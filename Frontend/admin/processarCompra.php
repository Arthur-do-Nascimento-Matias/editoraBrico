<?php
session_start();
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Método não permitido.');
}
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}

require_once __DIR__ . '/../../Backend/conexao.php';
require_once __DIR__ . '/../../Backend/enviarEmailPedido.php';

function voltarCompras(string $tipo, string $mensagem, int $id = 0): void
{
    $_SESSION['retorno_compras_admin'] = ['tipo' => $tipo, 'mensagem' => $mensagem];
    $fragmento = $id > 0 ? '#pedido-' . $id : '';
    header('Location: compras.php' . $fragmento, true, 303);
    exit;
}

$idAdmin = (int) $_SESSION['id'];
$stmt = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $idAdmin);
$stmt->execute();
$adm = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$adm || (int) $adm['adm'] !== 1) {
    http_response_code(403);
    exit('Acesso negado.');
}

$token = (string) ($_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf_compras_admin']) || !hash_equals($_SESSION['csrf_compras_admin'], $token)) {
    http_response_code(403);
    exit('Sessão de formulário inválida. Atualize a página e tente novamente.');
}
$idCompra = filter_var($_POST['id_compra'] ?? null, FILTER_VALIDATE_INT);
if (!$idCompra || $idCompra < 1) {
    voltarCompras('erro', 'Selecione um pedido válido.');
}
$acao = (string) ($_POST['acao'] ?? '');

if ($acao === 'reenviar_email') {
    $tipo = (string) ($_POST['tipo_notificacao'] ?? '');
    if (!in_array($tipo, ['ENVIO', 'ENTREGA'], true)) {
        voltarCompras('erro', 'Tipo de notificação inválido.', $idCompra);
    }
    $stmt = $mysqli->prepare(
        'SELECT id, status FROM notificacoes_pedidos WHERE id_compra = ? AND tipo = ? LIMIT 1'
    );
    $stmt->bind_param('is', $idCompra, $tipo);
    $stmt->execute();
    $notificacao = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$notificacao || !in_array($notificacao['status'], ['PENDENTE', 'ERRO'], true)) {
        voltarCompras('erro', 'Essa notificação não está disponível para reenvio.', $idCompra);
    }
    $envio = bricoEnviarNotificacao($mysqli, (int) $notificacao['id']);
    voltarCompras($envio['ok'] ? 'sucesso' : 'aviso', $envio['mensagem'], $idCompra);
}

if ($acao !== 'alterar_status') {
    voltarCompras('erro', 'Ação inválida.', $idCompra);
}

$novoStatus = (string) ($_POST['novo_status'] ?? '');
if (!in_array($novoStatus, ['EM_PREPARACAO', 'ENVIADO', 'ENTREGUE'], true)) {
    voltarCompras('erro', 'Status de entrega inválido.', $idCompra);
}

$codigoRastreio = trim((string) ($_POST['codigo_rastreio'] ?? ''));
if ($novoStatus === 'ENVIADO' && !preg_match('/^[A-Za-z0-9._\/\- ]{4,100}$/D', $codigoRastreio)) {
    voltarCompras('erro', 'Informe um código de rastreio válido (4 a 100 caracteres).', $idCompra);
}

