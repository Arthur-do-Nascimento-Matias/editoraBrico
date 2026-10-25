<?php

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/notificacoesPedido.php";
// A conexão com o banco só é aberta depois da consulta externa à API,
// evitando "MySQL server has gone away" durante esperas pelo Mercado Pago.

/**
 * 1. ACEITAR SOMENTE POST
 */
if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") {
    http_response_code(405);
    exit("Método não permitido.");
}

/**
 * 2. LER O JSON UMA ÚNICA VEZ
 * Os dados ainda não estão autenticados neste ponto.
 */
$corpo = file_get_contents("php://input");
$dados = json_decode($corpo, true);

if (!is_array($dados)) {
    http_response_code(400);
    exit("JSON inválido.");
}

error_log("=== ORIGEM DA NOTIFICACAO (NAO VERIFICADA) ===");
error_log("Application ID: " . (isset($dados["application_id"])
    ? (string) $dados["application_id"]
    : "ausente"));
error_log("Live mode: " . var_export($dados["live_mode"] ?? null, true));
error_log("Tipo: " . (string) ($dados["type"] ?? "ausente"));
error_log("Acao: " . (string) ($dados["action"] ?? "ausente"));
error_log("===============================================");

/**
 * 3. OBTER OS DADOS DA ASSINATURA
 */
$xSignature = $_SERVER["HTTP_X_SIGNATURE"] ?? "";
$xRequestId = $_SERVER["HTTP_X_REQUEST_ID"] ?? "";

// O PHP pode converter pontos dos parâmetros GET em underscores.
$idOrderQuery = $_GET["data.id"] ?? $_GET["data_id"] ?? null;

error_log("=== ENTRADA DO WEBHOOK ===");
error_log("Query string: " . ($_SERVER["QUERY_STRING"] ?? ""));
error_log("Chaves GET: " . implode(", ", array_keys($_GET)));
error_log("X-Signature presente: " . ($xSignature !== "" ? "sim" : "nao"));
error_log("X-Request-Id presente: " . ($xRequestId !== "" ? "sim" : "nao"));
error_log("==========================");

if ($xSignature === "" || $xRequestId === "" || !is_string($idOrderQuery) || $idOrderQuery === "") {
    http_response_code(400);
    exit("Dados da assinatura incompletos.");
}

/**
 * 4. EXTRAIR TS E V1
 */
$partes = [];
foreach (explode(",", $xSignature) as $parte) {
    $item = explode("=", trim($parte), 2);
    if (count($item) === 2) {
        $partes[trim($item[0])] = trim($item[1]);
    }
}

$ts = $partes["ts"] ?? "";
$v1 = $partes["v1"] ?? "";
$secret = trim((string) MERCADOPAGO_WEBHOOK_SECRET);
$dataIdOriginal = trim($idOrderQuery);
$dataId = strtolower($dataIdOriginal);

if ($ts === "" || $v1 === "" || $secret === "" || !preg_match('/^[a-f0-9]{64}$/i', $v1)) {
    http_response_code(401);
    exit("Assinatura inválida ou incompleta.");
}

/**
 * 5. VALIDAR A ASSINATURA HMAC
 * Apenas o ID em minúsculas pode autorizar o processamento.
 * A versão original é calculada somente para diagnóstico.
 * Não depende do SDK do Mercado Pago.
 */
$manifestoMinusculo = "id:" . $dataId
    . ";request-id:" . $xRequestId
    . ";ts:" . $ts . ";";

$manifestoOriginal = "id:" . $dataIdOriginal
    . ";request-id:" . $xRequestId
    . ";ts:" . $ts . ";";

$assinaturaMinusculo = hash_hmac("sha256", $manifestoMinusculo, $secret);
$assinaturaOriginal = hash_hmac("sha256", $manifestoOriginal, $secret);
$assinaturaRecebida = strtolower($v1);

