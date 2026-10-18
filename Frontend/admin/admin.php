<?php
session_start();
header('Cache-Control: private, no-store');

/**
 * Converte texto em HTML seguro.
 */
function escapar(string $valor): string
{
    return htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Exibe apenas parte do e-mail, como no index.php da editora.
 * O valor original em $_SESSION['email'] não é alterado.
 */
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

// ==========================================================
// SEGURANÇA — APENAS USUÁRIOS LOGADOS E ADMINISTRADORES
// ==========================================================
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit();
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

    <title>Painel administrativo — Editora Brico</title>

    <link rel="icon" type="image/png" href="../../faviconPreto.png" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" href="../../faviconBranco.png" media="(prefers-color-scheme: dark)">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="header-index-admin.css?v=3">
</head>
<body class="pagina-admin" id="topo-pagina">

    <!-- ======================================================
         CABEÇALHO — MESMO PADRÃO DAS OUTRAS PÁGINAS
    ======================================================= -->
    <header class="header">
    <div class="logo-header">
        <a href="../../index.php" aria-label="Página inicial da Editora Bricô">
            <img src="../../isotipoPreto.png" alt="Editora Bricô" draggable="false">
        </a>
    </div>

    <nav class="menu-principal" aria-label="Navegação principal">
        <a href="../../index.php#livros">livros</a>
        <a href="../sobrenos/sobreNos.php">sobre</a>
        <a href="../../index.php#contato">contato</a>
        <a href="../pedidos/meusPedidos.php">Meus pedidos</a>
        <a href="../autores/autores.php">autores</a>
    </nav>

    <div class="header-direita">
        <span class="login-header">olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION['email'] ?? '')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        <a href="admin.php" class="login-header" aria-current="page">painel</a>
    </div>
</header>

    <!-- ======================================================
         ÁREA ADMINISTRATIVA
    ======================================================= -->
    <main class="admin-container admin-conteudo" id="conteudo">
        <div class="admin-retorno">
            <a href="../../index.php" class="voltar-header">← voltar à página inicial</a>
        </div>

        <section class="admin-intro" aria-labelledby="titulo-admin">
            <span class="admin-label">administração / visão geral</span>

            <div class="intro-flex">
                <div>
                    <h1 id="titulo-admin">painel <em>administrativo.</em></h1>
                    <p>
                        Organize autores e publicações, acompanhe as compras e gerencie
                        as solicitações de cancelamento da Editora Brico.
                    </p>
                </div>
                <span class="edicao" aria-hidden="true">BRICÔ. / GESTÃO</span>
            </div>
        </section>

        <div class="menu-cabecalho">
            <h2>áreas de gerenciamento</h2>
            <span>SELECIONE UMA OPÇÃO / 01—05</span>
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
        </nav>

        <div class="admin-rodape-conteudo">
            <span>EDITORA BRICÔ. / ACESSO ADMINISTRATIVO</span>
            <a href="../../index.php">visitar o site <span aria-hidden="true">↗</span></a>
        </div>
    </main>

    <!-- ======================================================
         RODAPÉ — MESMO PADRÃO DAS PÁGINAS ADMINISTRATIVAS
    ======================================================= -->
    <footer class="rodape-site" id="contato">
        <div class="rodape-superior">
            <div class="rodape-coluna">
                <span class="rodape-titulo">navegue</span>
                <a href="../../index.php#livros">livros</a>
                <a href="../sobrenos/sobreNos.php">sobre</a>
                <a href="../../index.php#contato">contato</a>
                <a href="../pedidos/meusPedidos.php">meus pedidos</a>
                <a href="../autores/autores.php">autores</a>
            </div>
            <div class="rodape-coluna">
                <span class="rodape-titulo">administração</span>
                <a href="admin.php">painel</a>
                <a href="cadastrarLivro.php">cadastrar livro</a>
                <a href="cadastrarAutor.php">cadastrar autores</a>
                <a href="excluirLivro.php">gerenciar livros</a>
                <a href="compras.php">compras</a>
                <a href="cancelamentos.php?origem=admin">cancelamentos</a>
            </div>
            <a href="#topo-pagina" class="rodape-voltar">voltar ao topo ↑</a>
        </div>
        <div class="rodape-marca">
            <img src="../../logoBranco.png" alt="Editora Brico" loading="lazy">
        </div>
        <div class="rodape-final">
            <span>© <?= date('Y') ?> bricô. editora</span>
            <span>todos os direitos reservados</span>
        </div>
    </footer>
</body>
</html>
