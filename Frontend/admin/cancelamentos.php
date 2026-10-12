<?php
session_start();
if (empty($_SESSION['id'])) { header('Location: ../login/login.php'); exit; }
header('Cache-Control: private, no-store');
require_once __DIR__ . '/../../Backend/conexao.php';
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function dinheiro($v): string { return 'R$ '.number_format((float)$v, 2, ',', '.'); }
$idAdmin = (int)$_SESSION['id'];
$stmt = $mysqli->prepare('SELECT adm FROM usuarios WHERE id=? LIMIT 1');
$stmt->bind_param('i', $idAdmin); $stmt->execute();
$admin = $stmt->get_result()->fetch_assoc(); $stmt->close();
if (!$admin || (int)$admin['adm'] !== 1) { http_response_code(403); exit('Acesso negado.'); }
if (empty($_SESSION['csrf_compras_admin'])) $_SESSION['csrf_compras_admin'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf_compras_admin'];
$flash = $_SESSION['flash_admin_cancelamento'] ?? null;
unset($_SESSION['flash_admin_cancelamento']);
$filtro = (string)($_GET['filtro'] ?? 'abertos');
if (!in_array($filtro, ['abertos','todos'], true)) $filtro = 'abertos';
$pedidos = []; $erro = false;
try {
    $condicao = $filtro === 'abertos' ? "WHERE sc.status IN ('SOLICITADO','PROCESSANDO')" : '';
    $sql = "SELECT sc.*, c.data_compra, c.total, c.status AS entrega, c.status_pagamento,
                   u.email AS comprador_email, COALESCE(l.titulo,'Livro indisponível') AS titulo
            FROM solicitacoes_cancelamento sc
            INNER JOIN compras c ON c.id=sc.id_compra
            INNER JOIN usuarios u ON u.id=sc.id_usuario
            LEFT JOIN livro l ON l.id=c.id_livro
            {$condicao}
            ORDER BY CASE WHEN sc.status='SOLICITADO' THEN 0
                          WHEN sc.status='PROCESSANDO' THEN 1 ELSE 2 END,
                     sc.solicitado_em ASC LIMIT 100";
    $res = $mysqli->query($sql);
    while ($row = $res->fetch_assoc()) $pedidos[] = $row;
    $res->free();
} catch (Throwable $ex) { $erro = true; error_log('Listagem cancelamentos: '.$ex->getMessage()); }
?>
<!doctype html>
<html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Cancelamentos — Editora Brico</title>
<link rel="stylesheet" href="compras.css"><link rel="stylesheet" href="cancelamentos.css">

    <link
        rel="icon"
        type="image/png"
        href="../../faviconPreto.png"
        media="(prefers-color-scheme: light)"
    >

    <link
        rel="icon"
        type="image/png"
        href="../../faviconBranco.png"
        media="(prefers-color-scheme: dark)"
    >

</head><body>
<main class="pagina">
    <p class="voltar"><a href="compras.php">← Voltar para gerenciar compras</a></p>
    <section class="intro"><span class="rotulo">ADMINISTRAÇÃO / REEMBOLSOS</span>
        <h1>Solicitações de <em>cancelamento.</em></h1>
        <p>A aprovação solicita o reembolso integral ao Mercado Pago. Confira o pedido antes de aprovar. O status financeiro só muda quando o reembolso for confirmado.</p>
    </section>
    <?php if ($flash): ?><div class="mensagem mensagem-<?= e($flash['tipo']) ?>" role="status"><?= e($flash['mensagem']) ?></div><?php endif; ?>
    <nav class="filtros"><a class="<?= $filtro==='abertos'?'ativo':'' ?>" href="?filtro=abertos">Aguardando decisão / confirmação</a>
        <a class="<?= $filtro==='todos'?'ativo':'' ?>" href="?filtro=todos">Histórico completo</a></nav>
    <?php if ($erro): ?><div class="vazio">Erro ao consultar solicitações. Verifique a migração SQL.</div>
    <?php elseif (!$pedidos): ?><div class="vazio">Nenhuma solicitação nesse filtro.</div>
    <?php else: ?><div class="pedidos">
    <?php foreach ($pedidos as $p): ?>
        <article class="pedido" id="pedido-<?= (int)$p['id_compra'] ?>">
            <div class="pedido-cabecalho">
                <strong>Pedido #<?= (int)$p['id_compra'] ?> — <?= e($p['titulo']) ?></strong>
                <span class="etiqueta transporte"><?= e(str_replace('_',' ',$p['status'])) ?></span>
            </div>
            <div class="pedido-conteudo">
                <div class="detalhes">
                    <p><strong>Comprador:</strong> <?= e($p['comprador_email']) ?></p>
                    <p><strong>Total:</strong> <?= e(dinheiro($p['total'])) ?></p>
                    <p><strong>Pagamento:</strong> <?= e($p['status_pagamento']) ?> &nbsp; <strong>Entrega:</strong> <?= e($p['entrega']) ?></p>
                    <p><strong>Solicitado em:</strong> <?= e($p['solicitado_em']) ?></p>
                    <p><strong>Motivo:</strong></p><blockquote class="motivo"><?= nl2br(e($p['motivo'])) ?></blockquote>
                    <?php if ($p['admin_observacao']): ?><p><strong>Justificativa da recusa:</strong> <?= e($p['admin_observacao']) ?></p><?php endif; ?>
                    <?php if ($p['ultimo_erro']): ?><div class="aviso" role="alert"><?= e($p['ultimo_erro']) ?></div><?php endif; ?>
                </div>
                <div class="operacoes">
                    <?php if ($p['status'] === 'SOLICITADO'): ?>
                        <form method="post" action="processarCancelamento.php" onsubmit="return confirm('Aprovar o cancelamento e solicitar o REEMBOLSO INTEGRAL desta compra?');" class="form-status">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="id_compra" value="<?= (int)$p['id_compra'] ?>">
                            <button type="submit" class="botao" name="acao" value="aprovar">Aprovar e reembolsar</button>
                        </form>
                        <form method="post" action="processarCancelamento.php" class="form-status">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="id_compra" value="<?= (int)$p['id_compra'] ?>">
                            <label for="observacao-<?= (int)$p['id_compra'] ?>">Justificativa para recusar</label>
                            <textarea id="observacao-<?= (int)$p['id_compra'] ?>" name="observacao" minlength="10" maxlength="500" required rows="3"></textarea>
                            <button type="submit" class="botao secundario" name="acao" value="recusar">Recusar solicitação</button>
                        </form>
                    <?php elseif ($p['status'] === 'PROCESSANDO'): ?>
                        <p class="aviso">Não há confirmação definitiva de reembolso. O pedido permanece bloqueado para envio.</p>
                        <form method="post" action="processarCancelamento.php" class="form-status" onsubmit="return confirm('Consultar e retomar usando a mesma chave de idempotência?');">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="id_compra" value="<?= (int)$p['id_compra'] ?>">
                            <button type="submit" class="botao" name="acao" value="verificar">Verificar / reconciliar Mercado Pago</button>
                        </form>
                    <?php else: ?><p class="aviso fim">Solicitação encerrada. <?= $p['status']==='REEMBOLSADO'?'Reembolso confirmado.':'Recusada pelo administrador.' ?></p><?php endif; ?>
                </div>
            </div>
        </article>
    <?php endforeach; ?></div><?php endif; ?>
</main></body></html>
