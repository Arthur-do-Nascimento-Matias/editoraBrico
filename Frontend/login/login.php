<?php

ini_set('display_errors', '0');

ini_set('display_startup_errors', '0');

error_reporting(E_ALL);

session_start();
require_once __DIR__ . '/../../Backend/modoLancamento.php';
if (!bricoVendasHabilitadas()) {
    unset($_SESSION['checkout_pendente'], $_SESSION['cotacao_frete'], $_SESSION['cpf_pagamento'], $_SESSION['brico_compra_pagamento_id']);
}

// Usuários autenticados não devem acessar login, cadastro nem recuperação.

// A checagem ocorre antes de qualquer envio de e-mail ou operação no banco.

if (!empty($_SESSION['id'])) {

    header('Cache-Control: no-store, private');

    header(

        'Location: ' . (!empty($_SESSION['checkout_pendente'])

            ? '../endereco/retomarCheckout.php' : '../../index.php'),

        true,

        ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? 303 : 302

    );

    exit;

}

// Mesma máscara de e-mail usada no cabeçalho da página inicial.

function mascararEmail(string $email): string

{

    $partes = explode('@', trim($email), 2);

    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {

        return '***';

    }

    [$nome, $dominio] = $partes;

    $caracteres = preg_split('//u', $nome, -1, PREG_SPLIT_NO_EMPTY);

    if (!$caracteres) return '***';

    $visiveis = min(4, (int) floor(count($caracteres) / 2));

    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;

}

require_once __DIR__ . "/../../vendor/autoload.php";

use PHPMailer\PHPMailer\PHPMailer;

// PRIMEIRO cria a conexão

include(__DIR__ . "/../../Backend/conexao.php");

// DEPOIS define as mensagens

$mensagemLogin = "";

$mensagemCadastro = "";

$mensagemVerificacao = "";

// DEPOIS pega a ação

$acao = $_POST["acao"] ?? "";

// Somente o cadastro via JavaScript recebe JSON; login e verificacao seguem normalmente.

$cadastroAjax = (

    ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'

    && $acao === 'cadastro'

    && strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'

);

if ($cadastroAjax) {

    // Impede que notices de desenvolvimento quebrem a resposta JSON.

    ini_set('display_errors', '0');

}

// =====================================================

// TROCAR EMAIL

// =====================================================

if ($acao === "trocar_email") {

    if (isset($_SESSION["email_verificacao"])) {

        $email = $_SESSION["email_verificacao"];

        $stmt = $mysqli->prepare(

            "DELETE FROM verificacoes_email WHERE email = ?"

        );

        $stmt->bind_param("s", $email);

        $stmt->execute();

        $stmt->close();

        unset($_SESSION["email_verificacao"]);

    }

    header("Location: login.php");

    exit();

}

// =====================================================

// REENVIAR CÓDIGO

// =====================================================

if ($acao === "reenviar_codigo") {

    if (!isset($_SESSION["email_verificacao"])) {

        header("Location: login.php");

        exit();

    }

    $email = $_SESSION["email_verificacao"];

    // Gera um novo código de 6 dígitos

    $codigo = str_pad(

        random_int(0, 999999),

        6,

        "0",

        STR_PAD_LEFT

    );

    // Cria o hash do novo código

    $codigoHash = password_hash(

        $codigo,

        PASSWORD_DEFAULT

    );

    // Código válido por mais 10 minutos

    $expiraEm = date(

        "Y-m-d H:i:s",

        time() + 600

    );

    // Atualiza o código existente

    $stmt = $mysqli->prepare(

        "UPDATE verificacoes_email

         SET codigo_hash = ?,

             expira_em = ?,

             tentativas = 0

         WHERE email = ?"

    );

    $stmt->bind_param(

        "sss",

        $codigoHash,

        $expiraEm,

        $email

    );

    $stmt->execute();

    $stmt->close();

    // Envia o novo código

    if (enviarCodigoEmail($email, $codigo)) {

        $mensagemVerificacao =

            "Um novo código foi enviado para seu email.";

    } else {

        $mensagemVerificacao =

            "Não foi possível enviar o código.";

    }

}

/*

**=================================**

**ENVIO DO EMAIL**

**=================================**

*/

function enviarCodigoEmail($email, $codigo): bool

