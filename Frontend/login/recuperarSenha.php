<?php

// Coloque este arquivo na mesma pasta do login.php da Editora Brico.

// O link público desta página deve estar configurado em Backend/configEmail.php.

session_start();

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

        // O cabeçalho do site já usa este isotipo: incorpore-o ao e-mail
        // como imagem CID para dispensar um link externo de imagem.
        $caminhoLogo = __DIR__ . '/../../logoPreto.png';

        if (!is_file($caminhoLogo)) {
            throw new RuntimeException('Logo da Editora Brico não encontrada: ' . $caminhoLogo);
        }

        $mail->addEmbeddedImage(
            $caminhoLogo,
            'logo_brico',
            'logoPreto.png',
            'base64',
            'image/png'
        );

        $mail->isHTML(true);
        $mail->Subject = 'Recuperação de senha - Editora Brico';
        $mail->Body = <<<HTML
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recuperação de senha - Editora Brico</title>
</head>
<body style="margin:0;padding:32px 12px;background-color:#f4f0e9;font-family:Arial,Helvetica,sans-serif;color:#171820;">
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" width="100%" style="max-width:560px;background-color:#faf6ec;border-collapse:collapse;">
        <tr>
            <td style="padding:36px 34px 22px;">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                    <tr>
                        <td style="vertical-align:middle;padding-right:12px;">
                            <img src="cid:logo_brico" alt="Logo Editora Brico" width="52" style="width:400px;max-width:400px;height:auto;display:block;border:0;">
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
        <tr>
            <td style="padding:10px 34px 40px;">
                <div style="height:3px;background-color:#68002f;margin-bottom:30px;"></div>
                <h1 style="font-size:29px;line-height:1.2;letter-spacing:-1px;margin:0 0 20px;color:#171820;">Recupere sua senha.</h1>
                <p style="font-size:16px;line-height:1.7;margin:0 0 15px;">Olá!</p>
                <p style="font-size:16px;line-height:1.7;margin:0 0 26px;">Recebemos uma solicitação para redefinir sua senha na Editora Brico. Para continuar, clique no botão abaixo.</p>
                <a href="{$linkHtml}" style="display:inline-block;background-color:#68002f;color:#ffffff;text-decoration:none;padding:16px 26px;font-size:15px;font-weight:bold;border-radius:3px;">Redefinir minha senha</a>
                <p style="font-size:14px;line-height:1.6;margin:26px 0 0;color:#55545a;">Este link é válido por 30 minutos e pode ser utilizado apenas uma vez.</p>
                <p style="font-size:14px;line-height:1.6;margin:12px 0 0;color:#55545a;">Se você não fez essa solicitação, ignore este e-mail. Sua senha continuará a mesma.</p>
        </tr>
        <tr>
            <td style="background-color:#202128;color:#faf6ec;padding:18px 34px;font-size:12px;line-height:1.6;">© Editora Brico. Esta é uma mensagem automática.</td>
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

    <style>

        /* Complemento visual da recuperação; login.css continua compartilhado. */

        .recuperacao-page .formularios h2 { text-transform: lowercase; }

        .recuperacao-page .recuperacao-aviso { margin: 0; line-height: 1.5; }

        .recuperacao-page .recuperacao-links {

            display: flex; flex-wrap: wrap; gap: 12px 24px; margin-top: 4px;

            font-size: 13px; line-height: 1.6;

        }

        .recuperacao-links a { text-decoration: underline; text-underline-offset: 4px; }

        .recuperacao-links a:hover { color: var(--wine); }

        .recuperacao-aside {

            position: absolute; left: 0; right: 0; bottom: 48px; padding: 0 48px;

        }

        .recuperacao-aside h2 {

            font-size: clamp(56px, 6.2vw, 90px); font-weight: 800;

            letter-spacing: -.065em; line-height: .9; margin-bottom: 26px;

        }

        .recuperacao-aside p { font-size: 20px; line-height: 1.5; margin-bottom: 32px; }

        .recuperacao-aside a {

            display: inline-flex; align-items: center; justify-content: center;

            min-height: 56px; border: 2px solid currentColor; padding: 14px 28px;

            font-size: 17px; font-weight: 700;

        }

        .recuperacao-aside a:hover { background: var(--paper); color: var(--wine); }

        @media (min-width: 761px) {

            .recuperacao-page .card { position: relative; }

        }

        @media (max-width: 1000px) {

            .recuperacao-aside { padding-inline: 32px; }

            .recuperacao-aside h2 { font-size: 64px; }

            .recuperacao-aside p { font-size: 18px; }

        }

        @media (min-width: 761px) and (max-height: 800px) {

            .recuperacao-aside { bottom: 28px; }

            .recuperacao-aside h2 { font-size: clamp(48px, 8dvh, 64px); margin-bottom: 18px; }

            .recuperacao-aside p { font-size: 17px; margin-bottom: 20px; }

            .recuperacao-aside a { min-height: 46px; padding-block: 10px; }

        }

        @media (min-width: 761px) and (max-height: 620px) {

            .recuperacao-aside h2 { font-size: 46px; }

        }

        @media (max-width: 760px) {

            .recuperacao-aside { bottom: 25px; right: 74px; padding-inline: 24px; }

            .recuperacao-aside h2 { font-size: 40px; line-height: .97; margin-bottom: 12px; }

            .recuperacao-aside p { font-size: 14px; line-height: 1.5; margin-bottom: 18px; }

            .recuperacao-aside a { min-height: 43px; font-size: 14px; padding: 10px 20px; }

        }

        @media (max-width: 760px) and (max-height: 850px) {

            .recuperacao-aside { bottom: 20px; }

            .recuperacao-aside h2 { font-size: 32px; margin-bottom: 9px; }

            .recuperacao-aside p { font-size: 13px; margin-bottom: 12px; }

            .recuperacao-aside a { min-height: 38px; padding-block: 7px; }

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



</head>

<body class="recuperacao-page">

<header class="header">

        <div class="logo-header">

            <a href="../../index.php">

                <img src="../../isotipoPreto.png" alt="Editora Brico" draggable="false">

                <div class="logo-header-text">

                    <strong>bricô.</strong>

                    <span>editora</span>

                </div>

            </a>

        </div>



        <nav class="menu-principal" aria-label="Navegação principal">

            <a href="../../index.php#livros">livros</a>

            <a href="../sobrenos/sobreNos.php">sobre</a>

            <a href="../../index.php#contato">contato</a>

            <a href="../pedidos/meusPedidos.php" aria-current="page">Meus pedidos</a>

        </nav>



        <div class="header-direita">

            <?php if (!isset($_SESSION["id"])): ?>

                <a href="../login/login.php" class="login-header">entrar</a>

            <?php else: ?>

                <span class="login-header">olá, <?= escapar($_SESSION["email"] ?? "leitor") ?></span>

                <?php if (isset($_SESSION["adm"]) && $_SESSION["adm"] == 1): ?>

                    <a href="../admin/admin.php" class="login-header">painel</a>

                <?php endif; ?>

            <?php endif; ?>

        </div>

    </header>

    <div class="container">

        <div class="card"><div class="panel-brand"><span>b.</span><svg viewBox="0 0 56 56" fill="none" aria-hidden="true"><path fill="currentColor" d="M0 0h56v56H0z"/><path stroke="var(--mark-line)" stroke-width=".7" d="M0 0l56 56M56 0L0 56M28 0v56M0 28h56M9 0l38 56M47 0L9 56M0 9l56 38M0 47L56 9M19 0l18 56M37 0L19 56M0 19l56 18M0 37L56 19"/></svg></div><div class="recuperacao-aside"><h2>um novo<br>começo.</h2><p>recupere seu acesso e continue<br>sua próxima história.</p><a href="login.php">voltar ao login</a></div></div>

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

                            <input type="password" id="nova_senha" name="nova_senha" minlength="6" maxlength="72" autocomplete="new-password" required>

                        </div>

                        <div class="inputbox">

                            <label for="confirmar_senha">Confirmar nova senha</label>

                            <input type="password" id="confirmar_senha" name="confirmar_senha" minlength="8" maxlength="72" autocomplete="new-password" required>

                        </div>

                        <input type="hidden" name="acao" value="redefinir_senha">

                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_recuperar_senha'], ENT_QUOTES, 'UTF-8'); ?>">

                        <button type="submit">Alterar senha</button>

                    <?php elseif (!$temToken): ?>

                        <p class="recuperacao-aviso">Digite o e-mail da sua conta. Enviaremos um link para escolher uma nova senha.</p>

                        <div class="inputbox">

                            <label for="email">E-mail</label>

                            <input type="email" id="email" name="email" maxlength="254" autocomplete="email" required>

                        </div>

                        <input type="hidden" name="acao" value="solicitar_recuperacao">

                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_recuperar_senha'], ENT_QUOTES, 'UTF-8'); ?>">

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
