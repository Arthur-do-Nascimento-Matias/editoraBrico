<?php

session_start();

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

header('Pragma: no-cache');

require_once __DIR__ . '/../../Backend/conexao.php';

function escapar($valor): string

{

    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

}

function normalizarStatus($valor): string

{

    return strtoupper(trim((string) $valor));

}

function dadosPagamento($status): array

{

    switch (normalizarStatus($status)) {

        case 'APROVADO':

            return ['Pagamento aprovado', 'aprovado', 'O pagamento foi confirmado pelo Mercado Pago.'];

        case 'PENDENTE':

            return ['Aguardando pagamento', 'pendente', 'Aguardando a confirmação do pagamento.'];

        case 'REJEITADO':

            return ['Pagamento recusado', 'recusado', 'O pagamento não foi aprovado.'];

        case 'CANCELADO':

            return ['Pagamento cancelado', 'cancelado', 'Este pagamento foi cancelado.'];

        case 'ESTORNADO':

            return ['Pagamento estornado', 'estornado', 'O pagamento foi estornado.'];

        default:

            return ['Status indisponível', 'neutro', 'Ainda não há informações sobre o pagamento.'];

    }

}

function dadosEntrega($status): array

{

    $status = normalizarStatus($status);

    switch ($status) {

        case 'CATALOGADO':

            return ['Pedido catalogado', 'catalogado', 'Seu pedido está registrado. Ainda não há confirmação de envio.'];

        case 'PENDENTE':

            return ['Aguardando confirmação', 'pendente', 'O pedido ainda aguarda a confirmação do pagamento.'];

        case 'EM_PREPARACAO':

        case 'EM PREPARACAO':

        case 'PREPARANDO':

            return ['Em preparação', 'preparando', 'Seu pedido está sendo preparado.'];

        case 'ENVIADO':

        case 'DESPACHADO':

            return ['Enviado', 'enviado', 'O envio foi registrado.'];

        case 'CANCELADO':

            return ['Cancelado após reembolso', 'neutro', 'Pedido cancelado e pagamento estornado.'];

        case 'ENTREGUE':

            return ['Entregue', 'entregue', 'O pedido foi marcado como entregue.'];

        default:

            return [$status !== '' ? str_replace('_', ' ', $status) : 'Não informado', 'neutro', 'O acompanhamento de entrega ainda não foi atualizado.'];

    }

}

/** O botão só é mostrado para pedidos ainda não encaminhados ao transporte. */
function podeAlterarEnderecoPedido(array $pedido): bool
{
    $status = normalizarStatus($pedido['status_entrega'] ?? '');
    $pagamento = normalizarStatus($pedido['status_pagamento'] ?? '');
    $cancelamento = normalizarStatus($pedido['status_cancelamento'] ?? '');
    $statusPermitidos = ['PENDENTE', 'CATALOGADO', 'EM_PREPARACAO', 'EM PREPARACAO', 'PREPARANDO', 'CONFIRMADO'];

    return in_array($status, $statusPermitidos, true)
        && !in_array($pagamento, ['CANCELADO', 'ESTORNADO', 'REJEITADO', 'REEMBOLSADO'], true)
        && ($cancelamento === '' || $cancelamento === 'RECUSADO')
        && empty($pedido['enviado_em'])
        && empty($pedido['entregue_em'])
        && trim((string) ($pedido['codigo_rastreio'] ?? '')) === '';
}

function formatarData($data): string

{

    if (empty($data)) {

        return 'Data não informada';

    }

    try {

        return (new DateTimeImmutable((string) $data))->format('d/m/Y \à\s H:i');

    } catch (Exception $e) {

        return 'Data não informada';

    }

}

function formatarMoeda($valor): string

{

    return 'R$ ' . number_format((float) $valor, 2, ',', '.');

}

function urlFiltro(string $filtro, int $pagina = 1): string

{

    return '?filtro=' . rawurlencode($filtro) . '&pagina=' . $pagina;

}

if (empty($_SESSION['csrf_cancelamento'])) $_SESSION['csrf_cancelamento'] = bin2hex(random_bytes(32));

$csrfCancelamento = $_SESSION['csrf_cancelamento'];

$flashCancelamento = $_SESSION['flash_cancelamento'] ?? null;

$flashEnderecoPedido = (string) ($_SESSION['flash_endereco_pedido'] ?? '');
unset($_SESSION['flash_endereco_pedido']);

unset($_SESSION['flash_cancelamento']);

$idUsuario = (int) $_SESSION['id'];

