<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

include(__DIR__ . "/../../Backend/conexao.php");

$mensagem = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (isset($_POST["email"]) && isset($_POST["senha"])) {

        $email = trim($_POST["email"]);
        $senha = $_POST["senha"];

        if (empty($email)) {

            $mensagem = "Preencha seu email.";

        } else if (empty($senha)) {

            $mensagem = "Preencha sua senha.";

        } else {

            $emailSeguro = $mysqli->real_escape_string($email);

            $sql = "SELECT * FROM usuarios WHERE email = '$emailSeguro'";

            $resultado = $mysqli->query($sql);

            if ($resultado && $resultado->num_rows === 1) {

                $usuario = $resultado->fetch_assoc();

                if (password_verify($senha, $usuario["senha"])) {

                    session_regenerate_id(true);

                    $_SESSION["id"] = $usuario["id"];
                    $_SESSION["email"] = $usuario["email"];
                    $_SESSION["adm"] = (int) $usuario["adm"];

                    header("Location: ../../index.php");
                    exit();

                } else {

                    $mensagem = "Email ou senha incorretos.";

                }

            } else {

                $mensagem = "Email ou senha incorretos.";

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

<title>Login</title>

<link rel="stylesheet" href="login.css">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400..900&display=swap" rel="stylesheet">


</head>

<body>


<div class="login-container cinzel">

    <p>Login</p>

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
                name="senha"
                required
            >

        </p>


        <button type="submit">
            Fazer login
        </button>

    </form>


    <br>


    <a href="../cadastro/cadastro.php">
        Ainda não tem conta? Cadastre-se
    </a>

</div>
```

</body>

</html>
