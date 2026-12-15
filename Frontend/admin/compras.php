<?php
session_start();
// Mascara somente a exibição; o e-mail original permanece na sessão.
function mascararEmail(string $email): string
{
    $partes = explode('@', trim($email), 2);
    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {
        return '***';
    }
    [$nome, $dominio] = $partes;
    $caracteres = preg_split('//u', $nome, -1, PREG_SPLIT_NO_EMPTY);
    if (!$caracteres) return '***';
    // Mostra até quatro letras, preservando ao menos metade do nome oculta.
    $visiveis = min(4, (int) floor(count($caracteres) / 2));
    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;
}
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/../../Backend/conexao.php';
function e($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function statusEntrega($status): string
{
    return [
        'PENDENTE' => 'Aguardando pagamento',
        'CATALOGADO' => 'Catalogado',
        'EM_PREPARACAO' => 'Em preparação',
        'ENVIADO' => 'Saiu para entrega',
        'ENTREGUE' => 'Entregue'
    ][strtoupper(trim((string) $status))] ?? (string) $status;
}
function moeda($valor): string
{
    return 'R$ ' . number_format((float) $valor, 2, ',', '.');
}
function dataBr($valor): string
{
    if (!$valor) return '—';
    try { return (new DateTimeImmutable((string) $valor))->format('d/m/Y H:i'); }
    catch (Throwable $e) { return '—'; }
}
$idAdmin = (int) $_SESSION['id'];
$stmt = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $idAdmin);
$stmt->execute();
$usuario = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$usuario || (int) $usuario['adm'] !== 1) {
    http_response_code(403);
    exit('Acesso negado.');
}
// Processa automaticamente avisos de preparação gerados por atualizações de status.
// Não interfere nos avisos existentes de envio e entrega.
require_once __DIR__ . '/../../Backend/avisosPreparacao.php';
try {
    bricoEnviarAvisosPreparacao($mysqli, 3);
} catch (Throwable $erroAviso) {
    error_log('[BRICO PREPARACAO] Falha no envio automático: ' . $erroAviso->getMessage());
}

