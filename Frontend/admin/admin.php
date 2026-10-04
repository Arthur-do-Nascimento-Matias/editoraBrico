<?php

session_start();

include(__DIR__ . "/../../Backend/conexao.php");

// Usuário precisa estar logado
if (!isset($_SESSION["id"])) {
    header("Location: ../login/login.php");
    exit();
}

$idUsuario = $_SESSION["id"];

// Confirma no banco se é administrador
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

    <title>Painel Administrativo</title>

    <link
        rel="stylesheet"
        href="admin.css"
    >

</head>

<body>

    <main class="admin-container">

        <h1>Painel Administrativo</h1>

        <p class="admin-subtitle">
            Gerencie os livros e as compras da Editora Brico.
        </p>

        <section class="admin-menu">

            <a
                href="cadastrarLivro.php"
                class="admin-card"
            >

                <span class="admin-icon">📚</span>

                <h2>Cadastrar livro</h2>

                <p>
                    Adicione um novo livro ao catálogo.
                </p>

            </a>


            <a
                href="excluirLivro.php"
                class="admin-card"
            >

                <span class="admin-icon">🗑️</span>

                <h2>Gerenciar livros</h2>

                <p>
                    Visualize e exclua livros do catálogo.
                </p>

            </a>


            <a
                href="compras.php"
                class="admin-card"
            >

                <span class="admin-icon">📦</span>

                <h2>Gerenciar compras</h2>

                <p>
                    Consulte compras e atualize seus status.
                </p>

            </a>

        </section>

        <a
            href="../index.php"
            class="voltar"
        >
            Voltar para a página inicial
        </a>

    </main>

</body>

</html>
