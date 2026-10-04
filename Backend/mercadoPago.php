<?php

require_once __DIR__ . "/../vendor/autoload.php";
require_once __DIR__ . "/config.php";

use MercadoPago\MercadoPagoConfig;


/*
|--------------------------------------------------------------------------
| Inicializar Mercado Pago
|--------------------------------------------------------------------------
*/

MercadoPagoConfig::setAccessToken(
    MERCADOPAGO_ACCESS_TOKEN
);

