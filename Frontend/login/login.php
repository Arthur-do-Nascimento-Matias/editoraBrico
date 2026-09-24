<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

include(__DIR__ . "/../../Backend/conexao.php");

$mensagemLogin = "";
$mensagemCadastro = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $acao = $_POST["acao"] ?? "";


    /*
    =================================
    LOGIN
    =================================
    */

    if ($acao === "login") {

        $email = trim($_POST["email"] ?? "");
        $senha = $_POST["senha"] ?? "";

        /*
        Validação
        */

        if (empty($email)) {

            $mensagemLogin = "Preencha seu email.";

        } else if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $mensagemLogin = "Email inválido.";

        } else if (empty($senha)) {

            $mensagemLogin = "Preencha sua senha.";

        } else {

            $emailSeguro = $mysqli->real_escape_string($email);

            $sql = "
                SELECT *
                FROM usuarios
                WHERE email = '$emailSeguro'
            ";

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

                    $mensagemLogin = "Email ou senha incorretos.";

                }

            } else {

                $mensagemLogin = "Email ou senha incorretos.";

            }
        }
    }


    /*
    =================================
    CADASTRO
    =================================
    */

    if ($acao === "cadastro") {

        $email = trim($_POST["email_cadastro"] ?? "");
        $senha1 = $_POST["senha1"] ?? "";
        $senha2 = $_POST["senha2"] ?? "";


        /*
        Verifica se todos os campos
        foram preenchidos
        */

        if (empty($email)) {

            $mensagemCadastro = "Preencha seu email.";

        } else if (empty($senha1)) {

            $mensagemCadastro = "Preencha sua senha.";

        } else if (empty($senha2)) {

            $mensagemCadastro = "Confirme sua senha.";

        } else if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $mensagemCadastro = "Email inválido.";

        } else if ($senha1 !== $senha2) {

            $mensagemCadastro = "As senhas são diferentes.";

        } else {

            /*
            Protege o email
            */

            $emailSeguro = $mysqli->real_escape_string($email);


            /*
            Criptografa a senha
            */

            $senha = password_hash(
                $senha1,
                PASSWORD_DEFAULT
            );


            /*
            Verifica se o email
            já está cadastrado
            */

            $sql_verificar = "
                SELECT id
                FROM usuarios
                WHERE email = '$emailSeguro'
            ";

            $resultado = $mysqli->query($sql_verificar);


            if ($resultado && $resultado->num_rows > 0) {

                $mensagemCadastro = "Este email já está cadastrado.";

            } else {

                /*
                Insere o usuário
                */

                $sql_code = "
                    INSERT INTO usuarios (email, senha)
                    VALUES ('$emailSeguro', '$senha')
                ";

                $sql_query = $mysqli->query($sql_code);


                if ($sql_query) {

                    /*
                    Cadastro realizado.
                    Volta para o login.
                    */

                    header("Location: login.php");
                    exit();

                } else {

                    $mensagemCadastro =
                        "Erro ao realizar o cadastro: "
                        . $mysqli->error;

                }
            }
        }
    }
}

?>

<!doctype html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <link
        rel="stylesheet"
        href="login.css"
    >

    <title>Login</title>

</head>

