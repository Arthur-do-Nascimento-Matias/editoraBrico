<?php

session_start();

if (!isset($_SESSION["id"])) {
    header("Location: ../Frontend/login/login.php");
    exit;
}

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/conexao.php";

/*
|--------------------------------------------------------------------------
| ID DA COMPRA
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
| CPF
|--------------------------------------------------------------------------
*/

$cpf = $_SESSION["cpf_pagamento"] ?? "";

$cpf = preg_replace(
    "/\D/",
    "",
    $cpf
);

if (strlen($cpf) !== 11) {
    exit("CPF inválido.");
}


/*
|--------------------------------------------------------------------------
| BUSCAR COMPRA
|--------------------------------------------------------------------------
*/

$idUsuario = (int) $_SESSION["id"];

$stmt = $mysqli->prepare(
    "SELECT
        compras.id,
        compras.id_user,
        compras.id_livro,
        compras.total,
        compras.status_pagamento,
        compras.id_pagamento_mp,
        livro.titulo,
        usuarios.email
     FROM compras
     INNER JOIN livro
        ON livro.id = compras.id_livro
     INNER JOIN usuarios
        ON usuarios.id = compras.id_user
     WHERE compras.id = ?
       AND compras.id_user = ?
     LIMIT 1"
);

if (!$stmt) {
    exit("Erro ao preparar consulta da compra.");
}

$stmt->bind_param(
    "ii",
    $idCompra,
    $idUsuario
);

$stmt->execute();

$resultado = $stmt->get_result();

$compra = $resultado->fetch_assoc();

$stmt->close();


if (!$compra) {
    exit("Compra não encontrada.");
}


/*
|--------------------------------------------------------------------------
| VERIFICAR STATUS
|--------------------------------------------------------------------------
*/

if ($compra["status_pagamento"] !== "PENDENTE") {
    exit("Esta compra não está aguardando pagamento.");
}


/*
|--------------------------------------------------------------------------
| EVITAR DUPLICAÇÃO
|--------------------------------------------------------------------------
*/

if (
    !empty($compra["id_pagamento_mp"])
) {
    exit("Esta compra já possui uma order do Mercado Pago.");
}


/*
|--------------------------------------------------------------------------
| DADOS DA COMPRA
|--------------------------------------------------------------------------
*/

$total = number_format(
    (float) $compra["total"],
    2,
    ".",
    ""
);

$titulo = $compra["titulo"];
$email = $compra["email"];


/*
|--------------------------------------------------------------------------
| ACCESS TOKEN
|--------------------------------------------------------------------------
*/

$accessToken = MERCADOPAGO_ACCESS_TOKEN;

if (
    empty($accessToken) ||
    strpos($accessToken, "APP_USR-") !== 0
) {
    exit("Access Token do Mercado Pago inválido.");
}


/*
|--------------------------------------------------------------------------
| IDEMPOTENCY KEY
|--------------------------------------------------------------------------
|
| Impede que a mesma requisição crie orders duplicadas.
|
*/

$idempotencyKey = bin2hex(
    random_bytes(16)
);


/*
|--------------------------------------------------------------------------
| DADOS DA ORDER
|--------------------------------------------------------------------------
*/

$dadosOrder = [
    "type" => "online",

    "external_reference" => (string) $idCompra,

    "total_amount" => $total,

    "processing_mode" => "automatic",

    "transactions" => [
        "payments" => [
            [
                "amount" => $total,

                "payment_method" => [
                    "id" => "pix",
                    "type" => "bank_transfer"
                ]
            ]
        ]
    ],

    "payer" => [
        "email" => $email
    ]
];


/*
|--------------------------------------------------------------------------
| TESTE DO MERCADO PAGO
|--------------------------------------------------------------------------
|
| Para o teste oficial de Pix da Orders API,
| o Mercado Pago utiliza o primeiro nome "APRO"
| para gerar uma order de teste que posteriormente
| passa para aprovado.
|
*/

if (MERCADOPAGO_TESTE === true) {

    $dadosOrder["payer"]["first_name"] = "APRO";
}


/*
|--------------------------------------------------------------------------
| JSON
|--------------------------------------------------------------------------
*/

$json = json_encode(
    $dadosOrder,
    JSON_UNESCAPED_UNICODE |
    JSON_UNESCAPED_SLASHES
);

