<?php
declare(strict_types=1);

// Página pública acessada pelo link individual de cada newsletter.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

require_once __DIR__ . '/../../Backend/conexao.php';

$token = (string) (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    ? ($_POST['token'] ?? '')
    : ($_GET['token'] ?? ''));
$tokenValido = preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1;
$mensagem = '';
$confirmado = false;

/**
 * Valida links enviados pelas duas filas (autores e livros).
 * O token é sempre consultado com statement preparado e o nome da tabela é fixo.
 */
function buscarUsuarioNewsletter(mysqli $db, string $token, bool $bloquear = false): ?int
{
    foreach (['newsletter_autor_envios', 'newsletter_livro_envios', 'newsletter_promocao_envios'] as $tabela) {
        $sql = 'SELECT id_usuario FROM `' . $tabela . '` WHERE token_cancelamento = ? LIMIT 1';
        if ($bloquear) {
            $sql .= ' FOR UPDATE';
        }

        try {
            $stmt = $db->prepare($sql);
        } catch (mysqli_sql_exception $ex) {
            // Compatibilidade com instalação que ainda não tem a fila de livros.
            if ((int) $ex->getCode() === 1146) {
                continue;
            }
            throw $ex;
        }

        try {
            $stmt->bind_param('s', $token);
            $stmt->execute();
            $registro = $stmt->get_result()->fetch_assoc();
            if ($registro) {
                $id = (int) $registro['id_usuario'];
                return $id > 0 ? $id : null;
            }
        } finally {
            $stmt->close();
        }
    }
    return null;
}

/** Cancela a fila ainda não concluída sem alterar mensagens já enviadas. */
function cancelarPendenciasNewsletter(mysqli $db, string $tabela, int $usuarioId): void
{
    try {
        $stmt = $db->prepare(
            "UPDATE `{$tabela}`
             SET status = 'CANCELADO', reservado_em = NULL,
                 proxima_tentativa_em = NULL
             WHERE id_usuario = ? AND status IN ('PENDENTE', 'ERRO', 'ENVIANDO')"
        );
    } catch (mysqli_sql_exception $ex) {
        if ((int) $ex->getCode() === 1146) {
            return;
        }
        throw $ex;
    }

    try {
        $stmt->bind_param('i', $usuarioId);
        $stmt->execute();
    } finally {
        $stmt->close();
    }
}

if (!$tokenValido) {
    http_response_code(400);
    $mensagem = 'Este link de descadastramento é inválido.';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $transacaoAberta = false;
    try {
        $mysqli->begin_transaction();
        $transacaoAberta = true;
        $usuarioId = buscarUsuarioNewsletter($mysqli, $token, true);
        if (!$usuarioId) {
            throw new RuntimeException('Link de descadastramento não encontrado.');
        }

        // Descadastro vale para todos os e-mails de marketing da Editora Bricô.
        $stmt = $mysqli->prepare(
            'UPDATE usuarios SET newsletter_opt_in = 0, newsletter_consentido_em = NULL WHERE id = ?'
        );
        $stmt->bind_param('i', $usuarioId);
        try { $stmt->execute(); } finally { $stmt->close(); }

        foreach (['newsletter_autor_envios', 'newsletter_livro_envios', 'newsletter_promocao_envios'] as $tabela) {
            cancelarPendenciasNewsletter($mysqli, $tabela, $usuarioId);
        }

        $mysqli->commit();
        $transacaoAberta = false;
        $confirmado = true;
        $mensagem = 'Inscrição cancelada. Você não receberá novas newsletters da Editora Bricô.';
    } catch (Throwable $e) {
        if ($transacaoAberta) {
            try { $mysqli->rollback(); } catch (Throwable $ignorado) {}
        }
        error_log('Falha no cancelamento da newsletter: ' . get_class($e));
        http_response_code(400);
        $mensagem = 'Não foi possível concluir o descadastramento com este link.';
    }
} else {
    // GET nunca altera consentimento; scanners de e-mail podem abrir esses links.
    try {
        if (buscarUsuarioNewsletter($mysqli, $token) === null) {
            http_response_code(404);
            $mensagem = 'Este link não foi encontrado.';
        }
    } catch (Throwable $e) {
        error_log('Falha ao consultar inscrição: ' . get_class($e));
        http_response_code(503);
        $mensagem = 'Não foi possível consultar este link agora.';
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Preferências de newsletter | Editora Bricô</title>
    <link rel="stylesheet" href="../../index.css">
    <style>
        body { background:#faf6ec; color:#171820; font-family:Archivo,Arial,sans-serif; }
        .newsletter-caixa { max-width:560px; margin:10vh auto; padding:36px; background:#fffdf8; border:1px solid #ddd3c8; }
        .newsletter-marca { font-weight:900; color:#68002f; font-size:27px; text-decoration:none; }
        .newsletter-caixa h1 { margin:27px 0 15px; font-size:clamp(28px,5vw,43px); line-height:1.1; }
        .newsletter-caixa p { line-height:1.7; }
        .newsletter-botao { display:inline-block; border:0; background:#68002f; color:#faf6ec; padding:15px 20px; cursor:pointer; font-weight:700; font-size:14px; }
        .newsletter-voltar { display:inline-block; margin-left:16px; color:#68002f; }
        @media(max-width:600px) { .newsletter-caixa { margin:30px 16px; padding:24px; } .newsletter-voltar { margin:16px 0 0; } }
    </style>
</head>
<body>
    <main class="newsletter-caixa">
        <a class="newsletter-marca" href="../../index.php">bricô. editora</a>
        <h1>Preferências de e-mail</h1>
        <?php if ($mensagem !== ''): ?>
            <p role="status"><?= htmlspecialchars($mensagem, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php elseif (!$confirmado): ?>
            <p>Deseja deixar de receber novidades, lançamentos e promoções da Editora Bricô?</p>
            <p>Os e-mails necessários sobre suas compras e sua conta continuarão sendo enviados.</p>
            <form method="post" action="cancelar.php">
                <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="newsletter-botao">Cancelar minha inscrição →</button>
                <a class="newsletter-voltar" href="../../index.php">Continuar inscrito</a>
            </form>
        <?php endif; ?>
        <?php if ($mensagem !== ''): ?>
            <p><a href="../../index.php">Voltar à loja →</a></p>
        <?php endif; ?>
    </main>
</body>
</html>