$filtro = $_GET['filtro'] ?? 'todos';

if (!is_string($filtro) || !in_array($filtro, ['todos', 'pendentes', 'aprovados', 'outros'], true)) {

    $filtro = 'todos';

}

// Condições definidas pelo servidor, nunca interpoladas a partir do usuário.

$expressaoStatus = "COALESCE(UPPER(TRIM(c.status_pagamento)), '')";

$condicao = '';

if ($filtro === 'pendentes') {

    $condicao = " AND {$expressaoStatus} = 'PENDENTE'";

} elseif ($filtro === 'aprovados') {

    $condicao = " AND {$expressaoStatus} = 'APROVADO'";

} elseif ($filtro === 'outros') {

    $condicao = " AND {$expressaoStatus} NOT IN ('PENDENTE', 'APROVADO')";

}

$erroCarregamento = false;

$pedidos = [];

$contadores = ['todos' => 0, 'pendentes' => 0, 'aprovados' => 0, 'outros' => 0];

$porPagina = 8;

$pagina = filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT);

$pagina = ($pagina && $pagina > 0) ? $pagina : 1;

$totalPaginas = 1;

try {

    $stmtResumo = $mysqli->prepare(

        "SELECT

            COUNT(*) AS total,

            COALESCE(SUM(CASE WHEN UPPER(TRIM(status_pagamento)) = 'PENDENTE' THEN 1 ELSE 0 END), 0) AS pendentes,

            COALESCE(SUM(CASE WHEN UPPER(TRIM(status_pagamento)) = 'APROVADO' THEN 1 ELSE 0 END), 0) AS aprovados

        FROM compras WHERE id_user = ?"

    );

    if (!$stmtResumo) {

        throw new RuntimeException('Falha ao preparar resumo.');

    }

    $stmtResumo->bind_param('i', $idUsuario);

    $stmtResumo->execute();

    $resumo = $stmtResumo->get_result()->fetch_assoc();

    $stmtResumo->close();

    $contadores['todos'] = (int) ($resumo['total'] ?? 0);

    $contadores['pendentes'] = (int) ($resumo['pendentes'] ?? 0);

    $contadores['aprovados'] = (int) ($resumo['aprovados'] ?? 0);

    $contadores['outros'] = max(0, $contadores['todos'] - $contadores['pendentes'] - $contadores['aprovados']);

    $totalFiltrado = $contadores[$filtro];

    $totalPaginas = max(1, (int) ceil($totalFiltrado / $porPagina));

    $pagina = min($pagina, $totalPaginas);

    $offset = ($pagina - 1) * $porPagina;

    $sql = "SELECT c.id, c.id_livro, c.data_compra, c.total, c.status_pagamento,

                   c.status AS status_entrega, c.id_pagamento_mp, c.codigo_rastreio, c.enviado_em, c.entregue_em,

                   l.titulo, l.autor,

                   sc.status AS status_cancelamento, sc.motivo AS motivo_cancelamento,

                   sc.admin_observacao AS justificativa_recusa

            FROM compras c

            LEFT JOIN livro l ON l.id = c.id_livro

            LEFT JOIN solicitacoes_cancelamento sc ON sc.id = (
                  SELECT sc_mais_recente.id
                  FROM solicitacoes_cancelamento AS sc_mais_recente
                  WHERE sc_mais_recente.id_compra = c.id
                  ORDER BY sc_mais_recente.id DESC
                  LIMIT 1
              )

            WHERE c.id_user = ?{$condicao}

            ORDER BY c.data_compra DESC, c.id DESC

            LIMIT ? OFFSET ?";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {

        throw new RuntimeException('Falha ao preparar pedidos.');

    }

    $stmt->bind_param('iii', $idUsuario, $porPagina, $offset);

    $stmt->execute();

    $resultado = $stmt->get_result();

    while ($registro = $resultado->fetch_assoc()) {

        $pedidos[] = $registro;

    }

    $stmt->close();

} catch (Throwable $e) {

    error_log('Erro ao carregar Meus Pedidos: ' . $e->getMessage());

    $erroCarregamento = true;

}

$nomesFiltros = [

    'todos' => 'Todos',

    'pendentes' => 'Aguardando',

    'aprovados' => 'Aprovados',

    'outros' => 'Outros'

];

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#faf6ec">

    <meta name="description" content="Acompanhe o pagamento e a situação dos seus pedidos na Editora Brico.">

    <title>Meus pedidos | Bricô Editora</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="../../index.css?v=header-5-20261017">

    <link rel="stylesheet" href="meusPedidos.css?v=2">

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

    <script src="meusPedidos.js" defer></script>