if (empty($_SESSION['csrf_compras_admin'])) {
    $_SESSION['csrf_compras_admin'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_compras_admin'];
$flash = $_SESSION['retorno_compras_admin'] ?? null;
unset($_SESSION['retorno_compras_admin']);
$filtro = (string) ($_GET['filtro'] ?? 'todos');
$filtros = [
    'todos' => ['Todos', ''],
    'catalogados' => ['Catalogados', "c.status = 'CATALOGADO'"],
    'preparacao' => ['Em preparação', "c.status = 'EM_PREPARACAO'"],
    'enviados' => ['Enviados', "c.status = 'ENVIADO'"]
];
if (!array_key_exists($filtro, $filtros)) $filtro = 'todos';
// Apenas pedidos pagos e ainda não entregues são gerenciados nesta tela.
// Pedidos pendentes, expirados, rejeitados e entregues continuam no banco.
$somenteAtivos = "UPPER(TRIM(COALESCE(c.status_pagamento, ''))) = 'APROVADO'"
    . " AND UPPER(TRIM(COALESCE(c.status, ''))) <> 'ENTREGUE'";
$condicao = 'WHERE ' . $somenteAtivos;
if ($filtros[$filtro][1] !== '') {
    $condicao .= ' AND (' . $filtros[$filtro][1] . ')';
}
// Compatível com bancos ainda sem a migração da fila.
$temFilaPreparacao = false;
try {
    $testeFila = $mysqli->query("SHOW TABLES LIKE 'emails_preparacao_pedido'");
    $temFilaPreparacao = $testeFila && $testeFila->num_rows > 0;
    if ($testeFila) $testeFila->free();
} catch (Throwable $e) {
    error_log('[BRICO PREPARACAO] Não foi possível consultar a fila: ' . $e->getMessage());
}
$colunaEmailPreparacao = $temFilaPreparacao
    ? 'ap.status AS email_preparacao_status, ap.ultimo_erro AS email_preparacao_erro,'
    : 'NULL AS email_preparacao_status, NULL AS email_preparacao_erro,';
$joinEmailPreparacao = $temFilaPreparacao
    ? 'LEFT JOIN emails_preparacao_pedido ap ON ap.id_compra = c.id'
    : '';

$erro = false;
$pedidos = [];
$porPagina = 20;
$pagina = filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT);
$pagina = ($pagina && $pagina > 0) ? $pagina : 1;
$totalPaginas = 1;
$totalFiltrado = 0;
$resumo = ['total' => 0, 'catalogados' => 0, 'preparacao' => 0, 'enviados' => 0];
try {
    $rs = $mysqli->query(
        "SELECT COUNT(*) AS total,
         COALESCE(SUM(status = 'CATALOGADO'),0) AS catalogados,
         COALESCE(SUM(status = 'EM_PREPARACAO'),0) AS preparacao,
         COALESCE(SUM(status = 'ENVIADO'),0) AS enviados
         FROM compras
         WHERE UPPER(TRIM(COALESCE(status_pagamento, ''))) = 'APROVADO'
           AND UPPER(TRIM(COALESCE(status, ''))) <> 'ENTREGUE'"
    );
    $resumo = $rs->fetch_assoc();
    $rs->free();
    // Paginação SQL para que pedidos antigos também possam ser gerenciados.
    $rsContagem = $mysqli->query("SELECT COUNT(*) AS total FROM compras c {$condicao}");
    $totalFiltrado = (int) $rsContagem->fetch_assoc()['total'];
    $rsContagem->free();
    $totalPaginas = max(1, (int) ceil($totalFiltrado / $porPagina));
    $pagina = min($pagina, $totalPaginas);
    $offset = ($pagina - 1) * $porPagina;
    $sql = "SELECT c.id, c.data_compra, c.total, c.status_pagamento,
                   c.status AS status_entrega, c.codigo_rastreio,
                   nf.nome_arquivo AS nota_fiscal_nome,
                   sc.status AS cancelamento_status,
                   c.enviado_em, c.entregue_em,
                   u.email AS comprador_email,
                   ep.nome AS endereco_nome, ep.telefone AS endereco_telefone,
                   ep.cep AS endereco_cep, ep.rua AS endereco_rua,
                   ep.numero AS endereco_numero, ep.complemento AS endereco_complemento,
                   ep.bairro AS endereco_bairro, ep.cidade AS endereco_cidade,
                   ep.estado AS endereco_estado,
                   COALESCE(l.titulo, 'Livro indisponível no catálogo') AS titulo,
                                      {$colunaEmailPreparacao}
                   ne.status AS email_envio_status, ne.id AS id_email_envio,
                   ne.ultimo_erro AS email_envio_erro,
                   nd.status AS email_entrega_status, nd.id AS id_email_entrega,
                   nd.ultimo_erro AS email_entrega_erro
            FROM compras c
            INNER JOIN usuarios u ON u.id = c.id_user
            LEFT JOIN enderecos_pedidos ep ON ep.id_compra = c.id
            LEFT JOIN livro l ON l.id = c.id_livro
            LEFT JOIN notas_fiscais_compras nf ON nf.id_compra = c.id
            LEFT JOIN solicitacoes_cancelamento sc ON sc.id_compra = c.id
            {$joinEmailPreparacao}
            LEFT JOIN notificacoes_pedidos ne ON ne.id_compra = c.id AND ne.tipo = 'ENVIO'
            LEFT JOIN notificacoes_pedidos nd ON nd.id_compra = c.id AND nd.tipo = 'ENTREGA'
            {$condicao}
            ORDER BY c.id DESC
            LIMIT {$porPagina} OFFSET {$offset}";
    $rs = $mysqli->query($sql);
    while ($pedido = $rs->fetch_assoc()) $pedidos[] = $pedido;
    $rs->free();
} catch (Throwable $e) {
    error_log('Erro de listagem admin compras: ' . $e->getMessage());
    $erro = true;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#faf6ec">
    <title>Gerenciar compras — Editora Brico</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="compras.css">
    <link
        rel="icon"
        type="image/png"
        href="../imgs/faviconPreto.png"
        media="(prefers-color-scheme: light)"
    >
    <link
        rel="icon"
        type="image/png"
        href="../imgs/faviconBranco.png"
        media="(prefers-color-scheme: dark)"
    >
    <script src="compras.js" defer></script>
    <style>
        .campo-nota-fiscal { display: flex; flex-direction: column; gap: 8px; margin: 14px 0; }
        .campo-nota-fiscal[hidden], .campo-rastreio[hidden] { display: none !important; }
        .campo-nota-fiscal label { font-weight: 800; }
        .campo-nota-fiscal input[type="file"] {
            width: 100%; max-width: 100%; box-sizing: border-box;
            padding: 12px; border: 1px solid #d7c9ba; border-radius: 10px;
            background: #fffdf8; color: #171820;
            font: 500 13px Archivo, sans-serif;
        }
        .campo-nota-fiscal input[type="file"]::file-selector-button {
            background: #68002f; color: white; border: 0; border-radius: 7px;
            padding: 8px 12px; font: 700 12px Archivo, sans-serif;
            margin-right: 10px; cursor: pointer;
        }
        .campo-nota-fiscal small { color: #66574e; line-height: 1.5; }
        .nota-fiscal-salva { margin: 12px 0; font-size: 13px; overflow-wrap: anywhere; }
        .nota-fiscal-salva strong { color: #68002f; }
    </style>
    <link rel="stylesheet" href="header-index-admin.css?v=3">
</head>
<body id="topo-pagina" class="pagina-admin">
<header class="header">
    <div class="logo-header">
        <a href="../../index.php" aria-label="Página inicial da Editora Bricô">
            <img src="../imgs/isotipoPreto.png" alt="Editora Bricô" draggable="false">
        </a>
    </div>
    <nav class="menu-principal" aria-label="Navegação principal">
        <a href="../../index.php#livros">livros</a>
        <a href="../sobrenos/sobreNos.php">sobre</a>
        <a href="../autores/autores.php">autores</a>
        <a href="../pedidos/meusPedidos.php">meus pedidos</a>
        <a href="../../index.php#contato">contato</a>
    </nav>
    <div class="header-direita">
        <span class="login-header">olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION['email'] ?? '')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        <a href="admin.php" class="login-header">painel</a>
        <?php require __DIR__ . '/../login/botaoSair.php'; ?>
    </div>
</header>
    <main class="pagina admin-conteudo">
        <div class="voltar"><a href="admin.php">← voltar ao painel administrativo</a>
          &nbsp; · &nbsp; <a href="cancelamentos.php?origem=compras" style="font-weight:900">Ver solicitações de cancelamento →</a></div>
        <section class="intro">
            <div class="rotulo">ADMINISTRAÇÃO / PEDIDOS</div>
            <div class="intro-flex">
                <div><h1>Gerenciar <em>compras.</em></h1><p>Gerencie somente pedidos pagos: preparação, envio e entrega. Pedidos pendentes e entregues não aparecem nesta lista, mas continuam salvos no histórico.</p></div>
                <div class="edicao">BRICÔ. / GESTÃO</div>
            </div>
        </section>
        <section class="resumo" aria-label="Resumo">
            <div><span>PEDIDOS EM ABERTO</span><strong><?= e($resumo['total']) ?></strong></div>
            <div><span>CATALOGADOS</span><strong><?= e($resumo['catalogados']) ?></strong></div>
            <div><span>EM TRANSPORTE</span><strong><?= e($resumo['enviados']) ?></strong></div>
            <div><span>EM PREPARAÇÃO</span><strong><?= e($resumo['preparacao']) ?></strong></div>
        </section>
        <?php if ($flash): ?>
            <div class="mensagem mensagem-<?= e($flash['tipo']) ?>" role="status"><?= e($flash['mensagem']) ?></div>
        <?php endif; ?>
        <div class="lista-topo">
            <div><span class="rotulo">ACOMPANHAMENTO</span><h2>Pedidos em andamento</h2></div>
            <p><?= e($totalFiltrado) ?> pedido(s) encontrado(s)</p>
        </div>
        <nav class="filtros" aria-label="Filtrar pedidos">
            <?php foreach ($filtros as $slug => [$nome, $sqlCondicao]): ?>
                <a class="<?= $slug === $filtro ? 'ativo' : '' ?>" href="?filtro=<?= e($slug) ?>"><?= e($nome) ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($erro): ?>
            <div class="vazio" role="alert">Não foi possível carregar as compras. Execute o SQL de instalação e tente novamente.</div>
        <?php elseif (!$pedidos): ?>
            <div class="vazio">Nenhuma compra encontrada neste filtro.</div>
        <?php else: ?>
            <div class="pedidos">
            <?php foreach ($pedidos as $pedido):
                $id = (int) $pedido['id'];
                $pagamento = strtoupper(trim((string) $pedido['status_pagamento']));
                $entrega = strtoupper(trim((string) $pedido['status_entrega']));
                $pago = $pagamento === 'APROVADO';
                $bloqueadoCancelamento = in_array($pedido['cancelamento_status'] ?? '', ['SOLICITADO','PROCESSANDO','REEMBOLSADO'], true);
                $emAberto = in_array($entrega, ['CATALOGADO','EM_PREPARACAO'], true);
                $enviado = $entrega === 'ENVIADO';
                $concluido = $entrega === 'ENTREGUE';
            ?>
                <article class="pedido" id="pedido-<?= $id ?>">
                    <div class="pedido-cabecalho">
                        <div class="identidade"><span class="selo">PEDIDO</span><strong>#<?= $id ?></strong><time datetime="<?= e($pedido['data_compra']) ?>"><?= e(dataBr($pedido['data_compra'])) ?></time></div>
                        <div class="etiquetas"><span class="etiqueta <?= $pago ? 'ok' : 'alerta' ?>">Pagamento: <?= e($pagamento) ?></span><span class="etiqueta transporte">Entrega: <?= e(statusEntrega($entrega)) ?></span></div>
                    </div>
                    <div class="pedido-conteudo">
                        <div class="detalhes">
                            <span class="subtitulo">LIVRO</span>
                            <h3><?= e($pedido['titulo']) ?></h3>
                            <p class="comprador">Comprador: <strong><?= e($pedido['comprador_email']) ?></strong></p>
                            <section class="endereco-entrega" aria-label="Endereço de entrega do pedido #<?= $id ?>">
                                <span class="subtitulo">ENDEREÇO DE ENTREGA</span>
                                <?php if ($pedido['endereco_nome'] !== null): ?>
                                    <p class="destinatario"><strong><?= e($pedido['endereco_nome']) ?></strong></p>
                                    <p><?= e($pedido['endereco_rua']) ?>, <?= e($pedido['endereco_numero']) ?></p>
                                    <?php if (trim((string) $pedido['endereco_complemento']) !== ''): ?>
                                        <p>Complemento: <?= e($pedido['endereco_complemento']) ?></p>
                                    <?php endif; ?>
                                    <p><?= e($pedido['endereco_bairro']) ?> — <?= e($pedido['endereco_cidade']) ?>/<?= e($pedido['endereco_estado']) ?></p>
                                    <?php
                                        $cepSalvo = preg_replace('/\D/', '', (string) $pedido['endereco_cep']);
                                        $cepFormatado = strlen($cepSalvo) === 8
                                            ? substr($cepSalvo, 0, 5) . '-' . substr($cepSalvo, 5)
                                            : (string) $pedido['endereco_cep'];
                                    ?>
                                    <p><strong>CEP:</strong> <?= e($cepFormatado) ?></p>
                                    <p><strong>Telefone:</strong> <?= e($pedido['endereco_telefone']) ?></p>
                                <?php else: ?>
                                    <p class="endereco-indisponivel">Endereço não registrado nesta compra. Pedidos anteriores à atualização não possuem endereço salvo.</p>
                                <?php endif; ?>
                            </section>
                            <p class="total"><?= e(moeda($pedido['total'])) ?></p>
                            <?php if (!empty($pedido['codigo_rastreio'])): ?>
                                <p class="rastreio"><span>Código de rastreio</span><strong><?= e($pedido['codigo_rastreio']) ?></strong></p>
                            <?php endif; ?>
                            <?php if (!empty($pedido['nota_fiscal_nome'])): ?>
                                <p class="nota-fiscal-salva"><strong>Nota fiscal:</strong> <?= e($pedido['nota_fiscal_nome']) ?> (PDF salvo; será anexado à notificação de envio)</p>
                            <?php endif; ?>
                            <?php if ($pedido['enviado_em']): ?><p class="meta">Enviado em <?= e(dataBr($pedido['enviado_em'])) ?></p><?php endif; ?>
                            <?php if ($pedido['entregue_em']): ?><p class="meta">Entregue em <?= e(dataBr($pedido['entregue_em'])) ?></p><?php endif; ?>
                        </div>
                        <div class="operacoes">
                            <span class="subtitulo">GERENCIAR ENTREGA</span>
                            <?php if ($bloqueadoCancelamento): ?>
                                <p class="aviso">Pedido bloqueado: solicitação de cancelamento em análise ou reembolso. <a href="cancelamentos.php?origem=compras"><strong>Analisar solicitação →</strong></a></p>
                            <?php elseif (!$pago): ?>
                                <p class="aviso">Aguarde a aprovação do pagamento antes de enviar o pedido.</p>
                            <?php elseif ($concluido): ?>
                                <p class="aviso fim">Entrega concluída. Não é possível voltar etapas pelo painel.</p>
                            <?php elseif ($emAberto || $enviado): ?>
                                <form method="post" action="processarCompra.php" enctype="multipart/form-data" class="form-status" data-status-form>
                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="id_compra" value="<?= $id ?>">
                                    <input type="hidden" name="acao" value="alterar_status">
                                    <label for="status-<?= $id ?>">Próxima etapa</label>
                                    <select id="status-<?= $id ?>" name="novo_status" data-escolha-status>
                                        <?php if ($entrega === 'CATALOGADO'): ?><option value="EM_PREPARACAO">Em preparação</option><?php endif; ?>
                                        <?php if ($emAberto): ?><option value="ENVIADO">Saiu para entrega</option><?php endif; ?>
                                        <?php if ($enviado): ?><option value="ENTREGUE">Confirmar entrega</option><?php endif; ?>
                                    </select>
                                    <div class="campo-rastreio" data-campo-rastreio>
                                        <label for="rastreio-<?= $id ?>">Código de rastreio <span>obrigatório para envio</span></label>
                                        <input type="text" id="rastreio-<?= $id ?>" name="codigo_rastreio" placeholder="Ex.: AB123456789BR" minlength="4" maxlength="100" pattern="[A-Za-z0-9._/\\\\\\\\\\\\\\\- ]{4,100}" autocomplete="off" data-input-rastreio>
                                    </div>
                                    <div class="campo-nota-fiscal" data-campo-nota-fiscal hidden>
                                        <label for="nota-fiscal-<?= $id ?>">Nota fiscal (PDF) <span>obrigatória para envio</span></label>
                                        <input type="file" id="nota-fiscal-<?= $id ?>" name="nota_fiscal"
                                               accept=".pdf,application/pdf" data-input-nota-fiscal disabled>
                                        <small>Selecione a nota fiscal do pedido em PDF (até 5 MB). Será anexada ao e-mail enviado ao cliente junto com o rastreio.</small>
                                    </div>
                                    <button type="submit" class="botao" data-botao-submit>Atualizar pedido <span aria-hidden="true">→</span></button>
                                </form>
                            <?php else: ?>
                                <p class="aviso">O pedido ainda não pode ser atualizado.</p>
                            <?php endif; ?>
                            <?php if (!empty($pedido['email_preparacao_status'])): ?>
                                    <div class="email-estado">
                                        <span>E-mail de preparação:</span>
                                        <strong class="estado-email <?= $pedido['email_preparacao_status'] === 'ENVIADO' ? 'email-ok' : 'email-atencao' ?>"><?= e($pedido['email_preparacao_status']) ?></strong>
                                    </div>
                                <?php endif; ?>
                                <?php foreach (['ENVIO' => 'envio', 'ENTREGA' => 'entrega'] as $tipo => $nome):
                                $chaveStatus = $tipo === 'ENVIO' ? 'email_envio_status' : 'email_entrega_status';
                                $chaveErro = $tipo === 'ENVIO' ? 'email_envio_erro' : 'email_entrega_erro';
                                $emailStatus = (string) ($pedido[$chaveStatus] ?? '');
                                if ($emailStatus === '') continue;
                            ?>
                                <div class="email-estado">
                                    <span>E-mail de <?= e($nome) ?>:</span>
                                    <strong class="estado-email <?= $emailStatus === 'ENVIADO' ? 'email-ok' : 'email-atencao' ?>"><?= e($emailStatus) ?></strong>
                                    <?php if (in_array($emailStatus, ['ERRO', 'PENDENTE'], true)): ?>
                                        <form method="post" action="processarCompra.php" class="form-reenvio">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="id_compra" value="<?= $id ?>">
                                            <input type="hidden" name="acao" value="reenviar_email">
                                            <input type="hidden" name="tipo_notificacao" value="<?= e($tipo) ?>">
                                            <button type="submit" class="link-reenvio">Reenviar e-mail</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
            <?php if ($totalPaginas > 1): ?>
                <nav class="paginacao" aria-label="Paginação de pedidos">
                    <?php if ($pagina > 1): ?><a href="?filtro=<?= e($filtro) ?>&amp;pagina=<?= $pagina - 1 ?>">← Anterior</a><?php endif; ?>
                    <span>Página <?= $pagina ?> de <?= $totalPaginas ?></span>
                    <?php if ($pagina < $totalPaginas): ?><a href="?filtro=<?= e($filtro) ?>&amp;pagina=<?= $pagina + 1 ?>">Próxima →</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
        <div class="rodape-apoio">Ao mudar uma compra para <strong>Em preparação</strong>, <strong>Enviado</strong> ou <strong>Entregue</strong>, o comprador recebe um aviso por e-mail (desde que o SMTP esteja configurado). Se o SMTP falhar, o pedido permanece atualizado. Avisos de envio podem ser reenviados nesta lista; pedidos entregues não aparecem mais aqui.</div>
    </main>
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-status-form]').forEach((form) => {
            const escolha = form.querySelector('[data-escolha-status]');
            const campoNota = form.querySelector('[data-campo-nota-fiscal]');
            const arquivo = form.querySelector('[data-input-nota-fiscal]');
            const campoRastreio = form.querySelector('[data-campo-rastreio]');
            const rastreio = form.querySelector('[data-input-rastreio]');
            if (!escolha || !campoNota || !arquivo) return;

            const atualizar = () => {
                const envio = escolha.value === 'ENVIADO';
                campoNota.hidden = !envio;
                arquivo.required = envio;
                arquivo.disabled = !envio;
                // Mantém o campo de rastreio sincronizado mesmo sem o JS externo.
                if (campoRastreio) campoRastreio.hidden = !envio;
                if (rastreio) { rastreio.required = envio; rastreio.disabled = !envio; }
            };

            escolha.addEventListener('change', atualizar);
            atualizar();

            form.addEventListener('submit', (event) => {
                if (escolha.value !== 'ENVIADO') return;
                const pdf = arquivo.files?.[0];
                if (!pdf) { event.preventDefault(); arquivo.reportValidity(); return; }
                if (!pdf.name.toLowerCase().endsWith('.pdf') || pdf.size > 5 * 1024 * 1024 || pdf.size === 0) {
                    event.preventDefault();
                    alert('Escolha uma nota fiscal PDF válida de até 5 MB.');
                }
            });
        });
    });
    </script>
</body>
</html>