<body>

    <div class="container">


        <!-- ========================= -->
        <!-- IMAGEM -->
        <!-- ========================= -->

        <div class="card">

            <img
                src="../imgs/IMG-20260922-WA0004.jpg"
                alt=""
            >

        </div>


        <!-- ========================= -->
        <!-- FORMULÁRIOS -->
        <!-- ========================= -->

        <div class="formularios">

            <form method="POST">


                <!-- ========================= -->
                <!-- CADASTRO -->
                <!-- ========================= -->

                <div class="cadastrar none">

                    <h2>Cadastrar</h2>


                    <!-- Mensagem de cadastro -->

                    <?php if (!empty($mensagemCadastro)) { ?>

                        <p class="erro">

                            <?php
                            echo htmlspecialchars($mensagemCadastro);
                            ?>

                        </p>

                    <?php } ?>


                    <!-- EMAIL -->

                    <div class="inputbox">

                        <label for="cadastro-email">
                            Email
                        </label>

                        <input
                            type="email"
                            id="cadastro-email"
                            name="email_cadastro"
                            value="<?php
                                echo isset($_POST["email_cadastro"])
                                    ? htmlspecialchars($_POST["email_cadastro"])
                                    : "";
                            ?>"
                        >

                    </div>


                    <!-- SENHA -->

                    <div class="inputbox">

                        <label for="cadastro-senha">
                            Senha
                        </label>

                        <input
                            type="password"
                            id="cadastro-senha"
                            name="senha1"
                        >

                    </div>


                    <!-- CONFIRMAR SENHA -->

                    <div class="inputbox">

                        <label for="cadastro-senha2">
                            Confirmar senha
                        </label>

                        <input
                            type="password"
                            id="cadastro-senha2"
                            name="senha2"
                        >

                    </div>


                    <!-- BOTÃO -->

                    <button
                        type="submit"
                        name="acao"
                        value="cadastro"
                    >
                        Cadastrar
                    </button>


                    <!-- TROCA -->

                    <span class="troca">

                        Já tem uma conta?

                        <a class="troca-login">
                            Login
                        </a>

                    </span>

                </div>


                <!-- ========================= -->
                <!-- LOGIN -->
                <!-- ========================= -->

                <div class="login active">

                    <h2>Login</h2>


                    <!-- Mensagem de login -->

                    <?php if (!empty($mensagemLogin)) { ?>

                        <p class="erro">

                            <?php
                            echo htmlspecialchars($mensagemLogin);
                            ?>

                        </p>

                    <?php } ?>


                    <!-- EMAIL -->

                    <div class="inputbox">

                        <label for="email">
                            Email
                        </label>

                        <input
                            type="email"
                            id="email"
                            name="email"
                            value="<?php
                                echo isset($_POST["email"])
                                    ? htmlspecialchars($_POST["email"])
                                    : "";
                            ?>"
                        >

                    </div>


                    <!-- SENHA -->

                    <div class="inputbox">

                        <label for="senha">
                            Senha
                        </label>

                        <input
                            type="password"
                            id="senha"
                            name="senha"
                        >

                    </div>


                    <!-- BOTÃO -->

                    <button
                        type="submit"
                        name="acao"
                        value="login"
                    >
                        Login
                    </button>


                    <!-- TROCA -->

                    <span class="troca">

                        Não tem conta?

                        <a class="troca-cadastro">
                            Cadastrar
                        </a>

                    </span>

                </div>

            </form>

        </div>

    </div>


    <script src="scritpLogin.js"></script>


    <!-- ========================= -->
    <!-- VALIDAÇÃO DOS CAMPOS -->
    <!-- ========================= -->

    <script>

        const formulario = document.querySelector("form");

        const login = document.querySelector(".login");
        const cadastro = document.querySelector(".cadastrar");

        const emailLogin = document.querySelector("#email");
        const senhaLogin = document.querySelector("#senha");

        const emailCadastro =
            document.querySelector("#cadastro-email");

        const senhaCadastro =
            document.querySelector("#cadastro-senha");

        const senhaCadastro2 =
            document.querySelector("#cadastro-senha2");


        function atualizarRequired() {

            /*
            Se login estiver ativo,
            somente os campos do login
            serão obrigatórios.
            */

            const loginAtivo =
                !login.classList.contains("none");


            /*
            LOGIN
            */

            emailLogin.required = loginAtivo;
            senhaLogin.required = loginAtivo;


            /*
            CADASTRO
            */

            emailCadastro.required = !loginAtivo;
            senhaCadastro.required = !loginAtivo;
            senhaCadastro2.required = !loginAtivo;
        }


        /*
        Atualiza inicialmente
        */

        atualizarRequired();


        /*
        Quando clicar em Cadastrar
        */

        document
            .querySelector(".troca-cadastro")
            .addEventListener("click", function () {

                setTimeout(atualizarRequired, 10);

            });


        /*
        Quando clicar em Login
        */

        document
            .querySelector(".troca-login")
            .addEventListener("click", function () {

                setTimeout(atualizarRequired, 10);

            });

    </script>

</body>

</html>
