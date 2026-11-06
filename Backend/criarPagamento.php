<?php
/**
 * Editora Bricô — criação/reabertura segura do Pix (Orders API).
 *
 * Execute a migração criar_tentativas_pix.sql antes de substituir este arquivo.
 * Uma tentativa é registrada antes do POST, para evitar novas Orders em refresh,
 * timeout e requisições paralelas. A referência externa é única mesmo após
 * restaurações do banco. Falhas incertas exigem reconciliação, nunca
 * a geração automática de uma segunda chave.
 */
declare(strict_types=1);
require_once __DIR__ . '/modoLancamento.php';
bricoBloquearCheckout();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Método não permitido.');
}

function pixEscapar(string $texto): string
{
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pixInterromper(string $mensagem, int $status = 409): never
{
    http_response_code($status);
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Verificação do Pix | Editora Bricô</title>'
        . '<style>body{background:#faf6ec;color:#171820;font:16px/1.6 Arial,sans-serif;'
        . 'padding:32px 16px}main{max-width:580px;margin:auto;border:1px solid #171820;'
        . 'padding:28px;background:#fffdf8}h1{font-size:26px}a{color:#68002f}'
        . '</style></head><body><main><h1>Verificação do pagamento Pix</h1><p>'
        . pixEscapar($mensagem) . '</p><p>Não faça outro pagamento antes de confirmar o estado desta compra.</p>'
        . '<a href="../Frontend/pedidos/meusPedidos.php">Consultar meus pedidos</a>'
        . '</main></body></html>';
    exit;
}

function pixUUIDv4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4),
        substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
}

/**
 * Abre uma conexão realmente nova com o MySQL.
 * Nunca reutilizar uma conexão que ficou aberta durante chamadas HTTP externas.
 * require (e não require_once) é intencional: conexao.php cria $mysqli.
 */
function pixNovaConexaoBanco(): mysqli
{
    $mysqli = null;
    require __DIR__ . '/conexao.php';
    if (!($mysqli instanceof mysqli)) {
        throw new RuntimeException('conexao.php não inicializou uma conexão MySQL.');
    }
    return $mysqli;
}

/** @return array{status:int, dados:mixed, erro:string, request_id:string} */
function pixChamarApi(string $metodo, string $endereco, string $token, ?string $corpo = null, ?string $chave = null): array
{
    $cabecalhos = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
    if ($corpo !== null) $cabecalhos[] = 'Content-Type: application/json';
    if ($chave !== null) $cabecalhos[] = 'X-Idempotency-Key: ' . $chave;

    $requestId = '';
    $ch = curl_init($endereco);
    $opcoes = [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $cabecalhos,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false, // Não encaminha o token para outra origem.
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'EditoraBrico/1.1',
        CURLOPT_HEADERFUNCTION => static function ($ch, string $linha) use (&$requestId): int {
            if (stripos($linha, 'x-request-id:') === 0) {
                $requestId = trim(substr($linha, strlen('x-request-id:')));
            }
            return strlen($linha);
        },
    ];
    $cacert = __DIR__ . '/../certificados/cacert.pem';
    if (is_file($cacert)) $opcoes[CURLOPT_CAINFO] = $cacert;
    if ($corpo !== null) $opcoes[CURLOPT_POSTFIELDS] = $corpo;
    curl_setopt_array($ch, $opcoes);
    $resposta = curl_exec($ch);
    $erro = $resposta === false ? curl_error($ch) : '';
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [
        'status' => $status,
        'dados' => is_string($resposta) ? json_decode($resposta, true) : null,
        'erro' => $erro,
        'request_id' => $requestId,
    ];
}

function pixVerificarOrder(array $order, string $referenciaExterna, string $total): bool
{
    if ((string) ($order['external_reference'] ?? '') !== $referenciaExterna) return false;
    $totalMp = $order['total_amount'] ?? null;
    return is_numeric($totalMp) && (int) round((float) $totalMp * 100) === (int) round((float) $total * 100);
}

/**
 * Registra por que uma Order não pode ser vinculada à compra atual.
 * Não registra token, CPF, e-mail nem dados de pagamento do comprador.
 */
function pixRegistrarConflito(int $idCompra, array $compra, array $order, string $etapa): void
{
    $campos = [
        'etapa=' . $etapa,
        'compra=' . $idCompra,
        'total_local=' . (string) ($compra['total'] ?? 'ausente'),
        'criada_local=' . (string) ($compra['data_compra'] ?? 'ausente'),
        'order_mp=' . (string) ($order['id'] ?? 'ausente'),
        'referencia_mp=' . (string) ($order['external_reference'] ?? 'ausente'),
        'total_mp=' . (string) ($order['total_amount'] ?? 'ausente'),
        'criada_mp=' . (string) ($order['created_date'] ?? 'ausente'),
        'status_mp=' . (string) ($order['status'] ?? 'ausente'),
        'moeda_mp=' . (string) ($order['currency'] ?? 'ausente'),
    ];
    // Uma linha por evento, sem caracteres de controle vindos da API.
    error_log('Pix Order incompatível: ' . substr(str_replace(["\r", "\n"], ' ', implode(' ', $campos)), 0, 1200));
}

