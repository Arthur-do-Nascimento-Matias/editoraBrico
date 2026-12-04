<?php
/**
 * Retorno do checkout da Nuvemshop. A Nuvemshop leva o cliente para cá (script
 * da página de finalização). O pagamento é confirmado pelo webhook; esta
 * página só acompanha o status e encaminha ao agradecimento quando aprovado.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../Backend/modoLancamento.php';
bricoBloquearCheckout();

require_once __DIR__ . '/../../Backend/nuvemshop.php';

session_start();
header('Cache-Control: no-store, private');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/html; charset=UTF-8');

function retornoEscapar(string $texto): string
{
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$idUsuario = filter_var($_SESSION['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!is_int($idUsuario)) {
    // Sessão perdida: após o login o cliente acompanha o pedido em "Meus pedidos".
    header('Location: ../login/login.php', true, 303);
    exit;
}
$idCompra = filter_var($_SESSION['brico_compra_pagamento_id'] ?? null, FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]);
session_write_close();

require_once __DIR__ . '/../../Backend/conexao.php';

try {
    if (!is_int($idCompra)) {
        // Sem o ID na sessão, usa a compra mais recente deste cliente na Nuvemshop.
        $stmt = $mysqli->prepare('SELECT id FROM compras
            WHERE id_user = ? AND id_draft_nuvemshop IS NOT NULL
            ORDER BY id DESC LIMIT 1');
        $stmt->bind_param('i', $idUsuario);
        $stmt->execute();
        $recente = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $idCompra = $recente ? (int) $recente['id'] : null;
    }
    $compra = null;
    if (is_int($idCompra)) {
        // O dono da compra vem da sessão; nada vem da URL.
        $stmt = $mysqli->prepare('SELECT id, status_pagamento, checkout_url_nuvemshop
            FROM compras WHERE id = ? AND id_user = ? LIMIT 1');
        $stmt->bind_param('ii', $idCompra, $idUsuario);
        $stmt->execute();
        $compra = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    $mysqli->close();
} catch (Throwable $erro) {
    error_log('Retorno Nuvemshop: falha ao ler a compra: ' . $erro->getMessage());
    $compra = null;
}

if (!$compra) {
    header('Location: ../pedidos/meusPedidos.php', true, 303);
    exit;
}

$idCompra = (int) $compra['id'];
$statusLocal = strtoupper(trim((string) $compra['status_pagamento']));
if ($statusLocal === 'APROVADO') {
    header('Location: pedido-confirmado.php?id=' . $idCompra, true, 303);
    exit;
}

$finalNegativo = in_array($statusLocal, ['REJEITADO', 'CANCELADO', 'ESTORNADO'], true);
$urlPagamento = bricoNuvemshopUrlCheckout($compra['checkout_url_nuvemshop'] ?? null);
$abrirPagamento = ($_GET['abrir'] ?? '') === '1' && $urlPagamento !== null;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Confirmando pagamento | Editora Bricô</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 36px 16px 60px; color: #171820; background: #faf6ec; font-family: Arial, Helvetica, sans-serif; }
        main { width: min(100%, 620px); margin: 0 auto; padding: 32px; border: 1px solid #e7ddd1; border-radius: 15px; background: #fff; box-shadow: 0 12px 36px #17182012; }
        .marca { display: block; margin-bottom: 24px; font-size: .85rem; font-weight: 800; letter-spacing: .12em; color: #68002f; }
        h1 { margin: 0 0 10px; font-size: clamp(1.5rem, 4vw, 1.9rem); }
        p { line-height: 1.5; }
        .muted { color: #625e5e; }
        .status { margin: 18px 0; padding: 16px 18px; border: 1px solid #e4d5a8; border-radius: 10px; background: #fff8df; color: #5f4400; }
        .status.erro { background: #fff0f0; color: #852525; border-color: #f2caca; }
        .status.ok { background: #edf9ef; color: #17572b; border-color: #bce5c4; }
        .status strong { display: block; margin-bottom: 4px; }
        .status p { margin: 0; font-size: .95rem; }
        a.botao { display: inline-block; margin: 6px 10px 0 0; padding: 12px 20px; border-radius: 8px; background: #68002f; color: #fff; font-weight: 700; text-decoration: none; }
        a.botao.sec { background: transparent; color: #68002f; border: 1px solid #68002f; }
        .hidden { display: none !important; }
    </style>
</head>
<body>
<main>
    <span class="marca">EDITORA BRICO</span>
    <?php if ($finalNegativo): ?>
        <h1>Pagamento não concluído</h1>
        <div class="status erro" role="status">
            <strong>Status atual: <?= retornoEscapar($statusLocal) ?></strong>
            <p>O pagamento da compra #<?= $idCompra ?> não foi confirmado. Se precisar de ajuda, fale com a editora.</p>
        </div>
        <a class="botao" href="../pedidos/meusPedidos.php">Meus pedidos</a>
    <?php else: ?>
        <?php if ($abrirPagamento): ?>
            <h1>Finalize o pagamento</h1>
            <p class="muted">Compra #<?= $idCompra ?>. O pagamento abre em uma nova aba, na Nuvemshop. <strong>Mantenha esta página aberta:</strong> assim que o pagamento for confirmado, você será levado ao seu pedido.</p>
            <p><a class="botao" href="<?= retornoEscapar($urlPagamento) ?>" target="_blank" rel="noopener">Abrir pagamento</a></p>
        <?php else: ?>
        <h1>Confirmando o seu pagamento</h1>
        <p class="muted">Compra #<?= $idCompra ?>. Assim que a Nuvemshop confirmar, você será levado à página do seu pedido.</p>
        <?php endif; ?>
        <div id="estado" class="status" role="status" aria-live="polite" aria-atomic="true">
            <strong id="tituloEstado">Aguardando a confirmação</strong>
            <p id="mensagemEstado">Isso costuma levar poucos segundos. Você não precisa atualizar a página.</p>
        </div>
        <div id="acoes">
            <a class="botao sec" href="../pedidos/meusPedidos.php">Meus pedidos</a>
            <?php if ($urlPagamento !== null && !$abrirPagamento): ?>
                <a class="botao sec" href="<?= retornoEscapar($urlPagamento) ?>" rel="noopener">Ainda não paguei: voltar ao pagamento</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</main>
<?php if (!$finalNegativo): ?>
<script>
    const idCompra = <?= json_encode($idCompra) ?>;
    const urlConsulta = new URL('../../Backend/consultarPagamento.php', window.location.href);
    urlConsulta.searchParams.set('id', String(idCompra));
    const urlConfirmacao = new URL('pedido-confirmado.php', window.location.href);
    urlConfirmacao.searchParams.set('id', String(idCompra));

    const estado = document.getElementById('estado');
    const titulo = document.getElementById('tituloEstado');
    const mensagem = document.getElementById('mensagemEstado');
    const INTERVALO_MS = 3000;
    const LIMITE_TENTATIVAS = 100; // ~5 minutos
    let tentativas = 0;

    function mostrar(classe, tituloTexto, mensagemTexto) {
        estado.className = 'status' + (classe ? ' ' + classe : '');
        titulo.textContent = tituloTexto;
        mensagem.textContent = mensagemTexto;
    }

    async function consultar() {
        tentativas++;
        try {
            const resposta = await fetch(urlConsulta, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });
            if (resposta.status === 401) {
                mostrar('erro', 'Sessão encerrada', 'Entre na sua conta para acompanhar o pedido em "Meus pedidos".');
                return;
            }
            if (resposta.ok) {
                const dados = await resposta.json();
                const status = String(dados.status_pagamento || '').toUpperCase();
                if (status === 'APROVADO') {
                    mostrar('ok', 'Pagamento confirmado!', 'Abrindo o seu pedido…');
                    window.location.replace(urlConfirmacao.href);
                    return;
                }
                if (['REJEITADO', 'CANCELADO', 'ESTORNADO'].includes(status)) {
                    mostrar('erro', 'Pagamento não concluído', 'Status atual: ' + status + '.');
                    return;
                }
            }
        } catch (erro) {
            // Falha de rede momentânea: tenta de novo no próximo ciclo.
        }
        if (tentativas >= LIMITE_TENTATIVAS) {
            mostrar('', 'Ainda estamos confirmando',
                'A confirmação está demorando mais que o normal. Você receberá um e-mail quando for aprovada e pode acompanhar em "Meus pedidos".');
            return;
        }
        setTimeout(consultar, INTERVALO_MS);
    }
    consultar();
</script>
<?php endif; ?>
</body>
</html>
