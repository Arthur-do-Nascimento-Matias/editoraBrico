<?php
/**
 * Executar por um agendador (ex.: a cada minuto, no Windows).
 * Este script não pode ser acessado pelo navegador.
 * Exemplo manual: php Backend/expirarPedidos.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Acesso negado.');
}

require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/expiracaoPix.php';

$resultado = $mysqli->query(
    "SELECT id, status_pagamento, pix_expira_em, id_order_mp
     FROM compras
     WHERE status_pagamento = 'PENDENTE'
       AND pix_expira_em IS NOT NULL
       AND pix_expira_em <= UTC_TIMESTAMP()
       AND id_order_mp IS NOT NULL
       AND (pix_ultima_conciliacao IS NULL OR
            pix_ultima_conciliacao <= UTC_TIMESTAMP() - INTERVAL 1 MINUTE)
     ORDER BY pix_expira_em ASC
     LIMIT 25"
);

$processados = 0;
while ($compra = $resultado->fetch_assoc()) {
    bricoConciliarPixVencido($mysqli, $compra);
    $processados++;
}
$resultado->free();
echo 'Conciliações verificadas: ' . $processados . PHP_EOL;
