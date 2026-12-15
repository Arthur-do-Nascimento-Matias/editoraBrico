<?php

session_start();



// Mesma apresentação do e-mail usada no index.php e nas páginas administrativas.

function mascararEmail(string $email): string

{

    $partes = explode('@', trim($email), 2);

    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {

        return '***';

    }



    [$nome, $dominio] = $partes;

    $caracteres = preg_split('//u', $nome, -1, PREG_SPLIT_NO_EMPTY);

    if (!$caracteres) return '***';



    $visiveis = min(4, (int) floor(count($caracteres) / 2));

    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;

}



// =========================================================

// ACESSO E FUNÇÕES AUXILIARES

// =========================================================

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



function dinheiro($valor): string

{

    return 'R$ ' . number_format((float) $valor, 2, ',', '.');

}



function dataBr($valor): string

{

    if (!$valor) return '—';

    try {

        return (new DateTimeImmutable((string) $valor))->format('d/m/Y H:i');

    } catch (Throwable $ex) {

        return '—';

    }

}



function statusCancelamento($status): string

{

    return [

        'SOLICITADO' => 'Aguardando análise',

        'PROCESSANDO' => 'Processando reembolso',

        'REEMBOLSADO' => 'Reembolsado',

        'RECUSADO' => 'Recusado'

    ][$status] ?? str_replace('_', ' ', (string) $status);

}



// =========================================================

// VERIFICAÇÃO DE ADMINISTRADOR

// =========================================================

$idAdmin = (int) $_SESSION['id'];

$stmt = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');

$stmt->bind_param('i', $idAdmin);

$stmt->execute();

$admin = $stmt->get_result()->fetch_assoc();

$stmt->close();



if (!$admin || (int) $admin['adm'] !== 1) {

    http_response_code(403);

    exit('Acesso negado.');

}



// =========================================================

// TOKEN, MENSAGENS E FILTRO

// =========================================================

if (empty($_SESSION['csrf_compras_admin'])) {

    $_SESSION['csrf_compras_admin'] = bin2hex(random_bytes(32));

}

// Preserva a página pela qual o administrador chegou aos cancelamentos.
// Somente duas origens são admitidas: painel ou gerenciamento de compras.
$origemRecebida = $_GET['origem'] ?? null;
$origemCancelamentos = 'admin';

if (is_string($origemRecebida) && in_array($origemRecebida, ['admin', 'compras'], true)) {
    $origemCancelamentos = $origemRecebida;
} else {
    // Compatível com links antigos que ainda não incluem ?origem=...
    $referencia = parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH);
    $paginaAnterior = is_string($referencia) ? basename($referencia) : '';

    if ($paginaAnterior === 'compras.php') {
        $origemCancelamentos = 'compras';
    } elseif (in_array($paginaAnterior, ['cancelamentos.php', 'processarCancelamento.php'], true)) {
        // Preserva a origem ao retornar do processamento ou navegar em links antigos.
        $origemSalva = $_SESSION['origem_cancelamentos'] ?? null;
        if (in_array($origemSalva, ['admin', 'compras'], true)) {
            $origemCancelamentos = $origemSalva;
        }
    }
}

$_SESSION['origem_cancelamentos'] = $origemCancelamentos;

$csrf = $_SESSION['csrf_compras_admin'];



$flash = $_SESSION['flash_admin_cancelamento'] ?? null;

unset($_SESSION['flash_admin_cancelamento']);



$filtro = (string) ($_GET['filtro'] ?? 'abertos');

if (!in_array($filtro, ['abertos', 'todos'], true)) {

    $filtro = 'abertos';

}



// =========================================================

// CONSULTA DAS SOLICITAÇÕES — LÓGICA ORIGINAL PRESERVADA

// =========================================================

$pedidos = [];

$erro = false;



try {

    $condicao = $filtro === 'abertos'

        ? "WHERE sc.status IN ('SOLICITADO', 'PROCESSANDO')"

        : '';



    $sql = "SELECT sc.*, c.data_compra, c.total, c.status AS entrega,

                   c.status_pagamento, u.email AS comprador_email,

                   COALESCE(l.titulo, 'Livro indisponível') AS titulo

            FROM solicitacoes_cancelamento sc

            INNER JOIN compras c ON c.id = sc.id_compra

            INNER JOIN usuarios u ON u.id = sc.id_usuario

            LEFT JOIN livro l ON l.id = c.id_livro

            {$condicao}

            ORDER BY CASE

                WHEN sc.status = 'SOLICITADO' THEN 0

                WHEN sc.status = 'PROCESSANDO' THEN 1

                ELSE 2

            END,

            sc.solicitado_em ASC

            LIMIT 100";



    $resultado = $mysqli->query($sql);

    while ($pedido = $resultado->fetch_assoc()) {

        $pedidos[] = $pedido;

    }

    $resultado->free();

} catch (Throwable $ex) {

    $erro = true;

    error_log('Listagem cancelamentos: ' . $ex->getMessage());

}



