<?php
declare(strict_types=1);

/**
 * Integração Editora Brico <-> Nuvemshop (Tiendanube).
 *
 * BIBLIOTECA INTERNA: só deve ser usada via require/include. Está bloqueada
 * por HTTP no Backend/.htaccess e fora da lista de endpoints do router.php.
 *
 * Nenhum segredo fica neste arquivo. Os valores vêm de variáveis de ambiente
 * ou, se não existirem, de um arquivo .env (na raiz do projeto ou uma pasta
 * acima dela). A variável de ambiente real sempre tem prioridade. Só são lidas
 * do .env as chaves BRICO_NUVEMSHOP_* e BRICO_GATEWAY_PAGAMENTO. O .env é
 * ignorado pelo Git e bloqueado por HTTP (.htaccess da raiz e router.php).
 *
 * Variáveis:
 *
 *   BRICO_GATEWAY_PAGAMENTO     mercadopago (padrão) | nuvemshop
 *   BRICO_NUVEMSHOP_STORE_ID    ID numérico da loja (user_id devolvido no OAuth)
 *   BRICO_NUVEMSHOP_TOKEN       access token do app para essa loja
 *   BRICO_NUVEMSHOP_APP_SECRET  opcional: "client secret" de app de parceiro (assina os webhooks)
 *   BRICO_NUVEMSHOP_WEBHOOK_TOKEN opcional: segredo (24+ caracteres A-Z a-z 0-9 _ -) enviado
 *                               na URL do webhook (?k=...). Use quando o app for "sob medida",
 *                               que não tem client secret. Pelo menos um dos dois é exigido
 *                               pelo webhook; a criação do pagamento não precisa de nenhum.
 *   BRICO_NUVEMSHOP_CONTATO     e-mail de contato (exigido no User-Agent da API)
 *   BRICO_NUVEMSHOP_API_VERSION opcional; padrão v1
 *   BRICO_NUVEMSHOP_NOVA_ABA    opcional; 1 = abre o pagamento em nova aba e mantém
 *                               o site acompanhando o pedido (não exige script na Nuvemshop)
 */

/**
 * Interpreta o conteúdo de um .env (NOME=valor), sem executar nada.
 * Só aceita BRICO_NUVEMSHOP_* e BRICO_GATEWAY_PAGAMENTO; ignora o resto.
 *
 * @return array<string,string>
 */
function bricoNuvemshopParseEnv(string $conteudo): array
{
    $conteudo = preg_replace('/^\xEF\xBB\xBF/', '', $conteudo) ?? $conteudo; // BOM do Windows
    $valores = [];
    foreach (preg_split('/\R/', $conteudo) ?: [] as $linha) {
        $linha = trim($linha);
        if ($linha === '' || $linha[0] === '#') {
            continue;
        }
        if (str_starts_with($linha, 'export ')) {
            $linha = ltrim(substr($linha, 7));
        }
        $posicao = strpos($linha, '=');
        if ($posicao === false) {
            continue;
        }
        $nome = trim(substr($linha, 0, $posicao));
        if (!preg_match('/^(?:BRICO_NUVEMSHOP_[A-Z0-9_]+|BRICO_GATEWAY_PAGAMENTO)$/D', $nome)) {
            continue;
        }
        $valor = trim(substr($linha, $posicao + 1));
        $tamanho = strlen($valor);
        if ($tamanho >= 2 && ($valor[0] === '"' || $valor[0] === "'") && $valor[$tamanho - 1] === $valor[0]) {
            $valor = substr($valor, 1, -1);
        } else {
            $valor = trim((string) preg_replace('/\s+#.*$/', '', $valor)); // comentário no fim da linha
        }
        $valores[$nome] = $valor;
    }
    return $valores;
}

/**
 * Valor de uma variável da integração: ambiente do processo primeiro,
 * depois o .env. Retorna '' quando não definida.
 */
function bricoNuvemshopEnv(string $nome): string
{
    $doAmbiente = getenv($nome);
    if (is_string($doAmbiente) && trim($doAmbiente) !== '') {
        return trim($doAmbiente);
    }
    if (defined('BRICO_NUVEMSHOP_IGNORAR_ARQUIVO_ENV')) {
        return ''; // Usado nos testes para não depender do .env de cada máquina.
    }

    static $doArquivo = null;
    if ($doArquivo === null) {
        $doArquivo = [];
        foreach ([dirname(__DIR__) . '/.env', dirname(__DIR__, 2) . '/.env'] as $caminho) {
            if (is_file($caminho) && is_readable($caminho)) {
                $conteudo = @file_get_contents($caminho);
                if (is_string($conteudo)) {
                    $doArquivo = bricoNuvemshopParseEnv($conteudo);
                    break;
                }
            }
        }
    }
    return trim($doArquivo[$nome] ?? '');
}

