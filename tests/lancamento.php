<?php
declare(strict_types=1);
require_once __DIR__ . '/../Backend/modoLancamento.php';
if (bricoVendasHabilitadas()) {
    fwrite(STDERR, "ERRO: vendas habilitadas no modo catalogo.\n");
    exit(1);
}
$arquivos = [
    'Frontend/endereco/endereco.php',
    'Frontend/endereco/retomarCheckout.php',
    'Frontend/endereco/validarEndereco.php',
    'Backend/criarPagamento.php',
    'Backend/criarPagamentoNuvemshop.php',
    'Frontend/pedidoConfirmado/retornoNuvemshop.php',
    'Backend/cotarFrete.php'
];
foreach ($arquivos as $rel) {
    $texto = file_get_contents(__DIR__ . '/../' . $rel);
    if ($texto === false || !str_contains(substr($texto, 0, 600), 'bricoBloquearCheckout(')) {
        fwrite(STDERR, "ERRO: endpoint de checkout sem bloqueio inicial: {$rel}\n");
        exit(1);
    }
}
echo "OK: modo catalogo e endpoints protegidos.\n";
