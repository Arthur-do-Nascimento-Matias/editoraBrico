<?php

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/conexao.php";

use MercadoPago\Webhook\WebhookSignatureValidator;
use MercadoPago\Exceptions\InvalidWebhookSignatureException;


/*
|--------------------------------------------------------------------------
| 1. ACEITAR SOMENTE POST
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] !== "POST") {

    http_response_code(405);

    exit("Método não permitido.");
}


/*
|--------------------------------------------------------------------------
| 2. PEGAR DADOS DA ASSINATURA
|--------------------------------------------------------------------------
*/

$xSignature =
    $_SERVER["HTTP_X_SIGNATURE"] ?? null;

$xRequestId =
    $_SERVER["HTTP_X_REQUEST_ID"] ?? null;


/*
|--------------------------------------------------------------------------
| 3. PEGAR ID DA ORDER
|--------------------------------------------------------------------------
|
| A Orders API envia:
|
| ?data.id=ID_DA_ORDER&type=order
|
*/

$idOrderQuery =
    $_GET["data_id"]
    ?? $_GET["data.id"]
    ?? null;


if (
    !$xSignature ||
    !$xRequestId ||
    !$idOrderQuery
) {

    http_response_code(401);

    exit("Assinatura ou ID da Order não fornecido.");
}


/*
|--------------------------------------------------------------------------
| 4. VALIDAR ASSINATURA
|--------------------------------------------------------------------------
*/

try {

    WebhookSignatureValidator::validate(

        $xSignature,

        $xRequestId,

        $idOrderQuery,

        MERCADOPAGO_WEBHOOK_SECRET

    );

} catch (InvalidWebhookSignatureException $e) {

    http_response_code(401);

    error_log(
        "Webhook Mercado Pago rejeitado: assinatura inválida."
    );

    exit("Assinatura inválida.");
}


/*
|--------------------------------------------------------------------------
| 5. LER JSON
|--------------------------------------------------------------------------
*/

$corpo = file_get_contents(
    "php://input"
);


$dados = json_decode(
    $corpo,
    true
);


if (!is_array($dados)) {

    http_response_code(400);

    exit("JSON inválido.");
}


/*
|--------------------------------------------------------------------------
| 6. VERIFICAR TIPO DO EVENTO
|--------------------------------------------------------------------------
|
| Orders API:
|
| type = order
|
*/

$tipo =
    $dados["type"] ?? null;


if ($tipo !== "order") {

    /*
     * Pode existir outro tipo de notificação.
     * Não precisamos processá-lo.
     */

    http_response_code(200);

    echo "Evento ignorado.";

    exit;
}


/*
|--------------------------------------------------------------------------
| 7. PEGAR ID DA ORDER
|--------------------------------------------------------------------------
*/

$idOrder =
    $dados["data"]["id"]
    ?? $idOrderQuery;


if (!$idOrder) {

    http_response_code(400);

    exit("ID da Order não informado.");
}


/*
|--------------------------------------------------------------------------
| 8. CONSULTAR ORDER NO MERCADO PAGO
|--------------------------------------------------------------------------
|
| Não confiamos apenas no webhook.
|
| Consultamos:
|
| GET /v1/orders/{id}
|
*/

$accessToken =
    MERCADOPAGO_ACCESS_TOKEN;


$ch = curl_init();


curl_setopt_array(
    $ch,
    [

        CURLOPT_URL =>
            "https://api.mercadopago.com/v1/orders/"
            . urlencode($idOrder),

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_HTTPHEADER => [

            "Authorization: Bearer "
            . $accessToken,

            "Accept: application/json"

        ],

        CURLOPT_TIMEOUT => 30,

        CURLOPT_CONNECTTIMEOUT => 10,

        CURLOPT_SSL_VERIFYPEER => true,

        CURLOPT_SSL_VERIFYHOST => 2,

        CURLOPT_CAINFO =>
            __DIR__
            . "/../certificados/cacert.pem",

        CURLOPT_USERAGENT =>
            "EditoraBrico/1.0"

    ]
);


$resposta = curl_exec($ch);


$erroCurl =
    curl_error($ch);


$statusHTTP =
    curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );


curl_close($ch);


/*
|--------------------------------------------------------------------------
| 9. ERRO DE CONEXÃO
|--------------------------------------------------------------------------
*/

if ($resposta === false) {

    error_log(
        "Erro CURL ao consultar Order "
        . $idOrder
        . ": "
        . $erroCurl
    );

    http_response_code(500);

    exit("Erro ao consultar Order.");
}


/*
|--------------------------------------------------------------------------
| 10. ERRO DA API
|--------------------------------------------------------------------------
*/