{

    // Uma única configuração SMTP para cadastro e notificações dos pedidos.

    $configPath = __DIR__ . '/../../Backend/configEmail.php';

    try {

        if (!is_file($configPath)) {

            throw new RuntimeException('Arquivo de configuração SMTP não encontrado.');

        }

        $config = require $configPath;

        if (!is_array($config)) {

            throw new RuntimeException('Configuração SMTP inválida.');

        }

        foreach (['host', 'port', 'usuario', 'senha', 'remetente_email', 'remetente_nome'] as $chave) {

            if (empty($config[$chave])) {

                throw new RuntimeException('Configuração SMTP incompleta: ' . $chave);

            }

        }

        $mail = new PHPMailer(true);

        $mail->isSMTP();

        $mail->Host = (string) $config['host'];

        $mail->Port = (int) $config['port'];

        $mail->SMTPAuth = true;

        $mail->Username = (string) $config['usuario'];

        $mail->Password = (string) $config['senha'];

        $mail->CharSet = 'UTF-8';

        $seguranca = strtolower((string) ($config['seguranca'] ?? 'tls'));

        if ($seguranca === 'ssl') {

            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;

        } elseif ($seguranca === 'tls') {

            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;

        } else {

            $mail->SMTPSecure = '';

            $mail->SMTPAutoTLS = false;

        }

        $mail->setFrom(

            (string) $config['remetente_email'],

            (string) $config['remetente_nome']

        );

        $mail->addReplyTo(

            'contato@bricoeditora.com.br',

            'Editora Brico'

        );

        $mail->addAddress($email);

        $mail->isHTML(false);

        $mail->Subject = 'Código de verificação - Editora Brico';

        $mail->Body = "Olá!\n\n"

            . "Seu código de verificação da Editora Brico é:\n\n"

            . $codigo . "\n\n"

            . "Esse código é válido por 10 minutos.\n\n"

            . "Se você não realizou esse cadastro, ignore este email.";

        $mail->send();

        return true;

    } catch (\Throwable $e) {

        // Não exponha senhas SMTP ou detalhes internos ao navegador.

        error_log('Falha ao enviar verificação de e-mail: ' . get_class($e));

        return false;

    }

}

/*

**=================================**

*POST*

**=================================**

*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $acao = $_POST["acao"] ?? "";

/*

**    =================================**

**    LOGIN**

**    =================================**

*/

    if ($acao === "login") {

        $email = trim($_POST["email"] ?? "");

        $senha = $_POST["senha"] ?? "";

        if (empty($email)) {

            $mensagemLogin =

                "Preencha seu email.";

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $mensagemLogin =

                "Email inválido.";

        } elseif (empty($senha)) {

            $mensagemLogin =

                "Preencha sua senha.";

        } elseif (strlen($senha) < 8) {

        $mensagemLogin = "A senha deve ter pelo menos 8 caracteres.";

        } else {

/*

**            =================================**

**            BUSCA USUÁRIO**

**            =================================**

*/

            $stmt = $mysqli->prepare(

                "SELECT id, email, senha, adm

                 FROM usuarios

                 WHERE email = ?

                 LIMIT 1"

            );

            $stmt->bind_param(

                "s",

                $email

            );

            $stmt->execute();

            $resultado = $stmt->get_result();

            if ($resultado->num_rows === 1) {

                $usuario =

                    $resultado->fetch_assoc();

/*

**                =================================**

**                VERIFICA SENHA**

**                =================================**

*/

                if (

                    password_verify(

                        $senha,

                        $usuario["senha"]

                    )

                ) {

                    session_regenerate_id(true);

                    $_SESSION["id"] =

                        $usuario["id"];

                    $_SESSION["email"] =

                        $usuario["email"];

                    $_SESSION["adm"] =

                        (int) $usuario["adm"];

                    header(

                        'Location: ' . (!empty($_SESSION['checkout_pendente'])

                            ? '../endereco/retomarCheckout.php' : '../../index.php')

                    );

                    exit();

                } else {

                    $mensagemLogin =

                        "Email ou senha incorretos.";

                }

            } else {

                $mensagemLogin =

                    "Email ou senha incorretos.";

            }

            $stmt->close();

        }

    }

