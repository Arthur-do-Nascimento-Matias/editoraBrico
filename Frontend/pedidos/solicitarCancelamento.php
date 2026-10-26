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
    $stmt = $mysqli->prepare('SELECT status, status_pagamento, id_order_mp, enviado_em, entregue_em, codigo_rastreio FROM compras WHERE id = ? AND id_user = ? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('ii', $idCompra, $idUsuario);
    $stmt->execute();
    $compra = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$compra) throw new DomainException('Pedido não encontrado.');
    if (strtoupper(trim((string)$compra['status_pagamento'])) !== 'APROVADO'
        || !in_array(strtoupper(trim((string)$compra['status'])), ['CATALOGADO', 'EM_PREPARACAO'], true)
        || !empty($compra['enviado_em'])
        || !empty($compra['entregue_em'])
        || trim((string)($compra['codigo_rastreio'] ?? '')) !== '') {
        throw new DomainException('Este pedido não está mais disponível para cancelamento automático.');
    }
    // Uma compra possui no máximo uma linha ativa de cancelamento (UNIQUE id_compra).
    // Reabrir uma recusa reutiliza essa linha e preserva o histórico em tabela própria.
    $stmt = $mysqli->prepare(
        'SELECT id, id_usuario, motivo, status, ordem_mp, idempotency_key,
                admin_id, admin_observacao, solicitado_em, decidido_em, reembolsado_em
         FROM solicitacoes_cancelamento WHERE id_compra = ? LIMIT 1 FOR UPDATE'
    );
    $stmt->bind_param('i', $idCompra);
    $stmt->execute();
    $existente = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$existente) {
        $stmt = $mysqli->prepare(
            'INSERT INTO solicitacoes_cancelamento (id_compra, id_usuario, motivo) VALUES (?, ?, ?)'
        );
        $stmt->bind_param('iis', $idCompra, $idUsuario, $motivo);
        $stmt->execute();
        $stmt->close();
    } else {
        if (strtoupper(trim((string)$existente['status'])) !== 'RECUSADO') {
            throw new DomainException(
                'Já existe uma solicitação para este pedido. Não é possível solicitar outro reembolso agora.'
            );
        }
        // Uma tentativa de reembolso não pode ser reiniciada automaticamente.
        if (trim((string)($existente['ordem_mp'] ?? '')) !== ''
            || trim((string)($existente['idempotency_key'] ?? '')) !== ''
            || !empty($existente['reembolsado_em'])) {
            throw new DomainException(
                'Existe histórico de reembolso iniciado para este pedido. Procure o suporte antes de uma nova solicitação.'
            );
        }
        if ((int)$existente['id_usuario'] !== $idUsuario) {
            throw new DomainException('Solicitação anterior inconsistente. Procure o suporte.');
        }

        // Arquiva motivo e decisão anteriores na mesma transação.
        $arquivo = $mysqli->prepare(
            'INSERT INTO historico_solicitacoes_cancelamento
               (id_solicitacao, id_compra, id_usuario, motivo, status,
                admin_id, admin_observacao, solicitado_em, decidido_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $idSolicitacao = (int)$existente['id'];
        $statusAnterior = (string)$existente['status'];
        $adminAnterior = $existente['admin_id'] === null ? null : (int)$existente['admin_id'];
        $observacaoAnterior = $existente['admin_observacao'];
        $solicitadoAnterior = (string)$existente['solicitado_em'];
        $decididoAnterior = $existente['decidido_em'];
        $arquivo->bind_param(
            'iiississs',
            $idSolicitacao, $idCompra, $idUsuario,
            $existente['motivo'], $statusAnterior,
            $adminAnterior, $observacaoAnterior,
            $solicitadoAnterior, $decididoAnterior
        );
        $arquivo->execute();
        $arquivo->close();

        $stmt = $mysqli->prepare(
            "UPDATE solicitacoes_cancelamento
                SET status = 'SOLICITADO', motivo = ?,
                    admin_id = NULL, admin_observacao = NULL, decidido_em = NULL,
                    ordem_mp = NULL, idempotency_key = NULL, ultimo_erro = NULL,
                    reembolsado_em = NULL, solicitado_em = NOW()
              WHERE id = ? AND id_compra = ? AND status = 'RECUSADO'"
        );
        $stmt->bind_param('sii', $motivo, $idSolicitacao, $idCompra);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) {
            throw new RuntimeException('A solicitação foi alterada por outro processamento.');
        }
        $stmt->close();
    }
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
