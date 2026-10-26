<?php
// Uso exclusivo pelo servidor. Nunca exponha o Access Token ao navegador.
require_once __DIR__ . '/config.php';

function bricoRequisicaoMp(string $metodo, string $orderId, ?string $idempotencia = null): array
{
    if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $orderId)) {
        throw new InvalidArgumentException('Identificador de Order inválido.');
    }
    if (!defined('MERCADOPAGO_ACCESS_TOKEN') || !MERCADOPAGO_ACCESS_TOKEN) {
        throw new RuntimeException('Access Token do Mercado Pago não configurado.');
    }
    if (!in_array($metodo, ['GET', 'POST'], true)) {
        throw new InvalidArgumentException('Método inválido.');
    }
    $url = 'https://api.mercadopago.com/v1/orders/' . rawurlencode($orderId)
        . ($metodo === 'POST' ? '/refund' : '');
    $headers = ['Authorization: Bearer ' . MERCADOPAGO_ACCESS_TOKEN, 'Accept: application/json'];
    if ($metodo === 'POST') {
        if (!$idempotencia || !preg_match('/^[a-f0-9-]{36}$/D', $idempotencia)) {
            throw new InvalidArgumentException('Idempotência ausente.');
        }
        $headers[] = 'X-Idempotency-Key: ' . $idempotencia;
        $headers[] = 'Content-Type: application/json';
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 35,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'EditoraBrico/1.0',
    ]);
    // Endpoint de reembolso TOTAL: POST com body vazio.
    if ($metodo === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    }
    $pem = __DIR__ . '/../certificados/cacert.pem';
    if (is_file($pem)) curl_setopt($ch, CURLOPT_CAINFO, $pem);
    $body = curl_exec($ch);
    $erro = curl_error($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) {
        return ['ok' => false, 'http' => 0, 'dados' => null, 'erro' => 'Erro de comunicação: ' . $erro];
    }
    $dados = json_decode($body, true);
    return [
        'ok' => $http >= 200 && $http < 300 && is_array($dados),
        'http' => $http,
        'dados' => is_array($dados) ? $dados : null,
        'erro' => $http >= 200 && $http < 300 ? 'Resposta inválida' : 'Mercado Pago retornou HTTP ' . $http,
    ];
}

function bricoOrderReembolsada(array $order): bool
{
    // Exigir também confirmação dos refunds, não apenas status geral da Order.
    if (strtolower((string)($order['status'] ?? '')) !== 'refunded') return false;
    $refunds = $order['transactions']['refunds'] ?? [];
    if (!is_array($refunds) || !$refunds) return false;
    $totalCentavos = 0;
    foreach ($refunds as $refund) {
        if (!is_array($refund) || strtolower((string)($refund['status'] ?? '')) !== 'processed') return false;
        $totalCentavos += (int)round((float)($refund['amount'] ?? 0) * 100);
    }
    $pagoCentavos = (int)round((float)($order['total_paid_amount'] ?? $order['total_amount'] ?? 0) * 100);
    return $pagoCentavos > 0 && $totalCentavos >= $pagoCentavos;
}

function bricoOrderValidaParaCompra(array $order, int $idCompra, string $ordem, string $total): bool
{
    // Exige a MESMA Order: não relaxar a conferência de identificador.
    if (!hash_equals($ordem, (string) ($order['id'] ?? ''))) {
        return false;
    }

    // O checkout da Bricô tem usado dois formatos legítimos:
    //   "26" e "brico-26-<token hexadecimal>".
    // O token é obrigatório na variante com prefixo para impedir coincidências parciais.
    $referencia = trim((string) ($order['external_reference'] ?? ''));
    $referenciaValida = hash_equals((string) $idCompra, $referencia)
        || preg_match('/^brico-' . $idCompra . '-[a-f0-9]{32,64}$/iD', $referencia) === 1;
    if (!$referenciaValida) {
        return false;
    }

    // Não autoriza reembolso se o total original estiver ausente ou inválido.
    // Não substitua este campo por total_paid_amount: um reembolso pode alterá-lo.
    if (!isset($order['total_amount']) || !is_numeric($order['total_amount'])) {
        return false;
    }
    $totalMpCentavos = (int) round((float) $order['total_amount'] * 100);
    $totalBancoCentavos = (int) round((float) $total * 100);
    return $totalBancoCentavos > 0 && $totalMpCentavos === $totalBancoCentavos;
}
