<?php

session_start();

include(__DIR__ . "/../../Backend/conexao.php");

/*
 * Usuário precisa estar logado
 */
if (!isset($_SESSION["id"])) {
    header("Location: ../login/login.php");
    exit();
}

$idUsuario = $_SESSION["id"];

/*
 * Confirma no banco se é administrador
 */
$stmt = $mysqli->prepare(
    "SELECT adm FROM usuarios WHERE id = ? LIMIT 1"
);

$stmt->bind_param("i", $idUsuario);
$stmt->execute();

$resultado = $stmt->get_result();
$usuario = $resultado->fetch_assoc();

if (!$usuario || $usuario["adm"] != 1) {
    http_response_code(403);
    exit("Acesso negado.");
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

    <title>Painel administrativo — Editora Brico</title>

    <link
        rel="stylesheet"
        href="admin.css"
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

            <a
                href="../../index.php"
                class="voltar-header"
            >
                voltar
            </a>

    </header>


    <main class="admin-container">

        <section class="admin-intro">

            <span class="admin-label">
                administração
            </span>

            <h1>
                painel administrativo
            </h1>

            <p>
                Gerencie os livros e as compras da Editora Brico.
            </p>

        </section>


        <section class="admin-menu">

            <a
                href="cadastrarLivro.php"
                class="admin-card"
            >

                <span class="admin-number">
                    01
                </span>

                <div class="admin-card-content">

                    <h2>
                        cadastrar livro
                    </h2>

                    <p>
                        Adicione um novo livro ao catálogo.
                    </p>

                </div>

                <span class="admin-arrow">
                    →
                </span>

            </a>


            <a
                href="excluirLivro.php"
                class="admin-card"
            >

                <span class="admin-number">
                    02
                </span>

                <div class="admin-card-content">

                    <h2>
                        gerenciar livros
                    </h2>

                    <p>
                        Visualize e exclua livros do catálogo.
                    </p>

                </div>

                <span class="admin-arrow">
                    →
                </span>

            </a>


            <a
                href="compras.php"
                class="admin-card"
            >

                <span class="admin-number">
                    03
                </span>

                <div class="admin-card-content">

                    <h2>
                        gerenciar compras
                    </h2>

                    <p>
                        Consulte compras e atualize seus status.
                    </p>

                </div>

                <span class="admin-arrow">
                    →
                </span>

            </a>

        </section>


        <a
            href="../../index.php"
            class="voltar"
        >
            ← voltar para a página inicial
        </a>

    </main>


    <footer class="footer">

        <div class="footer-conteudo">

            <div>

                <strong>bricô.</strong>

                <p>
                    histórias que encontram pessoas.
                </p>

            </div>

            <div>

                <span class="footer-titulo">
                    navegação
                </span>

                <a href="../../index.php">
                    início
                </a>

                <a href="../../index.php#livros">
                    livros
                </a>

                <a href="../sobrenos/sobreNos.php">
                    sobre nós
                </a>

            </div>

        </div>

        <div class="footer-bottom">

            <span>
                editora bricô © 2026
            </span>

            <span>
                painel administrativo
            </span>

        </div>

    </footer>

</body>

</html>
