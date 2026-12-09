<?php
declare(strict_types=1);

// Testes da lógica pura da integração Nuvemshop, sem banco e sem rede.
// Os testes não devem depender de um .env existente na máquina de quem roda.
define('BRICO_NUVEMSHOP_IGNORAR_ARQUIVO_ENV', true);
require_once __DIR__ . '/../Backend/nuvemshop.php';

function exigirNuvemshop(bool $ok, string $mensagem): void
{
    if ($ok) {
        return;
    }
    fwrite(STDERR, 'FALHA: ' . $mensagem . PHP_EOL);
    exit(1);
}

// --- Valores monetários: nada de float na comparação ---
exigirNuvemshop(bricoNuvemshopCentavos('29.90') === 2990, 'centavos de 29.90');
exigirNuvemshop(bricoNuvemshopCentavos('29') === 2900, 'centavos de 29');
exigirNuvemshop(bricoNuvemshopCentavos('0.5') === 50, 'centavos de 0.5');
exigirNuvemshop(bricoNuvemshopCentavos('12.500') === 1250, 'zeros extras após os centavos');
exigirNuvemshop(bricoNuvemshopCentavos(29.9) === 2990, 'centavos de float 29.9');
exigirNuvemshop(bricoNuvemshopCentavos(30) === 3000, 'centavos de inteiro 30');
exigirNuvemshop(bricoNuvemshopCentavos('12.345') === null, 'fração de centavo deve ser recusada');
exigirNuvemshop(bricoNuvemshopCentavos('abc') === null, 'texto não numérico');
exigirNuvemshop(bricoNuvemshopCentavos('-1.00') === null, 'valor negativo');
exigirNuvemshop(bricoNuvemshopCentavos(null) === null, 'null');
exigirNuvemshop(bricoNuvemshopDinheiro(1250) === '12.50', 'formato de 1250 centavos');
exigirNuvemshop(bricoNuvemshopDinheiro(5) === '0.05', 'formato de 5 centavos');
exigirNuvemshop(bricoNuvemshopDinheiro(0) === '0.00', 'formato de zero');

// --- Assinatura do webhook (HMAC-SHA256 hex do corpo bruto) ---
$corpo = '{"store_id":123,"event":"order/paid","id":456}';
$segredo = 'segredo-de-teste';
$assinatura = hash_hmac('sha256', $corpo, $segredo);
exigirNuvemshop(bricoNuvemshopAssinaturaValida($corpo, $assinatura, $segredo), 'assinatura válida deve passar');
exigirNuvemshop(bricoNuvemshopAssinaturaValida($corpo, strtoupper($assinatura), $segredo), 'hex em maiúsculas deve passar');
exigirNuvemshop(!bricoNuvemshopAssinaturaValida($corpo . ' ', $assinatura, $segredo), 'corpo alterado deve falhar');
exigirNuvemshop(!bricoNuvemshopAssinaturaValida($corpo, $assinatura, 'outro-segredo'), 'segredo errado deve falhar');
exigirNuvemshop(!bricoNuvemshopAssinaturaValida($corpo, '', $segredo), 'assinatura ausente deve falhar');
exigirNuvemshop(!bricoNuvemshopAssinaturaValida($corpo, 'zzzz', $segredo), 'assinatura não hexadecimal deve falhar');
exigirNuvemshop(!bricoNuvemshopAssinaturaValida($corpo, $assinatura, ''), 'segredo vazio deve falhar');

// --- Nota que liga o pedido remoto à compra local ---
$referencia = bricoNuvemshopNovaReferencia();
exigirNuvemshop(preg_match('/^[a-f0-9]{32}$/D', $referencia) === 1, 'referência deve ter 32 hex');
$nota = bricoNuvemshopMontarNota(42, $referencia);
$lida = bricoNuvemshopLerNota('Pedido do site. ' . $nota);
exigirNuvemshop($lida !== null && $lida['id'] === 42 && $lida['referencia'] === $referencia, 'nota deve ser lida de volta');
exigirNuvemshop(bricoNuvemshopLerNota('sem referência') === null, 'nota sem referência');
exigirNuvemshop(bricoNuvemshopLerNota(null) === null, 'nota nula');
exigirNuvemshop(bricoNuvemshopLerNota('brico-nuvemshop:0:' . $referencia) === null, 'ID de compra zero');