$confereMinusculo = hash_equals($assinaturaMinusculo, $assinaturaRecebida);
$confereOriginal = hash_equals($assinaturaOriginal, $assinaturaRecebida);

error_log(
    "Teste HMAC: manifesto_minusculo=" . ($confereMinusculo ? "OK" : "FALHOU")
    . " | manifesto_original=" . ($confereOriginal ? "OK" : "FALHOU")
    . " | ts_length=" . strlen($ts)
    . " | data_id_length=" . strlen($dataId)
    . " | request_id_length=" . strlen($xRequestId)
);

if (!$confereMinusculo) {
    error_log("Webhook Mercado Pago rejeitado: assinatura inválida.");
    http_response_code(401);
    exit("Assinatura inválida.");
}

/**
 * 6. VERIFICAR O TIPO DO EVENTO
 */
$tipo = $dados["type"] ?? ($_GET["type"] ?? null);
if ($tipo !== "order") {
    http_response_code(200);
    exit("Evento ignorado.");
}

/**
 * 7. OBTER O ID DA ORDER
 * Usar o mesmo ID que foi validado na assinatura.
 */
$idOrder = $dataIdOriginal;

if ($idOrder === "") {
    http_response_code(400);
    exit("ID da Order não informado.");
}

/**
 * 8. CONSULTAR A ORDER NA API DO MERCADO PAGO
 */
$accessToken = MERCADOPAGO_ACCESS_TOKEN;
$ch = curl_init();

curl_setopt_array($ch, [
    CURLOPT_URL => "https://api.mercadopago.com/v1/orders/" . rawurlencode($idOrder),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        "Authorization: Bearer " . $accessToken,
        "Accept: application/json"
    ],
    CURLOPT_TIMEOUT => 30,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_CAINFO => __DIR__ . "/../certificados/cacert.pem",
    CURLOPT_USERAGENT => "EditoraBrico/1.0"
]);

$resposta = curl_exec($ch);
$erroCurl = curl_error($ch);
$statusHTTP = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

/**
 * 9. TRATAR ERROS DE CONEXÃO
 */
if ($resposta === false) {
    error_log("Erro CURL ao consultar Order " . $idOrder . ": " . $erroCurl);
    http_response_code(500);
    exit("Erro ao consultar Order.");
}

/**
 * 10. TRATAR ORDER INEXISTENTE
 */
if ($statusHTTP === 400 || $statusHTTP === 404) {
    error_log("Order inexistente ou inválida: " . $idOrder . ". Nenhuma compra foi alterada.");
    http_response_code(200);
    exit("Notificação recebida; Order não encontrada.");
}

/**
 * 11. TRATAR OUTROS ERROS DA API
 */
if ($statusHTTP < 200 || $statusHTTP >= 300) {
    error_log("Erro Mercado Pago ao consultar Order " . $idOrder . ". HTTP " . $statusHTTP);
    http_response_code(500);
    exit("Erro ao consultar Order.");
}

/**
 * 12. DECODIFICAR A ORDER
 */
$order = json_decode($resposta, true);
if (!is_array($order)) {
    http_response_code(500);
    exit("Resposta inválida do Mercado Pago.");
}

// As consultas à API já terminaram. Abrir uma conexão nova agora.
try {
    require __DIR__ . '/conexao.php';
    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        throw new RuntimeException('Banco de dados indisponível.');
    }
} catch (Throwable $erroBanco) {
    error_log('Webhook: MySQL indisponível: ' . $erroBanco->getMessage());
    http_response_code(503); // solicita nova entrega da notificação
    exit('Falha temporária ao conectar ao banco.');
}

/**
 * 13. IDENTIFICAR A COMPRA DE FORMA INEQUÍVOCA.
 * Novas Orders usam brico-ID-RANDOM e só podem ser associadas à referência
 * persistida em tentativas_pix. Orders antigas numéricas SÓ são aceitas
 * se o ID da própria Order já estiver vinculado em compras.id_order_mp.
 */
