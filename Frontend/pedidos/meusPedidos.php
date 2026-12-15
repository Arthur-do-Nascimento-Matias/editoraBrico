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

            return ['Pagamento aprovado', 'aprovado', 'O pagamento foi confirmado.'];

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

// Token exclusivo para envio das avaliações dos livros.

if (empty($_SESSION['csrf_avaliacao'])) {

    $_SESSION['csrf_avaliacao'] = bin2hex(random_bytes(32));

}

$csrfAvaliacao = $_SESSION['csrf_avaliacao'];

$flashAvaliacao = $_SESSION['flash_avaliacao'] ?? null;

unset($_SESSION['flash_avaliacao']);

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
                   EXISTS (SELECT 1 FROM notas_fiscais_compras nf WHERE nf.id_compra = c.id) AS tem_nota_fiscal,

                   l.titulo, l.autor,

                   av.id AS id_avaliacao,

                   av.nota AS nota_avaliacao,

                   av.descricao AS descricao_avaliacao,

                   av.nome_publico AS nome_publico_avaliacao,

                   av.atualizada_em AS atualizada_em_avaliacao,

                   (SELECT GROUP_CONCAT(af.id ORDER BY af.ordem, af.id SEPARATOR ',')

                    FROM avaliacoes_fotos af

                    WHERE af.id_avaliacao = av.id) AS ids_fotos_avaliacao,

                   av.criada_em AS criada_em_avaliacao,

                   sc.status AS status_cancelamento, sc.motivo AS motivo_cancelamento,

                   sc.admin_observacao AS justificativa_recusa

            FROM compras c

            LEFT JOIN livro l ON l.id = c.id_livro

            LEFT JOIN avaliacoes_livros av ON av.id_compra = c.id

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

    <link rel="stylesheet" href="avaliacoes.css?v=1">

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

    <script src="avaliacoes.js?v=1" defer></script>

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

            <a href="../autores/autores.php">autores</a>

            <a href="meusPedidos.php">Meus pedidos</a>

            <a href="#contato">contato</a>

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

                <?php require __DIR__ . '/../login/botaoSair.php'; ?>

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

            <?php if (is_array($flashAvaliacao) && isset($flashAvaliacao['mensagem'])): ?>

                <div class="avl-flash <?= !empty($flashAvaliacao['sucesso']) ? 'avl-flash-sucesso' : 'avl-flash-erro' ?>" role="<?= !empty($flashAvaliacao['sucesso']) ? 'status' : 'alert' ?>">

                    <?= escapar($flashAvaliacao['mensagem']) ?>

                </div>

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

                        // A avaliação só é liberada após a entrega de uma compra aprovada.

                        // Uma avaliação existente permanece visível, mas não pode ser enviada de novo.

                        $cancelamentoAvaliacao = normalizarStatus($pedido['status_cancelamento'] ?? '');

                        $podeAvaliar = normalizarStatus($pedido['status_entrega']) === 'ENTREGUE'

                            && normalizarStatus($pedido['status_pagamento']) === 'APROVADO'

                            && !in_array($cancelamentoAvaliacao, ['SOLICITADO', 'PROCESSANDO', 'REEMBOLSADO'], true)

                            && (int) ($pedido['id_livro'] ?? 0) > 0

                            && !empty($pedido['titulo'])

                            && empty($pedido['id_avaliacao']);

                    ?>

                    <article class="pedido" id="pedido-<?= (int) $pedido['id'] ?>" data-order-id="<?= escapar($pedido['id']) ?>" data-payment-status="<?= escapar(normalizarStatus($pedido['status_pagamento'])) ?>" data-delivery-status="<?= escapar(normalizarStatus($pedido['status_entrega'])) ?>">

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

                            <div class="pedido-total"><span class="detalhe-superior">TOTAL PAGO / A PAGAR</span><strong><?= escapar(formatarMoeda($pedido['total'])) ?></strong><span class="pagamento-forma">Pagamento via Nuvemshop</span></div>

                        </div>

                        <?php

                            $statusCancelamento = normalizarStatus($pedido['status_cancelamento'] ?? '');
                            $pagamentoAprovado = normalizarStatus($pedido['status_pagamento']) === 'APROVADO';
                            $etapaCancelavel = in_array(
                                normalizarStatus($pedido['status_entrega']),
                                ['CATALOGADO', 'EM_PREPARACAO'],
                                true
                            );
                            $aindaNaoEnviado = empty($pedido['enviado_em'])
                                && empty($pedido['entregue_em'])
                                && trim((string) ($pedido['codigo_rastreio'] ?? '')) === '';

                            // RECUSADO permite reabrir o pedido com novo motivo, desde que
                            // ainda esteja pago, antes do envio, e sem reembolso em andamento.
                            $podeSolicitar = $pagamentoAprovado
                                && $etapaCancelavel
                                && $aindaNaoEnviado
                                && in_array($statusCancelamento, ['', 'RECUSADO'], true);
                        ?>

                        <?php if ($statusCancelamento !== ''): ?>
                            <div class="pedido-cancelamento-estado" role="status">
                                <strong>Cancelamento: <?= escapar([
                                    'SOLICITADO' => 'Aguardando aprovação',
                                    'PROCESSANDO' => 'Reembolso em processamento',
                                    'REEMBOLSADO' => 'Reembolso confirmado',
                                    'RECUSADO' => 'Solicitação recusada'
                                ][$statusCancelamento] ?? $statusCancelamento) ?></strong>

                                <?php if ($statusCancelamento === 'RECUSADO' && !empty($pedido['justificativa_recusa'])): ?>
                                    <p>Justificativa: <?= escapar($pedido['justificativa_recusa']) ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($podeSolicitar): ?>
                            <details class="pedido-cancelamento">
                                <summary><?= $statusCancelamento === 'RECUSADO'
                                    ? 'Solicitar nova análise do cancelamento'
                                    : 'Solicitar cancelamento e reembolso' ?></summary>

                                <p><?= $statusCancelamento === 'RECUSADO'
                                    ? 'Sua solicitação anterior foi recusada. Você pode apresentar um novo motivo antes do envio; a equipe analisará novamente.'
                                    : 'Você pode solicitar antes do envio. A equipe analisará o pedido e, se aprovado, solicitará o reembolso pela Nuvemshop.' ?></p>

                                <form method="post" action="solicitarCancelamento.php"
                                      onsubmit="return confirm('Enviar solicitação de cancelamento para análise?');">
                                    <input type="hidden" name="csrf_cancelamento" value="<?= escapar($csrfCancelamento) ?>">
                                    <input type="hidden" name="id_compra" value="<?= (int) $pedido['id'] ?>">
                                    <label for="motivo-cancelamento-<?= (int) $pedido['id'] ?>">Motivo do cancelamento</label>
                                    <textarea id="motivo-cancelamento-<?= (int) $pedido['id'] ?>"
                                              name="motivo" minlength="10" maxlength="600" rows="3"
                                              required placeholder="Conte por que deseja cancelar..."></textarea>
                                    <button type="submit"><?= $statusCancelamento === 'RECUSADO'
                                        ? 'Enviar nova solicitação' : 'Enviar solicitação' ?></button>
                                </form>
                            </details>
                        <?php endif; ?>

                        <?php if (podeAlterarEnderecoPedido($pedido)): ?>

                            <a class="botao-comprovante" href="editarEnderecoPedido.php?id=<?= (int) $pedido['id'] ?>">Alterar endereço de entrega ↗</a>

                        <?php endif; ?>

                        <?php if (normalizarStatus($pedido['status_pagamento']) === 'APROVADO'): ?>

                            <a class="botao-comprovante" href="comprovante.php?id=<?= (int) $pedido['id'] ?>" target="_blank" rel="noopener noreferrer">Ver comprovante da compra ↗</a>

                        <?php endif; ?>

                        <?php if (!empty($pedido['tem_nota_fiscal'])): ?>
                            <a class="botao-comprovante"
                               href="notaFiscal.php?id=<?= (int) $pedido['id'] ?>"
                               target="_blank" rel="noopener noreferrer">
                               Ver nota fiscal (PDF) ↗
                            </a>
                        <?php endif; ?>

                        <!-- Avaliação vinculada à compra, liberada apenas após a entrega. -->

                        <?php if (!empty($pedido['id_avaliacao'])): ?>

                            <section class="avl-publicada" aria-label="Sua avaliação deste livro">

                                <div class="avl-publicada-cabecalho">

                                    <div>

                                        <span class="avl-sobretitulo">SUA OPINIÃO</span>

                                        <h4>Sua avaliação</h4>

                                    </div>

                                    <span class="avl-confirmacao">✓ Avaliado</span>

                                </div>

                                <?php

                                    $notaPublicada = max(1, min(5, (int) $pedido['nota_avaliacao']));

                                ?>

                                <div class="avl-estrelas-publicadas" role="img" aria-label="Nota: <?= $notaPublicada ?> de 5 estrelas">

                                    <span aria-hidden="true"><?= str_repeat('★', $notaPublicada) ?><span class="avl-estrelas-vazias"><?= str_repeat('☆', 5 - $notaPublicada) ?></span></span>

                                    <span class="avl-nota-numero"><?= $notaPublicada ?>/5</span>

                                </div>

                                <p class="avl-nome-publicado"><strong>Nome público:</strong> <?= escapar(trim((string) ($pedido['nome_publico_avaliacao'] ?? '')) ?: 'Leitor(a) verificado(a)') ?></p>

                                <p class="avl-texto-publicado"><?= nl2br(escapar($pedido['descricao_avaliacao'] ?? '')) ?></p>

                                <?php

                                    $idsFotos = array_filter(array_map('intval', explode(',', (string)($pedido['ids_fotos_avaliacao'] ?? ''))));

                                ?>

                                <?php if ($idsFotos): ?>

                                    <div class="avl-galeria-publicada" aria-label="Fotos da avaliação">

                                        <?php foreach ($idsFotos as $indiceFoto => $idFoto): ?>

                                            <a href="fotoAvaliacao.php?id=<?= $idFoto ?>" target="_blank" rel="noopener noreferrer" aria-label="Abrir foto <?= $indiceFoto + 1 ?> da avaliação">

                                                <img class="avl-foto-publicada"

                                                     src="fotoAvaliacao.php?id=<?= $idFoto ?>"

                                                     alt="Foto <?= $indiceFoto + 1 ?> enviada na sua avaliação do livro"

                                                     loading="lazy" decoding="async">

                                            </a>

                                        <?php endforeach; ?>

                                    </div>

                                <?php endif; ?>

                                <span class="avl-data-publicada">Enviada em <?= escapar(formatarData($pedido['criada_em_avaliacao'])) ?><?php if (!empty($pedido['atualizada_em_avaliacao'])): ?> · Editada em <?= escapar(formatarData($pedido['atualizada_em_avaliacao'])) ?><?php endif; ?></span>

                                <div class="avl-acoes-publicadas">

                                    <?php

                                        $podeEditarAvaliacao = normalizarStatus($pedido['status_entrega']) === 'ENTREGUE'

                                            && normalizarStatus($pedido['status_pagamento']) === 'APROVADO'

                                            && !in_array($cancelamentoAvaliacao, ['SOLICITADO', 'PROCESSANDO', 'REEMBOLSADO'], true);

                                    ?>

                                    <?php if ($podeEditarAvaliacao): ?>

                                        <details class="avl-painel avl-painel-editar">

                                            <summary><span class="avl-summary-esquerda"><span class="avl-icone">✎</span><span><strong>Editar avaliação</strong><small>Altere nome, nota, comentário ou fotos.</small></span></span><span class="avl-summary-seta" aria-hidden="true">＋</span></summary>

                                            <form class="avl-form" method="post" action="salvarAvaliacao.php" enctype="multipart/form-data" data-existing="<?= count($idsFotos) ?>">

                                                <input type="hidden" name="acao" value="editar">

                                                <input type="hidden" name="csrf_avaliacao" value="<?= escapar($csrfAvaliacao) ?>">

                                                <input type="hidden" name="id_compra" value="<?= (int) $pedido['id'] ?>">

                                                <input type="hidden" name="id_avaliacao" value="<?= (int) $pedido['id_avaliacao'] ?>">

                                                <input type="hidden" name="filtro_retorno" value="<?= escapar($filtro) ?>">

                                                <input type="hidden" name="pagina_retorno" value="<?= (int) $pagina ?>">

                                                <input type="hidden" name="MAX_FILE_SIZE" value="2097152">

                                                <label class="avl-label" for="avl-nome-edit-<?= (int) $pedido['id'] ?>">Nome para exibição <span class="avl-opcional">(opcional)</span></label>

                                                <input class="avl-input-texto" id="avl-nome-edit-<?= (int) $pedido['id'] ?>" type="text" name="nome_publico" maxlength="80" value="<?= escapar($pedido['nome_publico_avaliacao'] ?? '') ?>" placeholder="Como deseja ser identificado?">

                                                <span class="avl-ajuda">Deixe vazio para aparecer como Leitor(a) verificado(a). Não use dados pessoais.</span>

                                                <label class="avl-label" for="avl-nome-<?= (int) $pedido['id'] ?>">Nome para exibição <span class="avl-opcional">(opcional)</span></label>

                                    <input class="avl-input-texto" type="text" id="avl-nome-<?= (int) $pedido['id'] ?>" name="nome_publico" maxlength="80" placeholder="Como deseja ser identificado?">

                                    <span class="avl-ajuda">Se ficar vazio, sua avaliação aparecerá como Leitor(a) verificado(a).</span>

                                    <fieldset class="avl-nota-fieldset">

                                                    <legend>Sua nota <span class="avl-obrigatorio">*</span></legend>

                                                    <div class="avl-estrelas-selecao">

                                                        <?php for ($estrela = 5; $estrela >= 1; $estrela--): ?>

                                                            <input type="radio" name="nota" id="avl-edit-nota-<?= (int) $pedido['id'] ?>-<?= $estrela ?>" value="<?= $estrela ?>" <?= $notaPublicada === $estrela ? 'checked' : '' ?> required>

                                                            <label for="avl-edit-nota-<?= (int) $pedido['id'] ?>-<?= $estrela ?>" title="<?= $estrela ?> estrelas"><span aria-hidden="true">★</span><span class="avl-sr-only"><?= $estrela ?> estrelas</span></label>

                                                        <?php endfor; ?>

                                                    </div>

                                                </fieldset>

                                                <label class="avl-label" for="avl-edit-descricao-<?= (int) $pedido['id'] ?>">Sua avaliação <span class="avl-obrigatorio">*</span></label>

                                                <textarea id="avl-edit-descricao-<?= (int) $pedido['id'] ?>" name="descricao" rows="4" minlength="10" maxlength="1500" required><?= escapar($pedido['descricao_avaliacao'] ?? '') ?></textarea>

                                                <span class="avl-ajuda">Entre 10 e 1.500 caracteres.</span>

                                                <?php if ($idsFotos): ?>

                                                    <span class="avl-label">Fotos já publicadas</span>

                                                    <div class="avl-fotos-existentes">

                                                        <?php foreach ($idsFotos as $indiceFoto => $idFoto): ?>

                                                            <label class="avl-foto-existente">

                                                                <img src="fotoAvaliacao.php?id=<?= $idFoto ?>" alt="Foto <?= $indiceFoto + 1 ?> da sua avaliação" loading="lazy">

                                                                <span><input class="avl-manter-foto" type="checkbox" name="manter_fotos[]" value="<?= $idFoto ?>" checked> Manter foto</span>

                                                            </label>

                                                        <?php endforeach; ?>

                                                    </div>

                                                    <span class="avl-ajuda">Desmarque as fotos que deseja remover ao salvar.</span>

                                                <?php endif; ?>

                                                <label class="avl-label" for="avl-edit-foto-<?= (int) $pedido['id'] ?>">Adicionar novas fotos <span class="avl-opcional">(opcional)</span></label>

                                                <input class="avl-input-foto" id="avl-edit-foto-<?= (int) $pedido['id'] ?>" type="file" name="fotos[]" multiple accept="image/jpeg,image/png,image/webp">

                                                <span class="avl-ajuda">Até cinco imagens ao todo, com máximo de 2 MB por foto.</span>

                                                <span class="avl-contador-fotos" aria-live="polite"></span>

                                                <div class="avl-preview" aria-label="Prévia de novas fotos" hidden></div>

                                                <p class="avl-aviso-upload" role="alert" hidden></p>

                                                <button class="avl-botao-enviar" type="submit">Salvar alterações <span aria-hidden="true">↗</span></button>

                                            </form>

                                        </details>

                                    <?php endif; ?>

                                    <form method="post" action="excluirMinhaAvaliacao.php" class="avl-form-excluir" onsubmit="return confirm('Excluir permanentemente sua avaliação e todas as fotos?');">

                                        <input type="hidden" name="csrf_avaliacao" value="<?= escapar($csrfAvaliacao) ?>">

                                        <input type="hidden" name="id_avaliacao" value="<?= (int) $pedido['id_avaliacao'] ?>">

                                        <input type="hidden" name="id_compra" value="<?= (int) $pedido['id'] ?>">

                                        <input type="hidden" name="filtro_retorno" value="<?= escapar($filtro) ?>">

                                        <input type="hidden" name="pagina_retorno" value="<?= (int) $pagina ?>">

                                        <button class="avl-botao-excluir" type="submit">Excluir avaliação</button>

                                    </form>

                                </div>

                            </section>

                        <?php elseif ($podeAvaliar): ?>

                            <details class="avl-painel">

                                <summary>

                                    <span class="avl-summary-esquerda"><span class="avl-icone">★</span><span>

                                        <strong>Avalie sua leitura</strong>

                                        <small>O livro chegou? Conte sua experiência e adicione até 5 fotos.</small>

                                    </span></span>

                                    <span class="avl-summary-seta" aria-hidden="true">＋</span>

                                </summary>

                                <form class="avl-form" method="post" action="salvarAvaliacao.php" enctype="multipart/form-data">

                                    <input type="hidden" name="csrf_avaliacao" value="<?= escapar($csrfAvaliacao) ?>">

                                    <input type="hidden" name="id_compra" value="<?= (int) $pedido['id'] ?>">

                                    <input type="hidden" name="filtro_retorno" value="<?= escapar($filtro) ?>">

                                    <input type="hidden" name="pagina_retorno" value="<?= (int) $pagina ?>">

                                    <input type="hidden" name="MAX_FILE_SIZE" value="2097152">

                                    <fieldset class="avl-nota-fieldset">

                                        <legend>Sua nota <span class="avl-obrigatorio">*</span></legend>

                                        <div class="avl-estrelas-selecao">

                                            <?php for ($estrela = 5; $estrela >= 1; $estrela--): ?>

                                                <input type="radio" name="nota" id="avl-nota-<?= (int) $pedido['id'] ?>-<?= $estrela ?>" value="<?= $estrela ?>" required>

                                                <label for="avl-nota-<?= (int) $pedido['id'] ?>-<?= $estrela ?>"

                                                       title="<?= $estrela ?> <?= $estrela === 1 ? 'estrela' : 'estrelas' ?>">

                                                    <span aria-hidden="true">★</span>

                                                    <span class="avl-sr-only"><?= $estrela ?> <?= $estrela === 1 ? 'estrela' : 'estrelas' ?></span>

                                                </label>

                                            <?php endfor; ?>

                                        </div>

                                        <p class="avl-ajuda">Selecione de 1 a 5 estrelas.</p>

                                    </fieldset>

                                    <label class="avl-label" for="avl-descricao-<?= (int) $pedido['id'] ?>">

                                        Sua avaliação <span class="avl-obrigatorio">*</span>

                                    </label>

                                    <textarea id="avl-descricao-<?= (int) $pedido['id'] ?>" name="descricao"

                                              rows="4" minlength="10" maxlength="1500" required

                                              placeholder="Como foi a leitura? O que mais gostou no livro?"></textarea>

                                    <span class="avl-ajuda">Entre 10 e 1.500 caracteres.</span>

                                    <label class="avl-label" for="avl-foto-<?= (int) $pedido['id'] ?>">

                                        Fotos do livro <span class="avl-opcional">(opcional)</span>

                                    </label>

                                    <input class="avl-input-foto" type="file" id="avl-foto-<?= (int) $pedido['id'] ?>"

                                           name="fotos[]" multiple accept="image/jpeg,image/png,image/webp">

                                    <span class="avl-ajuda">Escolha até 5 imagens JPG, PNG ou WebP de até 2 MB cada (10 MB no total). É possível adicionar mais e remover fotos antes de publicar.</span>

                                    <span class="avl-contador-fotos" aria-live="polite">0 de 5 fotos selecionadas</span>

                                    <div class="avl-preview" aria-label="Prévia das fotos selecionadas" hidden></div>

                                    <p class="avl-aviso-upload" role="alert" hidden></p>

                                    <button class="avl-botao-enviar" type="submit">Enviar avaliação <span aria-hidden="true">↗</span></button>

                                </form>

                            </details>

                        <?php endif; ?>

                        <details class="pedido-detalhes">
                            <summary>Detalhes do pedido <span aria-hidden="true" class="seta-detalhes">↗</span></summary>
                            <div class="detalhes-grade">
                                <div>
                                    <span class="detalhe-superior">PAGAMENTO</span>
                                    <strong><?= escapar($rotuloPg) ?></strong>
                                    <p><?= escapar($detalhePg) ?></p>
                                </div>
                                <div>
                                    <span class="detalhe-superior">ANDAMENTO DO PEDIDO</span>
                                    <strong><?= escapar($rotuloEntrega) ?></strong>
                                    <p><?= escapar($detalheEntrega) ?></p>
                                </div>
                                <?php if (!empty($pedido['codigo_rastreio'])): ?>
                                    <div class="rastreio-cliente">
                                        <span class="detalhe-superior">CÓDIGO DE RASTREIO</span>
                                        <strong><?= escapar($pedido['codigo_rastreio']) ?></strong>
                                        <p>Use este código no site da transportadora responsável pela entrega.</p>
                                        <?php if ($pedido['enviado_em']): ?>
                                            <p>Enviado em: <?= escapar(formatarData($pedido['enviado_em'])) ?></p>
                                        <?php endif; ?>
                                        <?php if ($pedido['entregue_em']): ?>
                                            <p>Entregue em: <?= escapar(formatarData($pedido['entregue_em'])) ?></p>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($pedido['tem_nota_fiscal'])): ?>
                                    <div class="rastreio-cliente">
                                        <span class="detalhe-superior">NOTA FISCAL</span>
                                        <strong>Nota fiscal disponível</strong>
                                        <p>O documento fiscal deste pedido está disponível em PDF.</p>
                                        <p><a href="notaFiscal.php?id=<?= (int) $pedido['id'] ?>&amp;download=1">Baixar nota fiscal (PDF) ↓</a></p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </details>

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

    <!-- Rodapé original do index.php, com links relativos à página Meus Pedidos. -->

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
