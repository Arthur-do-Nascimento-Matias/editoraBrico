<?php

declare(strict_types=1);

/* Entrega a foto original em autores.foto (LONGBLOB), sem base64 no HTML. */
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(400);
    exit;
}

require_once __DIR__ . '/conexao.php';

try {
    $stmt = $mysqli->prepare('SELECT foto, foto_tipo FROM autores WHERE id = ? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Falha ao preparar a consulta da foto.');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $foto = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (Throwable $erro) {
    error_log('Erro ao carregar fotografia do autor: ' . $erro->getMessage());
    http_response_code(500);
    exit;
}

$binario = $foto['foto'] ?? null;
$mime = strtolower(trim((string) ($foto['foto_tipo'] ?? '')));
if (!is_string($binario) || $binario === '' ||
    !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(404);
    exit;
}

// Confere se o conteúdo armazenado realmente corresponde ao tipo informado.
$metadados = @getimagesizefromstring($binario);
if (!$metadados || ($metadados['mime'] ?? '') !== $mime) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Disposition: inline');
header('Content-Length: ' . strlen($binario));
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');
echo $binario;
