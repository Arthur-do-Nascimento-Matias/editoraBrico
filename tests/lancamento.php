<?php
declare(strict_types=1);
require_once __DIR__ . '/../Backend/modoLancamento.php';
if (bricoVendasHabilitadas()) { fwrite(STDERR, "ERRO: vendas habilitadas.\n"); exit(1); }
echo "OK: vendas desativadas no modo catálogo.\n";