/** Gateway ativo no checkout. Qualquer valor desconhecido mantém o Mercado Pago. */
function bricoGatewayPagamento(): string
{
    $valor = strtolower(bricoNuvemshopEnv('BRICO_GATEWAY_PAGAMENTO'));
    return $valor === 'nuvemshop' ? 'nuvemshop' : 'mercadopago';
}

/** Abrir o checkout da Nuvemshop em nova aba, deixando o site aguardando a confirmação. */
function bricoNuvemshopAbrirEmNovaAba(): bool
{
    return bricoNuvemshopEnv('BRICO_NUVEMSHOP_NOVA_ABA') === '1';
}

/**
 * @return array{loja:string, token:string, segredo:string, webhookToken:string, contato:string, versao:string}
 * @throws RuntimeException quando a configuração está incompleta
 */
function bricoNuvemshopConfig(): array
{
    $loja = bricoNuvemshopEnv('BRICO_NUVEMSHOP_STORE_ID');
    $token = bricoNuvemshopEnv('BRICO_NUVEMSHOP_TOKEN');
    $segredo = bricoNuvemshopEnv('BRICO_NUVEMSHOP_APP_SECRET');
    $webhookToken = bricoNuvemshopEnv('BRICO_NUVEMSHOP_WEBHOOK_TOKEN');
    $contato = bricoNuvemshopEnv('BRICO_NUVEMSHOP_CONTATO');
    $versao = bricoNuvemshopEnv('BRICO_NUVEMSHOP_API_VERSION');
    if ($versao === '') {
        $versao = 'v1';
    }

    if (!ctype_digit($loja) || $token === '' || $contato === '') {
        throw new RuntimeException('Configuração da Nuvemshop incompleta (BRICO_NUVEMSHOP_*).');
    }
    if (!preg_match('/^(?:v1|[0-9]{4}-[0-9]{2})$/D', $versao)) {
        throw new RuntimeException('Versão da API da Nuvemshop inválida.');
    }
    if ($webhookToken !== '' && !preg_match('/^[A-Za-z0-9_-]{24,128}$/D', $webhookToken)) {
        throw new RuntimeException('BRICO_NUVEMSHOP_WEBHOOK_TOKEN deve ter 24 a 128 caracteres (A-Z a-z 0-9 _ -).');
    }
    // O contato vai para um cabeçalho HTTP: nada de quebras de linha.
    if (preg_match('/[\x00-\x1F\x7F]/', $contato . $token)) {
        throw new RuntimeException('Configuração da Nuvemshop contém caracteres inválidos.');
    }

    return [
        'loja' => $loja,
        'token' => $token,
        'segredo' => $segredo,
        'webhookToken' => $webhookToken,
        'contato' => $contato,
        'versao' => $versao,
    ];
}

/**
 * Chamada à API REST da Nuvemshop.
 *
 * A API usa o cabeçalho NÃO padrão "Authentication: bearer TOKEN" (não é
 * "Authorization") e recusa requisições sem User-Agent identificando o app.
 *
 * @return array{status:int, dados:mixed, erro:string}
 */
function bricoNuvemshopChamar(string $metodo, string $caminho, ?array $corpo = null): array
{
    $cfg = bricoNuvemshopConfig();
    $url = 'https://api.nuvemshop.com.br/' . $cfg['versao'] . '/' . $cfg['loja'] . '/' . ltrim($caminho, '/');

    $cabecalhos = [
        'Authentication: bearer ' . $cfg['token'],
        'User-Agent: EditoraBrico (' . $cfg['contato'] . ')',
        'Accept: application/json',
    ];
    $json = null;
    if ($corpo !== null) {
        $json = json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $cabecalhos[] = 'Content-Type: application/json';
    }

    $ch = curl_init($url);
    $opcoes = [
        CURLOPT_CUSTOMREQUEST => strtoupper($metodo),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $cabecalhos,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false, // Não encaminha o token para outra origem.
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    $cacert = __DIR__ . '/../certificados/cacert.pem';
    if (is_file($cacert)) {
        $opcoes[CURLOPT_CAINFO] = $cacert;
    }
    if ($json !== null) {
        $opcoes[CURLOPT_POSTFIELDS] = $json;
    }
    curl_setopt_array($ch, $opcoes);

    $resposta = curl_exec($ch);
    $erro = $resposta === false ? curl_error($ch) : '';
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status' => $status,
        'dados' => is_string($resposta) && $resposta !== '' ? json_decode($resposta, true) : null,
        'erro' => $erro,
    ];
}