if ($json === false) {
    exit("Erro ao gerar JSON da order.");
}


/*
|--------------------------------------------------------------------------
| REQUISIÇÃO PARA ORDERS API
|--------------------------------------------------------------------------
*/

$ch = curl_init();

curl_setopt_array(
    $ch,
    [
        CURLOPT_URL =>
            "https://api.mercadopago.com/v1/orders",

        CURLOPT_POST => true,

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer " . $accessToken,
            "Content-Type: application/json",
            "Accept: application/json",
            "X-Idempotency-Key: " . $idempotencyKey
        ],

        CURLOPT_POSTFIELDS => $json,

        CURLOPT_TIMEOUT => 30,

        CURLOPT_CONNECTTIMEOUT => 10,

        CURLOPT_FOLLOWLOCATION => true,

        CURLOPT_SSL_VERIFYPEER => true,

        CURLOPT_SSL_VERIFYHOST => 2,

        CURLOPT_CAINFO =>
            __DIR__ .
            "/../certificados/cacert.pem",

        CURLOPT_USERAGENT =>
            "EditoraBrico/1.0"
    ]
);


$resposta = curl_exec($ch);

$erroCurl = curl_error($ch);

$codigoCurl = curl_errno($ch);

$statusHTTP = curl_getinfo(
    $ch,
    CURLINFO_HTTP_CODE
);

curl_close($ch);


/*
|--------------------------------------------------------------------------
| ERRO DE CONEXÃO
|--------------------------------------------------------------------------
*/

if ($resposta === false) {

    echo "<h2>Erro ao conectar ao Mercado Pago</h2>";

    echo "<pre>";
    echo htmlspecialchars(
        "Código cURL: " .
        $codigoCurl .
        "\n\n" .
        "Erro: " .
        $erroCurl
    );
    echo "</pre>";

    exit;
}


/*
|--------------------------------------------------------------------------
| DECODIFICAR RESPOSTA
|--------------------------------------------------------------------------
*/

$dadosResposta = json_decode(
    $resposta,
    true
);


/*
|--------------------------------------------------------------------------
| ERRO DA API
|--------------------------------------------------------------------------
*/

if (
    $statusHTTP < 200 ||
    $statusHTTP >= 300
) {

    echo "<h2>Erro ao criar pagamento Pix</h2>";

    echo "<p><strong>Status HTTP:</strong></p>";

    echo "<pre>";
    echo htmlspecialchars(
        (string) $statusHTTP
    );
    echo "</pre>";

    echo "<p><strong>Resposta do Mercado Pago:</strong></p>";

    echo "<pre>";
    echo htmlspecialchars(
        json_encode(
            $dadosResposta,
            JSON_PRETTY_PRINT |
            JSON_UNESCAPED_UNICODE
        )
    );
    echo "</pre>";

    exit;
}


/*
|--------------------------------------------------------------------------
| VALIDAR RESPOSTA
|--------------------------------------------------------------------------
*/

if (!is_array($dadosResposta)) {

    exit(
        "O Mercado Pago retornou uma resposta inválida."
    );
}


/*
|--------------------------------------------------------------------------
| ID DA ORDER
|--------------------------------------------------------------------------
*/

$idOrder = $dadosResposta["id"] ?? null;

if (!$idOrder) {
    exit(
        "A API não retornou o ID da order."
    );
}


/*
|--------------------------------------------------------------------------
| DADOS DO PAGAMENTO
|--------------------------------------------------------------------------
*/

$pagamento =
    $dadosResposta["transactions"]
    ["payments"][0]
    ?? null;

if (!$pagamento) {

    echo "<h2>Order criada, mas pagamento não encontrado.</h2>";

    echo "<pre>";

    echo htmlspecialchars(
        json_encode(
            $dadosResposta,
            JSON_PRETTY_PRINT |
            JSON_UNESCAPED_UNICODE
        )
    );

    echo "</pre>";

    exit;
}


/*
|--------------------------------------------------------------------------
| DADOS DO PIX
|--------------------------------------------------------------------------
*/

$statusPagamento =
    $pagamento["status"] ?? "";

$statusDetalhe =
    $pagamento["status_detail"] ?? "";

$idPagamento =
    $pagamento["id"] ?? null;

$paymentMethod =
    $pagamento["payment_method"] ?? [];


