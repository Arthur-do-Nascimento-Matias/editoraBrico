<?php
declare(strict_types=1);

// Entrega privada da nota fiscal em PDF — acessível apenas ao comprador do pedido.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

if (empty($_SESSION['id'])) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Faça login para consultar a nota fiscal.');
}

$idUsuario = (int) $_SESSION['id'];
$idCompra = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1]
]);
if ($idCompra === false || $idCompra === null) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Pedido inválido.');
}

require_once __DIR__ . '/../../Backend/conexao.php';

try {
    // O filtro por id_user impede acesso ao documento de outros compradores,
    // mesmo que alguém tente alterar o identificador na URL.
    $stmt = $mysqli->prepare(
        'SELECT nf.arquivo_pdf, nf.sha256
           FROM notas_fiscais_compras AS nf
           INNER JOIN compras AS c ON c.id = nf.id_compra
          WHERE nf.id_compra = ? AND c.id_user = ?
          LIMIT 1'
    );
    $stmt->bind_param('ii', $idCompra, $idUsuario);
    $stmt->execute();
    $nota = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$nota) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Nota fiscal não encontrada para este pedido.');
    }

    $pdf = $nota['arquivo_pdf'];
    $hash = (string) ($nota['sha256'] ?? '');
    if (!is_string($pdf) || strncmp($pdf, '%PDF-', 5) !== 0 ||
        !hash_equals($hash, hash('sha256', $pdf))) {
        throw new RuntimeException('Arquivo de nota fiscal inválido ou corrompido.');
    }
} catch (Throwable $e) {
    error_log('[BRICO NOTA FISCAL] Pedido #' . $idCompra . ': ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Não foi possível abrir a nota fiscal. Contate o suporte.');
}

// Solta o bloqueio da sessão antes de devolver o arquivo ao navegador.
session_write_close();

$download = ($_GET['download'] ?? '') === '1';
$disposicao = $download ? 'attachment' : 'inline';
$nome = 'nota-fiscal-pedido-' . $idCompra . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: ' . $disposicao . '; filename="' . $nome . '"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
exit;
