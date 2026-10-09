<?php
session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function responder(int $httpCode, array $dados): void
{
    http_response_code($httpCode);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    responder(405, ['ok' => false, 'erro' => 'Método não permitido.']);
}

if (empty($_SESSION['id'])) {
    responder(401, ['ok' => false, 'erro' => 'Sessão expirada.']);
}

$idCompra = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if ($idCompra === false || $idCompra === null || $idCompra < 1) {
    responder(400, ['ok' => false, 'erro' => 'Compra inválida.']);
}

$idUsuario = (int) $_SESSION['id'];
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/expiracaoPix.php';

// Só consulta registros que pertencem ao usuário autenticado.
$stmt = $mysqli->prepare(
    'SELECT id, status_pagamento, status, pix_expira_em, id_order_mp FROM compras WHERE id = ? AND id_user = ? LIMIT 1'
);

if (!$stmt) {
    error_log('Erro ao preparar consulta de status da compra: ' . $mysqli->error);
    responder(500, ['ok' => false, 'erro' => 'Erro interno ao consultar o pagamento.']);
}

$stmt->bind_param('ii', $idCompra, $idUsuario);
if (!$stmt->execute()) {
    error_log('Erro ao consultar status da compra: ' . $stmt->error);
    $stmt->close();
    responder(500, ['ok' => false, 'erro' => 'Erro interno ao consultar o pagamento.']);
}

$resultado = $stmt->get_result();
$compra = $resultado->fetch_assoc();
$stmt->close();

if (!$compra) {
    responder(404, ['ok' => false, 'erro' => 'Compra não encontrada.']);
}

// Se o prazo terminou, verifica a Order REAL antes de encerrar a compra.
bricoConciliarPixVencido($mysqli, $compra);

$stmt = $mysqli->prepare(
    'SELECT status_pagamento, status, pix_expira_em FROM compras WHERE id = ? AND id_user = ? LIMIT 1'
);
$stmt->bind_param('ii', $idCompra, $idUsuario);
$stmt->execute();
$compra = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$compra) responder(404, ['ok' => false, 'erro' => 'Compra não encontrada.']);

$statusPagamento = strtoupper(trim((string) $compra['status_pagamento']));
$expiraEm = $compra['pix_expira_em'] ?? null;
$expiraEmUnix = $expiraEm
    ? (new DateTimeImmutable($expiraEm, new DateTimeZone('UTC')))->getTimestamp()
    : null;

responder(200, [
    'ok' => true,
    'status_pagamento' => $statusPagamento,
    'status' => (string) $compra['status'],
    'aprovado' => $statusPagamento === 'APROVADO',
    'expira_em_unix' => $expiraEmUnix,
    'prazo_encerrado' => $statusPagamento === 'PENDENTE' && $expiraEmUnix !== null && $expiraEmUnix <= time()
]);
