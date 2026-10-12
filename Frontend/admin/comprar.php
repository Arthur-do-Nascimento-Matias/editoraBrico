<?php

session_start();

include __DIR__ . "/../../Backend/conexao.php";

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

/* =====================================================*

*   PEGA O ID DO LIVRO*

*===================================================== */

$idLivro = $_GET["id"] ?? null;

if (!$idLivro || !is_numeric($idLivro)) {

    die("Livro inválido.");

}

/* =====================================================*

*   BUSCA O LIVRO*

*===================================================== */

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

    <link rel="stylesheet" href="comprar-descricao.css">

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

<!-- =====================================================*

*     HEADER*

*====================================================== -->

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

        <a href="../sobrenos/sobreNos.php">

            sobre

        </a>

        <a href="#contato">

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

        <?php endif; ?>
    </div>

</header>

<!-- =====================================================*

*     CONTEÚDO*

*====================================================== -->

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

        <!-- =================================================*

*             CAPA*

*        ================================================== -->

        <div class="area-capa">

            <div class="zoomLivro">

                <img

                    id="capaLivro"

                    src="../../Backend/capa.php?id=<?= $livro["id"] ?>"

                    alt="Capa de <?= htmlspecialchars($livro["titulo"]) ?>"

                    draggable="false"

                >

            </div>

        </div>

        <!-- =================================================*

*             INFORMAÇÕES*

*        ================================================== -->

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

<!-- =================================================*

*                 COMPRAR*

*            ================================================== -->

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

                        Pix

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

                <div>

                    <strong class="arrependimento">

                        Em caso de arrependimento a compra poderá ser cancelada pelo site se o pedido ainda estiver em preparação. Caso contrário entre em contato com a editora.

                    </strong>

                </div>

            </div>

        </div>

    </section>

    <!-- Descrição da obra, abaixo da capa e das informações de compra -->
    <?php if (trim((string)($livro["descricao"] ?? "")) !== ""): ?>
        <section class="sinopse-livro" aria-labelledby="titulo-sinopse">
            <div class="sinopse-cabecalho">
                <span class="sinopse-rotulo">EDITORA BRICÔ. / PUBLICAÇÃO</span>
                <h2 id="titulo-sinopse">sobre o livro<span class="sinopse-ponto">.</span></h2>
            </div>
            <div class="sinopse-conteudo">
                <p class="sinopse-texto"><?= nl2br(htmlspecialchars((string)$livro["descricao"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8")) ?></p>
            </div>
        </section>
    <?php endif; ?>

</main>

<!-- =====================================================*

*     FOOTER*

*====================================================== -->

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

                draggable="false"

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
