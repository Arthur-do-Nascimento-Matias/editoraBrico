<?php
/**
 * Conciliação segura da validade do Pix (Orders API).
 * Esta rotina só atua quando o prazo local terminou e o pagamento segue PENDENTE.
 * Antes de atualizar a compra, consulta e, se cabível, cancela a Order remota.
 * Não a chame de um local que não tenha conexao.php/config.php carregados.
 */

function bricoRequisicaoOrder(string $orderId, string $metodo = 'GET'): array
{
    if (!defined('MERCADOPAGO_ACCESS_TOKEN') || MERCADOPAGO_ACCESS_TOKEN === '') {
        throw new RuntimeException('Credencial Mercado Pago não configurada.');
    }
    if (!preg_match('/^[a-zA-Z0-9_-]{8,100}$/', $orderId)) {
        throw new RuntimeException('Identificador da Order inválido.');
    }

    $url = 'https://api.mercadopago.com/v1/orders/' . rawurlencode($orderId);
    if ($metodo === 'POST') {
        $url .= '/cancel';
    }

    $cabecalhos = [
        'Authorization: Bearer ' . MERCADOPAGO_ACCESS_TOKEN,
        'Accept: application/json'
    ];
    if ($metodo === 'POST') {
        // Identificador estável para repetir cancelamentos sem duplicar operações.
        $hash = hash('sha256', 'brico-cancelar-' . $orderId);
        $chave = substr($hash, 0, 8) . '-' . substr($hash, 8, 4)
            . '-4' . substr($hash, 13, 3)
            . '-a' . substr($hash, 17, 3)
            . '-' . substr($hash, 20, 12);
        $cabecalhos[] = 'X-Idempotency-Key: ' . $chave;
        $cabecalhos[] = 'Content-Type: application/json';
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $cabecalhos,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 18,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CAINFO => __DIR__ . '/../certificados/cacert.pem',
        CURLOPT_USERAGENT => 'EditoraBrico/1.0'
    ]);
    if ($metodo === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    }

    $resposta = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $erro = curl_error($ch);
    curl_close($ch);
    if ($resposta === false) {
        throw new RuntimeException('Falha na consulta à API de pagamentos: ' . $erro);
    }

    $json = json_decode($resposta, true);
    return ['http' => $http, 'dados' => is_array($json) ? $json : []];
}

function bricoStatusPagamentoOrder(array $order): string
{
    // Nas Orders de Pix, o estado da transação tem prioridade.
    $pagamento = $order['transactions']['payments'][0] ?? [];
    return strtolower(trim((string) ($pagamento['status'] ?? $order['status'] ?? '')));
}

function bricoAtualizarEstadoPix(mysqli $mysqli, int $idCompra, string $novo, ?string $idPagamento = null): void
{
    $permitidos = ['APROVADO', 'EXPIRADO', 'CANCELADO', 'REJEITADO'];
    if (!in_array($novo, $permitidos, true)) {
        return;
    }

    if ($novo === 'APROVADO') {
        $stmt = $mysqli->prepare(
            "UPDATE compras
             SET status_pagamento = 'APROVADO',
                 status = CASE WHEN status = 'PENDENTE' THEN 'CATALOGADO' ELSE status END,
                 id_pagamento_mp = COALESCE(?, id_pagamento_mp)
             WHERE id = ? AND status_pagamento IN ('PENDENTE', 'EXPIRADO')"
        );
    } else {
        // Nunca rebaixa uma compra que já foi aprovada.
        $stmt = $mysqli->prepare(
            'UPDATE compras SET status_pagamento = ? WHERE id = ? AND status_pagamento = \'PENDENTE\''
        );
        $stmt->bind_param('si', $novo, $idCompra);
        $stmt->execute();
        $stmt->close();
        return;
    }
    $stmt->bind_param('si', $idPagamento, $idCompra);
    $stmt->execute();
    $stmt->close();
}

/**
 * $compra deve conter: id, status_pagamento, id_order_mp, pix_expira_em.
 * A coluna pix_expira_em é armazenada em UTC no MySQL.
 */