// --- URL do checkout: só https ---
exigirNuvemshop(bricoNuvemshopUrlCheckout('https://loja.exemplo.com.br/checkout/v3/abc') === 'https://loja.exemplo.com.br/checkout/v3/abc', 'https preservado');
exigirNuvemshop(bricoNuvemshopUrlCheckout('loja.exemplo.com.br/checkout/abc') === 'https://loja.exemplo.com.br/checkout/abc', 'URL sem esquema ganha https');
exigirNuvemshop(bricoNuvemshopUrlCheckout('http://loja.exemplo.com.br/x') === null, 'http deve ser recusado');
exigirNuvemshop(bricoNuvemshopUrlCheckout('ftp://loja.exemplo.com.br/x') === null, 'ftp deve ser recusado');
exigirNuvemshop(bricoNuvemshopUrlCheckout('') === null, 'URL vazia');
exigirNuvemshop(bricoNuvemshopUrlCheckout(null) === null, 'URL nula');
exigirNuvemshop(bricoNuvemshopUrlCheckout("https://loja.exemplo.com.br/x\r\nSet-Cookie: a=b") === null, 'quebra de linha deve ser recusada');

// --- Estados ---
exigirNuvemshop(bricoNuvemshopNomeEstado('SC') === 'Santa Catarina', 'SC');
exigirNuvemshop(bricoNuvemshopNomeEstado('sp') === 'São Paulo', 'sp minúsculo');
exigirNuvemshop(bricoNuvemshopNomeEstado('XX') === 'XX', 'sigla desconhecida permanece');

// --- Leitura do .env (sem executar nada, só chaves da integração) ---
$env = bricoNuvemshopParseEnv("\xEF\xBB\xBF# comentário\r\n"
    . "BRICO_NUVEMSHOP_STORE_ID=8587323\r\n"
    . "export BRICO_NUVEMSHOP_TOKEN=\"abc123\"\r\n"
    . "BRICO_NUVEMSHOP_CONTATO='contato@exemplo.com'\r\n"
    . "BRICO_GATEWAY_PAGAMENTO=nuvemshop # ativa\r\n"
    . "BRICO_DB_SENHA=nao-deve-ser-lida\r\n"
    . "OUTRA_COISA=x\r\n"
    . "linha sem igual\r\n");
exigirNuvemshop(($env['BRICO_NUVEMSHOP_STORE_ID'] ?? null) === '8587323', '.env: valor simples (com BOM e CRLF)');
exigirNuvemshop(($env['BRICO_NUVEMSHOP_TOKEN'] ?? null) === 'abc123', '.env: export e aspas duplas');
exigirNuvemshop(($env['BRICO_NUVEMSHOP_CONTATO'] ?? null) === 'contato@exemplo.com', '.env: aspas simples');
exigirNuvemshop(($env['BRICO_GATEWAY_PAGAMENTO'] ?? null) === 'nuvemshop', '.env: comentário no fim da linha');
exigirNuvemshop(!isset($env['BRICO_DB_SENHA']) && !isset($env['OUTRA_COISA']), '.env: chaves fora da integração são ignoradas');