if (
    $statusHTTP < 200 ||
    $statusHTTP >= 300
) {

    error_log(
        "Erro Mercado Pago ao consultar Order "
        . $idOrder
        . ". HTTP "
        . $statusHTTP
        . ": "
        . $resposta
    );

    http_response_code(500);

    exit("Erro ao consultar Order.");
}


/*
|--------------------------------------------------------------------------
| 11. DECODIFICAR ORDER
|--------------------------------------------------------------------------
*/

$order = json_decode(
    $resposta,
    true
);


if (!is_array($order)) {

    http_response_code(500);

    exit("Resposta inválida do Mercado Pago.");
}


/*
|--------------------------------------------------------------------------
| 12. PEGAR EXTERNAL_REFERENCE
|--------------------------------------------------------------------------
|
| No criarPagamento.php:
|
| external_reference = idCompra
|
*/

$idCompra =
    $order["external_reference"]
    ?? null;


if (!$idCompra) {

    error_log(
        "Order "
        . $idOrder
        . " não possui external_reference."
    );

    http_response_code(400);

    exit("Compra não identificada.");
}


$idCompra = filter_var(
    $idCompra,
    FILTER_VALIDATE_INT
);


if (!$idCompra) {

    http_response_code(400);

    exit("ID da compra inválido.");
}


/*
|--------------------------------------------------------------------------
| 13. PEGAR PAGAMENTO DA ORDER
|--------------------------------------------------------------------------
*/

$pagamento =
    $order["transactions"]["payments"][0]
    ?? null;


if (!$pagamento) {

    /*
     * A Order pode existir antes de possuir
     * um pagamento processado.
     */

    http_response_code(200);

    echo "Order sem pagamento processado.";

    exit;
}


/*
|--------------------------------------------------------------------------
| 14. STATUS DO PAGAMENTO
|--------------------------------------------------------------------------
*/

$statusPagamento =
    $pagamento["status"]
    ?? null;


$idPagamento =
    $pagamento["id"]
    ?? null;


/*
|--------------------------------------------------------------------------
| 15. CONVERTER STATUS
|--------------------------------------------------------------------------
*/

switch ($statusPagamento) {

    case "approved":

        $novoStatusPagamento =
            "APROVADO";

        $novoStatusEntrega =
            "CATALOGADO";

        break;


    case "pending":

    case "action_required":

    case "in_process":

        $novoStatusPagamento =
            "PENDENTE";

        $novoStatusEntrega =
            "PENDENTE";

        break;


    case "rejected":

        $novoStatusPagamento =
            "REJEITADO";

        $novoStatusEntrega =
            "PENDENTE";

        break;


    case "cancelled":

        $novoStatusPagamento =
            "CANCELADO";

        $novoStatusEntrega =
            "PENDENTE";

        break;


    case "refunded":

    case "charged_back":

        $novoStatusPagamento =
            "ESTORNADO";

        $novoStatusEntrega =
            "PENDENTE";

        break;


    default:

        error_log(
            "Status de pagamento não tratado: "
            . $statusPagamento
            . " | Order: "
            . $idOrder
        );

        http_response_code(200);

        exit("Status ignorado.");
}


/*
|--------------------------------------------------------------------------
| 16. ATUALIZAR COMPRA
|--------------------------------------------------------------------------
*/

$stmt = $mysqli->prepare(

    "UPDATE compras

     SET
        status_pagamento = ?,
        status = ?,
        id_pagamento_mp = ?

     WHERE id = ?

     LIMIT 1"

);


if (!$stmt) {

    error_log(
        "Erro ao preparar UPDATE da compra "
        . $idCompra
        . ": "
        . $mysqli->error
    );

    http_response_code(500);

    exit("Erro ao atualizar compra.");
}


$idPagamentoString =
    (string) ($idPagamento ?? $idOrder);


$stmt->bind_param(

    "sssi",

    $novoStatusPagamento,

    $novoStatusEntrega,

    $idPagamentoString,

    $idCompra

);


if (!$stmt->execute()) {

    error_log(
        "Erro ao atualizar compra "
        . $idCompra
        . ": "
        . $stmt->error
    );

    $stmt->close();

    http_response_code(500);

    exit("Erro ao atualizar compra.");
}


$stmt->close();


/*
|--------------------------------------------------------------------------
| 17. LOG
|--------------------------------------------------------------------------
*/

error_log(

    "Webhook Mercado Pago processado. "
    . "Order: "
    . $idOrder
    . " | Compra: "
    . $idCompra
    . " | Pagamento: "
    . ($idPagamento ?? "N/A")
    . " | Status MP: "
    . $statusPagamento
    . " | Status banco: "
    . $novoStatusPagamento

);


/*
|--------------------------------------------------------------------------
| 18. RESPONDER AO MERCADO PAGO
|--------------------------------------------------------------------------
*/

http_response_code(200);

echo "OK";
