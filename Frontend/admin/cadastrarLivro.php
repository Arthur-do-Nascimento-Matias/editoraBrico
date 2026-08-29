<?php

session_start();

include(__DIR__ . "/../../Backend/conexao.php");

/*
 * VERIFICAÇÃO DE SEGURANÇA
 *
 * O usuário precisa:
 * 1. Estar logado
 * 2. Ser administrador
 */

if (!isset($_SESSION["id"])) {
    header("Location: ../login/login.php");
    exit();
}


/*
 * Buscamos novamente no banco se o usuário
 * realmente é administrador.
 *
 * Não confiamos apenas em $_SESSION["adm"].
 */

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
 * Se chegou aqui:
 *
 * usuário está autenticado
 * E
 * usuário é administrador
 */


/*
 * CADASTRO DO LIVRO
 */

$mensagem = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $titulo = trim($_POST["titulo"] ?? "");
    $autor = trim($_POST["autor"] ?? "");
    $preco = trim($_POST["preco"] ?? "");
    $descricao = trim($_POST["descricao"] ?? "");


    if ($titulo === "") {

        $mensagem = "Informe o título do livro.";

    } elseif ($autor === "") {

        $mensagem = "Informe o autor.";

    } elseif ($preco === "" || !is_numeric($preco)) {

        $mensagem = "Informe um preço válido.";

    } else {

        /*
         * Prepared Statement:
         * evita colocar diretamente os dados
         * recebidos pelo usuário dentro do SQL.
         */

        $stmt = $mysqli->prepare(
            "INSERT INTO livro
            (titulo, autor, preco, descricao)
            VALUES (?, ?, ?, ?)"
        );

        $preco = (float) $preco;

        $stmt->bind_param(
            "ssds",
            $titulo,
            $autor,
            $preco,
            $descricao
        );

        if ($stmt->execute()) {

            $mensagem = "Livro cadastrado com sucesso!";

        } else {

            $mensagem = "Erro ao cadastrar o livro.";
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

<title>Cadastrar livro</title>


</head>

<body>


<h1>Cadastrar novo livro</h1>


<?php if ($mensagem !== ""): ?>

    <p>
        <?php echo htmlspecialchars($mensagem); ?>
    </p>

<?php endif; ?>


<form method="POST">

    <div>

        <label for="titulo">
            Título
        </label>

        <input
            type="text"
            id="titulo"
            name="titulo"
            required
            maxlength="255"
        >

    </div>


    <div>

        <label for="autor">
            Autor
        </label>

        <input
            type="text"
            id="autor"
            name="autor"
            required
            maxlength="255"
        >

    </div>


    <div>

        <label for="preco">
            Preço
        </label>

        <input
            type="number"
            id="preco"
            name="preco"
            min="0"
            step="0.01"
            required
        >

    </div>


    <div>

        <label for="descricao">
            Descrição
        </label>

        <textarea
            id="descricao"
            name="descricao"
            maxlength="5000"
        ></textarea>

    </div>


    <button type="submit">
        Cadastrar livro
    </button>

</form>


<br>

<a href="../../index.php">
    Voltar para a página inicial
</a>

</body>

</html>
