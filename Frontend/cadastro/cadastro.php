<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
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

        /*
         * VALIDAÇÕES
         */

        if ($email === "") {

            $mensagem = "Preencha seu email.";

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $mensagem = "Email inválido.";

        } elseif ($senha1 === "") {

            $mensagem = "Preencha sua senha.";

        } elseif (strlen($senha1) < 8) {

            $mensagem = "A senha deve possuir pelo menos 8 caracteres.";

        } elseif ($senha1 !== $senha2) {

            $mensagem = "As senhas são diferentes.";

        } else {

            /*
             * Verifica se o email já existe.
             */

            $stmt = $mysqli->prepare(
                "SELECT id FROM usuarios WHERE email = ?"
            );

            $stmt->bind_param("s", $email);
            $stmt->execute();

            $resultado = $stmt->get_result();

            if ($resultado->num_rows > 0) {

                $mensagem = "Este email já está cadastrado.";

            } else {

                /*
                 * Gera um código aleatório de 6 dígitos.
                 */

                $codigo = (string) random_int(100000, 999999);

                /*
                 * Criptografa o código.
                 */

                $codigoHash = password_hash(
                    $codigo,
                    PASSWORD_DEFAULT
                );

                /*
                 * Criptografa a senha.
                 */

                $senhaHash = password_hash(
                    $senha1,
                    PASSWORD_DEFAULT
                );

                /*
                 * Código válido por 10 minutos.
                 */

                $expiraEm = date(
                    "Y-m-d H:i:s",
                    time() + 600
                );

                /*
                 * Remove uma possível verificação
                 * antiga desse email.
                 */

                $stmt = $mysqli->prepare(
                    "DELETE FROM verificacoes_email
                     WHERE email = ?"
                );

                $stmt->bind_param("s", $email);
                $stmt->execute();

                /*
                 * Salva a nova verificação.
                 */

                $stmt = $mysqli->prepare(
                    "INSERT INTO verificacoes_email
                    (
                        email,
                        senha_hash,
                        codigo_hash,
                        expira_em
                    )
                    VALUES (?, ?, ?, ?)"
                );

                $stmt->bind_param(
                    "ssss",
                    $email,
                    $senhaHash,
                    $codigoHash,
                    $expiraEm
                );

                if ($stmt->execute()) {

                    /*
                     * Guarda o email na sessão.
                     *
                     * Isso impede que o usuário simplesmente
                     * tente verificar outro email pela URL.
                     */

                    $_SESSION["email_verificacao"] = $email;

                    /*
                     * ENVIO DO EMAIL
                     */

                    $assunto = "Código de confirmação - Editora Brico";

                    $corpo =
                        "Olá!\n\n" .
                        "Seu código de confirmação é:\n\n" .
                        $codigo .
                        "\n\n" .
                        "Esse código é válido por 10 minutos.\n\n" .
                        "Se você não solicitou este cadastro, ignore este email.";

                    $headers =
                        "From: noreply@editora-brico.com\r\n" .
                        "Reply-To: noreply@editora-brico.com\r\n" .
                        "Content-Type: text/plain; charset=UTF-8\r\n";

                    /*
                     * Tenta enviar.
                     */

                    if (
                        mail(
                            $email,
                            $assunto,
                            $corpo,
                            $headers
                        )
                    ) {

                        header(
                            "Location: ../verificar/verificar_email.php"
                        );

                        exit();

                    } else {

                        /*
                         * Se o envio falhar,
                         * apaga a verificação criada.
                         */

                        $stmt = $mysqli->prepare(
                            "DELETE FROM verificacoes_email
                             WHERE email = ?"
                        );

                        $stmt->bind_param("s", $email);
                        $stmt->execute();

                        unset($_SESSION["email_verificacao"]);

                        $mensagem =
                            "Não foi possível enviar o email.";
                    }

                } else {

                    $mensagem =
                        "Erro ao iniciar a verificação.";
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