/*

**    =================================**

**    CADASTRO**

**    =================================**

*/

    if ($acao === "cadastro") {

        $email =

            trim($_POST["email_cadastro"] ?? "");

        $senha1 =

            $_POST["senha1"] ?? "";

        $senha2 =

            $_POST["senha2"] ?? "";

        // Consentimento opcional: uma caixa desmarcada sempre significa NÃO.
        $newsletterOptIn = (($_POST['receber_newsletter'] ?? '') === '1') ? 1 : 0;

/*

**        =================================**

**        VALIDAÇÕES**

**        =================================**

*/

        if (empty($email)) {

            $mensagemCadastro =

                "Preencha seu email.";

        } elseif (empty($senha1)) {

            $mensagemCadastro =

                "Preencha sua senha.";

        } elseif (empty($senha2)) {

            $mensagemCadastro =

                "Confirme sua senha.";

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $mensagemCadastro =

                "Email inválido.";

        } elseif (strlen($senha1) < 8) {

            $mensagemCadastro =

                "A senha deve ter pelo menos 8 caracteres.";

        } elseif (strlen($senha1) > 72) {

            $mensagemCadastro =

                "A senha deve ter no máximo 72 caracteres.";

        } elseif ($senha1 !== $senha2) {

            $mensagemCadastro =

        "As senhas são diferentes.";

        } else {

/*

**            =================================**

**            VERIFICA SE EMAIL JÁ EXISTE**

**            =================================**

*/

            $stmt = $mysqli->prepare(

                "SELECT id

                 FROM usuarios

                 WHERE email = ?

                 LIMIT 1"

            );

            $stmt->bind_param(

                "s",

                $email

            );

            $stmt->execute();

            $resultado =

                $stmt->get_result();

            $stmt->close();

            if ($resultado->num_rows > 0) {

                $mensagemCadastro =

                    "Este email já está cadastrado.";

            } else {

/*

**                =================================**

**                GERA CÓDIGO**

**                =================================**

*/

                $codigo =

                    (string) random_int(

                        100000,

                        999999

                    );

/*

**                =================================**

**                HASH DA SENHA**

**                =================================**

*/

                $senhaHash =

                    password_hash(

                        $senha1,

                        PASSWORD_DEFAULT

                    );

/*

**                =================================**

**                HASH DO CÓDIGO**

**                =================================**

*/

                $codigoHash =

                    password_hash(

                        $codigo,

                        PASSWORD_DEFAULT

                    );

/*

**                =================================**

**                DATA DE EXPIRAÇÃO**

**                10 MINUTOS**

**                =================================**

*/

                $expiraEm =

                    date(

                        "Y-m-d H:i:s",

                        time() + 600

                    );

/*

**                =================================**

**                REMOVE VERIFICAÇÃO ANTIGA**

**                DESSE EMAIL**

**                =================================**

*/

                $stmt =

                    $mysqli->prepare(

                        "DELETE FROM verificacoes_email

                         WHERE email = ?"

                    );

                $stmt->bind_param(

                    "s",

                    $email

                );

                $stmt->execute();

                $stmt->close();

/*

**                =================================**

**                INSERE NOVA VERIFICAÇÃO**

**                =================================**

*/

                $tentativas = 0;

                $stmt = $mysqli->prepare(

                    "INSERT INTO verificacoes_email

                    (

                        email,

                        senha_hash,

                        codigo_hash,

                        expira_em,

                        tentativas,

                        newsletter_opt_in

                    )

                    VALUES (?, ?, ?, ?, ?, ?)"

                );

                $stmt->bind_param(

                    "ssssii",

                    $email,

                    $senhaHash,

                    $codigoHash,

                    $expiraEm,

                    $tentativas,

                    $newsletterOptIn

                );

                if ($stmt->execute()) {

                    $stmt->close();

/*

**                    =================================**

**                    ENVIA EMAIL**

**                    =================================**

*/

                    if (

                        enviarCodigoEmail(

                            $email,

                            $codigo

                        )

                    ) {

/*

**                        =================================**

**                        GUARDA SOMENTE O EMAIL**

**                        NA SESSÃO**

**                        =================================**

*/

                        $_SESSION[

                            "email_verificacao"

                        ] = $email;

/*

**                        =================================**

**                        REDIRECIONA**

**                        EVITA REENVIO AO ATUALIZAR**

**                        =================================**

*/

                        if ($cadastroAjax) {

                            header('Content-Type: application/json; charset=utf-8');

                            echo json_encode([

                                'sucesso' => true,

                                'redirecionar' => 'login.php'

                            ], JSON_UNESCAPED_UNICODE);

                            exit();

                        }

                        header(

                            "Location: login.php"

                        );

                        exit();

                    } else {

/*

**                        =================================**

**                        EMAIL NÃO FOI ENVIADO**

**                        REMOVE A VERIFICAÇÃO**

**                        =================================**

*/

                        $stmt =

                            $mysqli->prepare(

                                "DELETE FROM verificacoes_email

                                 WHERE email = ?"

                            );

                        $stmt->bind_param(

                            "s",

                            $email

                        );

                        $stmt->execute();

                        $stmt->close();

                        $mensagemCadastro =

                            "Não foi possível enviar o email de verificação.";

                    }

                } else {

                    $stmt->close();

                    $mensagemCadastro =

                        "Erro ao criar a verificação: " .

                        $mysqli->error;

                }

            }

        }

    }

