<?php
session_start();
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405); exit('Método não permitido.');
}
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php', true, 303); exit;
}
require_once __DIR__ . '/../../Backend/conexao.php';
require_once __DIR__ . '/../../Backend/mercadoPagoReembolso.php';

function voltarCancelamento(string $tipo, string $mensagem): void
{
    $_SESSION['flash_admin_cancelamento'] = ['tipo' => $tipo, 'mensagem' => $mensagem];
    header('Location: cancelamentos.php', true, 303);
    exit;
}

/**
 * Abre uma conexão NOVA após as chamadas HTTP ao Mercado Pago.
 * É intencional usar require, não require_once: require_once impediria
 * a segunda execução do arquivo de conexão, deixando a conexão antiga.
 * A variável $mysqli é LOCAL à função para não interferir no restante.
 */
function bricoNovaConexaoConciliacao(): mysqli
{
    $mysqli = null;
    require __DIR__ . '/../../Backend/conexao.php';

    if (!($mysqli instanceof mysqli)) {
        throw new RuntimeException('Conexão MySQL de conciliação não foi inicializada.');
    }
    return $mysqli;
}

$idAdmin = (int)$_SESSION['id'];
$stmt = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $idAdmin);
$stmt->execute();
$admin = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$admin || (int)$admin['adm'] !== 1) { http_response_code(403); exit('Acesso negado.'); }
if (empty($_SESSION['csrf_compras_admin']) || !hash_equals($_SESSION['csrf_compras_admin'], (string)($_POST['csrf_token'] ?? ''))) {
    http_response_code(403); exit('Sessão expirada.');
}
$idCompra = filter_var($_POST['id_compra'] ?? null, FILTER_VALIDATE_INT);
$acao = (string)($_POST['acao'] ?? '');
if (!$idCompra || $idCompra < 1 || !in_array($acao, ['aprovar', 'recusar', 'verificar'], true)) {
    voltarCancelamento('erro', 'Solicitação ou operação inválida.');
}

