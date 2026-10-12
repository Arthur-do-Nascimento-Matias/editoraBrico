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

include(__DIR__ . "/Backend/conexao.php");
$stmt = $mysqli->prepare("
    SELECT id, titulo, autor, preco, descricao
    FROM livro
    ORDER BY id DESC
");
$stmt->execute();
$resultadoLivros = $stmt->get_result();
$stmtDestaques = $mysqli->prepare("
    SELECT id, titulo, autor, preco, descricao
    FROM livro
    ORDER BY id DESC
    LIMIT 2
");
$stmtDestaques->execute();
$destaques = $stmtDestaques->get_result();
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >
    <title>Editora Brico</title>
    <link
        rel="icon"
        type="image/png"
        href="faviconPreto.png"
        media="(prefers-color-scheme: light)"
    >
    <link
        rel="icon"
        type="image/png"
        href="faviconBranco.png"
        media="(prefers-color-scheme: dark)"
    >
    <link rel="stylesheet" href="index.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >
    <link
        href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap"
        rel="stylesheet"
    >
</head>
<body>
<!-- =========================================================
     HEADER
========================================================= -->
<header class="header">
    <div class="logo-header">
        <a href="index.php">
            <img
                src="isotipoPreto.png"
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
        <a href="#livros">livros</a>
        <a href="./Frontend/sobrenos/sobreNos.php">
            sobre
        </a>
        <a href="#contato">
            contato
        </a>
        <a href="Frontend/pedidos/meusPedidos.php">
            Meus pedidos
        </a>
    </nav>
    <div class="header-direita">
        <?php if (!isset($_SESSION["id"])): ?>
            <a
                href="Frontend/login/login.php"
                class="login-header"
            >
                entrar
            </a>
        <?php else: ?>
            <span class="login-header">
                olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION["email"] ?? "")), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>
            </span>
            <?php if (isset($_SESSION["adm"]) && $_SESSION["adm"] == 1): ?>
                <a
                    href="Frontend/admin/admin.php"
                    class="login-header"
                >
                    painel
                </a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</header>
<!-- =========================================================
     CONTEÚDO
========================================================= -->
<main>
    <!-- =====================================================
         HERO
    ====================================================== -->
    <section class="hero">
        <div class="hero-imagem">
            <img
                src="./Frontend/imgs/foto-inicio-pedestres.jpg"
                alt="Editora Brico"
                draggable="false"
            >
        </div>
        <div class="hero-marca">
            <div class="marca-grande">
                <img
                    src="logoBranco.png"
                    alt=""
                    draggable="false"
                >
            </div>
        </div>
        <div class="hero-textura">
            <span>
                histórias,
            </span>
            <span>
                pessoas,
            </span>
            <span>
                contemporâneo.
            </span>
        </div>
    </section>
    <!-- =====================================================
         FAIXA
    ====================================================== -->
    <section class="faixa">
        <div class="faixa-conteudo">
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
             <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
            <span>editora bricô</span>
            <b>✹</b>
        </div>
    </section>
    <!-- =====================================================
         DESTAQUES
    ====================================================== -->
    <section class="destaques">
        <div class="destaques-livros">
            <?php while ($livro = $destaques->fetch_assoc()): ?>
                <a
                    href="capa.php?id=<?= $livro["id"] ?>"
                    class="livro-flutuante"
                >
                    <img
                        src="./Backend/capa.php?id=<?= $livro["id"] ?>"
                        alt="<?= htmlspecialchars($livro["titulo"]) ?>"
                        draggable="false"
                    >
                    <div class="tooltip-livro">
                        <?= htmlspecialchars($livro["titulo"]) ?>
                    </div>
                </a>
            <?php endwhile; ?>
        </div>
    </section>
    <!-- =====================================================
         LIVROS
    ====================================================== -->
    <section
        class="secao-livros"
        id="livros"
    >
        <div class="titulo-secao">
            <div>
                <h1>livros</h1>
                <span class="contador-livros">
                    <?php echo $resultadoLivros->num_rows; ?> títulos
                </span>
            </div>
        </div>
        <div class="linha-separadora"></div>
        <?php
        $contador = 0;
        while ($livro = $resultadoLivros->fetch_assoc()):
            $contador++;
        ?>
            <article
                class="livro-item <?php echo $contador % 2 === 0 ? 'livro-invertido' : ''; ?>"
            >
                <div class="capa-livro">
                    <img
                        src="./Backend/capa.php?id=<?= $livro["id"] ?>"
                        alt="Capa de <?= htmlspecialchars($livro["titulo"]) ?>"
                        draggable="false"
                    >
                </div>
                <div class="dados-livro">
                    <div class="autor">
                        <span>autoria</span>
                        <strong>
                            <?= htmlspecialchars($livro["autor"]) ?>
                        </strong>
                    </div>
                    <span class="etiqueta">
                        lançamento
                    </span>
                    <h2>
                        <?= htmlspecialchars($livro["titulo"]) ?>
                    </h2>
                    <h3>
                        <?= htmlspecialchars($livro["descricao"]) ?>
                    </h3>
                    <p class="texto-livro">
                        uma publicação da editora bricô.
                    </p>
                    <a
                        href="/Frontend/comprar/comprar.php?id=<?= $livro["id"] ?>"
                        class="link-livro"
                    >
                        conheça o livro
                        <span>→</span>
                    </a>
                </div>
            </article>
            <div class="linha-separadora"></div>
        <?php endwhile; ?>
    </section>
</main>
<!-- =========================================================
     FOOTER
========================================================= -->
<footer id="contato">
    <div class="footer-superior">
        <div class="footer-coluna">
            <span class="footer-titulo">
                navegue
            </span>
            <a href="#livros">
                livros
            </a>
            <a href="#">
                autores
            </a>
            <a href="#">
                sobre
            </a>
            <a href="#contato">
                contato
            </a>
        </div>
        <div class="footer-coluna">
            <span class="footer-titulo">
                atendimento
            </span>
            <a href="mailto:contato@editorabrico.com">
                [e-mail de contato]
            </a>
            <a href="#">
                [telefone]
            </a>
        </div>
        <div class="footer-coluna">
            <span class="footer-titulo">
                redes
            </span>
            <a href="#">
                instagram
            </a>
        </div>
        <a
            href="#"
            class="voltar-topo"
        >
            voltar ao topo ↑
        </a>
    </div>
    <div class="footer-logo">
        <div class="footer-logo-marca">
            <img
                src="logoBranco.png"
                alt=""
                draggable="false"
            >
        </div>
    </div>
    <div class="footer-final">
        <span>
            © 2026 bricô. editora
        </span>
        <span>
            todos os direitos reservados
        </span>
    </div>
</footer>
<script>
const usuarioEhAdm = <?php
echo (
    isset($_SESSION["id"]) &&
    isset($_SESSION["adm"]) &&
    $_SESSION["adm"] == 1
) ? "true" : "false";
?>;
</script>
<script src="main.js"></script>
</body>
</html>