/*

**    =================================**

**    VERIFICAÇÃO DO EMAIL**

**    =================================**

*/

    // Em caso de erro no cadastro, devolve a mensagem sem recarregar a pagina.

    if ($cadastroAjax) {

        header('Content-Type: application/json; charset=utf-8');

        http_response_code(422);

        echo json_encode([

            'sucesso' => false,

            'mensagem' => $mensagemCadastro ?: 'Não foi possível concluir o cadastro.'

        ], JSON_UNESCAPED_UNICODE);

        exit();

    }

    if ($acao === "verificar_email") {

        $codigo =

            trim($_POST["codigo"] ?? "");

/*

**        =================================**

**        VERIFICA SE EXISTE EMAIL**

**        AGUARDANDO VERIFICAÇÃO**

**        =================================**

*/

        if (

            empty(

                $_SESSION["email_verificacao"]

            )

        ) {

            $mensagemVerificacao =

                "Nenhum cadastro aguardando verificação.";

        } elseif (

            !preg_match(

                '/^[0-9]{6}$/',

                $codigo

            )

        ) {

            $mensagemVerificacao =

                "Digite um código de 6 números.";

        } else {

            $email =

                $_SESSION["email_verificacao"];

/*

**            =================================**

**            BUSCA A VERIFICAÇÃO**

**            =================================**

*/

            $stmt = $mysqli->prepare(

                "SELECT

                    senha_hash,

                    codigo_hash,

                    expira_em,

                    tentativas,

                    newsletter_opt_in

                 FROM verificacoes_email

                 WHERE email = ?

                 LIMIT 1"

            );

            $stmt->bind_param(

                "s",

                $email

            );

            $stmt->execute();

            $resultado =

                $stmt->get_result();

/*

**            =================================**

**            VERIFICA SE ENCONTROU**

**            =================================**

*/

            if ($resultado->num_rows === 0) {

                $stmt->close();

                $mensagemVerificacao =

                    "Nenhuma verificação encontrada.";

            } else {

                $dados =

                    $resultado->fetch_assoc();

                $stmt->close();

/*

**                =================================**

**                LIMITE DE TENTATIVAS**

**                =================================**

*/

                if (

                    (int) $dados["tentativas"] >= 5

                ) {

                    $mensagemVerificacao =

                        "Número máximo de tentativas atingido.";

                } elseif (

                    strtotime(

                        $dados["expira_em"]

                    ) < time()

                ) {

/*

**                    =================================**

**                    CÓDIGO EXPIRADO**

**                    =================================**

*/

                    $stmt =

                        $mysqli->prepare(

                            "DELETE FROM verificacoes_email

                             WHERE email = ?"

                        );

                    $stmt->bind_param(

                        "s",

                        $email

                    );

                    $stmt->execute();

                    $stmt->close();

                    unset(

                        $_SESSION[

                            "email_verificacao"

                        ]

                    );

                    $mensagemVerificacao =

                        "O código expirou. Faça o cadastro novamente.";

                } elseif (

                    password_verify(

                        $codigo,

                        $dados["codigo_hash"]

                    )

                ) {

/*

**                    =================================**

**                    CÓDIGO CORRETO**

**                    =================================**

*/

/*

**                    =================================**

**                    CRIA USUÁRIO**

**                    =================================**

*/

                    $stmt = $mysqli->prepare(

                        "INSERT INTO usuarios

                        (

                            email,

                            senha,

                            newsletter_opt_in,

                            newsletter_consentido_em

                        )

                        VALUES (?, ?, ?, IF(? = 1, NOW(), NULL))"

                    );

                    $newsletterConfirmado = ((int) ($dados['newsletter_opt_in'] ?? 0) === 1) ? 1 : 0;

                    $stmt->bind_param(

                        "ssii",

                        $email,

                        $dados["senha_hash"],

                        $newsletterConfirmado,

                        $newsletterConfirmado

                    );

                    if ($stmt->execute()) {

                        $stmt->close();

/*

**                        =================================**

**                        REMOVE VERIFICAÇÃO**

**                        =================================**

*/

                        $stmt =

                            $mysqli->prepare(

                                "DELETE FROM verificacoes_email

                                 WHERE email = ?"

                            );

                        $stmt->bind_param(

                            "s",

                            $email

                        );

                        $stmt->execute();

                        $stmt->close();

/*

**                        =================================**

**                        REMOVE EMAIL DA SESSÃO**

**                        =================================**

*/

                        unset(

                            $_SESSION[

                                "email_verificacao"

                            ]

                        );

/*

**                        =================================**

**                        CADASTRO CONCLUÍDO**

**                        =================================**

*/

                        header(

                            "Location: login.php?cadastro=sucesso"

                        );

                        exit();

                    } else {

                        $stmt->close();

                        $mensagemVerificacao =

                            "Erro ao criar a conta: " .

                            $mysqli->error;

                    }

                } else {

/*

**                    =================================**

**                    CÓDIGO INCORRETO**

**                    =================================**

*/

                    $stmt =

                        $mysqli->prepare(

                            "UPDATE verificacoes_email

                             SET tentativas =

                                 tentativas + 1

                             WHERE email = ?"

                        );

                    $stmt->bind_param(

                        "s",

                        $email

                    );

                    $stmt->execute();

                    $stmt->close();

                    $mensagemVerificacao =

                        "Código incorreto.";

                }

            }

        }

    }

}