function bricoConciliarPixVencido(mysqli $mysqli, array $compra): void
{
    if (strtoupper((string) ($compra['status_pagamento'] ?? '')) !== 'PENDENTE') {
        return;
    }
    $expiraEm = (string) ($compra['pix_expira_em'] ?? '');
    if ($expiraEm === '' || $expiraEm > gmdate('Y-m-d H:i:s')) {
        return;
    }

    $idCompra = (int) ($compra['id'] ?? 0);
    $orderId = (string) ($compra['id_order_mp'] ?? '');
    if ($idCompra < 1 || $orderId === '') {
        // Sem a referência à Order não há como cancelar com segurança.
        return;
    }

    // Claim de 1 minuto: evita chamadas duplicadas à API a cada 4 segundos
    // de polling e evita o trabalho simultâneo do agendador e do navegador.
    $claim = $mysqli->prepare(
        "UPDATE compras SET pix_ultima_conciliacao = UTC_TIMESTAMP()
         WHERE id = ? AND status_pagamento = 'PENDENTE'
           AND pix_expira_em <= UTC_TIMESTAMP()
           AND (pix_ultima_conciliacao IS NULL OR
                pix_ultima_conciliacao <= UTC_TIMESTAMP() - INTERVAL 1 MINUTE)"
    );
    $claim->bind_param('i', $idCompra);
    $claim->execute();
    $podeConciliar = $claim->affected_rows === 1;
    $claim->close();
    if (!$podeConciliar) return;

    try {
        $consulta = bricoRequisicaoOrder($orderId);
        if ($consulta['http'] !== 200) {
            throw new RuntimeException('GET Order HTTP ' . $consulta['http']);
        }
        $order = $consulta['dados'];
        if ((string) ($order['external_reference'] ?? '') !== (string) $idCompra) {
            throw new RuntimeException('A Order não pertence à compra informada.');
        }

        $status = bricoStatusPagamentoOrder($order);
        if (in_array($status, ['approved', 'processed'], true)) {
            bricoAtualizarEstadoPix($mysqli, $idCompra, 'APROVADO',
                isset($order['transactions']['payments'][0]['id'])
                    ? (string) $order['transactions']['payments'][0]['id'] : null);
            return;
        }
        if (in_array($status, ['cancelled', 'canceled', 'expired'], true)) {
            bricoAtualizarEstadoPix($mysqli, $idCompra, 'EXPIRADO');
            return;
        }
        if ($status === 'rejected') {
            bricoAtualizarEstadoPix($mysqli, $idCompra, 'REJEITADO');
            return;
        }
        if (!in_array($status, ['action_required', 'pending', 'created', 'in_process', 'processing'], true)) {
            return; // Estado desconhecido: não altere a compra.
        }

        // Passado o prazo, solicita cancelamento remoto em vez de apenas
        // esconder o QR Code ou marcar como cancelado no banco local.
        $cancelamento = bricoRequisicaoOrder($orderId, 'POST');
        if ($cancelamento['http'] === 200) {
            bricoAtualizarEstadoPix($mysqli, $idCompra, 'EXPIRADO');
            return;
        }

        // Pode ter sido pago enquanto solicitávamos o cancelamento.
        $novaConsulta = bricoRequisicaoOrder($orderId);
        if ($novaConsulta['http'] === 200 &&
            (string) ($novaConsulta['dados']['external_reference'] ?? '') === (string) $idCompra) {
            $statusAtual = bricoStatusPagamentoOrder($novaConsulta['dados']);
            if (in_array($statusAtual, ['approved', 'processed'], true)) {
                bricoAtualizarEstadoPix($mysqli, $idCompra, 'APROVADO',
                    isset($novaConsulta['dados']['transactions']['payments'][0]['id'])
                        ? (string) $novaConsulta['dados']['transactions']['payments'][0]['id'] : null);
            } elseif (in_array($statusAtual, ['cancelled', 'canceled', 'expired'], true)) {
                bricoAtualizarEstadoPix($mysqli, $idCompra, 'EXPIRADO');
            }
        }
        // Se o Mercado Pago não confirmar, permanece pendente para nova tentativa.
    } catch (Throwable $e) {
        error_log('Falha ao conciliar vencimento Pix da compra #' . $idCompra . ': ' . $e->getMessage());
    }
}
