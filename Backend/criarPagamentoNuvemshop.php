<?php
/**
 * Editora Bricô — pagamento pela Nuvemshop (draft order + checkout dela).
 *
 * Roda depois de validarEndereco.php, que já criou a compra local PENDENTE.
 * O preço do livro do site é a referência: o valor dos produtos no pedido da
 * Nuvemshop precisa bater com compras.subtotal_livro, senão o pedido remoto é
 * apagado e nada é cobrado. O FRETE é calculado pela Nuvemshop no checkout
 * dela: o site só repassa o endereço e não envia valor de frete.
 */
declare(strict_types=1);
require_once __DIR__ . '/modoLancamento.php';
bricoBloquearCheckout();

require_once __DIR__ . '/nuvemshop.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Método não permitido.');
}

function nsEscapar(string $texto): string
{
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function nsInterromper(string $mensagem, int $status = 409): never
{
    http_response_code($status);
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Pagamento | Editora Bricô</title>'
        . '<style>body{background:#faf6ec;color:#171820;font:16px/1.6 Arial,sans-serif;'
        . 'padding:32px 16px}main{max-width:580px;margin:auto;border:1px solid #171820;'
        . 'padding:28px;background:#fffdf8}h1{font-size:26px}a{color:#68002f}'
        . '</style></head><body><main><h1>Não foi possível abrir o pagamento</h1><p>'
        . nsEscapar($mensagem) . '</p><p>Se o valor já saiu da sua conta, não pague de novo: '
        . 'confira o estado do pedido antes.</p>'
        . '<a href="../Frontend/pedidos/meusPedidos.php">Consultar meus pedidos</a>'
        . '</main></body></html>';
    exit;
}

function nsRedirecionar(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

/**
 * Com BRICO_NUVEMSHOP_NOVA_ABA=1 o cliente cai antes na página de retorno do site,
 * que abre o pagamento em nova aba e acompanha a confirmação nesta aba.
 */
function nsDestinoPagamento(string $urlCheckout): string
{
    return bricoNuvemshopAbrirEmNovaAba()
        ? '../Frontend/pedidoConfirmado/retornoNuvemshop.php?abrir=1'
        : $urlCheckout;
}

/** Cada require cria uma conexão nova em $mysqli (ver Backend/conexao.php). */
function nsNovaConexao(): mysqli
{
    $mysqli = null;
    require __DIR__ . '/conexao.php';
    if (!($mysqli instanceof mysqli)) {
        throw new RuntimeException('conexao.php não inicializou uma conexão MySQL.');
    }
    return $mysqli;
}

/** Libera a reserva da tentativa para uma nova tentativa imediata. */
function nsLiberarTentativa(int $idCompra): void
{
    try {
        $db = nsNovaConexao();
        $stmt = $db->prepare('UPDATE compras SET nuvemshop_tentativa_em = NULL
            WHERE id = ? AND id_draft_nuvemshop IS NULL LIMIT 1');
        $stmt->bind_param('i', $idCompra);
        $stmt->execute();
        $stmt->close();
        $db->close();
    } catch (Throwable $erro) {
        error_log('Nuvemshop: falha ao liberar tentativa da compra ' . $idCompra . ': ' . $erro->getMessage());
    }
}

/** Mensagem curta da API, sem dados pessoais, para o log. */
function nsDescricaoErro(mixed $dados): string
{
    if (!is_array($dados)) {
        return '';
    }
    $texto = (string) ($dados['description'] ?? $dados['message'] ?? '');
    return substr(str_replace(["\r", "\n"], ' ', $texto), 0, 300);
}

$idUsuario = filter_var($_SESSION['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!is_int($idUsuario)) {
    header('Location: ../Frontend/login/login.php', true, 303);
    exit;
}
$idCompra = filter_var($_SESSION['brico_compra_pagamento_id'] ?? null, FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]);
if (!is_int($idCompra)) {
    nsInterromper('Nenhuma compra selecionada para pagamento nesta sessão.', 403);
}

if (bricoGatewayPagamento() !== 'nuvemshop') {
    nsInterromper('O pagamento pela Nuvemshop não está ativo.', 503);
}
try {
    bricoNuvemshopConfig();
} catch (Throwable $erro) {
    error_log('Nuvemshop: ' . $erro->getMessage());
    nsInterromper('O pagamento está temporariamente indisponível.', 503);
}

// 1) Lê a compra, o livro vinculado e o endereço gravado no pedido.
try {
    $mysqli = nsNovaConexao();
    $stmt = $mysqli->prepare('SELECT c.id, c.total, c.subtotal_livro, c.frete_valor,
            c.status_pagamento, c.id_draft_nuvemshop, c.checkout_url_nuvemshop,
            c.referencia_nuvemshop,
            l.titulo, l.nuvemshop_product_id, l.nuvemshop_variant_id,
            u.email,
            e.nome, e.telefone, e.cep, e.rua, e.numero, e.complemento,
            e.bairro, e.cidade, e.estado
        FROM compras AS c
        INNER JOIN livro AS l ON l.id = c.id_livro
        INNER JOIN usuarios AS u ON u.id = c.id_user
        LEFT JOIN enderecos_pedidos AS e ON e.id_compra = c.id
        WHERE c.id = ? AND c.id_user = ? LIMIT 1');
    $stmt->bind_param('ii', $idCompra, $idUsuario);
    $stmt->execute();
    $compra = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (Throwable $erro) {
    error_log('Nuvemshop: leitura da compra ' . $idCompra . ' falhou (migração instalada?): ' . $erro->getMessage());
    nsInterromper('O pagamento está temporariamente indisponível. Avise o administrador.', 503);
}
if (!$compra) {
    nsInterromper('Compra não encontrada.', 404);
}

$statusLocal = strtoupper(trim((string) $compra['status_pagamento']));
if ($statusLocal === 'APROVADO') {
    $mysqli->close();
    header('Location: ../Frontend/pedidoConfirmado/pedido-confirmado.php?id=' . $idCompra, true, 303);
    exit;
}
if ($statusLocal !== 'PENDENTE') {
    nsInterromper('Esta compra não está aguardando pagamento.');
}

// 2) Reabertura (refresh, voltar do navegador): reaproveita o pedido já criado.
if (!empty($compra['id_draft_nuvemshop'])) {
    $urlExistente = bricoNuvemshopUrlCheckout($compra['checkout_url_nuvemshop'] ?? null);
    $mysqli->close();
    if ($urlExistente === null) {
        nsInterromper('Já existe um pedido na Nuvemshop para esta compra, mas o link de pagamento não está disponível. Procure o atendimento.');
    }
    nsRedirecionar(nsDestinoPagamento($urlExistente));
}

// 3) Validações locais antes de qualquer chamada externa.
$idProduto = trim((string) ($compra['nuvemshop_product_id'] ?? ''));
$idVariante = trim((string) ($compra['nuvemshop_variant_id'] ?? ''));
if (!ctype_digit($idProduto) || !ctype_digit($idVariante) || $idProduto === '0' || $idVariante === '0') {
    $mysqli->close();
    nsInterromper('Este livro ainda não está disponível para pagamento pela Nuvemshop.', 409);
}

$totalCentavos = (int) round((float) $compra['total'] * 100);
$subtotalCentavos = (int) round((float) $compra['subtotal_livro'] * 100);
$freteCentavos = (int) round((float) $compra['frete_valor'] * 100);
if ($totalCentavos <= 0 || $subtotalCentavos <= 0 || $freteCentavos < 0
    || $subtotalCentavos + $freteCentavos !== $totalCentavos) {
    $mysqli->close();
    error_log('Nuvemshop: valores inconsistentes na compra ' . $idCompra);
    nsInterromper('Os valores desta compra estão inconsistentes. Refaça o pedido.', 422);
}

// 4) Reserva atômica da tentativa: só uma requisição cria o pedido remoto.
$referencia = trim((string) ($compra['referencia_nuvemshop'] ?? ''));
if (!preg_match('/^[a-f0-9]{32}$/D', $referencia)) {
    $referencia = bricoNuvemshopNovaReferencia();
}
$stmt = $mysqli->prepare("UPDATE compras
    SET nuvemshop_tentativa_em = UTC_TIMESTAMP(), referencia_nuvemshop = ?
    WHERE id = ? AND id_user = ? AND status_pagamento = 'PENDENTE'
      AND id_draft_nuvemshop IS NULL
      AND (nuvemshop_tentativa_em IS NULL
           OR nuvemshop_tentativa_em < UTC_TIMESTAMP() - INTERVAL 2 MINUTE)");
$stmt->bind_param('sii', $referencia, $idCompra, $idUsuario);
$stmt->execute();
$reservou = $stmt->affected_rows === 1;
$stmt->close();
// Não manter conexão aberta durante as chamadas HTTP.
$mysqli->close();
$mysqli = null;
if (!$reservou) {
    nsInterromper('Já estamos preparando o seu pagamento. Aguarde alguns segundos e atualize a página.');
}

// 5) Preço atual do livro na Nuvemshop. O site manda: a diferença vira desconto.
$retornoVariante = bricoNuvemshopChamar('GET', 'products/' . $idProduto . '/variants/' . $idVariante);
$dadosVariante = $retornoVariante['dados'];
if ($retornoVariante['status'] !== 200 || !is_array($dadosVariante)) {
    error_log('Nuvemshop: variante ' . $idVariante . ' do produto ' . $idProduto
        . ' HTTP=' . $retornoVariante['status'] . ' curl=' . $retornoVariante['erro']
        . ' ' . nsDescricaoErro($dadosVariante));
    nsLiberarTentativa($idCompra);
    nsInterromper('Não foi possível consultar o livro na Nuvemshop. Tente novamente em instantes.', 502);
}
$centavosPromocional = bricoNuvemshopCentavos($dadosVariante['promotional_price'] ?? null);
$centavosNormal = bricoNuvemshopCentavos($dadosVariante['price'] ?? null);
$precoNuvemCentavos = ($centavosPromocional !== null && $centavosPromocional > 0)
    ? $centavosPromocional
    : $centavosNormal;
if ($precoNuvemCentavos === null || $precoNuvemCentavos <= 0) {
    error_log('Nuvemshop: preço ilegível na variante ' . $idVariante);
    nsLiberarTentativa($idCompra);
    nsInterromper('Não foi possível ler o preço do livro na Nuvemshop.', 502);
}
if ($precoNuvemCentavos < $subtotalCentavos) {
    // Cobrar menos que o preço do site seria prejuízo: exigir correção do cadastro.
    error_log('Nuvemshop: preço da variante ' . $idVariante . ' (' . $precoNuvemCentavos
        . ' centavos) menor que o do site (' . $subtotalCentavos . ') na compra ' . $idCompra);
    nsLiberarTentativa($idCompra);
    nsInterromper('O preço deste livro na Nuvemshop está diferente do site. Avise o administrador.', 422);
}
$descontoCentavos = $precoNuvemCentavos - $subtotalCentavos;

// 6) Monta e cria o pedido (draft order) não pago.
$nomeCompleto = trim((string) preg_replace('/\s+/u', ' ', (string) ($compra['nome'] ?? '')));
if ($nomeCompleto === '') {
    $nomeCompleto = (string) strtok((string) $compra['email'], '@');
}
$partesNome = explode(' ', $nomeCompleto, 2);
$primeiroNome = $partesNome[0] !== '' ? $partesNome[0] : 'Cliente';
$sobrenome = $partesNome[1] ?? '-';

$pedido = [
    'contact_name' => $primeiroNome,
    'contact_lastname' => $sobrenome,
    'contact_email' => (string) $compra['email'],
    'payment_status' => 'unpaid',
    'sale_channel' => 'Site Editora Brico',
    'note' => bricoNuvemshopMontarNota($idCompra, $referencia),
    'products' => [[
        'variant_id' => (int) $idVariante,
        'quantity' => 1,
    ]],
    'shipping' => [
        'shipping_address' => [
            'address' => (string) ($compra['rua'] ?? ''),
            'number' => (string) ($compra['numero'] ?? ''),
            'floor' => (string) ($compra['complemento'] ?? ''),
            'locality' => (string) ($compra['bairro'] ?? ''),
            'city' => (string) ($compra['cidade'] ?? ''),
            'province' => bricoNuvemshopNomeEstado((string) ($compra['estado'] ?? '')),
            'zipcode' => preg_replace('/\D/', '', (string) ($compra['cep'] ?? '')),
        ],
    ],
];
$telefone = preg_replace('/\D/', '', (string) ($compra['telefone'] ?? ''));
if (is_string($telefone) && in_array(strlen($telefone), [10, 11], true)) {
    $pedido['contact_phone'] = '+55' . $telefone;
}
$cpf = preg_replace('/\D/', '', (string) ($_SESSION['cpf_pagamento'] ?? ''));
if (is_string($cpf) && strlen($cpf) === 11) {
    $pedido['cpf_cnpj'] = $cpf;
}
if ($descontoCentavos > 0) {
    $pedido['discount'] = bricoNuvemshopDinheiro($descontoCentavos);
    $pedido['discount_type'] = 'absolute';
}

$criacao = bricoNuvemshopChamar('POST', 'draft_orders', $pedido);
$draft = $criacao['dados'];
if ($criacao['status'] < 200 || $criacao['status'] >= 300 || !is_array($draft)) {
    error_log('Nuvemshop: falha ao criar draft order da compra ' . $idCompra
        . ' HTTP=' . $criacao['status'] . ' curl=' . $criacao['erro'] . ' ' . nsDescricaoErro($draft));
    nsLiberarTentativa($idCompra);
    nsInterromper('A Nuvemshop não aceitou o pedido (HTTP ' . $criacao['status'] . '). Tente novamente em instantes.', 502);
}

$idDraft = filter_var($draft['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$totalDraftCentavos = bricoNuvemshopCentavos($draft['total'] ?? null);
$freteDraftCentavos = bricoNuvemshopCentavos($draft['shipping_cost_customer'] ?? '0.00') ?? 0;
// Valor dos produtos no pedido remoto = total menos o frete que a Nuvemshop somou.
$produtosDraftCentavos = $totalDraftCentavos === null ? null : $totalDraftCentavos - $freteDraftCentavos;
$urlCheckout = bricoNuvemshopUrlCheckout($draft['checkout_url'] ?? ($draft['abandoned_checkout_url'] ?? null));

// 7) O valor dos produtos no pedido remoto precisa ser exatamente o do site.
if (!is_int($idDraft) || $produtosDraftCentavos !== $subtotalCentavos || $urlCheckout === null) {
    error_log('Nuvemshop: pedido remoto rejeitado na compra ' . $idCompra
        . ' draft=' . (is_int($idDraft) ? $idDraft : 'sem_id')
        . ' produtos_local=' . $subtotalCentavos
        . ' produtos_remoto=' . ($produtosDraftCentavos === null ? 'ilegivel' : $produtosDraftCentavos)
        . ' frete_remoto=' . $freteDraftCentavos
        . ' url=' . ($urlCheckout === null ? 'ausente' : 'ok'));
    if (is_int($idDraft)) {
        $remocao = bricoNuvemshopChamar('DELETE', 'draft_orders/' . $idDraft);
        if ($remocao['status'] < 200 || $remocao['status'] >= 300) {
            error_log('Nuvemshop: remova manualmente o draft order ' . $idDraft . ' (HTTP ' . $remocao['status'] . ').');
        }
    }
    nsLiberarTentativa($idCompra);
    nsInterromper('O valor calculado pela Nuvemshop não confere com o do pedido. Nada foi cobrado; avise o administrador.', 422);
}

// 8) Vincula o pedido remoto à compra local antes de redirecionar.
try {
    $mysqli = nsNovaConexao();
    $stmt = $mysqli->prepare('UPDATE compras
        SET id_draft_nuvemshop = ?, checkout_url_nuvemshop = ?, nuvemshop_tentativa_em = NULL
        WHERE id = ? AND id_user = ? AND id_draft_nuvemshop IS NULL LIMIT 1');
    $stmt->bind_param('isii', $idDraft, $urlCheckout, $idCompra, $idUsuario);
    $stmt->execute();
    $vinculou = $stmt->affected_rows === 1;
    $stmt->close();
    $mysqli->close();
    $mysqli = null;
} catch (Throwable $erro) {
    error_log('Nuvemshop: draft ' . $idDraft . ' criado, mas não vinculado à compra '
        . $idCompra . ': ' . $erro->getMessage());
    nsInterromper('O pedido foi criado, mas não conseguimos vinculá-lo à sua compra. Procure o atendimento antes de pagar.', 503);
}
if (!$vinculou) {
    error_log('Nuvemshop: draft ' . $idDraft . ' não vinculado (compra ' . $idCompra . ' mudou durante a criação).');
    nsInterromper('Esta compra mudou enquanto o pagamento era preparado. Consulte o pedido antes de continuar.');
}

unset($_SESSION['cpf_pagamento']);
session_write_close();
nsRedirecionar(nsDestinoPagamento($urlCheckout));
