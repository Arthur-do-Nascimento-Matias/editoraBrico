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

?>

<!DOCTYPE html>
<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Sobre nós | bricô.</title>

    <link
        rel="stylesheet"
        href="sobreNos.css"
    >

    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >

    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap"
        rel="stylesheet"
    >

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

</head>

<body>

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

        <a href="../../index.php#livros">
            livros
        </a>

        <a href="./sobreNos.php">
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


<main>

    <section class="sobre">

        <div class="titulo">

            <span>sobre nós</span>

            <h1>
                histórias que<br>
                encontram pessoas.
            </h1>

        </div>


        <div class="linha"></div>


        <div class="texto">

            <p>
                A Bricô. é uma editora que acredita no poder
                das histórias para aproximar pessoas,
                ideias e diferentes formas de enxergar o mundo.
            </p>

            <p>
                Nosso trabalho nasce da vontade de publicar
                livros que despertem curiosidade, reflexão
                e imaginação.
            </p>

            <p>
                Valorizamos autores, leitores e histórias
                que tenham algo a dizer sobre o presente.
            </p>
            
            <p>
                "Sentimos que, mesmo depois de serem respondidas 
                todas as questões científicas possíveis, os 
                problemas da vida permanecem completamente 
                intactos" - Ludwig Wittgenstein
            </p>

        </div>

    </section>

</main>


<footer id="contato">

    <div class="footer-superior">

        <div class="footer-coluna">

            <span class="footer-titulo">
                navegue
            </span>

            <a href="../../index.php#livros">
                livros
            </a>

            <a href="./sobreNos.php">
                sobre
            </a>

            <a href="../../index.php#contato">
                contato
            </a>

        </div>


        <div class="footer-coluna">

            <span class="footer-titulo">
                atendimento
            </span>

            <a href="mailto:asdafafa@gmail.com">
                asdafafa@gmail.com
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

        <img
            src="../../logoBranco.png"
            alt="bricô. editora"
            draggable="false"
        >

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

</body>
</html>