$referencia = trim((string) ($order['external_reference'] ?? ''));
$legada = false;
$idCompra = null;
$idUsuarioTentativa = null;
if (preg_match('/^brico-([1-9][0-9]*)-([a-f0-9]{32})$/D', $referencia, $match)) {
    $idReferencia = (int) $match[1];
    $stmtRef = $mysqli->prepare('SELECT id_compra, id_usuario FROM tentativas_pix WHERE referencia_externa = ? LIMIT 1');
    $stmtRef->bind_param('s', $referencia);
    $stmtRef->execute();
    $tentativa = $stmtRef->get_result()->fetch_assoc();
    $stmtRef->close();
    if (!$tentativa || (int) $tentativa['id_compra'] !== $idReferencia) {
        error_log('Webhook: referencia nao reconhecida; Order=' . $idOrder);
        http_response_code(200);
        exit('Order sem tentativa local correspondente.');
    }
    $idCompra = (int) $tentativa['id_compra'];
    $idUsuarioTentativa = (int) $tentativa['id_usuario'];
} elseif (preg_match('/^[1-9][0-9]*$/D', $referencia)) {
    $idCompra = (int) $referencia;
    $legada = true;
} else {
    error_log('Webhook: referencia desconhecida na Order ' . $idOrder);
    http_response_code(200);
    exit('Referencia nao reconhecida.');
}

/**
 * 14. OBTER O PAGAMENTO
 */
$pagamento = $order["transactions"]["payments"][0] ?? null;
if (!is_array($pagamento)) {
    http_response_code(200);
    exit("Order ainda sem pagamento.");
}

$statusPagamentoMP = strtolower((string) ($pagamento["status"] ?? ""));
$statusDetalheMP = strtolower((string) ($pagamento["status_detail"] ?? ""));
$idPagamento = $pagamento["id"] ?? null;

/**
 * 15. CONVERTER O STATUS DO MERCADO PAGO
 */
switch ($statusPagamentoMP) {
    case "approved":
    case "processed":
        $novoStatusPagamento = "APROVADO";
        $novoStatusEntrega = "CATALOGADO";
        break;

    case "pending":
    case "action_required":
    case "in_process":
    case "processing":
    case "created":
        $novoStatusPagamento = "PENDENTE";
        $novoStatusEntrega = "PENDENTE";
        break;

    case "rejected":
        $novoStatusPagamento = "REJEITADO";
        $novoStatusEntrega = "PENDENTE";
        break;

    case "cancelled":
    case "canceled":
        $novoStatusPagamento = "CANCELADO";
        $novoStatusEntrega = "PENDENTE";
        break;

    case "refunded":
    case "charged_back":
        $novoStatusPagamento = "ESTORNADO";
        $novoStatusEntrega = "PENDENTE";
        break;

    default:
        error_log(
            "Status de pagamento não tratado: " . $statusPagamentoMP
            . " | Detalhe: " . $statusDetalheMP
            . " | Order: " . $idOrder
        );
        http_response_code(200);
        exit("Status ignorado.");
}

/**
 * 16. VALIDAR REFERÊNCIA, VALOR E VÍNCULO EM TRANSAÇÃO, ANTES DO UPDATE.
 * Nunca atualizar compra apenas por coincidência do ID auto_increment.
 */
$idPagamentoString = trim((string) ($idPagamento ?? ''));
if ($idPagamentoString === '') {
    error_log('Webhook: pagamento sem ID na Order ' . $idOrder);
    http_response_code(200);
    exit('Pagamento sem identificador.');
}
$valorMp = $order['total_amount'] ?? null;
$moeda = strtoupper((string) ($order['currency'] ?? 'BRL'));
if (!is_numeric($valorMp) || $moeda !== 'BRL') {
    error_log('Webhook: valor ou moeda inválidos na Order ' . $idOrder);
    http_response_code(200);
    exit('Valor ou moeda incompatível.');
}