/**
 * Busca Orders pela referência da compra sem permitir nova cobrança em caso
 * de falha, resposta incompleta ou limite de paginação.
 *
 * A API exige begin_date / end_date em RFC 3339. Pesquisamos pequenos
 * intervalos, sem data final futura, com page_size=20 (padrão documentado).
 *
 * @return array{ok:bool, orders:array}
 */
function pixBuscarOrders(string $referenciaExterna, int $idCompra, string $token, ?string $dataCompra): array
{
    $utc = new DateTimeZone('UTC');
    $agora = new DateTimeImmutable('now', $utc);
    $inicio = $agora->sub(new DateInterval('P7D'));

    if ($dataCompra !== null && trim($dataCompra) !== '') {
        try {
            // DATETIME do MySQL da loja é salvo no horário de Brasília.
            $dataLocal = new DateTimeImmutable(trim($dataCompra), new DateTimeZone('America/Sao_Paulo'));
            $dataUtc = $dataLocal->setTimezone($utc)->sub(new DateInterval('P2D'));
            if ($dataUtc < $inicio) $inicio = $dataUtc;
        } catch (Throwable $ex) {
            error_log('Pix busca: data da compra inválida #' . $idCompra);
            return ['ok' => false, 'orders' => []];
        }
    }

    // Pedidos muito antigos precisam de reconciliação supervisionada.
    // Jamais deixar uma busca parcial autorizar a criação de outro pagamento.
    if ($inicio < $agora->sub(new DateInterval('P90D'))) {
        error_log('Pix busca: compra antiga, revisão manual exigida #' . $idCompra);
        return ['ok' => false, 'orders' => []];
    }

    $orders = [];
    $cursor = $inicio;
    $tamanhoPagina = 20;

    while ($cursor < $agora) {
        $fim = $cursor->add(new DateInterval('P7D'));
        if ($fim > $agora) $fim = $agora;

        // Impossível avançar: segurança contra laço sem progresso.
        if ($fim <= $cursor) return ['ok' => false, 'orders' => []];

        for ($pagina = 1; $pagina <= 10; $pagina++) {
            $params = http_build_query([
                'begin_date' => $cursor->format('Y-m-d\TH:i:s.v\Z'),
                'end_date' => $fim->format('Y-m-d\TH:i:s.v\Z'),
                'external_reference' => $referenciaExterna,
                'type' => 'online',
                'page' => $pagina,
                'page_size' => $tamanhoPagina,
            ], '', '&', PHP_QUERY_RFC3986);

            $retorno = pixChamarApi(
                'GET',
                'https://api.mercadopago.com/v1/orders?' . $params,
                $token
            );
            $dados = $retorno['dados'];
            if ($retorno['status'] !== 200 || !is_array($dados) ||
                !isset($dados['data']) || !is_array($dados['data'])) {
                $detalhe = '';
                if (is_array($dados)) {
                    $erros = $dados['errors'] ?? [];
                    $primeiroErro = is_array($erros) && is_array($erros[0] ?? null) ? $erros[0] : [];
                    $codigo = (string) ($primeiroErro['code'] ?? $dados['code'] ?? $dados['error'] ?? '');
                    $mensagem = (string) ($primeiroErro['message'] ?? $dados['message'] ?? '');
                    $detalhe = ' code=' . $codigo . ' mensagem=' . $mensagem;
                }
                error_log('Pix busca de Orders falhou: compra=' . $idCompra
                    . ' HTTP=' . $retorno['status']
                    . ' request_id=' . $retorno['request_id']
                    . ' curl=' . $retorno['erro']
                    . ' periodo=' . $cursor->format('Y-m-d') . '/' . $fim->format('Y-m-d')
                    . ' pagina=' . $pagina
                    . ' ' . substr(str_replace(["\r", "\n"], ' ', $detalhe), 0, 450));
                return ['ok' => false, 'orders' => []];
            }

            foreach ($dados['data'] as $order) {
                if (!is_array($order) ||
                    (string) ($order['external_reference'] ?? '') !== $referenciaExterna) {
                    continue;
                }
                $idOrder = (string) ($order['id'] ?? '');
                if ($idOrder === '') {
                    error_log('Pix busca: Order sem ID na compra ' . $idCompra);
                    return ['ok' => false, 'orders' => []];
                }
                $orders[$idOrder] = $order;
            }

            // paging.total_pages é exposto como texto em algumas respostas.
            $paging = is_array($dados['paging'] ?? null) ? $dados['paging'] : [];
            $totalPaginas = filter_var($paging['total_pages'] ?? null, FILTER_VALIDATE_INT);
            if ($totalPaginas === false || $totalPaginas === null) {
                $total = filter_var($paging['total'] ?? null, FILTER_VALIDATE_INT);
                if ($total === false || $total === null) {
                    // Sem informações de paginação, não é seguro presumir que
                    // uma página cheia seja o conjunto completo.
                    if (count($dados['data']) >= $tamanhoPagina) {
                        error_log('Pix busca: paginação indeterminada na compra ' . $idCompra);
                        return ['ok' => false, 'orders' => []];
                    }
                    break;
                }
                $totalPaginas = (int) ceil($total / $tamanhoPagina);
            }

            if ($pagina >= $totalPaginas) break;
            if ($pagina === 10) {
                error_log('Pix busca: limite de paginação na compra ' . $idCompra);
                return ['ok' => false, 'orders' => []];
            }
        }

        $cursor = $fim;
    }

    return ['ok' => true, 'orders' => array_values($orders)];
}

