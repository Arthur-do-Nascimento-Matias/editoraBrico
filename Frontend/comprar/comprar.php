<?php

session_start();

include __DIR__ . "/../../Backend/conexao.php";


/* =====================================================
   PEGA O ID DO LIVRO
===================================================== */

$idLivro = $_GET["id"] ?? null;


if (!$idLivro || !is_numeric($idLivro)) {

    die("Livro inválido.");

}


/* =====================================================
   BUSCA O LIVRO
===================================================== */

$stmt = $mysqli->prepare("
    SELECT
        id,
        titulo,
        autor,
        preco,
        descricao
    FROM livro
    WHERE id = ?
");


$stmt->bind_param("i", $idLivro);

$stmt->execute();


$resultado = $stmt->get_result();

$livro = $resultado->fetch_assoc();


if (!$livro) {

    die("Livro não encontrado.");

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

    <title>
        <?= htmlspecialchars($livro["titulo"]) ?> | Editora Brico
    </title>


    <link
        rel="stylesheet"
        href="comprar.css"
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

</head>


<body>


<!-- =====================================================
     HEADER
====================================================== -->

<header class="header">

    <div class="logo-header">

        <a href="../../index.php">

            <img
                src="../../isotipoPreto.png"
                alt="Editora Brico"
            >

            <div class="logo-header-text">

                <strong>bricô.</strong>

                <span>
                    editora
                </span>

            </div>

        </a>

    </div>


    <nav class="menu-principal">

        <a href="../../index.php">
            livros
        </a>

        <a href="../sobrenos/sobreNos.html">
            sobre
        </a>

        <a href="#contato">
            contato
        </a>

    </nav>


   <div class="header-direita">

    <span class="botao-pesquisa">
        ⌕
    </span>

    <?php if (!isset($_SESSION["id"])): ?>

        <a
            href="../login/login.php"
            class="login-header"
        >
            entrar
        </a>

    <?php else: ?>

        <span class="login-header">
            olá, <?= htmlspecialchars($_SESSION["email"]) ?>
        </span>

        <?php endif; ?>

        <span class="carrinho">
            ♡
        </span>

        <span class="contador-carrinho">
            0
        </span>

        </div>

</header>


<!-- =====================================================
     CONTEÚDO
====================================================== -->

<main class="conteudo">


    <div class="caminho">

        <a href="../../index.php">
            livros
        </a>

        <span>/</span>

        <span>
            <?= htmlspecialchars($livro["titulo"]) ?>
        </span>

    </div>



    <section class="produto">


        <!-- =================================================
             CAPA
        ================================================== -->

        <div class="area-capa">

            <div class="numero-livro">

                <?= str_pad(
                    $livro["id"],
                    2,
                    "0",
                    STR_PAD_LEFT
                ) ?>

            </div>


            <div class="zoomLivro">

                <img
                    id="capaLivro"
                    src="../../Backend/capa.php?id=<?= $livro["id"] ?>"
                    alt="Capa de <?= htmlspecialchars($livro["titulo"]) ?>"
                >

            </div>

        </div>



        <!-- =================================================
             INFORMAÇÕES
        ================================================== -->

        <div class="descricao">


            <div class="tipo-livro">

                <span>
                    editora bricô.
                </span>

                <span>
                    publicação
                </span>

            </div>


            <h1>

                <?= htmlspecialchars($livro["titulo"]) ?>

            </h1>


            <div class="linha"></div>


            <div class="autor">

                <span>
                    autoria
                </span>

                <strong>

                    <?= htmlspecialchars($livro["autor"]) ?>

                </strong>

            </div>


            <div class="preco-area">

                <span>
                    preço
                </span>

                <h2>

                    R$

                    <?= number_format(
                        $livro["preco"],
                        2,
                        ",",
                        "."
                    ) ?>

                </h2>

            </div>


            <p class="descricao-texto">

                <?= nl2br(
                    htmlspecialchars($livro["descricao"])
                ) ?>

            </p>


            <!-- =================================================
                 COMPRAR
            ================================================== -->

            <form
                action="../endereco/endereco.php"
                method="GET"
            >

                <input
                    type="hidden"
                    name="id"
                    value="<?= $livro["id"] ?>"
                >


                <button
                    type="submit"
                    id="botaoComprar"
                >

                    Comprar agora

                    <span>
                        →
                    </span>

                </button>

            </form>


            <div class="informacoes-compra">

                <div>

                    <span>
                        pagamento
                    </span>

                    <strong>
                        seguro
                    </strong>

                </div>


                <div>

                    <span>
                        envio
                    </span>

                    <strong>
                        para todo o Brasil
                    </strong>

                </div>

            </div>


        </div>

    </section>

</main>



<!-- =====================================================
     FOOTER
====================================================== -->

<footer id="contato">


    <div class="footer-superior">


        <div class="footer-coluna">

            <span class="footer-titulo">
                navegue
            </span>

            <a href="../../index.php">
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
                src="../../isotipoBranco.png"
                alt=""
            >

            <div>

                <strong>
                    bricô.
                </strong>

                <span>
                    editora
                </span>

            </div>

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

<script src="comprar.js"></script>

</body>

</html>
