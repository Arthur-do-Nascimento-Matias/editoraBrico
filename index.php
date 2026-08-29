<?php

session_start();

include(__DIR__ . "/Backend/conexao.php");

$stmt = $mysqli->prepare(
    "SELECT id, titulo, autor, preco, descricao
     FROM livro
     ORDER BY id DESC"
);

$stmt->execute();

$resultadoLivros = $stmt->get_result();


?>

<!DOCTYPE html>

<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editora Brico</title>
    <link rel="stylesheet" href="index.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin">
</head>

<body>


<div class="header schoolbell-regular" id="myHeader">

    <nav>
        <h2><a href="index.php">Home</a></h2>

        <h2>
            <a href="./Frontend/sobrenos/sobreNos.html">
                Sobre nós
            </a>
        </h2>
    </nav>

</div>


<div class="content">

    <div class="abreMenu schoolbell-regular">

        <a id="botaoAbreMenu">Menu</a>

        <div class="menuAberto">

            <nav>
                <a href="index.php">Home</a>

                <a href="./Frontend/sobrenos/sobreNos.html">
                    Sobre nós
                </a>
            </nav>

        </div>

    </div>


    <!-- LOGIN -->

    <?php if (!isset($_SESSION["id"])) { ?>

        <div class="botaoLogin">

            <a href="Frontend/login/login.php">
                Faça login
            </a>

        </div>

    <?php } else { ?>

        <div class="botaoLogin">

            <p>
                Olá,
                <?php echo htmlspecialchars($_SESSION["email"]); ?>
            </p>

        </div>


    <?php } ?>

    <?php if (isset($_SESSION["id"]) && isset($_SESSION["adm"]) && $_SESSION["adm"] == 1): ?>

    <a href="Frontend/admin/cadastrarLivro.php" class="cadastro">
        Cadastrar livro
    </a>

    <?php endif; ?>


    <div class="fraseIntro">

        <h2>
            'Pai, cresci na velocidade da dureza de seus ensinamentos'
            - Luciano Rosa
        </h2>

    </div>


    <div class="imgIntro">

        <img src="./Frontend/imgs/imgIntro.png">

    </div>


    <div class="carrossel">

        <div class="carrossel-conteudo schoolbell-regular">

            <p>
                Editora Brico * livros * Editora Brico * livros *
                Editora Brico * livros * Editora Brico * livros *
                Editora Brico * livros * Editora Brico * livros *
            </p>

            <p>
                Editora Brico * livros * Editora Brico * livros *
                Editora Brico * livros * Editora Brico * livros *
                Editora Brico * livros * Editora Brico * livros *
            </p>

        </div>

    </div>


 <div class="livrosEmDestaque">

    <?php while ($livro = $resultadoLivros->fetch_assoc()): ?>

        <div class="livroEmDestaque">

            <img
                src="./Backend/capa.php?id=<?php echo $livro["id"]; ?>"
                alt="Capa de <?php echo htmlspecialchars($livro["titulo"]); ?>"
            >

            <div class="sobreLivro">

                <h3>
                    <?php echo htmlspecialchars($livro["titulo"]); ?>
                </h3>

                <p>
                    <?php echo htmlspecialchars($livro["autor"]); ?>
                </p>

                <p>
                    R$
                    <?php
                    echo number_format(
                        $livro["preco"],
                        2,
                        ",",
                        "."
                    );
                    ?>
                </p>

            </div>

        </div>

    <?php endwhile; ?>

    </div>



    <div class="livros"></div>

</div>


<footer>

    <div class="infoFooter">
        <p>Contato: asdafafa@gmail.com</p>
    </div>

</footer>


<script src="main.js"></script>


</body>

</html>
