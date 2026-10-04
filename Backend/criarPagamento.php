<?php

session_start();

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/mercadoPago.php";
require_once __DIR__ . "/conexao.php";

use MercadoPago\Client\Preference\PreferenceClient;


/*
|--------------------------------------------------------------------------
| Verificar login
|--------------------------------------------------------------------------
*/

if (!isset($_SESSION["id"])) {

    header(
        "Location: ../Frontend/login/login.php"
    );

    exit;
}


/*
|--------------------------------------------------------------------------
| Pegar ID da compra
|--------------------------------------------------------------------------
*/

$idCompra = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT
);

if (!$idCompra) {
    exit("Compra inválida.");
}


/*
|--------------------------------------------------------------------------
| Buscar compra
|--------------------------------------------------------------------------
*/

$stmt = $mysqli->prepare(
    "SELECT
        compras.id,
        compras.id_user,
        compras.id_livro,
        compras.total,
        compras.status_pagamento,
        livro.titulo
     FROM compras
     INNER JOIN livro
        ON livro.id = compras.id_livro
     WHERE compras.id = ?
     AND compras.id_user = ?
     LIMIT 1"
);

$stmt->bind_param(
    "ii",
    $idCompra,
    $_SESSION["id"]
);

$stmt->execute();

$resultado = $stmt->get_result();

$compra = $resultado->fetch_assoc();


/*
|--------------------------------------------------------------------------
| Verificar compra
|--------------------------------------------------------------------------
*/

if (!$compra) {
    exit("Compra não encontrada.");
}


/*
|--------------------------------------------------------------------------
| Verificar status do pagamento
|--------------------------------------------------------------------------
*/

if (
    $compra["status_pagamento"] !== "PENDENTE"
) {
    exit("Esta compra não está disponível para pagamento.");
}


/*
|--------------------------------------------------------------------------
| Dados do produto
|--------------------------------------------------------------------------
*/

$titulo = $compra["titulo"];

$total = (float) $compra["total"];


/*
|--------------------------------------------------------------------------
| Criar preferência Mercado Pago
|--------------------------------------------------------------------------
*/

$client = new PreferenceClient();

$preference = $client->create([

    /*
    |--------------------------------------------------------------------------
    | Produto
    |--------------------------------------------------------------------------
    */

    "items" => [

        [
            "title" => $titulo,
            "quantity" => 1,
            "unit_price" => $total
        ]

    ],


    /*
    |--------------------------------------------------------------------------
    | Referência da compra
    |--------------------------------------------------------------------------
    |
    | É através dela que o webhook descobrirá
    | qual compra do seu banco pertence ao pagamento.
    |
    */

    "external_reference" => (string) $idCompra,


    /*
    |--------------------------------------------------------------------------
    | Webhook
    |--------------------------------------------------------------------------
    */

    "notification_url" =>
        URL_SITE
        . "/Backend/webhookMercadoPago.php",


    /*
    |--------------------------------------------------------------------------
    | URLs de retorno
    |--------------------------------------------------------------------------
    */

    "back_urls" => [

        "success" =>
            URL_SITE
            . "/Frontend/endereco/pagamentoSucesso.php",

        "failure" =>
            URL_SITE
            . "/Frontend/endereco/pagamentoFalhou.php",

        "pending" =>
            URL_SITE
            . "/Frontend/endereco/pagamentoPendente.php"

    ]

]);


/*
|--------------------------------------------------------------------------
| Redirecionar para o Mercado Pago
|--------------------------------------------------------------------------
*/

if (!empty($preference->init_point)) {

    header(
        "Location: "
        . $preference->init_point
    );

    exit;
}


/*
|--------------------------------------------------------------------------
| Falha
|--------------------------------------------------------------------------
*/

exit(
    "Não foi possível criar o pagamento."
);
