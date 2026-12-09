<?php
declare(strict_types=1);

/**
 * Webhook da Nuvemshop (eventos order/paid, order/cancelled, order/voided...).
 *
 * Cadastre-o na API da Nuvemshop (POST /webhooks) apontando para este arquivo,
 * em HTTPS, um cadastro por evento. Ver INTEGRACAO_NUVEMSHOP.md.
 *
 * Segurança:
 *  - a assinatura HMAC-SHA256 do corpo bruto é conferida com o client secret
 *    (ou, em app sob medida, um token secreto na URL);
 *  - o evento é só um aviso: o estado real vem de GET /orders/{id};
 *  - o valor dos PRODUTOS do pedido remoto (total menos frete) precisa ser igual a
 *    compras.subtotal_livro; o frete é o calculado pela Nuvemshop e é gravado na compra;
 *  - o processamento é idempotente (a Nuvemshop reenvia em caso de falha).
 */

require_once __DIR__ . '/nuvemshop.php';
require_once __DIR__ . '/notificacoesPedido.php';

// A Nuvemshop espera resposta em ~3 s, mas reenvia se falharmos: concluir o
// trabalho mesmo que ela feche a conexão antes.
ignore_user_abort(true);
@set_time_limit(60);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Método não permitido.');
}

$corpo = (string) file_get_contents('php://input');

try {
    $cfg = bricoNuvemshopConfig();
} catch (Throwable $erro) {
    error_log('Webhook Nuvemshop: ' . $erro->getMessage());
    http_response_code(503); // Pede reenvio quando a configuração for corrigida.
    exit('Integração não configurada.');
}

// Autenticação (falha fechada):
//  - com client secret (app de parceiro): assinatura HMAC do corpo é obrigatória;
//  - sem ele (app "sob medida"): token secreto na URL (?k=...).
if ($cfg['segredo'] !== '') {
    $assinatura = (string) ($_SERVER['HTTP_X_LINKEDSTORE_HMAC_SHA256'] ?? '');
    $autenticado = bricoNuvemshopAssinaturaValida($corpo, $assinatura, $cfg['segredo']);
} elseif ($cfg['webhookToken'] !== '') {
    $autenticado = hash_equals($cfg['webhookToken'], (string) ($_GET['k'] ?? ''));
} else {
    error_log('Webhook Nuvemshop: defina BRICO_NUVEMSHOP_APP_SECRET ou BRICO_NUVEMSHOP_WEBHOOK_TOKEN.');
    http_response_code(503);
    exit('Autenticação do webhook não configurada.');
}
if (!$autenticado) {
    error_log('Webhook Nuvemshop rejeitado: assinatura/token inválido ou ausente.');
    http_response_code(401);
    exit('Não autorizado.');
}

$dados = json_decode($corpo, true);
if (!is_array($dados)) {
    http_response_code(400);
    exit('JSON inválido.');
}
if ((string) ($dados['store_id'] ?? '') !== $cfg['loja']) {
    error_log('Webhook Nuvemshop: store_id diferente da loja configurada.');
    http_response_code(200);
    exit('Loja ignorada.');
}

