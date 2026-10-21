<?php



// Coloque este arquivo na mesma pasta do login.php da Editora Brico.

// O link público desta página deve estar configurado em Backend/configEmail.php.



session_start();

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

header('Cache-Control: no-store, private');

header('Referrer-Policy: no-referrer');



require_once __DIR__ . '/../../vendor/autoload.php';

require_once __DIR__ . '/../../Backend/conexao.php';



use PHPMailer\PHPMailer\PHPMailer;



if (empty($_SESSION['csrf_recuperar_senha'])) {

    $_SESSION['csrf_recuperar_senha'] = bin2hex(random_bytes(32));

}



$erro = '';

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');

$temToken = $token !== '';

$tokenFormatoValido = preg_match('/\A[a-f0-9]{64}\z/', $token) === 1;

$mostrarFormularioNovaSenha = false;



function enviarLinkRecuperacao(string $destinatario, string $token): bool

{

    try {

        $arquivo = __DIR__ . '/../../Backend/configEmail.php';

        if (!is_file($arquivo)) {

            throw new RuntimeException('configEmail.php não encontrado');

        }



        $config = require $arquivo;

        if (!is_array($config)) {

            throw new RuntimeException('configEmail.php inválido');

        }



        foreach (['host', 'port', 'usuario', 'senha', 'remetente_email', 'remetente_nome', 'url_recuperacao'] as $chave) {

            if (empty($config[$chave])) {

                throw new RuntimeException('Configuração de e-mail incompleta: ' . $chave);

            }

        }



        // Use a URL confiável configurada no servidor, nunca HTTP_HOST.

        $urlPagina = (string) $config['url_recuperacao'];

        if (!filter_var($urlPagina, FILTER_VALIDATE_URL)) {

            throw new RuntimeException('url_recuperacao inválida');

        }



        $separador = strpos($urlPagina, '?') === false ? '?' : '&';

        $link = $urlPagina . $separador . 'token=' . rawurlencode($token);

        $linkHtml = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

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

        $mail->addReplyTo('contato@bricoeditora.com.br', 'Editora Brico');

        $mail->addAddress($destinatario);



        // Incorpora as duas versões da logo para trocar conforme o tema

        // quando o aplicativo de e-mail oferece suporte a prefers-color-scheme.

        $logos = [

            ['arquivo' => __DIR__ . '/../imgs/logoPreto.png', 'cid' => 'logo_brico_preta', 'nome' => 'logoPreto.png'],

            ['arquivo' => __DIR__ . '/../imgs/logoBranco.png', 'cid' => 'logo_brico_branca', 'nome' => 'logoBranco.png']

        ];



        foreach ($logos as $logo) {

            if (!is_file($logo['arquivo'])) {

                throw new RuntimeException('Logo da Editora Brico não encontrada: ' . $logo['arquivo']);

            }



            $mail->addEmbeddedImage(

                $logo['arquivo'],

                $logo['cid'],

                $logo['nome'],

                'base64',

                'image/png'

            );

        }

        $mail->isHTML(true);

        $mail->Subject = 'Recuperação de senha - Editora Brico';



        $mail->Body = <<<HTML

<!doctype html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- Gmail (versoes recentes): evita inverter as cores e mantem a logo preta legivel. -->*

    <meta name="color-scheme" content="light only">

    <meta name="supported-color-schemes" content="light dark">

    <meta name="x-apple-disable-message-reformatting">

    <title>Recuperação de senha - Editora Brico</title>

    <style type="text/css">

        */* Clientes como Apple Mail continuam podendo usar as regras do tema escuro.*

*&#xA0;          O Gmail usa o meta color-scheme="light only" acima e apresenta*

*&#xA0;          a versao clara, pois nao oferece troca confiavel de imagens por tema. */*

        :root {

            color-scheme: light dark;

        }



        */* Alguns aplicativos respeitam estilos internos; os estilos inline*

*&#xA0;          e atributos bgcolor são o fallback para os demais. */*

        .email-fundo {

            background-color: #f4f0e9 !important;

        }

        .email-cartao, .email-celula {

            background-color: #faf6ec !important;

        }

        .email-texto {

            color: #171820 !important;

        }

        .email-secundario {

            color: #55545a !important;

        }

        .email-faixa {

            background-color: #171820 !important;

        }

        .email-botao {

            background-color: #171820 !important;

        }

        .email-botao a {

            color: #ffffff !important;

            -webkit-text-fill-color: #ffffff !important;

        }

        .email-rodape {

            background-color: #202128 !important;

            color: #faf6ec !important;

        }



        */* A versão preta é o fallback para clientes sem suporte a tema. */*

        .email-logo-preta {

            display: block !important;

        }

        .email-logo-branca {

            display: none !important;

            max-height: 0 !important;

            overflow: hidden !important;

        }



        @media screen and (max-width: 480px) {

            .email-espacamento {

                padding: 12px 8px !important;

            }

            .email-cabecalho {

                padding: 26px 20px 18px !important;

            }

            .email-conteudo {

                padding: 8px 20px 32px !important;

            }

            .email-titulo {

                font-size: 26px !important;

                letter-spacing: -0.5px !important;

            }

            .email-rodape {

                padding: 18px 20px !important;

            }

            .email-botao-tabela {

                width: 100% !important;

            }

            .email-botao a {

                display: block !important;

                text-align: center !important;

            }

        }



        */* Muda somente o cabeçalho para dar contraste à logo branca;*

*&#xA0;          o restante do e-mail preserva sua paleta original. */*

        @media (prefers-color-scheme: dark) {

            .email-cabecalho {

                background-color: #202128 !important;

            }

            .email-logo-preta {

                display: none !important;

                max-height: 0 !important;

            }

            .email-logo-branca {

                display: block !important;

                width: 100% !important;

                max-width: 320px !important;

                height: auto !important;

                max-height: none !important;

            }

            .email-fundo {

                background-color: #f4f0e9 !important;

            }

            .email-cartao, .email-celula {

                background-color: #faf6ec !important;

            }

            .email-texto {

                color: #171820 !important;

            }

            .email-secundario {

                color: #55545a !important;

            }

            .email-faixa, .email-botao {

                background-color: #171820 !important;

            }

            .email-botao a {

                color: #ffffff !important;

                -webkit-text-fill-color: #ffffff !important;

            }

            .email-rodape {

                background-color: #202128 !important;

                color: #faf6ec !important;

            }

        }



        */* Outlook.com sinaliza o tema escuro com data-ogsc. */*

        [data-ogsc] .email-cabecalho {

            background-color: #202128 !important;

        }

        [data-ogsc] .email-logo-preta {

            display: none !important;

            max-height: 0 !important;

        }

        [data-ogsc] .email-logo-branca {

            display: block !important;

            width: 100% !important;

            max-width: 320px !important;

            height: auto !important;

            max-height: none !important;

        }

        [data-ogsc] .email-fundo {

            background-color: #f4f0e9 !important;

        }

        [data-ogsc] .email-cartao, [data-ogsc] .email-celula {

            background-color: #faf6ec !important;

        }

        [data-ogsc] .email-texto {

            color: #171820 !important;

        }

        [data-ogsc] .email-secundario {

            color: #55545a !important;

        }

        [data-ogsc] .email-faixa, [data-ogsc] .email-botao {

            background-color: #171820 !important;

        }

        [data-ogsc] .email-botao a {

            color: #ffffff !important;

        }

        [data-ogsc] .email-rodape {

            background-color: #202128 !important;

            color: #faf6ec !important;

        }

    </style>

</head>

<body

    class="email-fundo"

    bgcolor="#f4f0e9"

    style="margin:0;padding:0;width:100%;background-color:#f4f0e9;color:#171820;font-family:Arial,Helvetica,sans-serif;"

>

    <table

        role="presentation"

        class="email-fundo"

        cellpadding="0"

        cellspacing="0"

        border="0"

        width="100%"

        bgcolor="#f4f0e9"

        style="width:100%;border-collapse:collapse;background-color:#f4f0e9;"

    >

        <tr>

            <td

                class="email-fundo email-espacamento"

                align="center"

                bgcolor="#f4f0e9"

                style="padding:32px 12px;background-color:#f4f0e9;"

            >

                <!--[if mso]>*

*&#xA0;               <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="560"><tr><td>*

*&#xA0;               <![endif]-->*

                <table

                    role="presentation"

                    class="email-cartao"

                    cellpadding="0"

                    cellspacing="0"

                    border="0"

                    align="center"

                    width="100%"

                    bgcolor="#faf6ec"

                    style="width:100%;max-width:560px;border-collapse:collapse;background-color:#faf6ec;table-layout:fixed;"

                >

                    <tr>

                        <td

                            class="email-celula email-cabecalho"

                            bgcolor="#faf6ec"

                            style="padding:36px 34px 22px;background-color:#faf6ec;"

                        >

                            <img

                                class="email-logo-preta"

                                src="cid:logo_brico_preta"

                                alt="Editora Brico"

                                width="320"

                                style="display:block;width:100%;max-width:320px;height:auto;border:0;outline:none;text-decoration:none;"

                            >

                            <img

                                class="email-logo-branca"

                                src="cid:logo_brico_branca"

                                alt="Editora Brico"

                                width="320"

                                style="display:none;max-height:0;overflow:hidden;mso-hide:all;width:100%;max-width:320px;height:auto;border:0;outline:none;text-decoration:none;"

                            >

                        </td>

                    </tr>

                    <tr>

                        <td

                            class="email-celula email-conteudo"

                            bgcolor="#faf6ec"

                            style="padding:10px 34px 40px;background-color:#faf6ec;word-wrap:break-word;overflow-wrap:break-word;"

                        >

                            <div

                                class="email-faixa"

                                style="height:3px;line-height:3px;font-size:0;background-color:#171820;margin:0 0 30px;"

                            >&nbsp;</div>

                            <h1

                                class="email-texto email-titulo"

                                style="font-family:Arial,Helvetica,sans-serif;font-size:29px;line-height:1.2;letter-spacing:-1px;margin:0 0 20px;color:#171820;"

                            >Recupere sua senha.</h1>

                            <p

                                class="email-texto"

                                style="font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.7;margin:0 0 15px;color:#171820;"

                            >Olá!</p>

                            <p

                                class="email-texto"

                                style="font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.7;margin:0 0 26px;color:#171820;"

                            >Recebemos uma solicitação para redefinir sua senha na Editora Brico. Para continuar, clique no botão abaixo.</p>

                            <table

                                role="presentation"

                                class="email-botao-tabela"

                                cellpadding="0"

                                cellspacing="0"

                                border="0"

                                style="border-collapse:separate;"

                            >

                                <tr>

                                    <td

                                        class="email-botao"

                                        align="center"

                                        bgcolor="#171820"

                                        style="background-color:#171820;border-radius:3px;"

                                    >

                                        <a

                                            href="{$linkHtml}"

                                            style="display:inline-block;padding:16px 22px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.35;font-weight:bold;text-decoration:none;text-align:center;color:#ffffff;-webkit-text-fill-color:#ffffff;"

                                        >Redefinir minha senha</a>

                                    </td>

                                </tr>

                            </table>

                            <p

                                class="email-secundario"

                                style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;margin:26px 0 0;color:#55545a;"

                            >Este link é válido por 30 minutos e pode ser utilizado apenas uma vez.</p>

                            <p

                                class="email-secundario"

                                style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;margin:12px 0 0;color:#55545a;"

                            >Se você não fez essa solicitação, ignore este e-mail. Sua senha continuará a mesma.</p>

                        </td>

                    </tr>

                    <tr>

                        <td

                            class="email-rodape"

                            bgcolor="#202128"

                            style="padding:18px 34px;background-color:#202128;color:#faf6ec;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;"

                        >

                            © Editora Brico. Esta é uma mensagem automática.

                        </td>

                    </tr>

                </table>

                <!--[if mso]>*

*&#xA0;               </td></tr></table>*

*&#xA0;               <![endif]-->*

            </td>

        </tr>

    </table>

</body>

</html>

HTML;



        // A versão em texto é exibida por leitores de e-mail sem suporte a HTML.

        $mail->AltBody = "Olá!\n\n"

            . "Recebemos uma solicitação para redefinir sua senha na Editora Brico.\n\n"

            . "Acesse este link para cadastrar uma nova senha:\n{$link}\n\n"

            . "O link é válido por 30 minutos e só pode ser usado uma vez.\n\n"

            . "Se não foi você, ignore esta mensagem. Sua senha continuará a mesma.";

        $mail->send();



        return true;

    } catch (Throwable $e) {



        // Não exponha detalhes de SMTP ou do token no navegador.

        error_log('Falha no envio da recuperação de senha: ' . get_class($e) . ': ' . $e->getMessage());



        return false;

    }

}