// Contagem apenas das solicitações exibidas (a consulta retorna até 100).

$resumo = [

    'total' => count($pedidos),

    'solicitados' => 0,

    'processando' => 0,

    'encerrados' => 0

];



foreach ($pedidos as $pedido) {

    if ($pedido['status'] === 'SOLICITADO') {

        $resumo['solicitados']++;

    } elseif ($pedido['status'] === 'PROCESSANDO') {

        $resumo['processando']++;

    } else {

        $resumo['encerrados']++;

    }

}

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#faf6ec">



    <title>Solicitações de cancelamento — Editora Brico</title>



    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">

<link rel="stylesheet" href="compras.css">

    <link rel="stylesheet" href="cancelamentos.css">



    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">

    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">

    <link rel="stylesheet" href="header-index-admin.css?v=3">
</head>

<body id="topo-pagina" class="pagina-admin pagina-cancelamentos">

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

    <div class="voltar">

        <?php if ($origemCancelamentos === 'compras'): ?>
            <a href="compras.php">← voltar para gerenciar compras</a>
            <a href="admin.php">painel administrativo</a>
        <?php else: ?>
            <a href="admin.php">← voltar ao painel administrativo</a>
            <a href="compras.php">gerenciar compras</a>
        <?php endif; ?>

    </div>



    <section class="intro" aria-labelledby="titulo-pagina">

        <div class="rotulo">ADMINISTRAÇÃO / REEMBOLSOS</div>

        <div class="intro-flex">

            <div>

                <h1 id="titulo-pagina">Solicitações de <em>cancelamento.</em></h1>

                <p>A aprovação solicita o reembolso integral ao Mercado Pago. Confira os dados do pedido antes de aprovar. O status financeiro só muda após a confirmação do reembolso.</p>

            </div>

            <div class="edicao">BRICÔ. / GESTÃO</div>

        </div>

    </section>



    <section class="resumo" aria-label="Resumo das solicitações exibidas">

        <div><span>EXIBIDAS NA LISTAGEM</span><strong><?= $resumo['total'] ?></strong></div>

        <div><span>AGUARDANDO ANÁLISE</span><strong><?= $resumo['solicitados'] ?></strong></div>

        <div><span>EM PROCESSAMENTO</span><strong><?= $resumo['processando'] ?></strong></div>

        <div><span>ENCERRADAS</span><strong><?= $resumo['encerrados'] ?></strong></div>

    </section>



    <?php if ($flash): ?>

        <div class="mensagem mensagem-<?= e($flash['tipo'] ?? '') ?>" role="status">

            <?= e($flash['mensagem'] ?? '') ?>

        </div>

    <?php endif; ?>



    <div class="lista-topo">

        <div>

            <span class="rotulo">ACOMPANHAMENTO</span>

            <h2>Pedidos com cancelamento</h2>

        </div>

        <p>Até 100 solicitações por listagem</p>

    </div>



    <nav class="filtros" aria-label="Filtrar solicitações de cancelamento">

        <a href="?filtro=abertos&amp;origem=<?= e($origemCancelamentos) ?>" class="<?= $filtro === 'abertos' ? 'ativo' : '' ?>" <?= $filtro === 'abertos' ? 'aria-current="page"' : '' ?>>

            Aguardando decisão / confirmação

        </a>

        <a href="?filtro=todos&amp;origem=<?= e($origemCancelamentos) ?>" class="<?= $filtro === 'todos' ? 'ativo' : '' ?>" <?= $filtro === 'todos' ? 'aria-current="page"' : '' ?>>

            Histórico completo

        </a>

    </nav>



    <?php if ($erro): ?>

        <div class="vazio" role="alert">Erro ao consultar solicitações. Verifique a migração SQL.</div>

    <?php elseif (!$pedidos): ?>

        <div class="vazio">Nenhuma solicitação encontrada para este filtro.</div>

    <?php else: ?>

        <div class="pedidos">

            <?php foreach ($pedidos as $pedido): ?>

                <?php

                    $idCompra = (int) $pedido['id_compra'];

                    $idSolicitacao = (int) $pedido['id'];

                    $status = (string) $pedido['status'];

                    $statusCss = strtolower(preg_replace('/[^A-Z_]/', '', strtoupper($status)));

                ?>

                <article class="pedido" id="pedido-<?= $idCompra ?>">

                    <div class="pedido-cabecalho">

                        <div class="identidade">

                            <span class="selo">PEDIDO</span>

                            <strong>#<?= $idCompra ?></strong>

                            <time datetime="<?= e($pedido['solicitado_em']) ?>">

                                Solicitado em <?= e(dataBr($pedido['solicitado_em'])) ?>

                            </time>

                        </div>

                        <div class="etiquetas">

                            <span class="etiqueta status-<?= e($statusCss) ?>">

                                <?= e(statusCancelamento($status)) ?>

                            </span>

                        </div>

                    </div>



                    <div class="pedido-conteudo">

                        <div class="detalhes">

                            <span class="subtitulo">LIVRO</span>

                            <h3><?= e($pedido['titulo']) ?></h3>



                            <div class="dados-pedido">

                                <div>

                                    <span>COMPRADOR</span>

                                    <strong><?= e($pedido['comprador_email']) ?></strong>

                                </div>

                                <div>

                                    <span>VALOR DA COMPRA</span>

                                    <strong><?= e(dinheiro($pedido['total'])) ?></strong>

                                </div>

                                <div>

                                    <span>PAGAMENTO</span>

                                    <strong><?= e($pedido['status_pagamento']) ?></strong>

                                </div>

                                <div>

                                    <span>ENTREGA</span>

                                    <strong><?= e($pedido['entrega']) ?></strong>

                                </div>

                            </div>



                            <div class="motivo-container">

                                <span class="subtitulo">MOTIVO DO CANCELAMENTO</span>

                                <blockquote class="motivo"><?= nl2br(e($pedido['motivo'])) ?></blockquote>

                            </div>



                            <?php if (!empty($pedido['admin_observacao'])): ?>

                                <div class="justificativa">

                                    <span class="subtitulo">JUSTIFICATIVA DA RECUSA</span>

                                    <p><?= e($pedido['admin_observacao']) ?></p>

                                </div>

                            <?php endif; ?>



                            <?php if (!empty($pedido['ultimo_erro'])): ?>

                                <div class="aviso aviso-erro" role="alert">

                                    <?= e($pedido['ultimo_erro']) ?>

                                </div>

                            <?php endif; ?>

                        </div>



                        <div class="operacoes">

                            <span class="subtitulo">GERENCIAR SOLICITAÇÃO</span>



                            <?php if ($status === 'SOLICITADO'): ?>

                                <p class="texto-operacao">Analise o motivo antes de autorizar o reembolso.</p>



                                <form

                                    method="post"

                                    action="processarCancelamento.php"

                                    class="form-status"

                                    onsubmit="return confirm('Aprovar o cancelamento e solicitar o REEMBOLSO INTEGRAL desta compra?');"

                                >

                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">

                                    <input type="hidden" name="id_compra" value="<?= $idCompra ?>">

                                    <button type="submit" class="botao" name="acao" value="aprovar">

                                        Aprovar e reembolsar <span aria-hidden="true">→</span>

                                    </button>

                                </form>



                                <form method="post" action="processarCancelamento.php" class="form-status form-recusa">

                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">

                                    <input type="hidden" name="id_compra" value="<?= $idCompra ?>">

                                    <label for="observacao-<?= $idSolicitacao ?>">Justificativa para recusar</label>

                                    <textarea

                                        id="observacao-<?= $idSolicitacao ?>"

                                        name="observacao"

                                        minlength="10"

                                        maxlength="500"

                                        required

                                        rows="4"

                                        placeholder="Explique o motivo da recusa (mínimo de 10 caracteres)"

                                    ></textarea>

                                    <button type="submit" class="botao secundario" name="acao" value="recusar">

                                        Recusar solicitação <span aria-hidden="true">→</span>

                                    </button>

                                </form>



                            <?php elseif ($status === 'PROCESSANDO'): ?>

                                <p class="aviso">Ainda não há confirmação definitiva do reembolso. O pedido permanece bloqueado para envio.</p>



                                <form

                                    method="post"

                                    action="processarCancelamento.php"

                                    class="form-status"

                                    onsubmit="return confirm('Consultar e retomar usando a mesma chave de idempotência?');"

                                >

                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">

                                    <input type="hidden" name="id_compra" value="<?= $idCompra ?>">

                                    <button type="submit" class="botao" name="acao" value="verificar">

                                        Verificar Mercado Pago <span aria-hidden="true">→</span>

                                    </button>

                                </form>



                            <?php else: ?>

                                <p class="aviso <?= $status === 'REEMBOLSADO' ? 'fim' : 'aviso-recusado' ?>">

                                    <?= $status === 'REEMBOLSADO'

                                        ? 'Solicitação encerrada. Reembolso confirmado.'

                                        : 'Solicitação encerrada. Recusada pelo administrador.' ?>

                                </p>

                            <?php endif; ?>

                        </div>

                    </div>

                </article>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>



    <div class="rodape-apoio">

        Os pedidos só devem prosseguir para envio após a análise das solicitações pendentes. A confirmação definitiva do reembolso depende do retorno do Mercado Pago.

    </div>

</main>



</body>

</html>