// O POST do reembolso NUNCA é feito com uma transação MySQL aberta.
// Bloqueio lógico é gravado primeiro para impedir envio, clique duplo e outra aprovação simultânea.
try {
    $mysqli->begin_transaction();
    $stmt = $mysqli->prepare('SELECT id, total, id_order_mp, id_pagamento_mp, status_pagamento, status FROM compras WHERE id = ? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('i', $idCompra);
    $stmt->execute();
    $compra = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$compra) throw new DomainException('Compra não encontrada.');
    $stmt = $mysqli->prepare('SELECT * FROM solicitacoes_cancelamento WHERE id_compra = ? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('i', $idCompra);
    $stmt->execute();
    $solicitacao = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$solicitacao) throw new DomainException('Solicitação não encontrada.');
    $status = (string)$solicitacao['status'];

    if ($acao === 'recusar') {
        if ($status !== 'SOLICITADO') throw new DomainException('Somente solicitações pendentes podem ser recusadas.');
        $observacao = trim((string)($_POST['observacao'] ?? ''));
        if ((function_exists('mb_strlen') ? mb_strlen($observacao, 'UTF-8') : strlen($observacao)) < 10 || (function_exists('mb_strlen') ? mb_strlen($observacao, 'UTF-8') : strlen($observacao)) > 500) {
            throw new DomainException('Justifique a recusa em 10 a 500 caracteres.');
        }
        $stmt = $mysqli->prepare("UPDATE solicitacoes_cancelamento SET status='RECUSADO', admin_id=?, admin_observacao=?, decidido_em=NOW() WHERE id_compra=? AND status='SOLICITADO'");
        $stmt->bind_param('isi', $idAdmin, $observacao, $idCompra);
        $stmt->execute(); $stmt->close();
        $mysqli->commit();
        voltarCancelamento('sucesso', 'Solicitação recusada. O fluxo de envio foi liberado.');
    }
    if ($acao === 'aprovar') {
        if ($status !== 'SOLICITADO') throw new DomainException('Essa solicitação não pode ser aprovada novamente.');
        if (strtoupper(trim((string)$compra['status_pagamento'])) !== 'APROVADO'
            || !in_array(strtoupper(trim((string)$compra['status'])), ['CATALOGADO', 'EM_PREPARACAO'], true)) {
            throw new DomainException('Pagamento ou andamento do pedido não permite reembolso automático.');
        }
        $ordem = trim((string)($compra['id_order_mp'] ?? ''));
        if ($ordem === '' && strncmp((string)$compra['id_pagamento_mp'], 'ORD', 3) === 0) {
            $ordem = (string)$compra['id_pagamento_mp'];
        }
        if ($ordem === '' || !preg_match('/^ORD[A-Za-z0-9_-]{5,125}$/D', $ordem)) {
            throw new DomainException('ID da Order não identificado. Verifique pagamentos antigos manualmente no Mercado Pago.');
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        $key = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
        $stmt = $mysqli->prepare("UPDATE solicitacoes_cancelamento SET status='PROCESSANDO', admin_id=?, decidido_em=NOW(), ordem_mp=?, idempotency_key=?, ultimo_erro=NULL WHERE id_compra=? AND status='SOLICITADO'");
        $stmt->bind_param('issi', $idAdmin, $ordem, $key, $idCompra);
        $stmt->execute(); $stmt->close();
        $solicitacao['ordem_mp'] = $ordem;
        $solicitacao['idempotency_key'] = $key;
    } else {
        if ($status !== 'PROCESSANDO') throw new DomainException('Esse reembolso não está em processamento.');
    }
    $mysqli->commit();
} catch (DomainException $e) {
    try { $mysqli->rollback(); } catch (Throwable $ignored) {}
    voltarCancelamento('erro', $e->getMessage());
} catch (Throwable $e) {
    try { $mysqli->rollback(); } catch (Throwable $ignored) {}
    error_log('Preparar reembolso: ' . $e->getMessage());
    voltarCancelamento('erro', 'Falha ao preparar o reembolso.');
}

// Permite atualizar outros pedidos enquanto o Mercado Pago responde.
$ordem = (string)$solicitacao['ordem_mp'];
$key = (string)$solicitacao['idempotency_key'];
$problema = '';
$confirmado = false;
try {
    // Em retomadas, primeiramente consulta a Order. Se ela já foi reembolsada,
    // somente concilia o banco, jamais emite um segundo reembolso.
    $consulta = bricoRequisicaoMp('GET', $ordem);

    // Diagnóstico de dados de Order. Nunca registra Access Token, CPF ou e-mail.
    // Executado ANTES de tentar POST /refund para ajudar a explicar recusas.
    if (!empty($consulta['ok']) && is_array($consulta['dados'] ?? null)) {
        $order = $consulta['dados'];
        $referenciaMp = trim((string) ($order['external_reference'] ?? ''));
        $valorMp = $order['total_amount'] ?? null;
        $valorPagoMp = $order['total_paid_amount'] ?? null;
        $centavosBanco = (int) round((float) $compra['total'] * 100);
        $centavosOrder = is_numeric($valorMp) ? (int) round((float) $valorMp * 100) : null;
        $centavosPagos = is_numeric($valorPagoMp) ? (int) round((float) $valorPagoMp * 100) : null;
        $idRetornado = (string) ($order['id'] ?? '');
        $idBanco = trim((string) ($compra['id_order_mp'] ?? ''));
        $referenciaValida = hash_equals((string) $idCompra, $referenciaMp)
            || preg_match('/^brico-' . $idCompra . '-[a-f0-9]{32,64}$/iD', $referenciaMp) === 1;

        error_log('[BRICO REEMBOLSO] Diagnóstico da Order: ' . json_encode([
            'id_compra' => $idCompra,
            'id_order_banco' => $idBanco,
            'ordem_solicitacao' => $ordem,
            'id_order_mp' => $idRetornado,
            'id_confere' => hash_equals($ordem, $idRetornado)
                && ($idBanco === '' || hash_equals($idBanco, $ordem)),
            'external_reference' => $referenciaMp,
            'referencia_valida' => $referenciaValida,
            'total_banco' => (string) $compra['total'],
            'total_mp' => $valorMp,
            'total_pago_mp' => $valorPagoMp,
            'total_banco_centavos' => $centavosBanco,
            'total_mp_centavos' => $centavosOrder,
            'total_pago_mp_centavos' => $centavosPagos,
            'valor_confere' => $centavosOrder !== null && $centavosOrder === $centavosBanco,
            'moeda_mp' => $order['currency_id'] ?? null,
            'status_mp' => $order['status'] ?? null,
            'status_detail_mp' => $order['status_detail'] ?? null,
            'validacao_order' => bricoOrderValidaParaCompra(
                $order, $idCompra, $ordem, (string) $compra['total']
            ),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    if (!$consulta['ok']) {
        $problema = 'Não foi possível consultar a Order no Mercado Pago (HTTP ' . $consulta['http'] . ').';
    } elseif (!bricoOrderValidaParaCompra($consulta['dados'], $idCompra, $ordem, (string)$compra['total'])) {
        $problema = 'A Order não corresponde ao ID ou valor deste pedido. Reembolso suspenso.';
    } elseif (bricoOrderReembolsada($consulta['dados'])) {
        $confirmado = true;
    } elseif (strtolower((string)($consulta['dados']['status'] ?? '')) === 'refunded') {
        $problema = 'Reembolso solicitado, aguardando confirmação de processamento. Consulte novamente mais tarde.';
    } elseif (strtolower((string)($consulta['dados']['status'] ?? '')) !== 'processed') {
        $problema = 'A Order ainda não está processada para reembolso. Consulte o Mercado Pago.';
    } else {
        // Retomar com a MESMA chave de idempotência, mesmo após erro de rede.
        // 'verificar' pode repetir de modo idempotente: nunca gera nova chave.
        $envio = bricoRequisicaoMp('POST', $ordem, $key);
        if ($envio['ok'] && bricoOrderReembolsada($envio['dados'])) {
            $confirmado = true;
        } else {
            $novaConsulta = bricoRequisicaoMp('GET', $ordem);
            $confirmado = $novaConsulta['ok'] && bricoOrderValidaParaCompra(
                $novaConsulta['dados'], $idCompra, $ordem, (string)$compra['total']
            ) && bricoOrderReembolsada($novaConsulta['dados']);
            if (!$confirmado) {
                $problema = $envio['ok']
                    ? 'O reembolso ainda não foi confirmado. Verifique novamente mais tarde.'
                    : 'Reembolso não confirmado (HTTP ' . $envio['http'] . '). Consulte o Mercado Pago antes de insistir.';
            }
        }
    }
} catch (Throwable $e) {
    error_log('Reembolso pedido #' . $idCompra . ': ' . $e->getMessage());
    $problema = 'Falha de comunicação; confira o reembolso no Mercado Pago antes de tentar novamente.';
}

// A consulta/reembolso no Mercado Pago pode durar vários segundos e fazer
// o MySQL derrubar a conexão mantida desde o início do POST.
// Descartamos a conexão antiga e abrimos OUTRA antes de conciliar o resultado.
// Este trecho NÃO realiza outro POST ao Mercado Pago.
try {
    if ($mysqli instanceof mysqli) {
        $mysqli->close();
    }
} catch (Throwable $ignored) {
    // A conexão antiga pode já ter sido perdida. Isso é esperado aqui.
}
$mysqli = null;

try {
    $mysqli = bricoNovaConexaoConciliacao();
    $mysqli->begin_transaction();
    $stmt = $mysqli->prepare('SELECT id, status, status_pagamento FROM compras WHERE id=? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('i', $idCompra);
    $stmt->execute(); $atual = $stmt->get_result()->fetch_assoc(); $stmt->close();
    $stmt = $mysqli->prepare('SELECT status FROM solicitacoes_cancelamento WHERE id_compra=? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('i', $idCompra);
    $stmt->execute(); $atualSol = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if (($atualSol['status'] ?? '') === 'PROCESSANDO') {
        if ($confirmado) {
            // Mesmo quando webhook chega antes, status da solicitação convergirá.
            $stmt = $mysqli->prepare("UPDATE compras SET status_pagamento='ESTORNADO',
                status=CASE WHEN status IN ('CATALOGADO','EM_PREPARACAO','CANCELADO') THEN 'CANCELADO' ELSE status END
                WHERE id=?");
            $stmt->bind_param('i', $idCompra);
            $stmt->execute(); $stmt->close();
            $stmt = $mysqli->prepare("UPDATE solicitacoes_cancelamento SET status='REEMBOLSADO', reembolsado_em=NOW(), ultimo_erro=NULL WHERE id_compra=? AND status='PROCESSANDO'");
            $stmt->bind_param('i', $idCompra);
            $stmt->execute(); $stmt->close();
        } else {
            $stmt = $mysqli->prepare('UPDATE solicitacoes_cancelamento SET ultimo_erro=? WHERE id_compra=? AND status=\'PROCESSANDO\'');
            $stmt->bind_param('si', $problema, $idCompra);
            $stmt->execute(); $stmt->close();
        }
    }
    $mysqli->commit();
} catch (Throwable $e) {
    if ($mysqli instanceof mysqli) {
        try { $mysqli->rollback(); } catch (Throwable $ignored) {}
    }
    error_log('Conciliacao reembolso #' . $idCompra . ': ' . $e->getMessage());
    // Nunca marcar como reembolsado sem confirmação do banco.
    voltarCancelamento('aviso', 'Mercado Pago consultado, mas a conexão MySQL falhou ao salvar. O pedido continua bloqueado; consulte novamente.');
}
voltarCancelamento($confirmado ? 'sucesso' : 'aviso', $confirmado
    ? 'Reembolso confirmado pelo Mercado Pago; compra estornada.'
    : $problema);