/*

**=================================**

**CADASTRO CONCLUÍDO**

**=================================**

*/

if (

    isset($_GET["cadastro"]) &&

    $_GET["cadastro"] === "sucesso"

) {

    $mensagemLogin =

        "Cadastro realizado com sucesso! Agora faça login.";

}

if (($_GET["senha"] ?? "") === "alterada") {

    $mensagemLogin =

        "Sua senha foi alterada! Faça login com a nova senha.";

}

?>

<!doctype html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta

        name="viewport"

        content="width=device-width, initial-scale=1.0"

    >

    <link

        rel="stylesheet"

        href="login.css?v=header-5-1"

    >

    <link rel="stylesheet" href="header-index.css?v=header-5-1">

    <style>
        /* Consentimento separado dos campos obrigatórios do cadastro. */
        .cadastrar .newsletter-opcao {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin: 8px 0 24px;
            cursor: pointer;
        }

        .cadastrar .newsletter-opcao input[type="checkbox"] {
            appearance: auto !important;
            -webkit-appearance: checkbox !important;
            width: 18px !important;
            height: 18px !important;
            min-width: 18px;
            flex: 0 0 18px;
            padding: 0 !important;
            margin: 2px 0 0;
            accent-color: #68002f;
            cursor: pointer;
        }

        .cadastrar .newsletter-texto {
            display: block;
            color: #171820;
            font: 600 13px/1.5 "Archivo", Arial, sans-serif;
        }

        .cadastrar .newsletter-ajuda {
            display: block;
            margin-top: 4px;
            color: #665f5d;
            font: 400 11px/1.55 "Archivo", Arial, sans-serif;
        }
    </style>

    <link

        rel="icon"

        type="image/png"

        href="../../faviconPreto.png"

        media="(prefers-color-scheme: light)"

    >

    <link

        rel="icon"

        type="image/png"

        href="../../faviconBranco.png"

        media="(prefers-color-scheme: dark)"

    >

    <title>Login</title>

</head>

<body>

 <header class="header">

    <div class="logo-header">

        <a href="../../index.php">

            <img src="../imgs/isotipoPreto.png" alt="Editora Brico" draggable="false">

        </a>

    </div>

    <nav class="menu-principal" aria-label="Navegação principal">

        <a href="../../index.php#livros">livros</a>

        <a href="../sobrenos/sobreNos.php">sobre</a>

        <a href="../../index.php#contato">contato</a>

        <a href="../pedidos/meusPedidos.php">Meus pedidos</a>

        <a href="../autores/autores.php">autores</a>

    </nav>

    <div class="header-direita">

        <?php if (!isset($_SESSION["id"])): ?>

            <a href="login.php" class="login-header">entrar</a>

        <?php else: ?>

            <span class="login-header">

                olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION["email"] ?? "")), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>

            </span>

            <?php if (isset($_SESSION["adm"]) && $_SESSION["adm"] == 1): ?>

                <a href="../admin/admin.php" class="login-header">painel</a>

            <?php endif; ?>

        <?php endif; ?>

    </div>

</header>

