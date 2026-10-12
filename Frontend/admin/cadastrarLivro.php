<?php

session_start();

include(__DIR__ . "/../../Backend/conexao.php");

/*
 * ==========================================================
 * VERIFICAÇÃO DE SEGURANÇA
 * ==========================================================
 *
 * O usuário precisa:
 * 1. Estar logado
 * 2. Ser administrador
 */

if (!isset($_SESSION["id"])) {
    header("Location: ../login/login.php");
    exit();
}

$idUsuario = $_SESSION["id"];

$stmt = $mysqli->prepare(
    "SELECT adm FROM usuarios WHERE id = ? LIMIT 1"
);

$stmt->bind_param("i", $idUsuario);
$stmt->execute();

$resultado = $stmt->get_result();
$usuario = $resultado->fetch_assoc();

if (!$usuario || $usuario["adm"] != 1) {
    http_response_code(403);
    die("Acesso negado.");
}


/*
 * ==========================================================
 * CADASTRO DO LIVRO
 * ==========================================================
 */

$mensagem = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $titulo = trim($_POST["titulo"] ?? "");
    $autor = trim($_POST["autor"] ?? "");
    $preco = trim($_POST["preco"] ?? "");
    $descricao = trim($_POST["descricao"] ?? "");


    /*
     * ======================================================
     * VALIDAÇÕES DOS CAMPOS
     * ======================================================
     */

    if ($titulo === "") {

        $mensagem = "Informe o título do livro.";

    } elseif ($autor === "") {

        $mensagem = "Informe o autor.";

    } elseif ($preco === "" || !is_numeric($preco)) {

        $mensagem = "Informe um preço válido.";

    } elseif (
        !isset($_FILES["capa"]) ||
        $_FILES["capa"]["error"] !== UPLOAD_ERR_OK
    ) {

        $mensagem = "Selecione uma capa para o livro.";

    } else {


        /*
         * ==================================================
         * VALIDAÇÃO DA IMAGEM
         * ==================================================
         */

        $arquivo = $_FILES["capa"];

        /*
         * Limite de 5 MB
         */

        $tamanhoMaximo = 5 * 1024 * 1024;

        if ($arquivo["size"] > $tamanhoMaximo) {

            $mensagem = "A capa deve ter no máximo 5 MB.";

        } else {


            /*
             * Detecta o MIME real do arquivo.
             * Não confiamos apenas no nome/extensão.
             */

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $tipo = $finfo->file($arquivo["tmp_name"]);


            /*
             * Tipos permitidos
             */

            $tiposPermitidos = [
                "image/jpeg",
                "image/png",
                "image/webp"
            ];


            if (!in_array($tipo, $tiposPermitidos, true)) {

                $mensagem = "Formato de imagem não permitido.";

            } else {


                /*
                 * Lê a imagem como dados binários.
                 */

                $capa = file_get_contents($arquivo["tmp_name"]);


                if ($capa === false) {

                    $mensagem = "Não foi possível ler a imagem.";

                } else {


                    /*
                     * ==================================================
                     * INSERT
                     * ==================================================
                     */

                    $stmt = $mysqli->prepare(
                        "INSERT INTO livro
                            (titulo, autor, preco, descricao, capa, capa_tipo)
                        VALUES (?, ?, ?, ?, ?, ?)"
                    );

                    $preco = (float) $preco;

                    $stmt->bind_param(
                        "ssdsss",
                        $titulo,
                        $autor,
                        $preco,
                        $descricao,
                        $capa,
                        $tipo
                    );


                    if ($stmt->execute()) {

                        $mensagem = "Livro cadastrado com sucesso!";

                    } else {

                        $mensagem = "Erro ao cadastrar o livro: " . $stmt->error;
                    }
                }
            }
        }
    }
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

    <title>Cadastrar livro — Editora Brico</title>

    <link
        rel="stylesheet"
        href="cadastrarLivro.css"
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

    <main class="cadastro-container">

        <section class="cadastro-intro">

            <span class="cadastro-label">
                administração / livros
            </span>

            <h1>
                cadastrar livro
            </h1>

            <p>
                Adicione um novo título ao catálogo da Editora Brico.
            </p>

        </section>


        <?php if ($mensagem !== ""): ?>

            <div
                class="mensagem
                <?php echo str_contains($mensagem, "sucesso") ? "sucesso" : "erro"; ?>"
            >
                <?php echo htmlspecialchars($mensagem); ?>
            </div>

        <?php endif; ?>


        <form
            method="POST"
            enctype="multipart/form-data"
            class="formulario"
        >

            <div class="campo">

                <label for="titulo">
                    título
                </label>

                <input
                    type="text"
                    id="titulo"
                    name="titulo"
                    maxlength="255"
                    required
                    value="<?php echo htmlspecialchars($_POST["titulo"] ?? ""); ?>"
                >

            </div>


            <div class="campo">

                <label for="autor">
                    autor
                </label>

                <input
                    type="text"
                    id="autor"
                    name="autor"
                    maxlength="255"
                    required
                    value="<?php echo htmlspecialchars($_POST["autor"] ?? ""); ?>"
                >

            </div>


            <div class="campo">

                <label for="preco">
                    preço
                </label>

                <div class="preco-input">

                    <span>
                        R$
                    </span>

                    <input
                        type="number"
                        id="preco"
                        name="preco"
                        min="0"
                        step="0.01"
                        required
                        value="<?php echo htmlspecialchars($_POST["preco"] ?? ""); ?>"
                    >

                </div>

            </div>


            <div class="campo">

                <label for="descricao">
                    descrição
                </label>

                <textarea
                    id="descricao"
                    name="descricao"
                    maxlength="5000"
                    rows="7"
                ><?php echo htmlspecialchars($_POST["descricao"] ?? ""); ?></textarea>

            </div>


            <div class="campo">

                <label for="capa">
                    capa do livro
                </label>

                <div class="arquivo-container">

                    <input
                        type="file"
                        id="capa"
                        name="capa"
                        accept="image/jpeg,image/png,image/webp"
                        required
                    >

                    <span>
                        JPG, PNG ou WEBP — máximo 5 MB
                    </span>

                </div>

            </div>


            <div class="acoes">

                <a
                    href="admin.php"
                    class="botao-voltar"
                >
                    cancelar
                </a>

                <button
                    type="submit"
                    class="botao-cadastrar"
                >
                    cadastrar livro →
                </button>

            </div>

        </form>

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
                    administração
                </span>

                <a href="admin.php">
                    painel
                </a>

                <a href="cadastrarLivro.php">
                    cadastrar livro
                </a>

                <a href="excluirLivro.php">
                    gerenciar livros
                </a>

                <a href="compras.php">
                    compras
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
