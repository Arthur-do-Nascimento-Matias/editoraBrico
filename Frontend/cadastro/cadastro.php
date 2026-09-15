<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

if (!isset($_SESSION)) {
    session_start();
}

include("../../Backend/conexao.php");

$mensagem = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        isset($_POST["email"]) &&
        isset($_POST["senha1"]) &&
        isset($_POST["senha2"])
    ) {

        $email = trim($_POST["email"]);
        $senha1 = $_POST["senha1"];
        $senha2 = $_POST["senha2"];

        if (strlen($email) == 0) {

            $mensagem = "Preencha seu email.";

        } else if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $mensagem = "Email inválido.";

        } else if (strlen($senha1) == 0) {

            $mensagem = "Preencha sua senha.";

        } else if ($senha1 != $senha2) {

            $mensagem = "As senhas são diferentes.";

        } else {

            $emailSeguro = $mysqli->real_escape_string($email);

            // Criptografa a senha
            $senha = password_hash(
                $senha1,
                PASSWORD_DEFAULT
            );

            // Verifica se o email já existe
            $sql_verificar = "SELECT id FROM usuarios WHERE email = '$emailSeguro'";

            $resultado = $mysqli->query($sql_verificar);

            if ($resultado->num_rows > 0) {

                $mensagem = "Este email já está cadastrado.";

            } else {

                $sql_code = "INSERT INTO usuarios(email, senha)
                             VALUES ('$emailSeguro', '$senha')";

                $sql_query = $mysqli->query($sql_code);

                if ($sql_query) {

                    header("Location: ../login/login.php");
                    exit();

                } else {

                    $mensagem = "Erro ao realizar o cadastro: " . $mysqli->error;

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

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Cadastro</title>

    <link rel="stylesheet" href="cadastro.css">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400..900&display=swap" rel="stylesheet">

</head>

<body>

    <div class="cadastro-container cinzel">

        <p>Cadastro</p>

        <?php if (!empty($mensagem)) { ?>

            <p class="erro">
                <?php echo $mensagem; ?>
            </p>

        <?php } ?>

        <form method="POST">

            <p>
                Email:

                <input
                    type="email"
                    name="email"
                    required
                >
            </p>


            <p>
                Senha:

                <input
                    type="password"
                    name="senha1"
                    required
                >
            </p>


            <p>
                Confirmar senha:

                <input
                    type="password"
                    name="senha2"
                    required
                >
            </p>


            <button type="submit">
                Fazer cadastro
            </button>

        </form>

        <br>

        <a href="../login/login.php">
            Já tem conta? Faça login!
        </a>

    </div>

</body>

</html>