<div class="container">

    <!-- ========================= -->

    <!-- IMAGEM -->

    <!-- ========================= -->

    <div class="card" aria-hidden="true"><div class="panel-brand"><span>b.</span><svg viewBox="0 0 56 56" fill="none" aria-hidden="true"><path fill="currentColor" d="M0 0h56v56H0z"/><path stroke="var(--mark-line)" stroke-width=".7" d="M0 0l56 56M56 0L0 56M28 0v56M0 28h56M9 0l38 56M47 0L9 56M0 9l56 38M0 47L56 9M19 0l18 56M37 0L19 56M0 19l56 18M0 37L56 19"/></svg></div><div class="verification-aside"><h2>quase<br>lá.</h2><p>Confirme seu e-mail para começar<br>seu próximo capítulo.</p></div></div>

    <!-- ========================= -->

    <!-- FORMULÁRIOS -->

    <!-- ========================= -->

    <div class="formularios">

        <form method="POST">

            <!-- ========================= -->

            <!-- CADASTRO -->

            <!-- ========================= -->

            <div

                class="cadastrar <?php

                    echo isset(

                        $_SESSION["email_verificacao"]

                    )

                        ? "active"

                        : "none";

                ?>"

            >

                <?php if (

                    !isset(

                        $_SESSION["email_verificacao"]

                    )

                ) { ?>

                    <h2>Criar conta</h2>

                    <?php if (

                        !empty($mensagemCadastro)

                    ) { ?>

                        <p class="erro">

                            <?php

                            echo htmlspecialchars(

                                $mensagemCadastro

                            );

                            ?>

                        </p>

                    <?php } ?>

                    <!-- Exibido pelo JavaScript sem recarregar a pagina -->

                    <p id="erro-cadastro-ajax" class="erro" role="alert" aria-live="polite" style="display:none"></p>

                    <!-- EMAIL -->

                    <div class="inputbox">

                        <label for="cadastro-email">

                            Email

                        </label>

                        <input

                            type="email"

                            id="cadastro-email"

                            name="email_cadastro"

                            value="<?php

                                echo isset(

                                    $_POST["email_cadastro"]

                                )

                                    ? htmlspecialchars(

                                        $_POST["email_cadastro"]

                                    )

                                    : "";

                            ?>"

                        >

                    </div>

                    <!-- SENHA -->

                    <div class="inputbox">

                        <label for="cadastro-senha">

                            Senha

                        </label>

                        <input

                            type="password"

                            id="cadastro-senha"

                            name="senha1"

                            minlength="8"

                            maxlength="72"

                        >

                    </div>

                    <!-- CONFIRMAR SENHA -->

                    <div class="inputbox">

                        <label for="cadastro-senha2">

                            Confirmar senha

                        </label>

                        <input

                            type="password"

                            id="cadastro-senha2"

                            name="senha2"

                            minlength="8"

                            maxlength="72"

                        >

                    </div>

                    <!-- NEWSLETTER: participação opcional e desmarcada por padrão -->
                    <label class="newsletter-opcao" for="receber-newsletter">
                        <input
                            type="checkbox"
                            id="receber-newsletter"
                            name="receber_newsletter"
                            value="1"
                            <?= ($_POST['receber_newsletter'] ?? '') === '1' ? 'checked' : '' ?>
                        >
                        <span>
                            <span class="newsletter-texto">
                                Quero receber newsletters da Editora Bricô por e-mail,
                                com novidades, lançamentos e promoções.
                            </span>
                            <small class="newsletter-ajuda">
                                Opcional. Sua escolha não afeta o cadastro
                                nem os e-mails sobre seus pedidos.
                            </small>
                        </span>
                    </label>

                    <!-- BOTÃO -->

                    <button

                        type="submit"

                        name="acao"

                        value="cadastro"

                            formnovalidate

                        >criar conta <span aria-hidden="true">→</span></button>

                    <!-- TROCA -->

                    <div class="troca"><h2>Já tem<br>conta?</h2><p>Entre com seu e-mail e senha.</p><a class="troca-login" role="button" tabindex="0">entrar</a></div>

                <?php } else { ?>

                    <!-- ========================= -->

                    <!-- VERIFICAÇÃO -->

                    <!-- ========================= -->

                    <h2>verificar<br>e-mail</h2>

                    <p>

                        Digite o código de 6 números

                        enviado para:

                    </p>

                    <p>

                        <strong>

                            <?php

                            echo htmlspecialchars(

                                $_SESSION[

                                    "email_verificacao"

                                ]

                            );

                            ?>

                        </strong>

                    </p>

                    <?php if (

                        !empty(

                            $mensagemVerificacao

                        )

                    ) { ?>

                        <p class="erro">

                            <?php

                            echo htmlspecialchars(

                                $mensagemVerificacao

                            );

                            ?>

                        </p>

                    <?php } ?>

                    <div class="inputbox">

                        <label for="codigo">

                            Código de verificação

                        </label>

                        <input

                            type="text"

                            id="codigo"

                            name="codigo"

                            maxlength="6"

                            minlength="6"

                            pattern="[0-9]{6}"

                            inputmode="numeric"

                            autocomplete="one-time-code"

                            required

                        >

                    </div>

                    <button

                        type="submit"

                        name="acao"

                        value="verificar_email"

                    >

                        Verificar email

                    </button>

                    <p>Não recebeu o email?</p>

                    <button

                        type="submit"

                        name="acao"

                        value="reenviar_codigo"

                        formnovalidate

                    >

                        Reenviar código

                    </button>

                    <button

                        type="submit"

                        name="acao"

                        value="trocar_email"

                        formnovalidate

                    >

                        Trocar email

                    </button>

                <?php } ?>

            </div>

            <!-- ========================= -->

            <!-- LOGIN -->

            <!-- ========================= -->

            <div

                class="login <?php

                    echo isset(

                        $_SESSION["email_verificacao"]

                    )

                        ? "none"

                        : "active";

                ?>"

            >

                <h2>Entrar</h2>

                <!-- MENSAGEM -->

                <?php if (

                    !empty($mensagemLogin)

                ) { ?>

                    <p class="erro">

                        <?php

                        echo htmlspecialchars(

                            $mensagemLogin

                        );

                        ?>

                    </p>

                <?php } ?>

                <!-- EMAIL -->

                <div class="inputbox">

                    <label for="email">

                        Email

                    </label>

                    <input

                        type="email"

                        id="email"

                        name="email"

                        value="<?php

                            echo isset(

                                $_POST["email"]

                            )

                                ? htmlspecialchars(

                                    $_POST["email"]

                                )

                                : "";

                        ?>"

                    >

                </div>

                <!-- SENHA -->

                <div class="inputbox">

                    <label for="senha">

                        Senha

                    </label>

                    <input

                        type="password"

                        id="senha"

                        name="senha"

                    >

                </div>

                <div class="esqueceu-senha">

                    <a href="recuperarSenha.php">

                        Esqueceu sua senha?

                    </a>

                </div>

                <!-- BOTÃO -->

                <button

                    type="submit"

                    name="acao"

                    value="login"

                >entrar <span aria-hidden="true">→</span></button>

                <!-- TROCA -->

                <div class="troca"><h2>Seu próximo<br>capítulo.</h2><p>"O orgulho é um professor severo" <br> -Luciano Rosa</p><a class="troca-cadastro" role="button" tabindex="0">criar conta</a></div>

            </div>

        </form>

    </div>