try {
    $mysqli->begin_transaction();
    // A linha da compra fica bloqueada até concluir o update do pagamento
    // e a baixa do estoque. Notificações simultâneas aguardam o mesmo lock.
    $stmtCompra = $mysqli->prepare('SELECT id, id_user, id_livro, total, status,
        status_pagamento, id_order_mp, id_pagamento_mp,
        estoque_baixado_em, estoque_pendente
        FROM compras WHERE id = ? LIMIT 1 FOR UPDATE');
    $stmtCompra->bind_param('i', $idCompra);
    $stmtCompra->execute();
    $compra = $stmtCompra->get_result()->fetch_assoc();
    $stmtCompra->close();

    if (!$compra) {
        $mysqli->rollback();
        error_log('Webhook: compra ausente; Order=' . $idOrder);
        http_response_code(200);
        exit('Compra inexistente.');
    }

    $orderAtual = trim((string) ($compra['id_order_mp'] ?? ''));
    $pagamentoAtual = trim((string) ($compra['id_pagamento_mp'] ?? ''));
    $valorLocal = (int) round((float) $compra['total'] * 100);
    $valorRemoto = (int) round((float) $valorMp * 100);
    $usuarioCorreto = $idUsuarioTentativa === null || (int) $compra['id_user'] === $idUsuarioTentativa;
    $vinculoValido = $legada
        ? $orderAtual === $idOrder
        : ($orderAtual === '' || $orderAtual === $idOrder);
    $pagamentoCompativel = $pagamentoAtual === ''
        || $pagamentoAtual === $idPagamentoString
        || $pagamentoAtual === $idOrder; // Formato legado, que salvava ORD no campo pagamento.

    if (!$usuarioCorreto || !$vinculoValido || !$pagamentoCompativel || $valorLocal !== $valorRemoto) {
        $mysqli->rollback();
        error_log('Webhook: Order nao corresponde a compra atual. Order=' . $idOrder
            . ' compra=' . $idCompra . ' legado=' . ($legada ? 'sim' : 'nao')
            . ' valor_local=' . $compra['total'] . ' valor_mp=' . $valorMp);
        http_response_code(200);
        exit('Order divergente ignorada.');
    }

    // Nunca transformar uma compra já aprovada em pendente por evento atrasado.
    $statusAnterior = strtoupper(trim((string) $compra['status_pagamento']));
    if ($statusAnterior === 'APROVADO' && $novoStatusPagamento === 'PENDENTE') {
        $mysqli->commit();
        http_response_code(200);
        exit('Evento antigo ignorado.');
    }

    // Uma notificação repetida não pode rebaixar o status logístico,
    // especialmente se o pedido foi enviado ou aguarda reposição.
    if ($statusAnterior === 'APROVADO' && $novoStatusPagamento === 'APROVADO') {
        $novoStatusEntrega = (string) $compra['status'];
    }

    /**
     * 17. BAIXA TRANSACIONAL DO ESTOQUE.
     *
     * Uma compra deste checkout contém uma unidade de um livro (compras.id_livro).
     * Nunca retirar no momento de gerar o Pix: somente na primeira passagem
     * de um pagamento confirmado para APROVADO. O marcador persistente evita
     * baixar novamente se houver notificações duplicadas ou mudança de status.
     *
     * UPDATE condicional é atômico: estoque nunca fica negativo, mesmo
     * quando duas compras do mesmo livro são aprovadas ao mesmo tempo.
     */
    $estoqueBaixado = false;
    $estoqueInsuficiente = false;
    $primeiraAprovacao = $novoStatusPagamento === 'APROVADO'
        && $statusAnterior !== 'APROVADO';

    if ($primeiraAprovacao && empty($compra['estoque_baixado_em'])) {
        $idLivro = (int) ($compra['id_livro'] ?? 0);
        if ($idLivro > 0) {
            $stmtEstoque = $mysqli->prepare(
                'UPDATE livro SET estoque = estoque - 1
                 WHERE id = ? AND estoque IS NOT NULL AND estoque >= 1 LIMIT 1'
            );
            $stmtEstoque->bind_param('i', $idLivro);
            $stmtEstoque->execute();
            $estoqueBaixado = $stmtEstoque->affected_rows === 1;
            $stmtEstoque->close();
        }

        if ($estoqueBaixado) {
            $stmtBaixa = $mysqli->prepare(
                'UPDATE compras SET estoque_baixado_em = NOW(), estoque_pendente = 0
                 WHERE id = ? AND estoque_baixado_em IS NULL LIMIT 1'
            );
            $stmtBaixa->bind_param('i', $idCompra);
            $stmtBaixa->execute();
            if ($stmtBaixa->affected_rows !== 1) {
                throw new RuntimeException('Falha ao confirmar a baixa de estoque da compra ' . $idCompra);
            }
            $stmtBaixa->close();
        } else {
            // A cobrança já foi paga. Não rejeitar a aprovação financeira.
            // Registrar pendência para o administrador, sem criar estoque negativo.
            $estoqueInsuficiente = true;
            $stmtPendente = $mysqli->prepare(
                'UPDATE compras SET estoque_pendente = 1 WHERE id = ? LIMIT 1'
            );
            $stmtPendente->bind_param('i', $idCompra);
            $stmtPendente->execute();
            $stmtPendente->close();
            // Evitar marcar como catalogado um pedido sem unidade disponível.
            $novoStatusEntrega = 'AGUARDANDO_ESTOQUE';
        }
    }

    $stmtAtualizar = $mysqli->prepare('UPDATE compras
        SET status_pagamento = ?, status = ?, id_pagamento_mp = ?, id_order_mp = ?
        WHERE id = ? LIMIT 1');
    $stmtAtualizar->bind_param('ssssi', $novoStatusPagamento, $novoStatusEntrega,
        $idPagamentoString, $idOrder, $idCompra);
    $stmtAtualizar->execute();
    $linhasAlteradas = $stmtAtualizar->affected_rows;
    $stmtAtualizar->close();
    // Somente na aprovação: fila idempotente na mesma transação.
    if ($primeiraAprovacao) {
        bricoEmailCriarFila($mysqli, $idCompra);
    }
    $mysqli->commit();
} catch (Throwable $erro) {
    try { $mysqli->rollback(); } catch (Throwable $ignored) {}
    error_log('Webhook: falha ao atualizar compra ' . $idCompra . ': ' . $erro->getMessage());
    http_response_code(500);
    exit('Erro ao processar a notificação.');
}

// SMTP acontece APÓS o COMMIT. Falha de e-mail não desfaz compra nem baixa de estoque.
if ($novoStatusPagamento === 'APROVADO') {
    try {
        bricoEmailProcessarCompra($idCompra);
    } catch (Throwable $erroEmail) {
        error_log('[BRICO EMAIL] Avisos da compra ' . $idCompra
            . ': ' . $erroEmail->getMessage());
    }
}

if ($estoqueInsuficiente) {
    error_log('ATENCAO ESTOQUE: pagamento aprovado, mas sem unidade disponível; compra='
        . $idCompra . ' livro=' . (int) ($compra['id_livro'] ?? 0)
        . ' order=' . $idOrder . ' — verificar reposição/atendimento.');
}
error_log('Webhook Order conciliada: order=' . $idOrder . ' compra=' . $idCompra
    . ' status=' . $novoStatusPagamento
    . ' estoque=' . ($estoqueBaixado ? 'baixado' : ($estoqueInsuficiente ? 'pendente' : 'sem_nova_baixa'))
    . ' linhas=' . $linhasAlteradas);
http_response_code(200);
echo 'OK';
