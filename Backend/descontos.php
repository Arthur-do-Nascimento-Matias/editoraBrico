<?php
declare(strict_types=1);

/** Calcula os centavos finais com arredondamento comercial, sempre no servidor. */
function bricoPrecoComDescontoCentavos($preco, $percentual): int
{
    $centavos = max(0, (int) round((float) $preco * 100, 0, PHP_ROUND_HALF_UP));
    $pontosBase = max(0, min(9999, (int) round((float) $percentual * 100, 0, PHP_ROUND_HALF_UP)));
    return (int) round(($centavos * (10000 - $pontosBase)) / 10000, 0, PHP_ROUND_HALF_UP);
}

function bricoPrecoComDesconto($preco, $percentual): float
{
    return bricoPrecoComDescontoCentavos($preco, $percentual) / 100;
}

function bricoTemDesconto($preco, $percentual): bool
{
    return (float) $percentual > 0 && bricoPrecoComDescontoCentavos($preco, $percentual) < (int) round((float) $preco * 100);
}

function bricoTextoDesconto($percentual): string
{
    return rtrim(rtrim(number_format((float) $percentual, 2, ',', '.'), '0'), ',');
}