</div>

<script src="scritpLogin.js"></script>

<!-- ========================= -->

<!-- VALIDAÇÃO DOS CAMPOS -->

<!-- ========================= -->

<script>

const formulario =

    document.querySelector("form");

const login =

    document.querySelector(".login");

const cadastro =

    document.querySelector(".cadastrar");

const emailLogin =

    document.querySelector("#email");

const senhaLogin =

    document.querySelector("#senha");

const emailCadastro =

    document.querySelector("#cadastro-email");

const senhaCadastro =

    document.querySelector("#cadastro-senha");

const senhaCadastro2 =

    document.querySelector("#cadastro-senha2");

const receberNewsletter = document.querySelector('#receber-newsletter');

function atualizarRequired() {

    const loginAtivo =

        !login.classList.contains("none");

    const cadastroAtivo =

        !cadastro.classList.contains("none");

    // Habilita somente os campos da tela ativa

    function configurarCampos(campos, ativo) {

        campos.forEach(campo => {

            if (!campo) return;

            campo.required = ativo;

            campo.disabled = !ativo;

        });

    }

    // LOGIN

    configurarCampos(

        [emailLogin, senhaLogin],

        loginAtivo

    );

    // CADASTRO

    configurarCampos(

        [

            emailCadastro,

            senhaCadastro,

            senhaCadastro2

        ],

        cadastroAtivo

    );

    // Checkbox opcional nunca é obrigatório; desativa-o na tela de login.
    if (receberNewsletter) {
        receberNewsletter.required = false;
        receberNewsletter.disabled = !cadastroAtivo;
    }

    // Desativa os botões de envio da tela oculta

    login.querySelectorAll('button[type="submit"]')

        .forEach(botao => {

            botao.disabled = !loginAtivo;

        });

    cadastro.querySelectorAll('button[type="submit"]')

        .forEach(botao => {

            botao.disabled = !cadastroAtivo;

        });

}

const observador = new MutationObserver(() => {

    atualizarRequired();

});

observador.observe(login, {

    attributes: true,

    attributeFilter: ["class"]

});

observador.observe(cadastro, {

    attributes: true,

    attributeFilter: ["class"]

});

/*

***=================================***

***ATUALIZA INICIALMENTE***

***=================================***

*/

atualizarRequired();

/*

***=================================***

***BOTÃO CADASTRAR***

***=================================***

*/

const trocaCadastro =

    document.querySelector(".troca-cadastro");

