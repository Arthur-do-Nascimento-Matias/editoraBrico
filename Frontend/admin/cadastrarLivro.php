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


    } elseif (!isset($_FILES["capa"]) || $_FILES["capa"]["error"] !== UPLOAD_ERR_OK) {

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
             *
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

```
<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title>Cadastrar livro</title>

<link
    rel="stylesheet"
    href="cadastrarLivro.css"
>
```

</head>

<body>

<?php if ($mensagem !== ""): ?>

```
<p>

    <?php echo htmlspecialchars($mensagem); ?>

</p>
```

<?php endif; ?>

<form
    method="POST"
    enctype="multipart/form-data"
>

```
<div class="cadastro-livro">


    <h1>
        Cadastrar novo livro
    </h1>


    <div>

        <p>

            Título

            <input
                type="text"
                id="titulo"
                name="titulo"
                required
                maxlength="255"
            >

        </p>

    </div>


    <div>

        <p>

            Autor

            <input
                type="text"
                id="autor"
                name="autor"
                required
                maxlength="255"
            >

        </p>

    </div>


    <div>

        <p>

            Preço

            <input
                type="number"
                id="preco"
                name="preco"
                min="0"
                step="0.01"
                required
            >

        </p>

    </div>


    <div>

        <p>

            Descrição

            <textarea
                id="descricao"
                name="descricao"
                maxlength="5000"
            ></textarea>

        </p>

    </div>


    <div>

        <p>

            Capa do livro

            <input
                type="file"
                id="capa"
                name="capa"
                accept="image/jpeg,image/png,image/webp"
                required
            >

        </p>

    </div>


    <button type="submit">

        Cadastrar livro

    </button>


</div>
```

</form>

<br>

<a href="../../index.php">

```
Voltar para a página inicial
```

</a>

</body>

</html>
