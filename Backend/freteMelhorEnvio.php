<?php
/** Cotação de frete. Nenhuma informação de preço/dimensões vem do navegador. */
declare(strict_types=1);

function bricoConfigFrete(): array
{
    $arquivo = __DIR__ . '/configFrete.php';
    if (!is_file($arquivo)) {
        throw new RuntimeException('Configure Backend/configFrete.php antes de calcular o frete.');
    }
    $config = require $arquivo;
    if (!is_array($config)) {
        throw new RuntimeException('Configuração de frete inválida.');
    }
    $token = trim((string) ($config['token'] ?? ''));
    $origem = preg_replace('/\D/', '', (string) ($config['cep_origem'] ?? ''));
    $agent = trim((string) ($config['user_agent'] ?? ''));
    if ($token === '' || str_starts_with($token, 'COLE_') || !preg_match('/^\d{8}$/', $origem)
        || $agent === '' || !str_contains($agent, '@')) {
        throw new RuntimeException('Preencha token, CEP de origem e User-Agent em configFrete.php.');
    }
    $config['token'] = $token;
    $config['cep_origem'] = $origem;
    $config['user_agent'] = $agent;
    return $config;
}

function bricoLivroParaFrete(mysqli $mysqli, int $idLivro): array
{
    $stmt = $mysqli->prepare(
        'SELECT id, titulo, preco, peso_kg, altura_cm, largura_cm, comprimento_cm
         FROM livro WHERE id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $idLivro);
    $stmt->execute();
    $livro = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$livro) {
        throw new RuntimeException('Livro não encontrado.');
    }
    foreach (['peso_kg', 'altura_cm', 'largura_cm', 'comprimento_cm'] as $campo) {
        if (!isset($livro[$campo]) || (float) $livro[$campo] <= 0) {
            throw new RuntimeException('Este livro ainda não possui peso e dimensões cadastrados.');
        }
    }
    if ((float) $livro['preco'] <= 0) {
        throw new RuntimeException('Preço do livro inválido.');
    }
    return $livro;
}

/** @return array<int,array{id:int,nome:string,transportadora:string,valor_centavos:int,prazo_dias:?int}> */
function bricoCotarFrete(array $livro, string $cepDestino): array
{
    $cepDestino = preg_replace('/\D/', '', $cepDestino);
    if (!preg_match('/^\d{8}$/', $cepDestino)) {
        throw new InvalidArgumentException('Digite um CEP de destino válido.');
    }
    $config = bricoConfigFrete();
    $host = !empty($config['sandbox'])
        ? 'https://sandbox.melhorenvio.com.br'
        : 'https://melhorenvio.com.br';

    $payload = [
        'from' => ['postal_code' => $config['cep_origem']],
        'to' => ['postal_code' => $cepDestino],
        'products' => [[
            'id' => (string) $livro['id'],
            'width' => (float) $livro['largura_cm'],
            'height' => (float) $livro['altura_cm'],
            'length' => (float) $livro['comprimento_cm'],
            'weight' => (float) $livro['peso_kg'],
            'insurance_value' => round((float) $livro['preco'], 2),
            'quantity' => 1,
        ]],
        'options' => ['receipt' => false, 'own_hand' => false],
    ];

    $json = json_encode($payload, JSON_THROW_ON_ERROR);
    $curl = curl_init($host . '/api/v2/me/shipment/calculate');
    if ($curl === false) {
        throw new RuntimeException('Não foi possível iniciar a consulta de frete.');
    }
    $opcoes = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $config['token'],
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: ' . $config['user_agent'],
        ],
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    $cert = __DIR__ . '/../certificados/cacert.pem';
    if (is_file($cert)) {
        $opcoes[CURLOPT_CAINFO] = $cert;
    }
    curl_setopt_array($curl, $opcoes);
    $resposta = curl_exec($curl);
    $erro = curl_error($curl);
    $http = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($resposta === false) {
        error_log('Melhor Envio: erro de conexão: ' . $erro);
        throw new RuntimeException('Não foi possível conectar ao serviço de frete.');
    }
    if ($http === 401 || $http === 403) {
        error_log('Melhor Envio: token sem acesso à cotação. HTTP ' . $http);
        throw new RuntimeException('A integração de frete precisa de autorização. Confira o token e o ambiente.');
    }
    if ($http < 200 || $http >= 300) {
        error_log('Melhor Envio: falha ao cotar. HTTP ' . $http . ' | resposta ' . substr($resposta, 0, 300));
        throw new RuntimeException('Não foi possível calcular frete para este CEP. Confira os dados e tente novamente.');
    }
    $dados = json_decode($resposta, true);
    if (!is_array($dados)) {
        throw new RuntimeException('Resposta inválida da transportadora.');
    }

    $servicos = [];
    foreach ($dados as $servico) {
        // Ignora qualquer modalidade SEDEX
        $nomeServico = (string) ($servico['name'] ?? '');

        if (stripos($nomeServico, 'SEDEX') !== false) {
            continue;
        }
        if (!is_array($servico) || !isset($servico['id']) || !empty($servico['error'])) {
            continue;
        }
        // Somente Correios (empresa 1 na API do Melhor Envio).
        // A filtragem no backend protege também o checkout de IDs adulterados.
        $empresa = $servico['company'] ?? null;
        if (!is_array($empresa)
            || (int) ($empresa['id'] ?? 0) !== 1
            || strcasecmp(trim((string) ($empresa['name'] ?? '')), 'Correios') !== 0) {
            continue;
        }
        // Preços customizados refletem descontos/acréscimos configurados na conta.
        $preco = $servico['custom_price'] ?? $servico['price'] ?? null;
        if (!is_numeric($preco) || (float) $preco <= 0) {
            continue;
        }
        $id = filter_var($servico['id'], FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            continue;
        }
        $centavos = (int) round((float) $preco * 100);
        if ($centavos < 1) {
            continue;
        }
        $prazo = $servico['custom_delivery_time'] ?? $servico['delivery_time'] ?? null;
        $companhia = 'Correios';
        $servicos[$id] = [
            'id' => $id,
            'nome' => substr((string) ($servico['name'] ?? 'Entrega'), 0, 100),
            'transportadora' => substr((string) $companhia, 0, 100),
            'valor_centavos' => $centavos,
            'prazo_dias' => is_numeric($prazo) ? max(0, (int) $prazo) : null,
        ];
    }
    // Ordena os serviços pelo menor preço
    uasort(
        $servicos,
        fn($a, $b) => $a['valor_centavos'] <=> $b['valor_centavos']
    );

    // Retorna apenas o serviço mais barato
    return array_slice(array_values($servicos), 0, 1);
}