// --- Gateway: padrão seguro é o Mercado Pago ---
putenv('BRICO_GATEWAY_PAGAMENTO');
exigirNuvemshop(bricoGatewayPagamento() === 'mercadopago', 'sem variável, mantém o Mercado Pago');
putenv('BRICO_GATEWAY_PAGAMENTO=outro');
exigirNuvemshop(bricoGatewayPagamento() === 'mercadopago', 'valor desconhecido mantém o Mercado Pago');
putenv('BRICO_GATEWAY_PAGAMENTO= Nuvemshop ');
exigirNuvemshop(bricoGatewayPagamento() === 'nuvemshop', 'nuvemshop (com espaços e maiúscula)');
putenv('BRICO_GATEWAY_PAGAMENTO');

// --- Abrir em nova aba: desligado por padrão ---
putenv('BRICO_NUVEMSHOP_NOVA_ABA');
exigirNuvemshop(!bricoNuvemshopAbrirEmNovaAba(), 'nova aba desligada por padrão');
putenv('BRICO_NUVEMSHOP_NOVA_ABA=1');
exigirNuvemshop(bricoNuvemshopAbrirEmNovaAba(), 'nova aba ligada com 1');
putenv('BRICO_NUVEMSHOP_NOVA_ABA=sim');
exigirNuvemshop(!bricoNuvemshopAbrirEmNovaAba(), 'qualquer valor diferente de 1 mantém desligado');
putenv('BRICO_NUVEMSHOP_NOVA_ABA');

// --- Configuração ---
foreach (['STORE_ID', 'TOKEN', 'APP_SECRET', 'CONTATO', 'API_VERSION'] as $sufixo) {
    putenv('BRICO_NUVEMSHOP_' . $sufixo);
}
$falhou = false;
try {
    bricoNuvemshopConfig();
} catch (RuntimeException $e) {
    $falhou = true;
}
exigirNuvemshop($falhou, 'configuração vazia deve lançar exceção');

putenv('BRICO_NUVEMSHOP_STORE_ID=123456');
putenv('BRICO_NUVEMSHOP_TOKEN=token-de-teste');
putenv('BRICO_NUVEMSHOP_APP_SECRET=segredo-de-teste');
putenv('BRICO_NUVEMSHOP_CONTATO=contato@exemplo.com');
$cfg = bricoNuvemshopConfig();
exigirNuvemshop($cfg['loja'] === '123456' && $cfg['versao'] === 'v1', 'configuração completa, versão padrão v1');

putenv('BRICO_NUVEMSHOP_STORE_ID=12ab');
$falhou = false;
try {
    bricoNuvemshopConfig();
} catch (RuntimeException $e) {
    $falhou = true;
}
exigirNuvemshop($falhou, 'ID de loja não numérico deve falhar');

// Sem client secret (app sob medida): a configuração continua válida.
putenv('BRICO_NUVEMSHOP_STORE_ID=123456');
putenv('BRICO_NUVEMSHOP_TOKEN=token-de-teste');
putenv('BRICO_NUVEMSHOP_CONTATO=contato@exemplo.com');
putenv('BRICO_NUVEMSHOP_APP_SECRET');
$cfg = bricoNuvemshopConfig();
exigirNuvemshop($cfg['segredo'] === '' && $cfg['webhookToken'] === '', 'secret e token do webhook são opcionais');

putenv('BRICO_NUVEMSHOP_WEBHOOK_TOKEN=abcdefghijklmnopqrstuvwx');
$cfg = bricoNuvemshopConfig();
exigirNuvemshop($cfg['webhookToken'] === 'abcdefghijklmnopqrstuvwx', 'token do webhook válido');

putenv('BRICO_NUVEMSHOP_WEBHOOK_TOKEN=curto');
$falhou = false;
try {
    bricoNuvemshopConfig();
} catch (RuntimeException $e) {
    $falhou = true;
}
exigirNuvemshop($falhou, 'token de webhook curto deve falhar');

foreach (['STORE_ID', 'TOKEN', 'APP_SECRET', 'CONTATO', 'WEBHOOK_TOKEN'] as $sufixo) {
    putenv('BRICO_NUVEMSHOP_' . $sufixo);
}

echo "OK: lógica da integração Nuvemshop validada." . PHP_EOL;