$eventosTratados = ['order/paid', 'order/cancelled', 'order/voided', 'order/updated'];
$evento = (string) ($dados['event'] ?? '');
if (!in_array($evento, $eventosTratados, true)) {
    http_response_code(200);
    exit('Evento ignorado.');
}
$idPedidoRemoto = filter_var($dados['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!is_int($idPedidoRemoto)) {
    http_response_code(400);
    exit('ID do pedido ausente.');
}

// 1) Consulta o pedido na API (antes de abrir o banco).
$consulta = bricoNuvemshopChamar('GET', 'orders/' . $idPedidoRemoto);
if ($consulta['status'] === 404) {
    error_log('Webhook Nuvemshop: pedido ' . $idPedidoRemoto . ' não encontrado.');
    http_response_code(200);
    exit('Pedido não encontrado.');
}
$pedido = $consulta['dados'];
if ($consulta['status'] !== 200 || !is_array($pedido)) {
    error_log('Webhook Nuvemshop: erro ao consultar pedido ' . $idPedidoRemoto
        . ' HTTP=' . $consulta['status'] . ' curl=' . $consulta['erro']);
    http_response_code(500); // Nuvemshop tentará de novo.
    exit('Erro ao consultar o pedido.');
}
if ((int) ($pedido['id'] ?? 0) !== $idPedidoRemoto) {
    error_log('Webhook Nuvemshop: resposta com ID diferente do solicitado (' . $idPedidoRemoto . ').');
    http_response_code(200);
    exit('Pedido divergente.');
}

// 2) Estado do pedido -> estado local. Baseado no pedido, não no evento,
// para que avisos atrasados ou fora de ordem não regridam a compra.
$statusRemoto = strtolower((string) ($pedido['status'] ?? ''));
$pagamentoRemoto = strtolower((string) ($pedido['payment_status'] ?? ''));
if ($pagamentoRemoto === 'paid' && $statusRemoto !== 'cancelled') {
    $novoStatusPagamento = 'APROVADO';
    $novoStatusEntrega = 'CATALOGADO';
} elseif ($pagamentoRemoto === 'refunded') {
    $novoStatusPagamento = 'ESTORNADO';
    $novoStatusEntrega = 'PENDENTE';
} elseif ($statusRemoto === 'cancelled' || $pagamentoRemoto === 'voided') {
    $novoStatusPagamento = 'CANCELADO';
    $novoStatusEntrega = 'PENDENTE';
} else {
    // pending / authorized / partially_*: ainda não há dinheiro confirmado.
    http_response_code(200);
    exit('Pagamento ainda não concluído.');
}

$moeda = strtoupper((string) ($pedido['currency'] ?? ''));
$totalRemotoCentavos = bricoNuvemshopCentavos($pedido['total'] ?? null);
if ($moeda !== 'BRL' || $totalRemotoCentavos === null) {
    error_log('Webhook Nuvemshop: moeda ou total inválidos no pedido ' . $idPedidoRemoto);
    http_response_code(200);
    exit('Valor ou moeda incompatível.');
}
// O frete é calculado pela Nuvemshop: separa o valor dos produtos do frete cobrado.
$freteRemotoCentavos = bricoNuvemshopCentavos($pedido['shipping_cost_customer'] ?? '0.00');
if ($freteRemotoCentavos === null || $freteRemotoCentavos > $totalRemotoCentavos) {
    error_log('Webhook Nuvemshop: frete inválido no pedido ' . $idPedidoRemoto);
    http_response_code(200);
    exit('Frete incompatível.');
}
$produtosRemotoCentavos = $totalRemotoCentavos - $freteRemotoCentavos;
$prazoRemotoDias = filter_var($pedido['shipping_max_days'] ?? null, FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 0, 'max_range' => 365]]);
$prazoRemotoDias = is_int($prazoRemotoDias) ? $prazoRemotoDias : null;
$notaPedido = bricoNuvemshopLerNota((string) ($pedido['owner_note'] ?? ''))
    ?? bricoNuvemshopLerNota((string) ($pedido['note'] ?? ''));

// 3) Agora, sim, o banco (nova conexão, após a chamada externa).
try {
    $mysqli = null;
    require __DIR__ . '/conexao.php';
    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        throw new RuntimeException('Banco de dados indisponível.');
    }
} catch (Throwable $erroBanco) {
    error_log('Webhook Nuvemshop: MySQL indisponível: ' . $erroBanco->getMessage());
    http_response_code(503);
    exit('Falha temporária ao conectar ao banco.');
}