if (trocaCadastro) {

    trocaCadastro.addEventListener(

        "click",

        function () {

            setTimeout(

                atualizarRequired,

                10

            );

        }

    );

}

/*

***=================================***

***BOTÃO LOGIN***

***=================================***

*/

const trocaLogin =

    document.querySelector(".troca-login");

if (trocaLogin) {

    trocaLogin.addEventListener(

        "click",

        function () {

            setTimeout(

                atualizarRequired,

                10

            );

        }

    );

}

// CADASTRO SEM RECARREGAMENTO EM CASO DE ERRO

const erroCadastroAjax = document.getElementById('erro-cadastro-ajax');

function mostrarErroCadastro(mensagem, campo = null) {

    erroCadastroAjax.textContent = mensagem;

    erroCadastroAjax.style.display = 'block';

    if (campo) {

        campo.setAttribute('aria-invalid', 'true');

        campo.focus();

    }

}

function limparErroCadastro() {

    erroCadastroAjax.textContent = '';

    erroCadastroAjax.style.display = 'none';

    [emailCadastro, senhaCadastro, senhaCadastro2].forEach(campo => {

        campo.removeAttribute('aria-invalid');

    });

}

[emailCadastro, senhaCadastro, senhaCadastro2].forEach(campo => {

    campo.addEventListener('input', limparErroCadastro);

});

formulario.addEventListener('submit', async (evento) => {

    const botao = evento.submitter;

    // O login, a verificacao, o reenvio e a troca de email nao sao alterados.

    if (!botao || botao.name !== 'acao' || botao.value !== 'cadastro') {

        return;

    }

    evento.preventDefault();

    limparErroCadastro();

    const email = emailCadastro.value.trim();

    const senha = senhaCadastro.value;

    const confirmacao = senhaCadastro2.value;

    const tamanhoSenha = new TextEncoder().encode(senha).length;

    if (!email) {

        mostrarErroCadastro('Preencha seu email.', emailCadastro);

        return;

    }

    if (!senha) {

        mostrarErroCadastro('Preencha sua senha.', senhaCadastro);

        return;

    }

    if (!confirmacao) {

        mostrarErroCadastro('Confirme sua senha.', senhaCadastro2);

        return;

    }

    if (!emailCadastro.checkValidity()) {

        mostrarErroCadastro('Email inválido.', emailCadastro);

        return;

    }

    if (tamanhoSenha < 8) {

        mostrarErroCadastro('A senha deve ter pelo menos 8 caracteres.', senhaCadastro);

        return;

    }

    if (tamanhoSenha > 72) {

        mostrarErroCadastro('A senha deve ter no máximo 72 caracteres.', senhaCadastro);

        return;

    }

    if (senha !== confirmacao) {

        mostrarErroCadastro('As senhas são diferentes.', senhaCadastro2);

        return;

    }

    botao.disabled = true;

    const textoOriginal = botao.innerHTML;

    botao.textContent = 'enviando...';

    try {

        // O proprio PHP valida o email no banco e tenta enviar a verificacao.

        const dados = new FormData(formulario);

        dados.set('acao', 'cadastro');

        const resposta = await fetch(window.location.pathname, {

            method: 'POST',

            body: dados,

            credentials: 'same-origin',

            headers: {

                'X-Requested-With': 'XMLHttpRequest',

                'Accept': 'application/json'

            }

        });

        const resultado = await resposta.json();

        if (!resposta.ok || !resultado.sucesso) {

            mostrarErroCadastro(resultado.mensagem || 'Não foi possível criar a conta.');

            return;

        }

        // Apenas no sucesso avanca para a verificacao do email.

        window.location.assign(resultado.redirecionar || 'login.php');

    } catch (erro) {

        mostrarErroCadastro('Não foi possível concluir o cadastro. Tente novamente.');

    } finally {

        botao.innerHTML = textoOriginal;

        atualizarRequired();

    }

});

// Enviar formulário com Enter
formulario.addEventListener("keydown", (evento) => {
    if (evento.key !== "Enter" || evento.isComposing) return;

    if (!evento.target.matches("input:not([type='checkbox'])")) {
        return;
    }

    let acao;

    if (!login.classList.contains("none")) {
        acao = "login";
    } else if (document.getElementById("codigo")) {
        acao = "verificar_email";
    } else {
        acao = "cadastro";
    }

    const botao = formulario.querySelector(
        `button[type="submit"][name="acao"][value="${acao}"]`
    );

    if (!botao || botao.disabled) return;

    evento.preventDefault();

    formulario.requestSubmit(botao);
});

</script>

</body>

</html>
