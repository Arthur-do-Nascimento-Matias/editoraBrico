<?php
/** O próprio comprador pode excluir a avaliação de uma compra sua. */
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Método não permitido.');
}
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php', true, 303);
    exit;
}
$usuarioId = (int)$_SESSION['id'];
$idAvaliacao = filter_input(INPUT_POST, 'id_avaliacao', FILTER_VALIDATE_INT);
$idCompra = filter_input(INPUT_POST, 'id_compra', FILTER_VALIDATE_INT);
$filtro = $_POST['filtro_retorno'] ?? 'todos';
if (!is_string($filtro) || !in_array($filtro, ['todos', 'pendentes', 'aprovados', 'outros'], true)) $filtro = 'todos';
$pagina = filter_var($_POST['pagina_retorno'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$retorno = 'meusPedidos.php?filtro=' . rawurlencode($filtro) . '&pagina=' . $pagina;
$transacaoAberta = false;
$sucesso = false;
$mensagem = 'Não foi possível excluir a avaliação.';
try {
    $csrf = $_POST['csrf_avaliacao'] ?? null;
    if (!is_string($csrf) || !is_string($_SESSION['csrf_avaliacao'] ?? null)
        || $_SESSION['csrf_avaliacao'] === '' || !hash_equals($_SESSION['csrf_avaliacao'], $csrf)) {
        throw new InvalidArgumentException('Sessão expirada. Atualize a página e tente novamente.');
    }
    if (!is_int($idAvaliacao) || $idAvaliacao < 1 || !is_int($idCompra) || $idCompra < 1) {
        throw new InvalidArgumentException('Avaliação inválida.');
    }
    require_once __DIR__ . '/../../Backend/conexao.php';
    $mysqli->begin_transaction();
    $transacaoAberta = true;
    $stmt = $mysqli->prepare(
        'SELECT av.id FROM avaliacoes_livros AS av
           INNER JOIN compras AS c ON c.id = av.id_compra
          WHERE av.id = ? AND av.id_compra = ? AND av.id_usuario = ? AND c.id_user = ? LIMIT 1 FOR UPDATE'
    );
    $stmt->bind_param('iiii', $idAvaliacao, $idCompra, $usuarioId, $usuarioId);
    $stmt->execute();
    $existe = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$existe) throw new InvalidArgumentException('Avaliação não encontrada na sua conta.');

    $delFotos = $mysqli->prepare('DELETE FROM avaliacoes_fotos WHERE id_avaliacao = ?');
    $delFotos->bind_param('i', $idAvaliacao);
    $delFotos->execute();
    $delFotos->close();
    $del = $mysqli->prepare('DELETE FROM avaliacoes_livros WHERE id = ? AND id_compra = ? AND id_usuario = ? LIMIT 1');
    $del->bind_param('iii', $idAvaliacao, $idCompra, $usuarioId);
    $del->execute();
    if ($del->affected_rows !== 1) throw new RuntimeException('Falha ao excluir avaliação.');
    $del->close();
    $mysqli->commit();
    $transacaoAberta = false;
    $sucesso = true;
    $mensagem = 'Sua avaliação e suas fotos foram excluídas.';
} catch (InvalidArgumentException $e) {
    $mensagem = $e->getMessage();
} catch (Throwable $e) {
    error_log('[BRICO REVIEW EXCLUSAO PROPRIA] ' . $e->getMessage());
} finally {
    if ($transacaoAberta && isset($mysqli)) {
        try { $mysqli->rollback(); } catch (Throwable $ignorado) {}
    }
}
$_SESSION['flash_avaliacao'] = ['mensagem' => $mensagem, 'sucesso' => $sucesso, 'id_compra' => $idCompra];
header('Location: ' . $retorno . '#pedido-' . (int)$idCompra, true, 303);
exit;