if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrfEnviado = (string) ($_POST['csrf_token'] ?? '');

    $acao = (string) ($_POST['acao'] ?? '');

    if (!hash_equals((string) $_SESSION['csrf_recuperar_senha'], $csrfEnviado)) {

        $erro = 'Sessão expirada ou formulário inválido. Atualize a página e tente novamente.';

    } elseif ($acao === 'solicitar_recuperacao') {

        $email = trim((string) ($_POST['email'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {

            $erro = 'Digite um e-mail válido.';

        } else {

            $stmt = $mysqli->prepare('SELECT id FROM usuarios WHERE email = ? LIMIT 1');

            $stmt->bind_param('s', $email);

            $stmt->execute();

            $usuario = $stmt->get_result()->fetch_assoc();

            $stmt->close();

            if ($usuario) {

                $idUsuario = (int) $usuario['id'];



                // Uma solicitação por conta a cada 60 segundos.

                $stmt = $mysqli->prepare(

                    'SELECT (solicitado_em > DATE_SUB(NOW(), INTERVAL 60 SECOND)) AS recente

                    FROM recuperacoes_senha WHERE usuario_id = ? LIMIT 1'

                );

                $stmt->bind_param('i', $idUsuario);

                $stmt->execute();

                $registro = $stmt->get_result()->fetch_assoc();

                $stmt->close();

                if (!$registro || !(int) $registro['recente']) {

                    $novoToken = bin2hex(random_bytes(32));

                    $hashToken = hash('sha256', $novoToken);

                    $stmt = $mysqli->prepare(

                        'INSERT INTO recuperacoes_senha

                        (usuario_id, token_hash, expira_em, solicitado_em)

                        VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE), NOW())

                        ON DUPLICATE KEY UPDATE

                        token_hash = VALUES(token_hash),

                        expira_em = VALUES(expira_em),

                        solicitado_em = VALUES(solicitado_em)'

                    );

                    $stmt->bind_param('is', $idUsuario, $hashToken);

                    $gravou = $stmt->execute();

                    $stmt->close();

                    if ($gravou) {



                        // A conexão MySQL pode expirar durante a chamada externa ao SMTP.

                        // Não faça novas consultas nesta requisição após tentar enviar.

                        // Se o SMTP falhar, o token não entregue expira automaticamente

                        // em 30 minutos e será substituído por uma nova solicitação.

                        // Também é possível que um e-mail tenha sido aceito mesmo

                        // quando a biblioteca não recebeu a confirmação do servidor.

                        enviarLinkRecuperacao($email, $novoToken);

                    }

                }

            }



            // Resposta idêntica para contas existentes e inexistentes.

            header('Location: recuperarSenha.php?enviado=1', true, 303);

            exit;

        }

    } elseif ($acao === 'redefinir_senha') {

        $senha = (string) ($_POST['nova_senha'] ?? '');

        $confirmar = (string) ($_POST['confirmar_senha'] ?? '');

        if (!$tokenFormatoValido) {

            $erro = 'Link inválido. Solicite outra recuperação de senha.';

        } elseif (strlen($senha) < 8) {

            $erro = 'A nova senha precisa ter pelo menos 8 caracteres.';

        } elseif (strlen($senha) > 72) {

            $erro = 'A senha deve ter no máximo 72 caracteres.';

        } elseif ($senha !== $confirmar) {

            $erro = 'As senhas digitadas não são iguais.';

        } else {



            // Bloqueio de linha + transação impedem reutilização concorrente do token.

            $mysqli->begin_transaction();

            try {

                $hashToken = hash('sha256', $token);

                $stmt = $mysqli->prepare(

                    'SELECT usuario_id FROM recuperacoes_senha

                    WHERE token_hash = ? AND expira_em > NOW()

                    LIMIT 1 FOR UPDATE'

                );

                $stmt->bind_param('s', $hashToken);

                $stmt->execute();

                $registro = $stmt->get_result()->fetch_assoc();

                $stmt->close();

                if (!$registro) {

                    throw new RuntimeException('TOKEN_INVALIDO');

                }



                $idUsuario = (int) $registro['usuario_id'];

                $senhaHash = password_hash($senha, PASSWORD_DEFAULT);

                $stmt = $mysqli->prepare('UPDATE usuarios SET senha = ? WHERE id = ?');

                $stmt->bind_param('si', $senhaHash, $idUsuario);

                $stmt->execute();

                $stmt->close();

                $stmt = $mysqli->prepare('DELETE FROM recuperacoes_senha WHERE usuario_id = ?');

                $stmt->bind_param('i', $idUsuario);

                $stmt->execute();

                $stmt->close();

                $mysqli->commit();

                header('Location: login.php?senha=alterada', true, 303);

                exit;

            } catch (Throwable $e) {

                $mysqli->rollback();

                if ($e->getMessage() === 'TOKEN_INVALIDO') {

                    $erro = 'Este link já foi utilizado ou expirou. Solicite outro.';

                } else {

                    error_log('Erro ao redefinir senha: ' . get_class($e));

                    $erro = 'Não foi possível alterar sua senha. Tente novamente.';

                }

            }

        }

    }

}



