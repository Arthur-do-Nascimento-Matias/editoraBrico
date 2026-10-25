<?php
/**
 * Exclusão permanente de avaliações por administradores da Bricô.
 * POST + token CSRF + permissão confirmada no banco + transação MySQL.
 */
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Método não permitido.');
}

$idAdmin = (int) ($_SESSION['id'] ?? 0);
$csrfSessao = $_SESSION['csrf_excluir_review'] ?? '';
$csrfRecebido = $_POST['csrf_excluir_review'] ?? '';

if ($idAdmin < 1 || !is_string($csrfSessao) || $csrfSessao === '' ||
    !is_string($csrfRecebido) || !hash_equals($csrfSessao, $csrfRecebido)) {
    http_response_code(403);
    exit('Acesso negado ou formulário expirado. Atualize a página.');
}

$idAvaliacao = filter_input(INPUT_POST, 'id_avaliacao', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$idLivro = filter_input(INPUT_POST, 'id_livro', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!is_int($idAvaliacao) || !is_int($idLivro)) {
    http_response_code(400);
    exit('Dados da avaliação inválidos.');
}

function redirecionarLivro(int $idLivro): void
{
    header('Location: comprar.php?id=' . $idLivro . '#avaliacoes', true, 303);
    exit;
}

try {
    require_once __DIR__ . '/../../Backend/conexao.php';

    // Nunca confiar somente em $_SESSION['adm'] nem em campos enviados no formulário.
    $stmtAdmin = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
    if (!$stmtAdmin) {
        throw new RuntimeException('Não foi possível verificar permissão administrativa.');
    }
    $stmtAdmin->bind_param('i', $idAdmin);
    if (!$stmtAdmin->execute()) {
        throw new RuntimeException('Erro ao consultar permissão administrativa.');
    }
    $usuario = $stmtAdmin->get_result()->fetch_assoc();
    $stmtAdmin->close();

    if (!$usuario || (int) $usuario['adm'] !== 1) {
        http_response_code(403);
        exit('Somente administradores podem excluir avaliações.');
    }

    if (!$mysqli->begin_transaction()) {
        throw new RuntimeException('Falha ao iniciar transação.');
    }

    $stmtAvaliacao = $mysqli->prepare('SELECT id_livro FROM avaliacoes_livros WHERE id = ? LIMIT 1 FOR UPDATE');
    if (!$stmtAvaliacao) {
        throw new RuntimeException('Falha ao localizar avaliação.');
    }
    $stmtAvaliacao->bind_param('i', $idAvaliacao);
    if (!$stmtAvaliacao->execute()) {
        throw new RuntimeException('Falha na consulta da avaliação.');
    }
    $avaliacao = $stmtAvaliacao->get_result()->fetch_assoc();
    $stmtAvaliacao->close();

    if (!$avaliacao || (int) $avaliacao['id_livro'] !== $idLivro) {
        $mysqli->rollback();
        $_SESSION['flash_exclusao_review'] = [
            'id_livro' => $idLivro,
            'mensagem' => 'A avaliação não foi encontrada neste livro. Talvez já tenha sido removida.',
        ];
        redirecionarLivro($idLivro);
    }

    // Sem FK ON DELETE CASCADE no SQL original: apagar primeiro as imagens.
    $stmtFotos = $mysqli->prepare('DELETE FROM avaliacoes_fotos WHERE id_avaliacao = ?');
    if (!$stmtFotos) {
        throw new RuntimeException('Falha ao preparar exclusão das fotos.');
    }
    $stmtFotos->bind_param('i', $idAvaliacao);
    if (!$stmtFotos->execute()) {
        throw new RuntimeException('Falha ao excluir fotos da avaliação.');
    }
    $stmtFotos->close();

    $stmtExcluir = $mysqli->prepare('DELETE FROM avaliacoes_livros WHERE id = ? AND id_livro = ? LIMIT 1');
    if (!$stmtExcluir) {
        throw new RuntimeException('Falha ao preparar exclusão da avaliação.');
    }
    $stmtExcluir->bind_param('ii', $idAvaliacao, $idLivro);
    if (!$stmtExcluir->execute() || $stmtExcluir->affected_rows !== 1) {
        throw new RuntimeException('Falha ao excluir avaliação.');
    }
    $stmtExcluir->close();

    if (!$mysqli->commit()) {
        throw new RuntimeException('Falha ao confirmar exclusão.');
    }

    error_log('[BRICO MODERACAO] Admin ID=' . $idAdmin . ' excluiu avaliacao ID=' . $idAvaliacao . ' livro ID=' . $idLivro);
    $_SESSION['flash_exclusao_review'] = [
        'id_livro' => $idLivro,
        'mensagem' => 'Avaliação e todas as fotos excluídas com sucesso.',
    ];
    redirecionarLivro($idLivro);
} catch (Throwable $e) {
    if (isset($mysqli) && $mysqli instanceof mysqli) {
        try { $mysqli->rollback(); } catch (Throwable $ignorado) {}
    }
    error_log('[BRICO MODERACAO ERRO] ' . $e->getMessage());
    $_SESSION['flash_exclusao_review'] = [
        'id_livro' => $idLivro,
        'mensagem' => 'Não foi possível excluir a avaliação. Verifique o log do servidor.',
    ];
    redirecionarLivro($idLivro);
}
