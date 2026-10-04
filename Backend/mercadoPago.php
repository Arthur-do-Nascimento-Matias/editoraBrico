<?php

require_once __DIR__ . "/../vendor/autoload.php";

use MercadoPago\MercadoPagoConfig;


/*
|--------------------------------------------------------------------------
| ACCESS TOKEN DO MERCADO PAGO
|--------------------------------------------------------------------------
|
| Coloque aqui o Access Token da sua aplicação.
|
| Durante os testes, use o Access Token de TESTE.
|
*/

MercadoPagoConfig::setAccessToken(
    "SEU_ACCESS_TOKEN_AQUI"
);
