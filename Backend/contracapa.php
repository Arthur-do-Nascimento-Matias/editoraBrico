<?php
require_once __DIR__ . '/conexao.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;

$stmt = $mysqli->prepare('SELECT contracapa, contracapa_tipo FROM livro WHERE id = ? AND COALESCE(oculto_compra, 0) = 0');
$stmt->bind_param('i', $id);
$stmt->execute();
$livro = $stmt->get_result()->fetch_assoc();

if (!$livro || $livro['contracapa'] === null
    || !in_array($livro['contracapa_tipo'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(404);
    exit();
}

header('Content-Type: ' . $livro['contracapa_tipo']);
header('X-Content-Type-Options: nosniff');
echo $livro['contracapa'];