</head>

<body>

    <!-- Cabeçalho original do index.php, com links relativos à página Meus Pedidos. -->

    <header class="header">

        <div class="logo-header">

            <a href="../../index.php">

                <img src="../imgs/isotipoPreto.png" alt="Editora Brico" draggable="false">

            </a>

        </div>

        <nav class="menu-principal" aria-label="Navegação principal">

            <a href="../../index.php#livros">livros</a>

            <a href="../sobrenos/sobreNos.php">sobre</a>

            <a href="#contato">contato</a>

            <a href="meusPedidos.php">Meus pedidos</a>

            <a href="../autores/autores.php">autores</a>

        </nav>

        <div class="header-direita">

            <?php if (!isset($_SESSION["id"])): ?>

                <a href="../login/login.php" class="login-header">entrar</a>

            <?php else: ?>

                <span class="login-header">

                    olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION["email"] ?? "")), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>

                </span>

                <?php if (isset($_SESSION["adm"]) && $_SESSION["adm"] == 1): ?>

                    <a href="../admin/admin.php" class="login-header">painel</a>

                <?php endif; ?>

            <?php endif; ?>

        </div>

    </header>

    <main class="pagina">

        <section class="introducao" aria-labelledby="titulo-pedidos">

            <div class="introducao-topo"><span class="sobretitulo"><span class="marcador"></span> SUA ÁREA DE COMPRAS</span><span class="numero-edicao">ACOMPANHAMENTO / 01</span></div>

            <div class="introducao-corpo">

                <div>

                    <h1 id="titulo-pedidos">Meus <em>pedidos.</em></h1>

                    <p class="introducao-texto">Suas histórias estão por aqui. Acompanhe o pagamento e o andamento de cada compra.</p>

                </div>

                <a class="botao-loja" href="../../index.php"><span>Explorar livros</span><span aria-hidden="true">↗</span></a>

            </div>

        </section>

        <section class="resumo" aria-label="Resumo dos pedidos">

            <div class="resumo-item"><span class="resumo-label">PEDIDOS REALIZADOS</span><strong><?= escapar($contadores['todos']) ?></strong><span class="resumo-legenda">no seu histórico</span></div>

            <div class="resumo-item"><span class="resumo-label">PAGAMENTOS APROVADOS</span><strong><?= escapar($contadores['aprovados']) ?></strong><span class="resumo-legenda">compras confirmadas</span></div>

            <div class="resumo-item"><span class="resumo-label">AGUARDANDO</span><strong><?= escapar($contadores['pendentes']) ?></strong><span class="resumo-legenda">confirmação de pagamento</span></div>

        </section>

        <?php if ($flashCancelamento): ?>

            <div class="flash-cancelamento" role="status"><?= escapar($flashCancelamento['mensagem']) ?></div>

        <?php endif; ?>

        <?php if ($flashEnderecoPedido !== ''): ?>
            <div class="flash-cancelamento" role="status"><?= escapar($flashEnderecoPedido) ?></div>
        <?php endif; ?>

        <section class="historico" aria-labelledby="titulo-historico">

            <div class="historico-cabecalho"><div><span class="sobretitulo">SEU ACERVO</span><h2 id="titulo-historico">Histórico de compras</h2></div><span class="atualizacao" id="mensagem-atualizacao" role="status" aria-live="polite">Status atualizado automaticamente</span></div>

            <nav class="filtros" aria-label="Filtrar pedidos">

                <?php foreach ($nomesFiltros as $chave => $nome): ?>

                    <a href="<?= escapar(urlFiltro($chave)) ?>" class="filtro <?= $filtro === $chave ? 'filtro-ativo' : '' ?>" <?= $filtro === $chave ? 'aria-current="page"' : '' ?>><?= escapar($nome) ?><span><?= escapar($contadores[$chave]) ?></span></a>

                <?php endforeach; ?>

            </nav>

            <?php if ($erroCarregamento): ?>

                <div class="estado-vazio" role="alert"><div class="estado-icone" aria-hidden="true">!</div><h3>Não foi possível carregar seus pedidos.</h3><p>Tente atualizar a página em alguns instantes.</p><a class="botao-loja" href="meusPedidos.php">Tentar novamente <span aria-hidden="true">↗</span></a></div>

            <?php elseif (!$pedidos): ?>

                <div class="estado-vazio"><div class="estado-icone" aria-hidden="true">✳</div><h3><?= $filtro === 'todos' ? 'Sua estante começa aqui.' : 'Nenhum pedido neste filtro.' ?></h3><p><?= $filtro === 'todos' ? 'Você ainda não realizou compras. Que tal descobrir sua próxima leitura?' : 'Escolha outro filtro para explorar seu histórico de pedidos.' ?></p><a class="botao-loja" href="<?= $filtro === 'todos' ? '../../index.php' : 'meusPedidos.php' ?>"><?= $filtro === 'todos' ? 'Ver livros disponíveis' : 'Ver todos os pedidos' ?><span aria-hidden="true">↗</span></a></div>

            <?php else: ?>

                <div class="lista-pedidos" id="lista-pedidos">

                    <?php foreach ($pedidos as $pedido):

                        [$rotuloPg, $classePg, $detalhePg] = dadosPagamento($pedido['status_pagamento']);

                        [$rotuloEntrega, $classeEntrega, $detalheEntrega] = dadosEntrega($pedido['status_entrega']);

                    ?>

                    <article class="pedido" data-order-id="<?= escapar($pedido['id']) ?>" data-payment-status="<?= escapar(normalizarStatus($pedido['status_pagamento'])) ?>" data-delivery-status="<?= escapar(normalizarStatus($pedido['status_entrega'])) ?>">

                        <div class="pedido-topo">

                            <span class="pedido-identificacao"><span class="pedido-selo">PEDIDO</span><strong>#<?= escapar($pedido['id']) ?></strong></span>

                            <time class="pedido-data" datetime="<?= escapar($pedido['data_compra']) ?>"><?= escapar(formatarData($pedido['data_compra'])) ?></time>

                        </div>

                        <div class="pedido-corpo">

                            <div class="pedido-descricao">

                                <span class="detalhe-superior">LIVRO ADQUIRIDO</span>

                                <h3><?= escapar($pedido['titulo'] ?: 'Livro indisponível no catálogo') ?></h3>

                                <p class="autor"><?= escapar($pedido['autor'] ?: 'Editora Brico') ?></p>

                                <div class="status-grupo"><span class="tag-status tag-<?= escapar($classePg) ?>"><i aria-hidden="true"></i><?= escapar($rotuloPg) ?></span><span class="tag-status tag-<?= escapar($classeEntrega) ?>"><i aria-hidden="true"></i><?= escapar($rotuloEntrega) ?></span></div>

                            </div>

                            <div class="pedido-total"><span class="detalhe-superior">TOTAL PAGO / A PAGAR</span><strong><?= escapar(formatarMoeda($pedido['total'])) ?></strong><span class="pagamento-forma">Pagamento via Mercado Pago</span></div>

                        </div>

                        <?php

                            $statusCancelamento = (string)($pedido['status_cancelamento'] ?? '');

                            $podeSolicitar = normalizarStatus($pedido['status_pagamento']) === 'APROVADO'

                                && in_array(normalizarStatus($pedido['status_entrega']), ['CATALOGADO','EM_PREPARACAO'], true)

                                && $statusCancelamento === '';

                        ?>

                        <?php if ($podeSolicitar): ?>

                            <details class="pedido-cancelamento">

                                <summary>Solicitar cancelamento e reembolso</summary>

                                <p>Você pode solicitar antes do envio. A equipe analisará o pedido e, se aprovado, reembolsará pelo Mercado Pago.</p>

                                <form method="post" action="solicitarCancelamento.php" onsubmit="return confirm('Enviar pedido de cancelamento para análise?');">

                                    <input type="hidden" name="csrf_cancelamento" value="<?= escapar($csrfCancelamento) ?>">

                                    <input type="hidden" name="id_compra" value="<?= (int)$pedido['id'] ?>">

                                    <label for="motivo-cancelamento-<?= (int)$pedido['id'] ?>">Motivo do cancelamento</label>

                                    <textarea id="motivo-cancelamento-<?= (int)$pedido['id'] ?>" name="motivo" minlength="10" maxlength="600" rows="3" required placeholder="Conte por que deseja cancelar..."></textarea>

                                    <button type="submit">Enviar solicitação</button>

                                </form>

                            </details>

                        <?php elseif ($statusCancelamento !== ''): ?>

                            <div class="pedido-cancelamento-estado" role="status">

                                <strong>Cancelamento: <?= escapar([

                                    'SOLICITADO' => 'Aguardando aprovação', 'PROCESSANDO' => 'Reembolso em processamento',

                                    'REEMBOLSADO' => 'Reembolso confirmado', 'RECUSADO' => 'Solicitação recusada'

                                ][$statusCancelamento] ?? $statusCancelamento) ?></strong>

                                <?php if ($statusCancelamento === 'RECUSADO' && $pedido['justificativa_recusa']): ?>

                                    <p>Justificativa: <?= escapar($pedido['justificativa_recusa']) ?></p>

                                <?php endif; ?>

                            </div>

                        <?php endif; ?>

                        <?php if (podeAlterarEnderecoPedido($pedido)): ?>
                            <a class="botao-comprovante" href="editarEnderecoPedido.php?id=<?= (int) $pedido['id'] ?>">Alterar endereço de entrega ↗</a>
                        <?php endif; ?>

                        <?php if (normalizarStatus($pedido['status_pagamento']) === 'APROVADO'): ?>

                            <a class="botao-comprovante" href="comprovante.php?id=<?= (int) $pedido['id'] ?>" target="_blank" rel="noopener noreferrer">Ver comprovante da compra ↗</a>

                        <?php endif; ?>

                        <details class="pedido-detalhes"><summary>Detalhes do pedido <span aria-hidden="true" class="seta-detalhes">↗</span></summary><div class="detalhes-grade"><div><span class="detalhe-superior">PAGAMENTO</span><strong><?= escapar($rotuloPg) ?></strong><p><?= escapar($detalhePg) ?></p></div><div><span class="detalhe-superior">ANDAMENTO DO PEDIDO</span><strong><?= escapar($rotuloEntrega) ?></strong><p><?= escapar($detalheEntrega) ?></p></div><?php if (!empty($pedido['codigo_rastreio'])): ?><div class="rastreio-cliente"><span class="detalhe-superior">CÓDIGO DE RASTREIO</span><strong><?= escapar($pedido['codigo_rastreio']) ?></strong><p>Use este código no site da transportadora responsável pela entrega.</p><?php if ($pedido['enviado_em']): ?><p>Enviado em: <?= escapar(formatarData($pedido['enviado_em'])) ?></p><?php endif; ?><?php if ($pedido['entregue_em']): ?><p>Entregue em: <?= escapar(formatarData($pedido['entregue_em'])) ?></p><?php endif; ?></div><?php endif; ?></div></details>

                    </article>

                    <?php endforeach; ?>

                </div>

                <?php if ($totalPaginas > 1): ?>

                    <nav class="paginacao" aria-label="Páginas do histórico">

                        <?php if ($pagina > 1): ?><a href="<?= escapar(urlFiltro($filtro, $pagina - 1)) ?>">← Anterior</a><?php else: ?><span class="paginacao-desabilitada">← Anterior</span><?php endif; ?>

                        <span>Página <?= escapar($pagina) ?> de <?= escapar($totalPaginas) ?></span>

                        <?php if ($pagina < $totalPaginas): ?><a href="<?= escapar(urlFiltro($filtro, $pagina + 1)) ?>">Próxima →</a><?php else: ?><span class="paginacao-desabilitada">Próxima →</span><?php endif; ?>

                    </nav>

                <?php endif; ?>

            <?php endif; ?>

        </section>

    </main>

    *<!-- Rodapé original do index.php, com links relativos à página Meus Pedidos. -->*

    <footer id="contato">

        <div class="footer-superior">

            <div class="footer-coluna footer-navegacao">

                <span class="footer-titulo">navegue</span>

                <a href="../../index.php#livros">livros</a>

                <a href="../sobrenos/sobreNos.php">sobre</a>

                <a href="../autores/autores.php">autores</a>

                <a href="meusPedidos.php">meus pedidos</a>

            </div>

            <div class="footer-coluna footer-atendimento">

                <span class="footer-titulo">atendimento</span>

                <a href="mailto:contato@bricoeditora.com.br">contato@bricoeditora.com.br</a>

                <a href="#">[telefone]</a>

            </div>

            <div class="footer-coluna footer-redes">

                <span class="footer-titulo">redes</span>

                <a href="#">instagram</a>

            </div>

            <a href="#" class="voltar-topo">voltar ao topo ↑</a>

            <div class="footer-logo">

                <div class="footer-logo-marca">

                    <img src="../imgs/logoBranco.png" alt="Bricô Editora" draggable="false">

                </div>

            </div>

        </div>

        <div class="footer-final">

            <span>© 2026 bricô. editora</span>

            <span>todos os direitos reservados</span>

        </div>

    </footer>

</body>

</html>