/**
 * Valida o webhook: HMAC-SHA256 em hexadecimal do corpo BRUTO, usando o
 * "client secret" do app. Comparação em tempo constante.
 */
function bricoNuvemshopAssinaturaValida(string $corpoBruto, string $assinatura, string $segredo): bool
{
    $assinatura = strtolower(trim($assinatura));
    if ($segredo === '' || !preg_match('/^[a-f0-9]{64}$/D', $assinatura)) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $corpoBruto, $segredo), $assinatura);
}

/**
 * Converte um valor monetário da API ("29.90", "29", 29.9) em centavos,
 * sem aritmética de ponto flutuante nas comparações. Retorna null se inválido.
 */
function bricoNuvemshopCentavos(mixed $valor): ?int
{
    if (is_int($valor) || is_float($valor)) {
        $valor = number_format((float) $valor, 2, '.', '');
    }
    if (!is_string($valor)) {
        return null;
    }
    if (!preg_match('/^([0-9]{1,9})(?:\.([0-9]{1,4}))?$/D', trim($valor), $m)) {
        return null;
    }
    $decimais = rtrim($m[2] ?? '', '0');
    if (strlen($decimais) > 2) {
        return null; // Fração de centavo: não há como comparar com segurança.
    }
    return ((int) $m[1]) * 100 + (int) str_pad($decimais, 2, '0');
}

/** Centavos -> "12.50", formato decimal esperado pela API. */
function bricoNuvemshopDinheiro(int $centavos): string
{
    $centavos = max(0, $centavos);
    return sprintf('%d.%02d', intdiv($centavos, 100), $centavos % 100);
}

/** Aceita apenas https; a API pode devolver a URL sem esquema. */
function bricoNuvemshopUrlCheckout(mixed $url): ?string
{
    if (!is_string($url)) {
        return null;
    }
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
        $url = 'https://' . ltrim($url, '/');
    }
    if (!str_starts_with(strtolower($url), 'https://')
        || filter_var($url, FILTER_VALIDATE_URL) === false
        || strlen($url) > 500) {
        return null;
    }
    return $url;
}

/** Referência que identifica a compra nos pedidos da Nuvemshop (campo de nota). */
function bricoNuvemshopNovaReferencia(): string
{
    return bin2hex(random_bytes(16));
}

function bricoNuvemshopMontarNota(int $idCompra, string $referencia): string
{
    return 'brico-nuvemshop:' . $idCompra . ':' . $referencia;
}

/** @return array{id:int, referencia:string}|null */
function bricoNuvemshopLerNota(?string $nota): ?array
{
    if ($nota !== null && preg_match('/brico-nuvemshop:([1-9][0-9]*):([a-f0-9]{32})/', $nota, $m)) {
        return ['id' => (int) $m[1], 'referencia' => $m[2]];
    }
    return null;
}

/** A Nuvemshop trabalha com o nome do estado; o banco guarda a sigla (UF). */
function bricoNuvemshopNomeEstado(string $uf): string
{
    static $estados = [
        'AC' => 'Acre', 'AL' => 'Alagoas', 'AP' => 'Amapá', 'AM' => 'Amazonas',
        'BA' => 'Bahia', 'CE' => 'Ceará', 'DF' => 'Distrito Federal',
        'ES' => 'Espírito Santo', 'GO' => 'Goiás', 'MA' => 'Maranhão',
        'MT' => 'Mato Grosso', 'MS' => 'Mato Grosso do Sul', 'MG' => 'Minas Gerais',
        'PA' => 'Pará', 'PB' => 'Paraíba', 'PR' => 'Paraná', 'PE' => 'Pernambuco',
        'PI' => 'Piauí', 'RJ' => 'Rio de Janeiro', 'RN' => 'Rio Grande do Norte',
        'RS' => 'Rio Grande do Sul', 'RO' => 'Rondônia', 'RR' => 'Roraima',
        'SC' => 'Santa Catarina', 'SP' => 'São Paulo', 'SE' => 'Sergipe',
        'TO' => 'Tocantins',
    ];
    $sigla = strtoupper(trim($uf));
    return $estados[$sigla] ?? trim($uf);
}
