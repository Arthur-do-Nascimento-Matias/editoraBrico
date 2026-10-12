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


include(__DIR__ . '/../../Backend/conexao.php');
if (!isset($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit();
}
$idUsuario = $_SESSION['id'];
$stmtUsuario = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmtUsuario->bind_param('i', $idUsuario);
$stmtUsuario->execute();
$resultadoUsuario = $stmtUsuario->get_result();
$usuario = $resultadoUsuario->fetch_assoc();
if (!$usuario || $usuario['adm'] != 1) {
    http_response_code(403);
    exit('Acesso negado.');
}
$stmtLivros = $mysqli->prepare('SELECT id, titulo, autor, preco FROM livro ORDER BY id DESC');
$stmtLivros->execute();
$resultadoLivros = $stmtLivros->get_result();
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Gerenciar livros — Editora Brico</title>
<link rel="stylesheet" href="excluirLivro.css">
<link rel="icon" type="image/png" href="../../faviconPreto.png" media="(prefers-color-scheme: light)">
<link rel="icon" type="image/png" href="../../faviconBranco.png" media="(prefers-color-scheme: dark)">
</head>
<body id="topo-pagina" class="pagina-admin">
<header class="header">
    <div class="logo-header">
        <a href="../../index.php">
            <img
                src="../../isotipoPreto.png"
                alt="Editora Brico"
                draggable="false"
            >
            <div class="logo-header-text">
                <strong>bricô.</strong>
                <span>editora</span>
            </div>
        </a>
    </div>
    <nav class="menu-principal">
        <a href="../../index.php#livros">livros</a>
        <a href="../sobrenos/sobreNos.php">
            sobre
        </a>
        <a href="../../index.php#contato">
            contato
        </a>
        <a href="../pedidos/meusPedidos.php">
            Meus pedidos
        </a>
    </nav>
    <div class="header-direita">
        <?php if (!isset($_SESSION["id"])): ?>
            <a
                href="../login/login.php"
                class="login-header"
            >
                entrar
            </a>
        <?php else: ?>
            <span class="login-header">
                olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION["email"] ?? "")), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>
            </span>
            <?php if (true): ?>
                <a
                    href="admin.php"
                    class="login-header"
                >
                    painel
                </a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</header>
<main class="container admin-conteudo">
<div class="admin-retorno"><a href="admin.php" class="voltar-header">← voltar ao painel</a></div>
<header class="topo">
<div><span class="subtitulo">ADMINISTRAÇÃO / LIVROS</span><h1>Gerenciar livros</h1><p>Cadastre e exclua livros da Editora Brico.</p></div>
<a href="cadastrarLivro.php" class="botao">+ cadastrar livro</a>
</header>
<section class="lista" aria-label="Livros cadastrados">
<?php if ($resultadoLivros->num_rows === 0): ?>
<div class="vazio"><h2>Nenhum livro cadastrado</h2><p>Cadastre um livro para ele aparecer aqui.</p><a href="cadastrarLivro.php" class="botao">Cadastrar livro</a></div>
<?php else: ?>
<?php while ($livro = $resultadoLivros->fetch_assoc()): ?>
<article class="livro">
<div class="informacoes">
<span class="id">#<?= htmlspecialchars($livro['id']) ?></span>
<h2><?= htmlspecialchars($livro['titulo']) ?></h2>
<p class="autor"><?= htmlspecialchars($livro['autor']) ?></p>
<span class="preco">R$ <?= number_format($livro['preco'], 2, ',', '.') ?></span>
</div>
<form action="excluirLivro.php" method="POST" onsubmit="return confirmarExclusao();">
<input type="hidden" name="id" value="<?= htmlspecialchars($livro['id']) ?>">
<button type="submit" class="botaoExcluir">Excluir</button>
</form>
</article>
<?php endwhile; ?>
<?php endif; ?>
</section>
<div class="acoes-lista"><a href="cadastrarLivro.php" class="botao">+ Cadastrar novo livro</a><a href="../../index.php" class="linkInicio">Página inicial</a></div>
</main>
<script>
function confirmarExclusao() {
    return confirm('Tem certeza que deseja excluir este livro?\n\nEssa ação não poderá ser desfeita.');
}
</script>
<footer class="rodape-site" id="contato">
  <div class="rodape-superior">
    <div class="rodape-coluna"><span class="rodape-titulo">navegue</span><a href="../../index.php#livros">livros</a><a href="../sobrenos/sobreNos.php">sobre</a><a href="../../index.php#contato">contato</a><a href="../pedidos/meusPedidos.php">meus pedidos</a></div>
    <div class="rodape-coluna"><span class="rodape-titulo">administração</span><a href="admin.php">painel</a><a href="cadastrarLivro.php">cadastrar livro</a><a href="excluirLivro.php">gerenciar livros</a><a href="compras.php">compras</a></div>
    <a href="#topo-pagina" class="rodape-voltar">voltar ao topo ↑</a>
  </div>
  <div class="rodape-marca"><img src="../../logoBranco.png" alt="Editora Brico" loading="lazy"></div>
  <div class="rodape-final"><span>© <?= date('Y') ?> bricô. editora</span><span>todos os direitos reservados</span></div>
</footer>
</body>
</html>
