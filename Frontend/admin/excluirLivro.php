<?php
session_start();

include(__DIR__ . "/../../Backend/conexao.php");

// Verifica se está logado
if (!isset($_SESSION["id"])) {
    header("Location: ../login/login.php");
    exit();
}

// Verifica se é administrador
$idUsuario = $_SESSION["id"];

$stmtUsuario = $mysqli->prepare(
    "SELECT adm
     FROM usuarios
     WHERE id = ?
     LIMIT 1"
);

$stmtUsuario->bind_param("i", $idUsuario);
$stmtUsuario->execute();

$resultadoUsuario = $stmtUsuario->get_result();
$usuario = $resultadoUsuario->fetch_assoc();

if (!$usuario || $usuario["adm"] != 1) {
    http_response_code(403);
    exit("Acesso negado.");
}


// Busca os livros
$stmtLivros = $mysqli->prepare(
    "SELECT id, titulo, autor, preco
     FROM livro
     ORDER BY id DESC"
);

$stmtLivros->execute();

$resultadoLivros = $stmtLivros->get_result();
?>

<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Gerenciar livros</title>

    <link rel="stylesheet" href="excluirLivro.css">
    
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

    <main class="container">

        <header class="topo">

            <div>
                <span class="subtitulo">ÁREA DO ADMINISTRADOR</span>
                <h1>Gerenciar livros</h1>
                <p>Cadastre e exclua livros da Editora Brico.</p>
            </div>

            <a href="admin.php" class="voltar">
                Voltar
            </a>

        </header>


        <section class="lista">

            <?php if ($resultadoLivros->num_rows === 0): ?>

                <div class="vazio">
                    <h2>Nenhum livro cadastrado</h2>
                    <p>Cadastre um livro para ele aparecer aqui.</p>

                    <a href="cadastrarLivro.php" class="botao">
                        Cadastrar livro
                    </a>
                </div>

            <?php else: ?>

                <?php while ($livro = $resultadoLivros->fetch_assoc()): ?>

                    <article class="livro">

                        <div class="informacoes">

                            <span class="id">
                                #<?= htmlspecialchars($livro["id"]) ?>
                            </span>

                            <h2>
                                <?= htmlspecialchars($livro["titulo"]) ?>
                            </h2>

                            <p class="autor">
                                <?= htmlspecialchars($livro["autor"]) ?>
                            </p>

                            <span class="preco">
                                R$
                                <?= number_format(
                                    $livro["preco"],
                                    2,
                                    ",",
                                    "."
                                ) ?>
                            </span>

                        </div>


                        <form
                            action="excluirLivro.php"
                            method="POST"
                            onsubmit="return confirmarExclusao();"
                        >

                            <input
                                type="hidden"
                                name="id"
                                value="<?= htmlspecialchars($livro["id"]) ?>"
                            >

                            <button
                                type="submit"
                                class="botaoExcluir"
                            >
                                Excluir
                            </button>

                        </form>

                    </article>

                <?php endwhile; ?>

            <?php endif; ?>

        </section>


        <footer>

            <a href="cadastrarLivro.php" class="botao">
                + Cadastrar novo livro
            </a>

            <a href="../../index.php" class="linkInicio">
                Página inicial
            </a>

        </footer>

    </main>


    <script>
        function confirmarExclusao() {
            return confirm(
                "Tem certeza que deseja excluir este livro?\n\nEssa ação não poderá ser desfeita."
            );
        }
    </script>

</body>

</html>
