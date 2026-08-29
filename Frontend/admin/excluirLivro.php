<?php

session_start();

include(__DIR__ . "/../../Backend/conexao.php");


/*
 * Verifica se o usuário está logado
 */

if (!isset($_SESSION["id"])) {

    header("Location: ../login/login.php");
    exit();

}


/*
 * Confirma no banco se o usuário é administrador
 */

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


/*
 * Pega o ID do livro
 */

$idLivro = filter_input(
    INPUT_POST,
    "id",
    FILTER_VALIDATE_INT
);


if (!$idLivro) {

    exit("Livro inválido.");

}


/*
 * Exclui usando Prepared Statement
 */

$stmtExcluir = $mysqli->prepare(
    "DELETE FROM livro
     WHERE id = ?
     LIMIT 1"
);

$stmtExcluir->bind_param(
    "i",
    $idLivro
);


if ($stmtExcluir->execute()) {

    header("Location: ../../index.php?mensagem=livro_excluido");
    exit();

}


exit("Erro ao excluir o livro.");
