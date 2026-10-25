<?php
/**
 * Reprocessa os e-mails PENDENTE/ERRO com tentativas restantes.
 * Execute no terminal: php Backend/processarEmailsPedidos.php
 * Não reenvia ENVIANDO: conferir manualmente os casos incertos.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/notificacoesPedido.php';
try {
    $db = bricoEmailAbrirBanco();
    try {
        $res = $db->query(
            "SELECT DISTINCT id_compra FROM emails_pedido
             WHERE status IN ('PENDENTE','ERRO') AND tentativas < 5
             ORDER BY id_compra ASC LIMIT 30"
        );
        $ids = [];
        while ($row = $res->fetch_assoc()) {
            $ids[] = (int) $row['id_compra'];
        }
        $res->free();
    } finally {
        $db->close();
    }
    foreach ($ids as $id) {
        bricoEmailProcessarCompra($id);
    }
    echo 'Pedidos processados: ' . count($ids) . "\n";
} catch (Throwable $e) {
    error_log('[BRICO EMAIL] Falha no processador: ' . $e->getMessage());
    fwrite(STDERR, "Falha no processamento. Confira o log do PHP.\n");
    exit(1);
}
