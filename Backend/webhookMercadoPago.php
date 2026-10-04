<?php

require_once __DIR__ . "/mercadoPago.php";
require_once __DIR__ . "/conexao.php";

use MercadoPago\Client\Payment\PaymentClient;
use MercadoPago\Webhook\WebhookSignatureValidator;
use MercadoPago\Exceptions\InvalidWebhookSignatureException;


/*
|--------------------------------------------------------------------------
| 1. Aceitar somente POST
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] !== "POST") {

    http_response_code(405);

    exit("Método não permitido.");
}


/*
|--------------------------------------------------------------------------
| 2. Validar assinatura do Mercado Pago
|--------------------------------------------------------------------------
*/

$xSignature = $_SERVER["HTTP_X_SIGNATURE"] ?? null;

$xRequestId = $_SERVER["HTTP_X_REQUEST_ID"] ?? null;


/*
 * O Mercado Pago envia o ID do pagamento também
 * através da query string.
 */

$idPagamentoQuery =
    $_GET["data_id"]
    ?? $_GET["data.id"]
    ?? null;


if (
    !$xSignature ||
    !$xRequestId ||
    !$idPagamentoQuery
) {

    http_response_code(401);

    exit("Assinatura não fornecida.");
}


try {

    WebhookSignatureValidator::validate(

        $xSignature,

        $xRequestId,

        $idPagamentoQuery,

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
| 3. Ler JSON
|--------------------------------------------------------------------------
*/

$dados = json_decode(
    file_get_contents("php://input"),
    true
);


if (!$dados) {

    http_response_code(400);

    exit("JSON inválido.");
}


/*
|--------------------------------------------------------------------------
| 4. Verificar tipo de evento
|--------------------------------------------------------------------------
*/

if (
    !isset($dados["type"]) ||
    $dados["type"] !== "payment"
) {

    /*
     * Não é um evento de pagamento.
     * Não precisamos processá-lo.
     */

    http_response_code(200);

    exit("Evento ignorado.");
}


/*
|--------------------------------------------------------------------------
| 5. Pegar ID do pagamento
|--------------------------------------------------------------------------
*/

$idPagamento =
    $dados["data"]["id"]
    ?? null;


if (!$idPagamento) {

    http_response_code(400);

    exit("ID do pagamento não informado.");
}


/*
|--------------------------------------------------------------------------
| 6. Consultar pagamento diretamente no Mercado Pago
|--------------------------------------------------------------------------
|
| Não confiamos apenas no JSON recebido pelo webhook.
|
*/

try {

    $client = new PaymentClient();

    $pagamento = $client->get(
        (int) $idPagamento
    );

} catch (Exception $e) {

    http_response_code(500);

    error_log(
        "Erro ao consultar pagamento "
        . $idPagamento
        . ": "
        . $e->getMessage()
    );

    exit("Erro ao consultar pagamento.");
}


/*
|--------------------------------------------------------------------------
| 7. Pegar external_reference
|--------------------------------------------------------------------------
|
| No criarPagamento.php colocamos:
|
| external_reference = ID da compra
|
*/

$idCompra =
    $pagamento->external_reference
    ?? null;


if (!$idCompra) {

    http_response_code(400);

    error_log(
        "Pagamento "
        . $idPagamento
        . " não possui external_reference."
    );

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
| 8. Pegar status do pagamento
|--------------------------------------------------------------------------
*/

$statusPagamento =
    $pagamento->status
    ?? null;


/*
|--------------------------------------------------------------------------
| 9. Converter status Mercado Pago
|    para os status do nosso sistema
|--------------------------------------------------------------------------
*/

switch ($statusPagamento) {

    case "approved":

        $novoStatusPagamento = "APROVADO";

        /*
         * Pagamento confirmado.
         * Agora o pedido pode entrar no processo
         * de preparação/envio.
         */

        $novoStatusEntrega = "CATALOGADO";

        break;


    case "pending":

    case "in_process":

        $novoStatusPagamento = "PENDENTE";

        $novoStatusEntrega = "PENDENTE";

        break;


    case "rejected":

        $novoStatusPagamento = "REJEITADO";

        $novoStatusEntrega = "PENDENTE";

        break;


    case "cancelled":

        $novoStatusPagamento = "CANCELADO";

        $novoStatusEntrega = "PENDENTE";

        break;


    case "refunded":

    case "charged_back":

        $novoStatusPagamento = "ESTORNADO";

        $novoStatusEntrega = "PENDENTE";

        break;


    default:

        /*
         * Não conhecemos esse status.
         * Não alteramos a compra.
         */

        http_response_code(200);

        error_log(
            "Status Mercado Pago não tratado: "
            . $statusPagamento
        );

        exit("Status ignorado.");
}


/*
|--------------------------------------------------------------------------
| 10. Atualizar compra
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


$idPagamentoString =
    (string) $idPagamento;


$stmt->bind_param(
    "sssi",
    $novoStatusPagamento,
    $novoStatusEntrega,
    $idPagamentoString,
    $idCompra
);


if (!$stmt->execute()) {

    http_response_code(500);

    error_log(
        "Erro ao atualizar compra "
        . $idCompra
        . ": "
        . $stmt->error
    );

    exit("Erro ao atualizar compra.");
}


/*
|--------------------------------------------------------------------------
| 11. Responder ao Mercado Pago
|--------------------------------------------------------------------------
*/

http_response_code(200);

echo "OK";