/**
 * Compara criação da Order com a criação da compra local.
 * Orders anteriores à compra são históricas e não podem ser vinculadas.
 * Na ausência de datas confiáveis, o sistema bloqueia, por segurança.
 */
function pixOrderAnteriorACompra(array $order, ?string $dataCompra): ?bool
{
    if ($dataCompra === null || trim($dataCompra) === '') return null;
    $dataMp = (string) ($order['created_date'] ?? '');
    if ($dataMp === '') return null;
    try {
        $local = new DateTimeImmutable($dataCompra, new DateTimeZone('America/Sao_Paulo'));
        $remota = new DateTimeImmutable($dataMp);
        // Margem de 2 minutos para diferenças pequenas entre relógios.
        return $remota->getTimestamp() < $local->getTimestamp() - 120;
    } catch (Throwable $erro) {
        return null;
    }
}

/**
 * Para novas tentativas, não utilizar somente o ID auto_increment.
 * O sufixo aleatório evita colisões com compras de backups anteriores.
 * Ex.: brico-10-1c0fe2f72626c01f258793569d407b3c
 */
function pixNovaReferencia(int $idCompra): string
{
    return 'brico-' . $idCompra . '-' . bin2hex(random_bytes(16));
}

/** Consulta a Order inteira por ID, sem assumir que o resumo é suficiente. */
function pixDetalharOrder(array $resumo, string $token, int $idCompra): array
{
    $idOrder = (string) ($resumo['id'] ?? '');
    if ($idOrder === '') pixInterromper('Uma cobrança encontrada não possui identificador.');
    $detalhe = pixChamarApi('GET', 'https://api.mercadopago.com/v1/orders/' . rawurlencode($idOrder), $token);
    if ($detalhe['status'] !== 200 || !is_array($detalhe['dados'])) {
        error_log('Pix detalhe: compra=' . $idCompra . ' order=' . $idOrder
            . ' HTTP=' . $detalhe['status'] . ' request_id=' . $detalhe['request_id']);
        pixInterromper('Encontramos uma possível cobrança, mas não conseguimos verificar seus dados.');
    }
    return $detalhe['dados'];
}

/**
 * Grava identificadores sem sobrescrever estados/IDs atribuídos pelo webhook.
 * id_pagamento_mp recebe id do pagamento (PAY...), nunca o ID da Order (ORD...).
 */
function pixVincularOrder(mysqli $db, int $idCompra, int $idUsuario, array $order): void
{
    $orderId = (string) ($order['id'] ?? '');
    $paymentId = (string) ($order['transactions']['payments'][0]['id'] ?? '');
    if ($orderId === '') throw new RuntimeException('Order sem identificador.');
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT id_order_mp, id_pagamento_mp, status_pagamento FROM compras WHERE id = ? AND id_user = ? FOR UPDATE');
        $stmt->bind_param('ii', $idCompra, $idUsuario);
        $stmt->execute();
        $existente = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$existente) throw new RuntimeException('Compra não encontrada.');
        $idAnterior = trim((string) ($existente['id_order_mp'] ?? ''));
        if ($idAnterior !== '' && $idAnterior !== $orderId) {
            throw new RuntimeException('Compra já vinculada a uma Order diferente.');
        }
        $status = strtoupper(trim((string) ($existente['status_pagamento'] ?? '')));
        if (!in_array($status, ['PENDENTE', 'APROVADO'], true)) {
            throw new RuntimeException('Status local não permite vincular cobrança.');
        }
        $update = $db->prepare("UPDATE compras SET id_order_mp = ?, id_pagamento_mp = CASE
            WHEN (id_pagamento_mp IS NULL OR id_pagamento_mp = '') AND ? <> '' THEN ?
            ELSE id_pagamento_mp END WHERE id = ? AND id_user = ?");
        $update->bind_param('sssii', $orderId, $paymentId, $paymentId, $idCompra, $idUsuario);
        $update->execute();
        $update->close();
        $db->commit();
    } catch (Throwable $erro) {
        $db->rollback();
        throw $erro;
    }
}

