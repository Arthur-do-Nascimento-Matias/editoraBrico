<?php
/** Serve uma foto da galeria somente para quem comprou o livro. */
session_start();
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; sandbox");
if (empty($_SESSION['id'])) {
    http_response_code(403);
    exit;
}
$idFoto = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$idFoto || $idFoto < 1) {
    http_response_code(404);
    exit;
}
try {
    require_once __DIR__ . '/../../Backend/conexao.php';
    $idUsuario = (int)$_SESSION['id'];
    $stmt = $mysqli->prepare(
        'SELECT f.foto, f.foto_mime
           FROM avaliacoes_fotos f
           JOIN avaliacoes_livros a ON a.id = f.id_avaliacao
           JOIN compras c ON c.id = a.id_compra
          WHERE f.id = ? AND c.id_user = ? LIMIT 1'
    );
    if (!$stmt) throw new RuntimeException('Falha ao preparar consulta da foto.');
    $stmt->bind_param('ii', $idFoto, $idUsuario);
    $stmt->execute();
    $imagem = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$imagem || !is_string($imagem['foto']) || $imagem['foto'] === ''
        || !in_array($imagem['foto_mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $imagem['foto_mime']);
    header('Content-Length: ' . strlen($imagem['foto']));
    echo $imagem['foto'];
} catch (Throwable $e) {
    error_log('[BRICO AVALIACOES] Erro ao exibir foto: ' . $e->getMessage());
    http_response_code(500);
}
