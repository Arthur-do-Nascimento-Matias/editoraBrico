<?php
/** Cotação de frete. Preço e dimensões vêm apenas do banco. */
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

/**
 * Normaliza a cotação do Melhor Envio para uma lista de serviços.
 * Quando apenas um serviço é solicitado, o JSON pode vir como objeto
 * direto: {"id":1,"name":"PAC","price":"...","company":{...}}.
 * Não percorra os campos desse objeto como se fossem serviços.
 */
function bricoNormalizarServicosCotacao(array $resposta): array
{
    if (isset($resposta['id']) && (
        array_key_exists('name', $resposta)
        || array_key_exists('price', $resposta)
        || array_key_exists('error', $resposta)
    )) {
        return [$resposta];
    }

    if (isset($resposta['data']) && is_array($resposta['data'])) {
        return bricoNormalizarServicosCotacao($resposta['data']);
    }

    return $resposta;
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

    // PAC dos Correios é o serviço 1 no Melhor Envio (API v2).
    // As três medidas cadastradas são dimensões físicas da embalagem.
    // A orientação é indiferente: o menor lado é a altura (espessura),
    // o intermediário é a largura, o maior é o comprimento.
    // Ex.: 24 x 16 x 3 cm => altura 3, largura 16, comprimento 24.
    $dimensoes = [
        (float) $livro['altura_cm'],
        (float) $livro['largura_cm'],
        (float) $livro['comprimento_cm'],
    ];
    sort($dimensoes, SORT_NUMERIC);
    [$altura, $largura, $comprimento] = $dimensoes;

    error_log('[BRICO PAC] Cotação solicitada: origem=' . $config['cep_origem']
        . ' destino=' . $cepDestino
        . ' livro=' . (int) $livro['id']
        . ' dimensões=' . json_encode(['altura' => $altura, 'largura' => $largura, 'comprimento' => $comprimento])
        . ' peso_kg=' . (float) $livro['peso_kg']);

    $payload = [
        'from' => ['postal_code' => $config['cep_origem']],
        'to' => ['postal_code' => $cepDestino],
        'services' => '1',
        'products' => [[
            'id' => (string) $livro['id'],
            'width' => $largura,
            'height' => $altura,
            'length' => $comprimento,
            'weight' => (float) $livro['peso_kg'],
            'insurance_value' => round((float) $livro['preco'], 2),
            'quantity' => 1,
        ]],
        'options' => ['receipt' => false, 'own_hand' => false],
    ];

    $curl = curl_init($host . '/api/v2/me/shipment/calculate');
    if ($curl === false) {
        throw new RuntimeException('Não foi possível iniciar a consulta de frete.');
    }

    $opcoesCurl = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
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
        $opcoesCurl[CURLOPT_CAINFO] = $cert;
    }
    curl_setopt_array($curl, $opcoesCurl);
    $resposta = curl_exec($curl);
    $erroCurl = curl_error($curl);
    $http = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($resposta === false) {
        error_log('[BRICO PAC] Falha de conexão: ' . $erroCurl);
        throw new RuntimeException('Não foi possível conectar ao serviço de frete.');
    }
    if ($http === 401 || $http === 403) {
        error_log('[BRICO PAC] Autorização recusada. HTTP ' . $http);
        throw new RuntimeException('A integração de frete precisa de autorização. Confira o token e o ambiente.');
    }
    if ($http < 200 || $http >= 300) {
        error_log('[BRICO PAC] HTTP ' . $http . ' | ' . substr($resposta, 0, 1200));
        throw new RuntimeException('O Melhor Envio não conseguiu calcular o PAC. Confira o peso, as dimensões e a configuração do envio.');
    }

    $dados = json_decode($resposta, true);
    if (!is_array($dados)) {
        throw new RuntimeException('Resposta inválida da transportadora.');
    }

    // A API pode retornar mensagem/erro de validação mesmo sem lista de serviços.
    if (isset($dados['message']) || isset($dados['errors'])) {
        error_log('[BRICO PAC] Retorno de validação: '
            . substr(json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0, 1800));
    }

    // A cotação de um único PAC pode vir como OBJETO e não como lista.
    // Sem esta normalização, o foreach interpreta company/packges como serviços.
    $dados = bricoNormalizarServicosCotacao($dados);

    $servicos = [];
    $diagnostico = [];
    foreach ($dados as $servico) {
        if (!is_array($servico)) {
            continue;
        }
        $id = filter_var($servico['id'] ?? null, FILTER_VALIDATE_INT);
        $empresa = $servico['company'] ?? null;
        $nome = trim((string) ($servico['name'] ?? ''));
        $erroServico = $servico['error'] ?? null;
        $diagnostico[] = [
            'id' => $id ?: null,
            'nome' => $nome,
            'empresa' => is_array($empresa) ? ($empresa['name'] ?? null) : null,
            'preco' => $servico['price'] ?? null,
            'preco_customizado' => $servico['custom_price'] ?? null,
            'erro' => $erroServico,
        ];

        if ($id !== 1 || !empty($erroServico)) {
            continue;
        }
        // ID de serviço 1 identifica PAC. Se a API trouxer company.id,
        // verifica também a transportadora; não depende de traduções de nomes.
        if (is_array($empresa) && isset($empresa['id']) && (int) $empresa['id'] !== 1) {
            continue;
        }
        $preco = $servico['custom_price'] ?? null;
        if (!is_numeric($preco) || (float) $preco <= 0) {
            $preco = $servico['price'] ?? null;
        }
        if (!is_numeric($preco) || (float) $preco <= 0) {
            continue;
        }
        $centavos = (int) round((float) $preco * 100);
        if ($centavos < 1) {
            continue;
        }
        $prazo = $servico['custom_delivery_time'] ?? $servico['delivery_time'] ?? null;
        $servicos[$id] = [
            'id' => $id,
            'nome' => 'PAC',
            'transportadora' => 'Correios',
            'valor_centavos' => $centavos,
            'prazo_dias' => is_numeric($prazo) ? max(0, (int) $prazo) : null,
        ];
    }

    if ($servicos === []) {
        // A API respondeu com sucesso, mas sem PAC com preço (ocorre, por exemplo,
        // quando origem e destino são muito próximos). Nesses casos o envio é
        // oferecido com frete grátis para o checkout poder avançar.
        // Falhas de conexão, autorização e HTTP de erro continuam lançando exceção
        // acima, para uma queda da API não virar frete grátis para todos os CEPs.
        error_log('[BRICO PAC] Sem cotação válida; aplicando frete grátis. Resposta detalhada: '
            . substr(json_encode($diagnostico, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0, 2500));
        $servicos[1] = [
            'id' => 1,
            'nome' => 'PAC',
            'transportadora' => 'Correios',
            'valor_centavos' => 0,
            'prazo_dias' => null,
        ];
    }

    // Somente uma modalidade foi solicitada; conserva formato usado no checkout.
    error_log('[BRICO PAC] PAC encontrado: preço em centavos=' . $servicos[1]['valor_centavos']
        . ', prazo=' . ($servicos[1]['prazo_dias'] ?? 'indisponível'));
    return array_values($servicos);
}
