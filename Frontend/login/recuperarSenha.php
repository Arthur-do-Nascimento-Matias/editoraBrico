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

        // URL definida pelo desenvolvedor: não construa links a partir de HTTP_HOST.
        $urlPagina = (string) $config['url_recuperacao'];
        if (!filter_var($urlPagina, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('url_recuperacao inválida');
        }
        $separador = strpos($urlPagina, '?') === false ? '?' : '&';
        $link = $urlPagina . $separador . 'token=' . rawurlencode($token);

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

        $mail->setFrom((string) $config['remetente_email'], (string) $config['remetente_nome']);
        $mail->addAddress($destinatario);
        $mail->isHTML(false);
        $mail->Subject = 'Recuperação de senha - Editora Brico';
        $mail->Body = "Olá!\n\nRecebemos uma solicitação para redefinir sua senha na Editora Brico.\n\n"
            . "Acesse este link para cadastrar uma nova senha:\n{$link}\n\n"
            . "O link é válido por 30 minutos e só pode ser usado uma vez.\n\n"
            . "Se não foi você, ignore esta mensagem. Sua senha continuará a mesma.";
        $mail->send();
        return true;
    } catch (Throwable $e) {
        // Nunca envie detalhes de SMTP ou dos tokens para o navegador.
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
        .recuperacao-voltar { display: inline-block; margin-top: 16px; }
        .recuperacao-aviso { margin: 12px 0; line-height: 1.5; }
    </style>
</head>
<body>
    <div class="container">
        <div class="card">
            <img src="../imgs/IMG-20260922-WA0004.jpg" alt="" draggable="false">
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

                    <span class="troca recuperacao-voltar">
                        <a href="login.php">Voltar ao login</a>
                        <?php if ($temToken || isset($_GET['enviado'])): ?>
                            | <a href="recuperarSenha.php">Solicitar outro link</a>
                        <?php endif; ?>
                    </span>
                </div>
            </form>
        </div>
    </div>
</body>
</html>
