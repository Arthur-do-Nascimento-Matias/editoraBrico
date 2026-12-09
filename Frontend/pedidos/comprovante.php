<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}

$idCompra = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!is_int($idCompra) || $idCompra <= 0) {
    http_response_code(400);
    exit('Pedido inválido.');
}

require_once __DIR__ . '/../../Backend/conexao.php';

function h($valor): string
{
    return htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function reais($valor): string
{
    return 'R$ ' . number_format((float) $valor, 2, ',', '.');
}

// Confere a identidade do comprador: nunca libera um comprovante só pelo ID da URL.
$stmt = $mysqli->prepare(
    'SELECT c.id, c.data_compra, c.total, c.status_pagamento,
            c.id_pagamento_mp, u.email AS comprador_email,
            l.titulo AS livro_titulo, l.autor AS livro_autor
     FROM compras c
     INNER JOIN usuarios u ON u.id = c.id_user
     LEFT JOIN livro l ON l.id = c.id_livro
     WHERE c.id = ? AND c.id_user = ?
     LIMIT 1'
);
if (!$stmt) {
    error_log('Erro ao preparar comprovante: ' . $mysqli->error);
    http_response_code(500);
    exit('Não foi possível consultar o pedido.');
}

$idUsuario = (int) $_SESSION['id'];
$stmt->bind_param('ii', $idCompra, $idUsuario);
if (!$stmt->execute()) {
    error_log('Erro ao consultar comprovante: ' . $stmt->error);
    $stmt->close();
    http_response_code(500);
    exit('Não foi possível consultar o pedido.');
}
$pedido = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pedido) {
    http_response_code(404);
    exit('Pedido não encontrado.');
}

// O comprovante só é emitido depois da confirmação do webhook.
if (strtoupper(trim((string) $pedido['status_pagamento'])) !== 'APROVADO') {
    http_response_code(403);
    exit('O comprovante só pode ser emitido para pagamentos aprovados.');
}

try {
    $dataCompra = (new DateTimeImmutable((string) $pedido['data_compra']))->format('d/m/Y');
} catch (Throwable $e) {
    $dataCompra = 'Não informada';
}

// Data de emissão deste documento (não representa a hora do pagamento).
$dataEmissao = (new DateTimeImmutable('now'))->format('d/m/Y \à\s H:i');
$referencia = trim((string) ($pedido['id_pagamento_mp'] ?? ''));

// Compras pagas pela Nuvemshop (coluna criada pela migração da integração).
// Consulta separada e tolerante: sem a migração, o comprovante do Pix segue igual.
$pedidoNuvemshop = '';
try {
    $stmtGateway = $mysqli->prepare(
        'SELECT id_pedido_nuvemshop FROM compras WHERE id = ? AND id_user = ? LIMIT 1'
    );
    $stmtGateway->bind_param('ii', $idCompra, $idUsuario);
    $stmtGateway->execute();
    $linhaGateway = $stmtGateway->get_result()->fetch_assoc();
    $stmtGateway->close();
    $pedidoNuvemshop = trim((string) ($linhaGateway['id_pedido_nuvemshop'] ?? ''));
} catch (Throwable $ignorado) {
    $pedidoNuvemshop = '';
}

// Define o destino do botão "Voltar".
// Prioridade 1: parâmetro explícito inserido no link da página de origem.
// Prioridade 2: Referer do próprio site, quando o navegador o disponibiliza.
// Sem origem reconhecida, retorna com segurança para "Meus pedidos".
$origemParam = $_GET['origem'] ?? null;
$origem = is_string($origemParam) ? strtolower(trim($origemParam)) : '';

