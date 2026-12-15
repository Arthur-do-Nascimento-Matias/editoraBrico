<?php
session_start();
header('Cache-Control: private, no-store');

/** Converte texto em HTML seguro. */
function escapar(string $valor): string
{
    return htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Exibe apenas parte do e-mail da sessão. */
function mascararEmail(string $email): string
{
    $partes = explode('@', trim($email), 2);
    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {
        return '***';
    }
    [$nome, $dominio] = $partes;
    $caracteres = preg_split('//u', $nome, -1, PREG_SPLIT_NO_EMPTY);
    if (!$caracteres) {
        return '***';
    }
    $visiveis = min(4, (int) floor(count($caracteres) / 2));
    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;
}

// Somente administradores autenticados.
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}
require_once __DIR__ . '/../../Backend/conexao.php';
$idUsuario = (int) $_SESSION['id'];
$stmtUsuario = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmtUsuario->bind_param('i', $idUsuario);
$stmtUsuario->execute();
$usuario = $stmtUsuario->get_result()->fetch_assoc();
$stmtUsuario->close();
if (!$usuario || (int) $usuario['adm'] !== 1) {
    http_response_code(403);
    exit('Acesso negado.');
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#faf6ec">
    <title>Painel administrativo — Editora Bricô</title>
    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="header-index-admin.css?v=3">
</head>
<body class="pagina-admin" id="topo-pagina">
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
        <span class="login-header">olá, <?= escapar(mascararEmail((string) ($_SESSION['email'] ?? ''))) ?></span>
        <a href="admin.php" class="login-header" aria-current="page">painel</a>
        <?php require __DIR__ . '/../login/botaoSair.php'; ?>
    </div>
</header>
<main class="admin-container admin-conteudo" id="conteudo">
    <div class="admin-retorno">
        <a href="../../index.php" class="voltar-header">← voltar à página inicial</a>
    </div>
    <section class="admin-intro" aria-labelledby="titulo-admin">
        <span class="admin-label">administração / visão geral</span>
        <div class="intro-flex">
            <div>
                <h1 id="titulo-admin">Painel <em>administrativo.</em></h1>
                <p>Organize autores, publicações e descontos, acompanhe as compras e gerencie as solicitações de cancelamento da Editora Bricô.</p>
            </div>
            <span class="edicao" aria-hidden="true">BRICÔ. / GESTÃO</span>
        </div>
    </section>
    <div class="menu-cabecalho">
        <h2>Áreas de gerenciamento</h2>
        <span>SELECIONE UMA OPÇÃO / 01—<?= is_file(__DIR__ . '/produtosNuvemshop.php') ? '09' : '08' ?></span>
    </div>
    <nav class="admin-menu" aria-label="Áreas de gerenciamento">
        <a href="cadastrarLivro.php" class="admin-card">
            <span class="admin-number">01</span>
            <div class="admin-card-content">
                <h3>cadastrar livro</h3>
                <p>Cadastre publicações com capa, preço, estoque e informações de envio.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <a href="excluirLivro.php" class="admin-card">
            <span class="admin-number">02</span>
            <div class="admin-card-content">
                <h3>gerenciar livros</h3>
                <p>Consulte o catálogo e exclua títulos quando necessário.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <a href="compras.php" class="admin-card">
            <span class="admin-number">03</span>
            <div class="admin-card-content">
                <h3>gerenciar compras</h3>
                <p>Acompanhe pedidos e atualize os status de preparação e entrega.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <a href="cancelamentos.php?origem=admin" class="admin-card">
            <span class="admin-number">04</span>
            <div class="admin-card-content">
                <h3>cancelamentos e reembolsos</h3>
                <p>Analise solicitações e acompanhe a confirmação dos reembolsos.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <a href="cadastrarAutor.php" class="admin-card">
            <span class="admin-number">05</span>
            <div class="admin-card-content">
                <h3>cadastrar autores</h3>
                <p>Registre escritores, biografias e fotografias diretamente no banco de dados.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <a href="gerenciarAutores.php" class="admin-card">
            <span class="admin-number">06</span>
            <div class="admin-card-content">
                <h3>gerenciar autores</h3>
                <p>Edite biografias e fotografias, consulte os vínculos com livros e exclua autores quando permitido.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <a href="descontos.php" class="admin-card">
            <span class="admin-number">07</span>
            <div class="admin-card-content">
                <h3>gerenciar descontos</h3>
                <p>Ative ou remova promoções percentuais em cada livro do catálogo.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <a href="nuvemshop.php" class="admin-card">
            <span class="admin-number">08</span>
            <div class="admin-card-content">
                <h3>pagamento nuvemshop</h3>
                <p>Vincule cada livro ao produto e à variante da Nuvemshop para liberar o pagamento.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <?php if (is_file(__DIR__ . '/produtosNuvemshop.php')): ?>
        <a href="produtosNuvemshop.php" class="admin-card">
            <span class="admin-number">09</span>
            <div class="admin-card-content">
                <h3>produtos da nuvemshop</h3>
                <p>Consulta direta à API da Nuvemshop, somente leitura: produtos, variantes e IDs.</p>
            </div>
            <span class="admin-arrow" aria-hidden="true">↗</span>
        </a>
        <?php endif; ?>
    </nav>
    <div class="admin-rodape-conteudo">
        <span>EDITORA BRICÔ. / ACESSO ADMINISTRATIVO</span>
        <a href="../../index.php">visitar o site <span aria-hidden="true">↗</span></a>
    </div>
</main>
</body>
</html>