$idCompra = null;
$estoqueBaixado = false;
$estoqueInsuficiente = false;
$idLivroCompra = 0;
try {
    // 3a) Identifica a compra: pelo ID do pedido/draft já vinculado; se o ID do
    // pedido final diferir do draft, pela referência gravada na nota.
    $stmt = $mysqli->prepare('SELECT id FROM compras
        WHERE id_draft_nuvemshop = ? OR id_pedido_nuvemshop = ? LIMIT 1');
    $stmt->bind_param('ii', $idPedidoRemoto, $idPedidoRemoto);
    $stmt->execute();
    $achada = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($achada) {
        $idCompra = (int) $achada['id'];
    } elseif ($notaPedido !== null) {
        $stmt = $mysqli->prepare('SELECT id FROM compras
            WHERE id = ? AND referencia_nuvemshop = ? LIMIT 1');
        $stmt->bind_param('is', $notaPedido['id'], $notaPedido['referencia']);
        $stmt->execute();
        $achada = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($achada) {
            $idCompra = (int) $achada['id'];
        }
    }
    if ($idCompra === null) {
        $mysqli->close();
        error_log('Webhook Nuvemshop: pedido ' . $idPedidoRemoto . ' sem compra correspondente.');
        http_response_code(200);
        exit('Pedido sem compra correspondente.');
    }

    // 3b) Transação com a linha da compra bloqueada: avisos simultâneos esperam.
    $mysqli->begin_transaction();
    $stmt = $mysqli->prepare('SELECT id, id_livro, total, subtotal_livro, status, status_pagamento,
            id_draft_nuvemshop, id_pedido_nuvemshop, estoque_baixado_em
        FROM compras WHERE id = ? LIMIT 1 FOR UPDATE');
    $stmt->bind_param('i', $idCompra);
    $stmt->execute();
    $compra = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$compra) {
        $mysqli->rollback();
        http_response_code(200);
        exit('Compra inexistente.');
    }

    $subtotalLocalCentavos = (int) round((float) $compra['subtotal_livro'] * 100);
    $pedidoVinculado = (int) ($compra['id_pedido_nuvemshop'] ?? 0);
    $draftVinculado = (int) ($compra['id_draft_nuvemshop'] ?? 0);

    if ($subtotalLocalCentavos !== $produtosRemotoCentavos) {
        $mysqli->rollback();
        error_log('Webhook Nuvemshop: valor dos produtos divergente; pedido=' . $idPedidoRemoto
            . ' compra=' . $idCompra . ' produtos_local=' . $subtotalLocalCentavos
            . ' produtos_remoto=' . $produtosRemotoCentavos . ' frete_remoto=' . $freteRemotoCentavos
            . ' (cupom/desconto da loja aplicado?)');
        http_response_code(200);
        exit('Valor divergente ignorado.');
    }
    // Se a compra já aponta para OUTRO pedido pago, não é o mesmo pagamento.
    if ($pedidoVinculado > 0 && $pedidoVinculado !== $idPedidoRemoto) {
        $mysqli->rollback();
        error_log('ATENCAO Nuvemshop: possível pagamento duplicado; compra=' . $idCompra
            . ' pedido_vinculado=' . $pedidoVinculado . ' novo_pedido=' . $idPedidoRemoto
            . ' status_novo=' . $novoStatusPagamento . ' — verificar reembolso.');
        http_response_code(200);
        exit('Pedido duplicado ignorado.');
    }
    if ($pedidoVinculado === 0 && $draftVinculado > 0 && $draftVinculado !== $idPedidoRemoto
        && $notaPedido === null) {
        // Sem ID nem nota que o liguem a esta compra: não arriscar.
        $mysqli->rollback();
        http_response_code(200);
        exit('Pedido não confirmado para esta compra.');
    }

    $statusAnterior = strtoupper(trim((string) $compra['status_pagamento']));

    // Pago e depois cancelado/anulado na Nuvemshop: exige decisão humana
    // (reembolso, cancelamento da entrega). Não desfazer sozinho.
    if ($statusAnterior === 'APROVADO' && $novoStatusPagamento === 'CANCELADO') {
        $mysqli->rollback();
        error_log('ATENCAO Nuvemshop: compra ' . $idCompra . ' aprovada foi cancelada na Nuvemshop (pedido '
            . $idPedidoRemoto . '). Revisão manual necessária.');
        http_response_code(200);
        exit('Cancelamento de compra aprovada registrado para revisão.');
    }
    if ($statusAnterior === 'APROVADO' && $novoStatusPagamento === 'APROVADO') {
        // Aviso repetido: não rebaixar o andamento logístico.
        $novoStatusEntrega = (string) $compra['status'];
    }

    // Baixa transacional de estoque, uma única vez, na primeira aprovação.
    // UPDATE condicional impede estoque negativo em aprovações simultâneas.
    $primeiraAprovacao = $novoStatusPagamento === 'APROVADO' && $statusAnterior !== 'APROVADO';
    if ($primeiraAprovacao && empty($compra['estoque_baixado_em'])) {
        $idLivroCompra = (int) ($compra['id_livro'] ?? 0);
        if ($idLivroCompra > 0) {
            $stmt = $mysqli->prepare('UPDATE livro SET estoque = estoque - 1
                WHERE id = ? AND estoque IS NOT NULL AND estoque >= 1 LIMIT 1');
            $stmt->bind_param('i', $idLivroCompra);
            $stmt->execute();
            $estoqueBaixado = $stmt->affected_rows === 1;
            $stmt->close();
        }
        if ($estoqueBaixado) {
            $stmt = $mysqli->prepare('UPDATE compras SET estoque_baixado_em = NOW(), estoque_pendente = 0
                WHERE id = ? AND estoque_baixado_em IS NULL LIMIT 1');
            $stmt->bind_param('i', $idCompra);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                throw new RuntimeException('Falha ao confirmar a baixa de estoque da compra ' . $idCompra);
            }
            $stmt->close();
        } else {
            // Já foi pago: não rejeitar a aprovação, apenas sinalizar a pendência.
            $estoqueInsuficiente = true;
            $stmt = $mysqli->prepare('UPDATE compras SET estoque_pendente = 1 WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $idCompra);
            $stmt->execute();
            $stmt->close();
            $novoStatusEntrega = 'AGUARDANDO_ESTOQUE';
        }
    }

    if ($novoStatusPagamento === 'APROVADO') {
        // Grava o frete e o total realmente cobrados pela Nuvemshop.
        $freteReais = $freteRemotoCentavos / 100;
        $totalReais = $totalRemotoCentavos / 100;
        $stmt = $mysqli->prepare('UPDATE compras
            SET frete_valor = ?, total = ?, frete_prazo_dias = ?
            WHERE id = ? LIMIT 1');
        $stmt->bind_param('ddii', $freteReais, $totalReais, $prazoRemotoDias, $idCompra);
        $stmt->execute();
        $stmt->close();
    }

    $stmt = $mysqli->prepare('UPDATE compras
        SET status_pagamento = ?, status = ?, id_pedido_nuvemshop = ?
        WHERE id = ? LIMIT 1');
    $stmt->bind_param('ssii', $novoStatusPagamento, $novoStatusEntrega, $idPedidoRemoto, $idCompra);
    $stmt->execute();
    $stmt->close();

    if ($primeiraAprovacao) {
        bricoEmailCriarFila($mysqli, $idCompra); // Fila idempotente, na mesma transação.
    }
    $mysqli->commit();
} catch (Throwable $erro) {
    try {
        $mysqli->rollback();
    } catch (Throwable $ignorado) {
    }
    error_log('Webhook Nuvemshop: falha ao atualizar a compra '
        . ($idCompra === null ? '?' : (string) $idCompra) . ': ' . $erro->getMessage());
    http_response_code(500);
    exit('Erro ao processar a notificação.');
}

// SMTP só depois do COMMIT: falha de e-mail não desfaz pagamento nem estoque.
if ($novoStatusPagamento === 'APROVADO') {
    try {
        bricoEmailProcessarCompra($idCompra);
    } catch (Throwable $erroEmail) {
        error_log('[BRICO EMAIL] Avisos da compra ' . $idCompra . ': ' . $erroEmail->getMessage());
    }
}
if ($estoqueInsuficiente) {
    error_log('ATENCAO ESTOQUE: pagamento aprovado sem unidade disponível; compra=' . $idCompra
        . ' livro=' . $idLivroCompra . ' pedido_nuvemshop=' . $idPedidoRemoto . ' — verificar reposição.');
}
error_log('Webhook Nuvemshop conciliado: pedido=' . $idPedidoRemoto . ' compra=' . $idCompra
    . ' status=' . $novoStatusPagamento
    . ' estoque=' . ($estoqueBaixado ? 'baixado' : ($estoqueInsuficiente ? 'pendente' : 'sem_nova_baixa')));
http_response_code(200);
echo 'OK';
