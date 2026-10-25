<?php
/**
 * Foto PÚBLICA de uma avaliação vinculada à compra aprovada e entregue.
 * Não mostra fotos de uma compra cancelada, reembolsada ou em processamento.
 * Apenas imagens validadas no envio (JPG, PNG, WEBP) são servidas.
 */
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, max-age=0');
header("Content-Security-Policy: default-src 'none'; sandbox");

$idFoto = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!is_int($idFoto)) {
    http_response_code(404);
    exit;
}

try {
    require_once __DIR__ . '/../../Backend/conexao.php';
    $stmt = $mysqli->prepare("
        SELECT af.foto, af.foto_mime
        FROM avaliacoes_fotos AS af
        INNER JOIN avaliacoes_livros AS av ON av.id = af.id_avaliacao
        INNER JOIN compras AS c ON c.id = av.id_compra
        WHERE af.id = ?
          AND c.id_livro = av.id_livro
          AND c.id_user = av.id_usuario
          AND UPPER(TRIM(c.status)) = 'ENTREGUE'
          AND UPPER(TRIM(c.status_pagamento)) = 'APROVADO'
          AND NOT EXISTS (
              SELECT 1 FROM solicitacoes_cancelamento AS sc
              WHERE sc.id = (SELECT MAX(sc2.id) FROM solicitacoes_cancelamento AS sc2
                             WHERE sc2.id_compra = c.id)
                AND UPPER(TRIM(sc.status)) IN ('SOLICITADO', 'PROCESSANDO', 'REEMBOLSADO')
          )
        LIMIT 1
");
    if (!$stmt) throw new RuntimeException('Falha ao consultar foto pública.');
    $stmt->bind_param('i', $idFoto);
    $stmt->execute();
    $foto = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$foto || !is_string($foto['foto']) || $foto['foto'] === '' ||
        !in_array($foto['foto_mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: ' . $foto['foto_mime']);
    header('Content-Length: ' . strlen($foto['foto']));
    echo $foto['foto'];
} catch (Throwable $e) {
    error_log('[BRICO REVIEWS PUBLICAS FOTO] ' . $e->getMessage());
    http_response_code(500);
}
