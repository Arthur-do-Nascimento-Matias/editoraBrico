<?php

session_start();

header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');

// Não aceita um ID enviado por GET ou POST. A compra foi selecionada
// pelo servidor ao iniciar o pagamento e está vinculada à sessão.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Método não permitido.');
}

$idUsuario = filter_var($_SESSION['id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if (!is_int($idUsuario)) {
    header('Location: ../Frontend/login/login.php', true, 303);
    exit;
}

$idCompra = filter_var(
    $_SESSION['brico_compra_pagamento_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if (!is_int($idCompra)) {
    http_response_code(403);
    exit('Nenhuma compra selecionada para pagamento nesta sessão. Retorne ao pedido e clique em pagar.');
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/conexao.php';

$stmt = $mysqli->prepare(

    "SELECT

        compras.id,

        compras.id_user,

        compras.id_livro,

        compras.total,

        compras.status_pagamento,

        compras.id_pagamento_mp,

        compras.id_order_mp,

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

if (strtoupper(trim((string) $compra['status_pagamento'])) === 'APROVADO') {

    header('Location: ../Frontend/pedidoConfirmado/pedido-confirmado.php?id=' . (int) $idCompra, true, 303);

    exit;

}

if ($compra["status_pagamento"] !== "PENDENTE") {

    exit("Esta compra não está aguardando pagamento.");

}

if (!empty($compra["id_pagamento_mp"]) || !empty($compra["id_order_mp"])) {

    exit("Esta compra já possui uma cobrança do Mercado Pago. Consulte o pedido antes de tentar novamente.");

}

$cpf = $_SESSION["cpf_pagamento"] ?? "";

$cpf = preg_replace(

    "/\D/",

    "",

    $cpf

);

if (strlen($cpf) !== 11) {

    exit("CPF inválido.");

}

$total = number_format(

    (float) $compra["total"],

    2,

    ".",

    ""

);

$titulo = $compra["titulo"];

$email = $compra["email"];

// A chamada à API pode demorar. Não mantenha uma conexão MySQL aberta nesse período.

$mysqli->close();

$accessToken = MERCADOPAGO_ACCESS_TOKEN;

if (

    empty($accessToken) ||

    strpos($accessToken, "APP_USR-") !== 0

) {

    exit("Access Token do Mercado Pago inválido.");

}

// Uma mesma compra reutiliza a mesma chave ao repetir a mesma operação.

// O HMAC evita expor dados da credencial e fornece uma chave estável para esta compra.

// Não altere o corpo da Order em uma repetição, ou o MP poderá responder HTTP 409.

$hexChave = substr(

    hash_hmac('sha256', 'editora-brico:pix:compra:' . $idCompra . ':usuario:' . $idUsuario, $accessToken),

    0,

    32

);

$idempotencyKey = sprintf(

    '%s-%s-4%s-8%s-%s',

    substr($hexChave, 0, 8),

    substr($hexChave, 8, 4),

    substr($hexChave, 13, 3),

    substr($hexChave, 17, 3),

    substr($hexChave, 20, 12)

);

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

if (MERCADOPAGO_TESTE === true) {

    $dadosOrder["payer"]["first_name"] = "APRO";

}

$json = json_encode(

    $dadosOrder,

    JSON_UNESCAPED_UNICODE |

    JSON_UNESCAPED_SLASHES

);

if ($json === false) {

    exit("Erro ao gerar JSON da order.");

}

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

$dadosResposta = json_decode(

    $resposta,

    true

);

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

if (!is_array($dadosResposta)) {

    exit(

        "O Mercado Pago retornou uma resposta inválida."

    );

}

$idOrder = $dadosResposta["id"] ?? null;

if (!$idOrder) {

    exit(

        "A API não retornou o ID da order."

    );

}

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

// A conexão anterior foi fechada antes do cURL. Agora abrimos outra conexão.

// O arquivo conexao.php precisa atribuir uma NOVA instância mysqli à variável $mysqli.

// "require" (sem _once) é intencional, pois o arquivo já foi carregado no início.

try {

    $mysqli = null;

    require __DIR__ . "/conexao.php";

    if (!($mysqli instanceof mysqli)) {

        throw new RuntimeException("conexao.php não forneceu uma conexão mysqli.");

    }

    // Só preenche IDs ainda vazios. Nunca altera o status nem substitui o pagamento

    // já registrado pelo webhook, que pode ter chegado antes desta resposta.

    $stmtUpdate = $mysqli->prepare(

        "UPDATE compras

         SET id_pagamento_mp = CASE

                 WHEN id_pagamento_mp IS NULL OR id_pagamento_mp = '' THEN ?

                 ELSE id_pagamento_mp

             END,

             id_order_mp = CASE

                 WHEN id_order_mp IS NULL OR id_order_mp = '' THEN ?

                 ELSE id_order_mp

             END

         WHERE id = ?

           AND id_user = ?

           AND UPPER(TRIM(status_pagamento)) IN ('PENDENTE', 'APROVADO')

           AND (id_order_mp IS NULL OR id_order_mp = '' OR id_order_mp = ?)"

    );

    $stmtUpdate->bind_param("ssiis", $idOrder, $idOrder, $idCompra, $idUsuario, $idOrder);

    $stmtUpdate->execute();

    $stmtUpdate->close();

    // Confirma o estado mais atual do pedido; uma notificação pode ter chegado

    // enquanto o Pix estava sendo criado.

    $stmtEstado = $mysqli->prepare(

        "SELECT status_pagamento, id_order_mp

         FROM compras

         WHERE id = ? AND id_user = ?

         LIMIT 1"

    );

    $stmtEstado->bind_param("ii", $idCompra, $idUsuario);

    $stmtEstado->execute();

    $estadoCompra = $stmtEstado->get_result()->fetch_assoc();

    $stmtEstado->close();

    $mysqli->close();

} catch (Throwable $erroBanco) {

    error_log('Falha ao registrar/reconsultar Order da compra ' . $idCompra .

        ' (Order ' . $idOrder . '): ' . $erroBanco->getMessage());

    http_response_code(503);

    exit('O Mercado Pago recebeu a solicitação, mas não foi possível confirmar os dados no banco de dados. '

        . 'Não crie outra compra nem tente pagar duas vezes. Consulte seu pedido novamente em instantes.');

}

if (!$estadoCompra) {

    http_response_code(404);

    exit("Compra não encontrada após a criação da cobrança.");

}

$estadoAtual = strtoupper(trim((string) $estadoCompra['status_pagamento']));

$orderRegistrada = trim((string) ($estadoCompra['id_order_mp'] ?? ''));

if ($orderRegistrada !== '' && $orderRegistrada !== (string) $idOrder) {

    error_log('Divergência de Order na compra ' . $idCompra .

        ': recebida ' . $idOrder . ', registrada ' . $orderRegistrada);

    if ($estadoAtual === 'APROVADO') {

        header('Location: ../Frontend/pedidoConfirmado/pedido-confirmado.php?id=' . $idCompra, true, 303);

        exit;

    }

    http_response_code(409);

    exit('Esta compra já está vinculada a outra cobrança. Não realize pagamentos duplicados.');

}

if ($estadoAtual === 'APROVADO') {

    header('Location: ../Frontend/pedidoConfirmado/pedido-confirmado.php?id=' . $idCompra, true, 303);

    exit;

}

if ($estadoAtual !== 'PENDENTE' || $orderRegistrada !== (string) $idOrder) {

    http_response_code(409);

    exit('A cobrança não está mais pendente ou não pôde ser vinculada à compra.');

}

unset(

    $_SESSION["cpf_pagamento"]

);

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