// Apenas exibe o formulário de nova senha para links existentes e dentro da validade.

if ($temToken && $tokenFormatoValido) {

    $hashToken = hash('sha256', $token);

    $stmt = $mysqli->prepare(

        'SELECT usuario_id FROM recuperacoes_senha

        WHERE token_hash = ? AND expira_em > NOW() LIMIT 1'

    );

    $stmt->bind_param('s', $hashToken);

    $stmt->execute();

    $mostrarFormularioNovaSenha = $stmt->get_result()->num_rows === 1;

    $stmt->close();

}



if ($temToken && !$mostrarFormularioNovaSenha && $erro === '') {

    $erro = 'Este link é inválido ou expirou. Solicite outro.';

}



?>



<!doctype html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Recuperar senha - Editora Brico</title>



    <link rel="stylesheet" href="login.css">

    <link rel="stylesheet" href="recuperarSenha.css">
    <link rel="stylesheet" href="header-index.css?v=2">



    <link

        rel="icon"

        type="image/png"

        href="../imgs/faviconPreto.png"

        media="(prefers-color-scheme: light)"

    >

    <link

        rel="icon"

        type="image/png"

        href="../imgs/faviconBranco.png"

        media="(prefers-color-scheme: dark)"

    >

</head>

<body class="recuperacao-page">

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
        <a href="../pedidos/meusPedidos.php">meus pedidos</a>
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

        <div class="card">

            <div class="panel-brand">

                <span>b.</span>

                <svg viewBox="0 0 56 56" fill="none" aria-hidden="true">

                    <path fill="currentColor" d="M0 0h56v56H0z" />

                    <path

                        stroke="var(--mark-line)"

                        stroke-width=".7"

                        d="M0 0l56 56M56 0L0 56M28 0v56M0 28h56M9 0l38 56M47 0L9 56M0 9l56 38M0 47L56 9M19 0l18 56M37 0L19 56M0 19l56 18M0 37L56 19"

                    />

                </svg>

            </div>



            <div class="recuperacao-aside">

                <h2>Um novo<br>começo.</h2>

                <p>Recupere seu acesso e continue<br>sua próxima história.</p>

                <a href="login.php">voltar ao login</a>

            </div>

        </div>



        <div class="formularios">

            <form method="POST" action="recuperarSenha.php<?php echo $mostrarFormularioNovaSenha ? '?token=' . rawurlencode($token) : ''; ?>">

                <div class="login active">

                    <h2><?php echo $mostrarFormularioNovaSenha ? 'Criar nova senha' : 'Recuperar senha'; ?></h2>



                    <?php if ($erro !== ''): ?>

                        <p class="erro"><?php echo htmlspecialchars($erro, ENT_QUOTES, 'UTF-8'); ?></p>

                    <?php endif; ?>



                    <?php if (isset($_GET['enviado'])): ?>

                        <p class="recuperacao-aviso">Se o e-mail estiver cadastrado, você receberá um link para redefinir sua senha. Confira também a caixa de spam.</p>



                    <?php elseif ($mostrarFormularioNovaSenha): ?>

                        <p class="recuperacao-aviso">Informe uma nova senha para sua conta.</p>

                        <input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">



                        <div class="inputbox">

                            <label for="nova_senha">Nova senha</label>

                            <input

                                type="password"

                                id="nova_senha"

                                name="nova_senha"

                                minlength="6"

                                maxlength="72"

                                autocomplete="new-password"

                                required

                            >

                        </div>



                        <div class="inputbox">

                            <label for="confirmar_senha">Confirmar nova senha</label>

                            <input

                                type="password"

                                id="confirmar_senha"

                                name="confirmar_senha"

                                minlength="8"

                                maxlength="72"

                                autocomplete="new-password"

                                required

                            >

                        </div>



                        <input type="hidden" name="acao" value="redefinir_senha">

                        <input

                            type="hidden"

                            name="csrf_token"

                            value="<?php echo htmlspecialchars($_SESSION['csrf_recuperar_senha'], ENT_QUOTES, 'UTF-8'); ?>"

                        >

                        <button type="submit">Alterar senha</button>



                    <?php elseif (!$temToken): ?>

                        <p class="recuperacao-aviso">Digite o e-mail da sua conta. Enviaremos um link para escolher uma nova senha.</p>



                        <div class="inputbox">

                            <label for="email">E-mail</label>

                            <input

                                type="email"

                                id="email"

                                name="email"

                                maxlength="254"

                                autocomplete="email"

                                required

                            >

                        </div>



                        <input type="hidden" name="acao" value="solicitar_recuperacao">

                        <input

                            type="hidden"

                            name="csrf_token"

                            value="<?php echo htmlspecialchars($_SESSION['csrf_recuperar_senha'], ENT_QUOTES, 'UTF-8'); ?>"

                        >

                        <button type="submit">Enviar link de recuperação</button>

                    <?php endif; ?>



                    <span class="recuperacao-links">

                        <a href="login.php">Voltar ao login</a>

                        <?php if ($temToken || isset($_GET['enviado'])): ?>

                            <a href="recuperarSenha.php">Solicitar outro link</a>

                        <?php endif; ?>

                    </span>

                </div>

            </form>

        </div>

    </div>

</body>

</html>