$idUsuario = filter_var($_SESSION['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!is_int($idUsuario)) {
    header('Location: ../Frontend/login/login.php', true, 303);
    exit;
}
$idCompra = filter_var($_SESSION['brico_compra_pagamento_id'] ?? null, FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]);
if (!is_int($idCompra)) {
    pixInterromper('Nenhuma compra selecionada para pagamento nesta sessão.', 403);
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexao.php';

$accessToken = (string) MERCADOPAGO_ACCESS_TOKEN;
if (!str_starts_with($accessToken, 'APP_USR-')) {
    pixInterromper('Configuração do Mercado Pago inválida.', 503);
}

// A tabela de tentativas deve existir antes do primeiro uso.
try {
    $mysqli->query('SELECT id_compra, referencia_externa FROM tentativas_pix WHERE id_compra = 0 LIMIT 1');
} catch (Throwable $e) {
    error_log('Instale criar_tentativas_pix.sql: ' . $e->getMessage());
    pixInterromper('A proteção contra cobranças duplicadas ainda não foi instalada. Solicite ao administrador que execute a migração SQL.', 503);
}

// Aceita ambas as versões do esquema da Editora: data_compra ou criado_em.
$dataCompraSql = 'NULL AS data_compra';
foreach (['data_compra', 'criado_em'] as $campoData) {
    $campoSeguro = $mysqli->real_escape_string($campoData);
    $coluna = $mysqli->query("SHOW COLUMNS FROM compras LIKE '$campoSeguro'");
    $presente = $coluna && $coluna->num_rows > 0;
    if ($coluna) $coluna->free();
    if ($presente) {
        $dataCompraSql = 'c.`' . $campoData . '` AS data_compra';
        break;
    }
}

$stmt = $mysqli->prepare('SELECT c.id, c.id_user, c.id_livro, c.total, ' . $dataCompraSql . ',
        c.status_pagamento, c.id_pagamento_mp, c.id_order_mp,
        l.titulo, u.email
    FROM compras AS c
    INNER JOIN livro AS l ON l.id = c.id_livro
    INNER JOIN usuarios AS u ON u.id = c.id_user
    WHERE c.id = ? AND c.id_user = ? LIMIT 1');
$stmt->bind_param('ii', $idCompra, $idUsuario);
$stmt->execute();
$compra = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$compra) pixInterromper('Compra não encontrada.', 404);
$statusLocal = strtoupper(trim((string) $compra['status_pagamento']));
if ($statusLocal === 'APROVADO') {
    header('Location: ../Frontend/pedidoConfirmado/pedido-confirmado.php?id=' . $idCompra, true, 303);
    exit;
}
if ($statusLocal !== 'PENDENTE') pixInterromper('Esta compra não está aguardando pagamento.');

$total = number_format((float) $compra['total'], 2, '.', '');
if ((float) $compra['total'] <= 0) pixInterromper('Valor da compra inválido.', 422);
$titulo = (string) $compra['titulo'];
$email = (string) $compra['email'];
$order = null;

// Identifica a referência persistida da tentativa, se existir.
$stmtTentativa = $mysqli->prepare('SELECT referencia_externa, hash_corpo FROM tentativas_pix WHERE id_compra = ? LIMIT 1');
$stmtTentativa->bind_param('i', $idCompra);
$stmtTentativa->execute();
$tentativaAnterior = $stmtTentativa->get_result()->fetch_assoc() ?: null;
$stmtTentativa->close();
$referenciaTentativa = trim((string) ($tentativaAnterior['referencia_externa'] ?? ''));
// Compras antigas usam apenas o ID; novas usam brico-ID-RANDOM.
$referenciaEsperada = $referenciaTentativa !== '' ? $referenciaTentativa : (string) $idCompra;
if ($referenciaTentativa !== '' && !preg_match('/^brico-[1-9][0-9]*-[a-f0-9]{32}$/D', $referenciaTentativa)) {
    pixInterromper('Referência de pagamento inválida no banco. Requer revisão do administrador.');
}

// A recuperação pode fazer diversas requisições à API (até dezenas de segundos).
// Encerramos a conexão antes de iniciar qualquer GET ao Mercado Pago.
$mysqli->close();
$mysqli = null;

// 1) Reabre a Order registrada, evitando criar outra ao atualizar a página.
$orderLocal = trim((string) ($compra['id_order_mp'] ?? ''));
$pagamentoLocal = trim((string) ($compra['id_pagamento_mp'] ?? ''));
if ($orderLocal === '' && str_starts_with($pagamentoLocal, 'ORD')) $orderLocal = $pagamentoLocal;

if ($orderLocal !== '') {
    $resposta = pixChamarApi('GET', 'https://api.mercadopago.com/v1/orders/' . rawurlencode($orderLocal), $accessToken);
    if ($resposta['status'] !== 200 || !is_array($resposta['dados'])) {
        error_log('Consulta Order ' . $orderLocal . ': HTTP ' . $resposta['status'] . ', request_id ' . $resposta['request_id']);
        pixInterromper('Já existe uma cobrança nesta compra, mas não conseguimos consultar o Mercado Pago. Tente consultar o pedido mais tarde.');
    }
    $order = $resposta['dados'];
    if (!pixVerificarOrder($order, $referenciaEsperada, $total)) {
        pixRegistrarConflito($idCompra, $compra, $order, 'order_ja_registrada');
        pixInterromper('Os dados da cobrança não coincidem com os dados da compra. Entre em contato com a editora.');
    }
} else {
    // 2) Tentativas novas têm referência exclusiva, gravada antes do POST.
    if ($tentativaAnterior !== null && $referenciaTentativa === '') {
        pixInterromper('Foi encontrada uma tentativa antiga sem referência exclusiva. É necessário reconciliar a cobrança antes de prosseguir.');
    }

    if ($tentativaAnterior !== null) {
        // Reabertura após timeout/refresh: consulta apenas a referência já gravada.
        // Se nada for encontrado, NÃO envia um segundo POST automaticamente.
        $busca = pixBuscarOrders($referenciaTentativa, $idCompra, $accessToken,
            (string) ($compra['data_compra'] ?? ''));
        if (!$busca['ok']) pixInterromper('Não foi possível recuperar a tentativa Pix já registrada.');
        if (count($busca['orders']) !== 1) {
            pixInterromper('Já existe uma tentativa de Pix registrada, mas ela ainda não pôde ser reconciliada no Mercado Pago.');
        }
        $order = pixDetalharOrder($busca['orders'][0], $accessToken, $idCompra);
        if (!pixVerificarOrder($order, $referenciaTentativa, $total)) {
            pixRegistrarConflito($idCompra, $compra, $order, 'tentativa_existente');
            pixInterromper('A cobrança retornada não corresponde à tentativa Pix cadastrada.');
        }
    } else {
        // 3) Verifica possíveis Orders LEGADAS usando external_reference numérica.
        // Uma Order antiga, criada ANTES da compra, não é a cobrança deste pedido.
        // Qualquer Order com data incerta ou criada depois obriga revisão manual.
        $legadas = pixBuscarOrders((string) $idCompra, $idCompra, $accessToken,
            (string) ($compra['data_compra'] ?? ''));
        if (!$legadas['ok']) pixInterromper('Não foi possível verificar as cobranças antigas. Não será criado outro Pix.');
        foreach ($legadas['orders'] as $resumo) {
            $antiga = pixDetalharOrder($resumo, $accessToken, $idCompra);
            $anterior = pixOrderAnteriorACompra($antiga, (string) ($compra['data_compra'] ?? ''));
            if ($anterior === true) {
                error_log('Pix: ignorando Order histórica anterior à compra atual, compra=' . $idCompra
                    . ' order=' . (string) ($antiga['id'] ?? '?')
                    . ' criada=' . (string) ($antiga['created_date'] ?? '?'));
                continue;
            }
            pixRegistrarConflito($idCompra, $compra, $antiga, 'order_legada_nao_reconciliada');
            pixInterromper('Foi localizada uma cobrança antiga ou com data incerta que pode pertencer a esta compra. Solicite a revisão do atendimento.');
        }

        // 4) Não foi identificada cobrança da compra atual: registrar a nova
        // referência exclusiva e a chave de idempotência ANTES de chamar a API.
        $cpf = preg_replace('/\D/', '', (string) ($_SESSION['cpf_pagamento'] ?? ''));
        if (strlen($cpf) !== 11) pixInterromper('CPF inválido ou sessão de pagamento expirada. Volte ao checkout.', 400);

        $referenciaEsperada = pixNovaReferencia($idCompra);
        $dadosOrder = [
            'type' => 'online',
            'external_reference' => $referenciaEsperada,
            'total_amount' => $total,
            'processing_mode' => 'automatic',
            'transactions' => ['payments' => [[
                'amount' => $total,
                'payment_method' => ['id' => 'pix', 'type' => 'bank_transfer'],
            ]]],
            'payer' => ['email' => $email],
        ];
        if (defined('MERCADOPAGO_TESTE') && MERCADOPAGO_TESTE === true) {
            $dadosOrder['payer']['first_name'] = 'APRO';
        }
        $json = json_encode($dadosOrder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $hashCorpo = hash('sha256', $json);
        $novaChave = pixUUIDv4();
        // Foi feita uma busca remota longa. A conexão inicial está fechada;
        // abrimos outra APENAS durante a gravação anterior ao POST.
        try {
            $mysqli = pixNovaConexaoBanco();
            $stmt = $mysqli->prepare('INSERT IGNORE INTO tentativas_pix
                (id_compra, id_usuario, chave_idempotencia, hash_corpo, referencia_externa)
                VALUES (?, ?, ?, ?, ?)');
            $stmt->bind_param('iisss', $idCompra, $idUsuario, $novaChave, $hashCorpo, $referenciaEsperada);
            $stmt->execute();
            $registrou = $stmt->affected_rows === 1;
            $stmt->close();
            $mysqli->close();
            $mysqli = null;
        } catch (Throwable $erroBanco) {
            error_log('Pix: falha ao registrar tentativa ANTES do POST, compra=' . $idCompra
                . ': ' . $erroBanco->getMessage());
            pixInterromper('Não foi possível registrar a tentativa Pix no banco. Nenhuma nova cobrança foi solicitada.', 503);
        }
        if (!$registrou) {
            // Outra requisição venceu a disputa; não envia POST concorrente.
            pixInterromper('Outra tentativa Pix já foi iniciada para esta compra. Consulte o pedido antes de continuar.');
        }

        // Somente após persistir a tentativa podemos chamar o Mercado Pago.
        $retorno = pixChamarApi('POST', 'https://api.mercadopago.com/v1/orders', $accessToken, $json, $novaChave);
        $statusHttp = (int) $retorno['status'];
        $erroApi = (string) ($retorno['dados']['errors'][0]['code'] ?? ($retorno['erro'] !== '' ? 'curl_error' : 'api_error'));

        // Mesmo que a API tenha criado a cobrança, uma falha MySQL não autoriza
        // gerar outra. A referência e a chave já estão persistidas em tentativas_pix.
        try {
            $mysqli = pixNovaConexaoBanco();
            $updateTentativa = $mysqli->prepare('UPDATE tentativas_pix SET ultimo_http = ?, ultimo_erro = ? WHERE id_compra = ?');
            $updateTentativa->bind_param('isi', $statusHttp, $erroApi, $idCompra);
            $updateTentativa->execute();
            $updateTentativa->close();
            $mysqli->close();
            $mysqli = null;
        } catch (Throwable $erroBanco) {
            error_log('Pix: erro ao registrar resposta da API, compra=' . $idCompra
                . ' HTTP=' . $statusHttp . ' order=' . (string) ($retorno['dados']['id'] ?? '')
                . ': ' . $erroBanco->getMessage());
            pixInterromper('O Mercado Pago pode ter recebido a cobrança, mas houve falha ao atualizar o banco. Não tente pagar novamente antes de verificar o pedido.', 503);
        }

        if ($statusHttp >= 200 && $statusHttp < 300 && is_array($retorno['dados'])) {
            $order = $retorno['dados'];
        } else {
            error_log('Erro criar Pix: compra=' . $idCompra . ' HTTP=' . $statusHttp
                . ' code=' . $erroApi . ' request_id=' . $retorno['request_id']);
            // Recupera pela referência NOVA e exclusiva, jamais pelo ID numérico.
            $recuperacao = pixBuscarOrders($referenciaEsperada, $idCompra, $accessToken,
                (string) ($compra['data_compra'] ?? ''));
            if ($recuperacao['ok'] && count($recuperacao['orders']) === 1) {
                $detalhe = pixDetalharOrder($recuperacao['orders'][0], $accessToken, $idCompra);
                if (pixVerificarOrder($detalhe, $referenciaEsperada, $total)) {
                    $order = $detalhe;
                }
            }
            if ($order === null) {
                pixInterromper('A tentativa Pix não pôde ser confirmada (HTTP ' . $statusHttp . ', código ' . $erroApi
                    . '). Nenhuma segunda cobrança será criada automaticamente. Solicite uma reconciliação ao atendimento.');
            }
        }
    }
}

// 4) Revalida referência e valor ANTES de vincular a Order.
if (!is_array($order) || !pixVerificarOrder($order, $referenciaEsperada, $total)) {
    if (is_array($order)) pixRegistrarConflito($idCompra, $compra, $order, 'validacao_final');
    pixInterromper('A cobrança retornada não corresponde à sua compra.');
}

try {
    // Nenhuma conexão ficou aberta durante consultas remotas ou recuperação.
    $mysqli = pixNovaConexaoBanco();
    pixVincularOrder($mysqli, $idCompra, $idUsuario, $order);

    $stmt = $mysqli->prepare('SELECT status_pagamento, id_order_mp FROM compras WHERE id = ? AND id_user = ? LIMIT 1');
    $stmt->bind_param('ii', $idCompra, $idUsuario);
    $stmt->execute();
    $estadoCompra = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $mysqli->close();
    $mysqli = null;
} catch (Throwable $erro) {
    error_log('Pix: falha ao vincular/reconsultar Order na compra ' . $idCompra
        . ', order=' . (string) ($order['id'] ?? '') . ': ' . $erro->getMessage());
    pixInterromper('Uma cobrança pode existir, mas não foi possível vinculá-la ao pedido. Procure o atendimento.', 503);
}

if (!$estadoCompra) pixInterromper('Compra não encontrada após a criação da cobrança.', 404);
$statusAtual = strtoupper(trim((string) $estadoCompra['status_pagamento']));
if ($statusAtual === 'APROVADO') {
    header('Location: ../Frontend/pedidoConfirmado/pedido-confirmado.php?id=' . $idCompra, true, 303);
    exit;
}
if ($statusAtual !== 'PENDENTE' || (string) ($estadoCompra['id_order_mp'] ?? '') !== (string) ($order['id'] ?? '')) {
    pixInterromper('A compra não está mais pendente ou foi vinculada a outra cobrança.');
}

$pagamento = $order['transactions']['payments'][0] ?? [];
$paymentMethod = is_array($pagamento) ? ($pagamento['payment_method'] ?? []) : [];
$qrCode = (string) ($paymentMethod['qr_code'] ?? '');
$qrCodeBase64 = (string) ($paymentMethod['qr_code_base64'] ?? '');
$ticketUrl = (string) ($paymentMethod['ticket_url'] ?? '');
if ($qrCode === '' && $qrCodeBase64 === '' && $ticketUrl === '') {
    pixInterromper('A cobrança foi localizada, mas os dados do Pix ainda não estão disponíveis. Consulte novamente o pedido ou contate a editora.');
}
unset($_SESSION['cpf_pagamento']);
session_write_close();
?>


<!DOCTYPE html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Pagamento Pix | Editora Brico</title>

    <style>

        * { box-sizing: border-box; }

        body {

            margin: 0;

            padding: 36px 16px 60px;

            color: #171820;

            background: #faf6ec;

            font-family: Arial, Helvetica, sans-serif;

        }

        .container {

            width: min(100%, 620px);

            margin: 0 auto;

            padding: 32px;

            border: 1px solid #e7ddd1;

            border-radius: 15px;

            background: white;

            box-shadow: 0 12px 36px #17182012;

        }

        .brand { display: block; margin-bottom: 24px; font-size: .85rem; font-weight: 800; letter-spacing: .12em; color: #68002f; }

        h1 { margin: 0 0 10px; font-size: clamp(1.65rem, 4vw, 2rem); }

        h2 { margin: 0 0 10px; font-size: 1.45rem; }

        p { line-height: 1.5; }

        .muted { color: #625e5e; }

        .dados-compra { margin: 18px 0; padding: 15px; border-radius: 10px; background: #faf6ec; }

        .dados-compra p { margin: 4px 0; }

        .status {

            margin: 18px 0;

            padding: 16px 18px;

            border: 1px solid #e4d5a8;

            border-radius: 10px;

            background: #fff8df;

            color: #5f4400;

        }

        .status strong { display: block; margin-bottom: 4px; }

        .status p { margin: 0; font-size: .95rem; }

        .status.aprovado { background: #edf9ef; color: #17572b; border-color: #bce5c4; }

        .status.erro { background: #fff0f0; color: #852525; border-color: #f2caca; }

        .pix-area { text-align: center; }

        .qr-code { display: block; width: min(280px, 100%); margin: 20px auto; }

        .pix-code {

            display: block;

            width: 100%;

            min-height: 104px;

            padding: 12px;

            margin: 10px 0 0;

            border: 1px solid #cfc4b9;

            border-radius: 8px;

            resize: vertical;

            font-size: .88rem;

            background: #fdfbf8;

        }

        .copiar, .ticket {

            display: inline-block;

            padding: 12px 20px;

            margin-top: 12px;

            background: #68002f;

            border: 0;

            border-radius: 8px;

            color: white;

            font-size: 1rem;

            font-weight: 700;

            cursor: pointer;

            text-decoration: none;

        }

        .copiar:hover, .ticket:hover { background: #510025; }

        .confirmacao { padding: 18px 0 8px; text-align: center; }

        .check { font-size: 3rem; color: #267744; }

        .hidden { display: none !important; }

        @media (max-width: 550px) { .container { padding: 22px 18px; } }

    </style>

</head>

<body>

<main class="container">

    <span class="brand">EDITORA BRICO</span>

    <h1>Pagamento via Pix</h1>

    <p class="muted">Após a confirmação do pagamento, você será redirecionado automaticamente.</p>

    <section class="dados-compra" aria-label="Dados da compra">

        <p>Compra <strong>#<?= (int) $idCompra ?></strong></p>

        <p><strong><?= htmlspecialchars((string) $titulo, ENT_QUOTES, 'UTF-8') ?></strong></p>

        <p>Valor: <strong>R$ <?= htmlspecialchars(number_format((float) $compra['total'], 2, ',', '.'), ENT_QUOTES, 'UTF-8') ?></strong></p>

    </section>

    <div id="estadoPagamento" class="status" role="status" aria-live="polite" aria-atomic="true">

        <strong id="tituloEstado">Aguardando confirmação do Pix</strong>

        <p id="mensagemEstado">Estamos verificando seu pagamento.</p>

    </div>

    <section id="pixArea" class="pix-area" aria-label="Dados para pagamento Pix">

        <?php if (!empty($qrCodeBase64)): ?>

            <img class="qr-code"

                 src="data:image/png;base64,<?= htmlspecialchars((string) $qrCodeBase64, ENT_QUOTES, 'UTF-8') ?>"

                 alt="QR Code para realizar o pagamento Pix">

        <?php elseif (!empty($ticketUrl)): ?>

            <p><a class="ticket" target="_blank" rel="noopener noreferrer"

                  href="<?= htmlspecialchars((string) $ticketUrl, ENT_QUOTES, 'UTF-8') ?>">Abrir pagamento Pix</a></p>

        <?php endif; ?>

        <?php if (!empty($qrCode)): ?>

            <label for="pixCode"><strong>Pix Copia e Cola</strong></label>

            <textarea id="pixCode" class="pix-code" readonly><?= htmlspecialchars((string) $qrCode, ENT_QUOTES, 'UTF-8') ?></textarea>

            <button id="copiarPix" type="button" class="copiar">Copiar Pix</button>

        <?php endif; ?>

    </section>

    <section id="confirmacao" class="confirmacao hidden" aria-live="polite">

        <div class="check" aria-hidden="true">✓</div>

        <h2>Pagamento confirmado!</h2>

        <p>Recebemos a confirmação do Mercado Pago. Sua compra foi registrada com sucesso.</p>

        <p class="muted">Pedido #<?= (int) $idCompra ?></p>

    </section>

</main>

<script>

    // O identificador é da compra local; a consulta verifica a sessão e a propriedade da compra.

    const idCompra = <?= json_encode((int) $idCompra) ?>;

    const urlConsulta = new URL('consultarPagamento.php', window.location.href);

    urlConsulta.searchParams.set('id', idCompra);

    const urlConfirmacao = new URL('../Frontend/pedidoConfirmado/pedido-confirmado.php', window.location.href);

    urlConfirmacao.searchParams.set('id', idCompra);

    const estado = document.getElementById('estadoPagamento');

    const tituloEstado = document.getElementById('tituloEstado');

    const mensagemEstado = document.getElementById('mensagemEstado');

    const areaPix = document.getElementById('pixArea');

    const confirmacao = document.getElementById('confirmacao');

    const botaoCopiar = document.getElementById('copiarPix');

    if (botaoCopiar) {

        botaoCopiar.addEventListener('click', async () => {

            const campo = document.getElementById('pixCode');

            try {

                await navigator.clipboard.writeText(campo.value);

                botaoCopiar.textContent = 'Código copiado!';

                setTimeout(() => { botaoCopiar.textContent = 'Copiar Pix'; }, 2200);

            } catch (error) {

                campo.focus();

                campo.select();

                const copiado = document.execCommand('copy');

                botaoCopiar.textContent = copiado ? 'Código copiado!' : 'Selecione e copie o código';

            }

        });

    }

    let ativo = true;

    let errosSeguidos = 0;

    function atualizarVisual(classe, titulo, mensagem) {

        estado.className = 'status' + (classe ? ' ' + classe : '');

        tituloEstado.textContent = titulo;

        mensagemEstado.textContent = mensagem;

    }

    async function consultarStatus() {

        if (!ativo) return;

        try {

            const resposta = await fetch(urlConsulta, {

                method: 'GET',

                credentials: 'same-origin',

                cache: 'no-store',

                headers: { 'Accept': 'application/json' }

            });

            if (resposta.status === 401) {

                ativo = false;

                atualizarVisual('erro', 'Sessão encerrada', 'Entre na sua conta novamente para acompanhar o pedido.');

                return;

            }

            if (!resposta.ok) throw new Error('Falha na consulta do pagamento');

            const dados = await resposta.json();

            if (!dados.ok) throw new Error('Resposta inesperada');

            errosSeguidos = 0;

            const status = String(dados.status_pagamento || '').toUpperCase();

            if (status === 'APROVADO') {

                ativo = false;

                areaPix.classList.add('hidden');

                atualizarVisual('aprovado', 'Pix aprovado!', 'Abrindo a confirmação do pedido…');

                window.location.replace(urlConfirmacao.href);

                return;

            }

            if (['REJEITADO', 'CANCELADO', 'ESTORNADO'].includes(status)) {

                ativo = false;

                atualizarVisual('erro', 'Pagamento não concluído',

                    'Status atual: ' + status + '. Entre em contato com a loja se precisar de ajuda.');

                return;

            }

            atualizarVisual('', 'Aguardando confirmação do Pix',

                'Estamos verificando o pagamento. Você não precisa atualizar a página.');

        } catch (error) {

            errosSeguidos++;

            if (errosSeguidos >= 3) {

                atualizarVisual('', 'Aguardando confirmação do Pix',

                    'Não foi possível consultar o status agora. Tentaremos novamente automaticamente.');

            }

        }

        if (ativo) setTimeout(consultarStatus, 4000);

    }

    consultarStatus();

</script>

</body>

</html>