if (!in_array($origem, ['confirmacao', 'pedidos'], true)) {
    $origem = 'pedidos';
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $refererHost = parse_url($referer, PHP_URL_HOST);
    $refererPath = parse_url($referer, PHP_URL_PATH);

    $hostAtual = parse_url('http://' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
    $mesmoSite = is_string($refererHost) && is_string($hostAtual)
        && $hostAtual !== '' && strcasecmp($refererHost, $hostAtual) === 0;

    if ($mesmoSite && is_string($refererPath)
        && preg_match('~(?:^|/)Frontend/pedidoConfirmado/pedido-confirmado\.php$~i', $refererPath)) {
        $origem = 'confirmacao';
    }
}

if ($origem === 'confirmacao') {
    $urlVoltar = '../pedidoConfirmado/pedido-confirmado.php?id=' . $idCompra;
    $textoVoltar = '← Voltar para Pedido Confirmado';
} else {
    $urlVoltar = 'meusPedidos.php';
    $textoVoltar = '← Voltar para Meus Pedidos';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Comprovante do pedido #<?= $idCompra ?> — Editora Brico</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { background: #faf6ec; color: #171820; font-family: 'Archivo', Arial, sans-serif; margin: 0; padding: 36px 18px; }
        .documento { max-width: 740px; margin: 0 auto; background: #fffdf8; border: 1px solid #e9ded0; border-top: 6px solid #68002f; box-shadow: 0 20px 50px #17182010; padding: clamp(24px, 5vw, 50px); }
        .cabecalho { display: flex; justify-content: space-between; align-items: start; gap: 16px; border-bottom: 1px solid #e9ded0; padding-bottom: 26px; }
        .marca { font-size: 32px; font-weight: 900; letter-spacing: -.07em; }
        .marca small { font-size: 12px; font-family: 'Space Mono', monospace; font-weight: 400; letter-spacing: .06em; margin-left: 8px; }
        .etiqueta { font: 11px 'Space Mono', monospace; letter-spacing: .08em; text-transform: uppercase; color: #68002f; }
        h1 { font-size: clamp(27px, 5vw, 39px); line-height: 1.1; letter-spacing: -.04em; margin: 32px 0 8px; }
        .subtitulo { color: #67616a; line-height: 1.5; margin: 0 0 28px; }
        .estado { display: inline-flex; align-items: center; background: #e9f3e6; border: 1px solid #bcd3b6; color: #315b35; padding: 11px 15px; font-weight: 800; border-radius: 7px; }
        .grade { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin: 32px 0; }
        .campo { border-top: 1px solid #e9ded0; padding-top: 15px; min-width: 0; }
        .campo span { display: block; color: #766e6c; font: 11px 'Space Mono', monospace; text-transform: uppercase; margin-bottom: 8px; }
        .campo strong { overflow-wrap: anywhere; font-size: 15px; }
        .titulo-livro { font-size: 21px; letter-spacing: -.02em; margin: 7px 0; }
        .bloco-livro { border: 1px solid #e9ded0; padding: 22px; margin: 0 0 20px; }
        .total { background: #171820; color: #fffdf8; display: flex; align-items: center; justify-content: space-between; gap: 15px; padding: 20px 24px; }
        .total span { font-size: 14px; }
        .total strong { font-size: 28px; }
        .rodape { color: #6d6665; line-height: 1.55; font-size: 12px; margin-top: 29px; }
        .acoes { max-width: 740px; margin: 22px auto 0; display: flex; gap: 12px; justify-content: space-between; align-items: center; flex-wrap: wrap; }
        .acoes a { color: #68002f; font-weight: 700; }
        .acoes button { border: 0; cursor: pointer; background: #68002f; color: white; padding: 13px 20px; border-radius: 7px; font-weight: 800; font-family: inherit; }
        @media (max-width: 520px) { .grade { grid-template-columns: 1fr; gap: 12px; } .cabecalho { flex-direction: column; } .total strong { font-size: 22px; } }
        @media print {
            @page { size: A4; margin: 14mm; }
            body { background: white; padding: 0; }
            .documento { max-width: 100%; border: none; border-top: 5px solid #68002f; box-shadow: none; padding: 14px 0 0; }
            .acoes { display: none; }
            .total { print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        }
    </style>
</head>
<body>
    <main class="documento">
        <header class="cabecalho">
            <div class="marca">bricô.<small>editora</small></div>
            <span class="etiqueta">Documento emitido pela loja</span>
        </header>

        <h1>Comprovante de compra</h1>
        <p class="subtitulo">Confirmação de pagamento registrada pela Editora Brico.</p>
        <div class="estado">✓ Pagamento aprovado</div>

        <section class="grade" aria-label="Identificação da compra">
            <div class="campo"><span>Número do pedido</span><strong>#<?= $idCompra ?></strong></div>
            <div class="campo"><span>Data da compra</span><strong><?= h($dataCompra) ?></strong></div>
            <div class="campo"><span>E-mail do comprador</span><strong><?= h($pedido['comprador_email']) ?></strong></div>
            <div class="campo"><span>Emitido em</span><strong><?= h($dataEmissao) ?></strong></div>
            <?php if ($pedidoNuvemshop !== ''): ?>
                <div class="campo"><span>Forma de pagamento</span><strong>Pagamento online — Nuvemshop</strong></div>
                <div class="campo"><span>Pedido Nuvemshop</span><strong><?= h($pedidoNuvemshop) ?></strong></div>
            <?php else: ?>
                <div class="campo"><span>Forma de pagamento</span><strong>Pix — Mercado Pago</strong></div>
                <?php if ($referencia !== ''): ?>
                    <div class="campo"><span>Referência Mercado Pago</span><strong><?= h($referencia) ?></strong></div>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="bloco-livro" aria-label="Livro adquirido">
            <span class="etiqueta">Livro adquirido</span>
            <h2 class="titulo-livro"><?= h($pedido['livro_titulo'] ?: 'Livro indisponível no catálogo') ?></h2>
            <?php if (!empty($pedido['livro_autor'])): ?><p><?= h($pedido['livro_autor']) ?></p><?php endif; ?>
        </section>

        <div class="total"><span>Valor total confirmado (inclui frete, quando aplicável)</span><strong><?= h(reais($pedido['total'])) ?></strong></div>

        <p class="rodape">Este comprovante é uma confirmação de compra emitida pela Editora Brico com base no status de pagamento registrado no sistema. Não é um comprovante bancário oficial do Pix, não substitui a nota fiscal e não informa a hora exata da liquidação. Para obter o comprovante bancário, consulte o aplicativo da instituição que realizou o pagamento.</p>
    </main>
    <div class="acoes">
        <a href="<?= h($urlVoltar) ?>"><?= h($textoVoltar) ?></a>
        <button type="button" onclick="window.print()">Imprimir / Salvar em PDF</button>
    </div>
</body>
</html>
