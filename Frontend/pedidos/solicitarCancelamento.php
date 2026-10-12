<?php
session_start();
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('Método não permitido.');
}
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php', true, 303);
    exit;
}
require_once __DIR__ . '/../../Backend/conexao.php';

function retornar(string $tipo, string $mensagem): void
{
    $_SESSION['flash_cancelamento'] = ['tipo' => $tipo, 'mensagem' => $mensagem];
    header('Location: meusPedidos.php', true, 303);
    exit;
}

$csrf = (string)($_POST['csrf_cancelamento'] ?? '');
if (empty($_SESSION['csrf_cancelamento']) || !hash_equals($_SESSION['csrf_cancelamento'], $csrf)) {
    http_response_code(403);
    exit('Formulário expirado. Recarregue a página.');
}
$idCompra = filter_var($_POST['id_compra'] ?? null, FILTER_VALIDATE_INT);
$motivo = trim((string)($_POST['motivo'] ?? ''));
if (!$idCompra || $idCompra < 1 || (function_exists('mb_strlen') ? mb_strlen($motivo, 'UTF-8') : strlen($motivo)) < 10 || (function_exists('mb_strlen') ? mb_strlen($motivo, 'UTF-8') : strlen($motivo)) > 600) {
    retornar('erro', 'Selecione uma compra e informe um motivo entre 10 e 600 caracteres.');
}
$idUsuario = (int)$_SESSION['id'];
try {
    $mysqli->begin_transaction();
    // Mantém a mesma ordem de locks usada pelo admin: compra, depois solicitação.
    $stmt = $mysqli->prepare('SELECT status, status_pagamento, id_order_mp FROM compras WHERE id = ? AND id_user = ? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('ii', $idCompra, $idUsuario);
    $stmt->execute();
    $compra = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$compra) throw new DomainException('Pedido não encontrado.');
    if (strtoupper(trim((string)$compra['status_pagamento'])) !== 'APROVADO'
        || !in_array(strtoupper(trim((string)$compra['status'])), ['CATALOGADO', 'EM_PREPARACAO'], true)) {
        throw new DomainException('Este pedido não está mais disponível para cancelamento automático.');
    }
    $stmt = $mysqli->prepare('SELECT id FROM solicitacoes_cancelamento WHERE id_compra = ? LIMIT 1');
    $stmt->bind_param('i', $idCompra);
    $stmt->execute();
    $existente = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($existente) throw new DomainException('Já existe uma solicitação de cancelamento para este pedido.');

    $stmt = $mysqli->prepare('INSERT INTO solicitacoes_cancelamento (id_compra, id_usuario, motivo) VALUES (?, ?, ?)');
    $stmt->bind_param('iis', $idCompra, $idUsuario, $motivo);
    $stmt->execute();
    $stmt->close();
    $mysqli->commit();
    retornar('sucesso', 'Solicitação recebida! O pedido não poderá ser enviado enquanto aguarda análise.');
} catch (DomainException $e) {
    try { $mysqli->rollback(); } catch (Throwable $ignored) {}
    retornar('erro', $e->getMessage());
} catch (Throwable $e) {
    try { $mysqli->rollback(); } catch (Throwable $ignored) {}
    error_log('Solicitar cancelamento #' . (int)$idCompra . ': ' . $e->getMessage());
    retornar('erro', 'Não foi possível registrar a solicitação. Tente novamente.');
}