$qrCode =
    $paymentMethod["qr_code"] ?? "";


$qrCodeBase64 =
    $paymentMethod["qr_code_base64"] ?? "";


$ticketUrl =
    $paymentMethod["ticket_url"] ?? "";


/*
|--------------------------------------------------------------------------
| SALVAR ID DA ORDER
|--------------------------------------------------------------------------
|
| Guardamos o ID da ORDER do Mercado Pago.
| Ele será utilizado posteriormente pelo webhook
| para consultar o pagamento.
|
*/

$stmtUpdate = $mysqli->prepare(
    "UPDATE compras
     SET id_pagamento_mp = ?
     WHERE id = ?
       AND id_user = ?"
);

if (!$stmtUpdate) {
    exit(
        "Order criada, mas não foi possível atualizar a compra."
    );
}

$stmtUpdate->bind_param(
    "sii",
    $idOrder,
    $idCompra,
    $idUsuario
);

$stmtUpdate->execute();

$stmtUpdate->close();


/*
|--------------------------------------------------------------------------
| LIMPAR CPF DA SESSÃO
|--------------------------------------------------------------------------
*/

unset(
    $_SESSION["cpf_pagamento"]
);


/*
|--------------------------------------------------------------------------
| EXIBIR PAGAMENTO
|--------------------------------------------------------------------------
*/

?>

<!DOCTYPE html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Pagamento Pix</title>

    <style>

        body {
            font-family: Arial, sans-serif;
            background: #f5f5f5;
            margin: 0;
            padding: 40px;
        }

        .container {
            max-width: 600px;
            margin: auto;
            background: white;
            padding: 30px;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            text-align: center;
        }

        h1 {
            margin-bottom: 10px;
        }

        .qr-code {
            width: 280px;
            max-width: 100%;
            margin: 20px auto;
            display: block;
        }

        .pix-code {
            width: 100%;
            min-height: 100px;
            resize: vertical;
            box-sizing: border-box;
            padding: 12px;
            margin-top: 10px;
        }

        .copiar {
            margin-top: 10px;
            padding: 12px 20px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
        }

        .status {
            margin-top: 20px;
            font-weight: bold;
        }

    </style>

</head>

<body>

<div class="container">

    <h1>Pagamento via Pix</h1>

    <p>
        Compra #<?= htmlspecialchars(
            (string) $idCompra
        ) ?>
    </p>

    <p>
        <strong>
            <?= htmlspecialchars($titulo) ?>
        </strong>
    </p>

    <p>
        Valor:
        <strong>
            R$ <?= htmlspecialchars(
                number_format(
                    (float) $compra["total"],
                    2,
                    ",",
                    "."
                )
            ) ?>
        </strong>
    </p>


    <?php if (!empty($qrCodeBase64)): ?>

        <img
            class="qr-code"
            src="data:image/png;base64,<?= htmlspecialchars(
                $qrCodeBase64
            ) ?>"
            alt="QR Code Pix"
        >

    <?php elseif (!empty($ticketUrl)): ?>

        <p>
            <a
                href="<?= htmlspecialchars($ticketUrl) ?>"
                target="_blank"
            >
                Abrir pagamento Pix
            </a>
        </p>

    <?php endif; ?>


    <?php if (!empty($qrCode)): ?>

        <p>
            <strong>
                Pix Copia e Cola
            </strong>
        </p>

        <textarea
            id="pixCode"
            class="pix-code"
            readonly
        ><?= htmlspecialchars($qrCode) ?></textarea>

        <button
            class="copiar"
            onclick="copiarPix()"
        >
            Copiar Pix
        </button>

    <?php endif; ?>


    <p class="status">

        Status:
        <?= htmlspecialchars(
            $statusPagamento
        ) ?>

        <?php if ($statusDetalhe): ?>

            -
            <?= htmlspecialchars(
                $statusDetalhe
            ) ?>

        <?php endif; ?>

    </p>

</div>


<script>

function copiarPix() {

    const campo =
        document.getElementById("pixCode");

    navigator.clipboard
        .writeText(campo.value)
        .then(() => {

            alert(
                "Código Pix copiado!"
            );

        })
        .catch(() => {

            campo.select();

            document.execCommand(
                "copy"
            );

            alert(
                "Código Pix copiado!"
            );

        });
}

</script>

</body>

</html>
