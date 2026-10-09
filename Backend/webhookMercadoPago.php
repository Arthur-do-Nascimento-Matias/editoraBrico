<?php

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/conexao.php";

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

/**
 * 13. IDENTIFICAR A COMPRA
 */
$idCompra = $order["external_reference"] ?? null;
if ($idCompra === null || $idCompra === "") {
    error_log("Order " . $idOrder . " sem external_reference.");
    http_response_code(200);
    exit("Order sem referência de compra.");
}

$idCompra = filter_var($idCompra, FILTER_VALIDATE_INT);
if (!$idCompra || $idCompra < 1) {
    error_log("ID de compra inválido na Order " . $idOrder);
    http_response_code(200);
    exit("Referência de compra inválida.");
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

    case "expired":
        $novoStatusPagamento = "EXPIRADO";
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
 * 16. ATUALIZAR A COMPRA NO BANCO
 */
$stmt = $mysqli->prepare(
    "UPDATE compras
     SET status_pagamento = CASE
           WHEN ? = 'PENDENTE' AND status_pagamento IN
                ('APROVADO', 'EXPIRADO', 'CANCELADO', 'REJEITADO', 'ESTORNADO')
                THEN status_pagamento
           WHEN status_pagamento = 'EXPIRADO' AND ? = 'CANCELADO'
                THEN status_pagamento
           ELSE ? END,
         status = CASE
           WHEN status IN ('EM_PREPARACAO', 'ENVIADO', 'ENTREGUE') THEN status
           WHEN status = 'CATALOGADO' AND ? <> 'APROVADO' THEN status
           ELSE ? END,
         id_pagamento_mp = ?,
         id_order_mp = COALESCE(id_order_mp, ?)
     WHERE id = ? AND (id_order_mp IS NULL OR id_order_mp = ?)
     LIMIT 1"
);

if (!$stmt) {
    error_log("Erro ao preparar UPDATE da compra " . $idCompra . ": " . $mysqli->error);
    http_response_code(500);
    exit("Erro ao preparar atualização da compra.");
}

$idPagamentoString = (string) ($idPagamento ?? $idOrder);
$stmt->bind_param(
    "sssssssis",
    $novoStatusPagamento,
    $novoStatusPagamento,
    $novoStatusPagamento,
    $novoStatusPagamento,
    $novoStatusEntrega,
    $idPagamentoString,
    $idOrder,
    $idCompra,
    $idOrder
);

if (!$stmt->execute()) {
    error_log("Erro ao atualizar compra " . $idCompra . ": " . $stmt->error);
    $stmt->close();
    http_response_code(500);
    exit("Erro ao atualizar compra.");
}

$linhasAlteradas = $stmt->affected_rows;
$stmt->close();

/**
 * 17. REGISTRAR LOG
 */
error_log(
    "Webhook Mercado Pago processado."
    . " | Order: " . $idOrder
    . " | Compra: " . $idCompra
    . " | Pagamento: " . $idPagamentoString
    . " | Status MP: " . $statusPagamentoMP
    . " | Detalhe: " . $statusDetalheMP
    . " | Status pagamento recebido: " . $novoStatusPagamento
    . " | Linhas alteradas: " . $linhasAlteradas
);

/**
 * 18. RESPONDER AO MERCADO PAGO
 */
http_response_code(200);
echo "OK";