try {
    $mysqli->begin_transaction();
    // Trava a compra enquanto validamos a transição; evita operações simultâneas.
    $stmt = $mysqli->prepare(
        "SELECT c.status, c.status_pagamento, c.codigo_rastreio, u.email
         FROM compras c INNER JOIN usuarios u ON u.id = c.id_user
         WHERE c.id = ? LIMIT 1 FOR UPDATE"
    );
    $stmt->bind_param('i', $idCompra);
    $stmt->execute();
    $compra = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$compra) {
        throw new DomainException('Compra não encontrada.');
    }
    $stmtCancelamento = $mysqli->prepare(
        "SELECT status FROM solicitacoes_cancelamento
         WHERE id_compra = ? LIMIT 1 FOR UPDATE"
    );
    $stmtCancelamento->bind_param('i', $idCompra);
    $stmtCancelamento->execute();
    $pedidoCancelamento = $stmtCancelamento->get_result()->fetch_assoc();
    $stmtCancelamento->close();
    if ($pedidoCancelamento && in_array($pedidoCancelamento['status'], ['SOLICITADO', 'PROCESSANDO', 'REEMBOLSADO'], true)) {
        throw new DomainException('Pedido bloqueado por solicitação de cancelamento ou reembolso.');
    }
    if (strtoupper(trim((string) $compra['status_pagamento'])) !== 'APROVADO') {
        throw new DomainException('A entrega só pode ser gerenciada após a aprovação do pagamento.');
    }

    $atual = strtoupper(trim((string) $compra['status']));
    // As etapas de envio são irreversíveis pelo painel; evita avisos duplicados.
    $transicoes = [
        'CATALOGADO' => ['EM_PREPARACAO', 'ENVIADO'],
        'EM_PREPARACAO' => ['ENVIADO'],
        'ENVIADO' => ['ENTREGUE']
    ];
    if (!in_array($novoStatus, $transicoes[$atual] ?? [], true)) {
        throw new DomainException('Mudança de status não permitida. Atualize a página.');
    }

    if ($novoStatus === 'ENTREGUE' && trim((string) $compra['codigo_rastreio']) === '') {
        throw new DomainException('Não é possível confirmar a entrega sem código de rastreio.');
    }

    if ($novoStatus === 'EM_PREPARACAO') {
        $upd = $mysqli->prepare('UPDATE compras SET status = ? WHERE id = ?');
        $upd->bind_param('si', $novoStatus, $idCompra);
    } elseif ($novoStatus === 'ENVIADO') {
        $upd = $mysqli->prepare(
            'UPDATE compras SET status = ?, codigo_rastreio = ?, enviado_em = NOW() WHERE id = ?'
        );
        $upd->bind_param('ssi', $novoStatus, $codigoRastreio, $idCompra);
    } else {
        $upd = $mysqli->prepare('UPDATE compras SET status = ?, entregue_em = NOW() WHERE id = ?');
        $upd->bind_param('si', $novoStatus, $idCompra);
    }
    $upd->execute();
    $upd->close();

    $idNotificacao = 0;
    if (in_array($novoStatus, ['ENVIADO', 'ENTREGUE'], true)) {
        $tipoNotificacao = $novoStatus === 'ENVIADO' ? 'ENVIO' : 'ENTREGA';
        $emailDestino = trim((string) $compra['email']);
        if (!filter_var($emailDestino, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('O e-mail cadastrado para este comprador é inválido.');
        }
        $fila = $mysqli->prepare(
            "INSERT INTO notificacoes_pedidos (id_compra, tipo, email_destino)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE id = id"
        );
        $fila->bind_param('iss', $idCompra, $tipoNotificacao, $emailDestino);
        $fila->execute();
        $fila->close();
        $stmt = $mysqli->prepare(
            'SELECT id FROM notificacoes_pedidos WHERE id_compra = ? AND tipo = ? LIMIT 1'
        );
        $stmt->bind_param('is', $idCompra, $tipoNotificacao);
        $stmt->execute();
        $notificacao = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $idNotificacao = (int) ($notificacao['id'] ?? 0);
        if ($idNotificacao < 1) {
            throw new RuntimeException('Falha ao agendar e-mail da compra.');
        }
    }

    $mysqli->commit();
} catch (DomainException $e) {
    try { $mysqli->rollback(); } catch (Throwable $ignored) {}
    voltarCompras('erro', $e->getMessage(), $idCompra);
} catch (Throwable $e) {
    try { $mysqli->rollback(); } catch (Throwable $ignored) {}
    error_log('Erro admin compras #' . $idCompra . ': ' . $e->getMessage());
    voltarCompras('erro', 'Não foi possível atualizar esta compra. Confira o banco e tente novamente.', $idCompra);
}

// O status e a notificação já foram salvos no banco.
// Uma falha no SMTP não desfaz a saída para entrega ou a entrega.
if ($idNotificacao > 0) {
    try {
        $envio = bricoEnviarNotificacao($mysqli, $idNotificacao);
    } catch (Throwable $e) {
        error_log('Erro ao disparar e-mail do pedido #' . $idCompra . ': ' . $e->getMessage());
        voltarCompras('aviso', 'Status salvo. O e-mail ficou pendente; verifique o SMTP e tente reenviar.', $idCompra);
    }
    if (!$envio['ok']) {
        voltarCompras('aviso', 'Status salvo, mas o e-mail não foi enviado. Revise o SMTP e use "Reenviar e-mail".', $idCompra);
    }
    voltarCompras('sucesso', 'Pedido atualizado e e-mail enviado ao cliente.', $idCompra);
}
voltarCompras('sucesso', 'Pedido atualizado para Em preparação.', $idCompra);
