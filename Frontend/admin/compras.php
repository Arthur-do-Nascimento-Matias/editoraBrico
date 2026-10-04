<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);

session_start();

require_once '../../vendor/autoload.php';
include(__DIR__ . "/../../Backend/conexao.php");

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;


// ======================================================
// VERIFICAÇÃO DE LOGIN
// ======================================================

if (!isset($_SESSION["id"])) {
    header("Location: ../login/login.php");
    exit();
}


// ======================================================
// VERIFICAÇÃO DE ADMINISTRADOR
// ======================================================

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


// ======================================================
// PEGA O ID DA COMPRA
// ======================================================

$id = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT
);

if (!$id) {
    exit("Compra inválida.");
}


// ======================================================
// BUSCA O E-MAIL DO DONO DA COMPRA
// ======================================================

$stmtCliente = $mysqli->prepare(
    "SELECT usuarios.email
     FROM compras
     JOIN usuarios
        ON usuarios.id = compras.id_user
     WHERE compras.id = ?
     LIMIT 1"
);

$stmtCliente->bind_param("i", $id);
$stmtCliente->execute();

$resultadoCliente = $stmtCliente->get_result();
$cliente = $resultadoCliente->fetch_assoc();

$email = $cliente["email"] ?? null;


// ======================================================
// FUNÇÃO PARA ENVIAR O E-MAIL
// ======================================================

function enviarEmailStatus($email, $status)
{
    if (!$email) {
        return;
    }

    $mail = new PHPMailer(true);

    try {

        // Configuração SMTP
        $mail->isSMTP();

        $mail->Host = 'smtp.gmail.com';

        $mail->SMTPAuth = true;

        // E-mail que vai enviar
        $mail->Username = '';

        // Senha de aplicativo do Gmail
        $mail->Password = '';

        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;

        $mail->Port = 587;


        // Remetente e destinatário
        $mail->setFrom('', '');

        $mail->addAddress($email);


        // E-mail em HTML
        $mail->isHTML(true);

        $mail->Subject = 'Atualização do status da sua compra';

        $mail->Body = "

            <h2>Atualização da sua compra</h2>

            <p>Olá!</p>

            <p>
                O status da sua compra foi atualizado para:
            </p>

            <h3 style='color: #333;'>
                $status
            </h3>

            <p>
                Acompanhe sua compra pelo nosso site.
            </p>

            <p>
                Obrigado pela preferência!
            </p>

        ";

        $mail->AltBody =
            "O status da sua compra foi atualizado para: $status";


        $mail->send();

    } catch (Exception $e) {

        // O erro no e-mail não impede a atualização da compra
        error_log(
            "Erro ao enviar e-mail: {$mail->ErrorInfo}"
        );
    }
}


// ======================================================
// ATUALIZAÇÃO DO STATUS
// ======================================================

if (isset($_POST["catalogar"])) {

    $status = "CATALOGADO";

    $stmt = $mysqli->prepare(
        "UPDATE compras
         SET status = ?
         WHERE id = ?"
    );

    $stmt->bind_param(
        "si",
        $status,
        $id
    );

    if (!$stmt->execute()) {
        exit("Erro ao atualizar a compra.");
    }

    enviarEmailStatus($email, $status);

    header("Location: compras.php");
    exit();
}


if (isset($_POST["entregando"])) {

    $status = "A CAMINHO";

    $stmt = $mysqli->prepare(
        "UPDATE compras
         SET status = ?
         WHERE id = ?"
    );

    $stmt->bind_param(
        "si",
        $status,
        $id
    );

    if (!$stmt->execute()) {
        exit("Erro ao atualizar a compra.");
    }

    enviarEmailStatus($email, $status);

    header("Location: compras.php");
    exit();
}


if (isset($_POST["entregue"])) {

    $status = "ENTREGUE";

    $stmt = $mysqli->prepare(
        "UPDATE compras
         SET status = ?
         WHERE id = ?"
    );

    $stmt->bind_param(
        "si",
        $status,
        $id
    );

    if (!$stmt->execute()) {
        exit("Erro ao atualizar a compra.");
    }

    enviarEmailStatus($email, $status);

    header("Location: compras.php");
    exit();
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

    <title>Atualizar compra</title>

    <link rel="stylesheet" href="atualizarCompra.css">

</head>

<body>

    <main class="container">

        <div class="card">

            <span class="subtitulo">
                ÁREA DO ADMINISTRADOR
            </span>

            <h1>
                Atualizar compra
            </h1>

            <p class="descricao">
                Qual é o novo status desta compra?
            </p>


            <!-- CATALOGADO -->

            <form action="" method="post">

                <div class="status">

                    <div>
                        <h2>Catalogado</h2>

                        <p>
                            O pedido foi registrado e catalogado.
                        </p>
                    </div>

                    <button
                        name="catalogar"
                        value="1"
                        type="submit"
                    >
                        Definir
                    </button>

                </div>

            </form>


            <!-- A CAMINHO -->

            <form action="" method="post">

                <div class="status">

                    <div>
                        <h2>A caminho</h2>

                        <p>
                            O pedido foi enviado e está a caminho.
                        </p>
                    </div>

                    <button
                        name="entregando"
                        value="1"
                        type="submit"
                    >
                        Definir
                    </button>

                </div>

            </form>


            <!-- ENTREGUE -->

            <form action="" method="post">

                <div class="status">

                    <div>
                        <h2>Entregue</h2>

                        <p>
                            O pedido foi entregue ao cliente.
                        </p>
                    </div>

                    <button
                        name="entregue"
                        value="1"
                        type="submit"
                    >
                        Definir
                    </button>

                </div>

            </form>


            <a
                href="compras.php"
                class="voltar"
            >
                ← Voltar para compras
            </a>

        </div>

    </main>

</body>

</html>
