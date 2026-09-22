<?php

include(__DIR__ . "/conexao.php");

$id = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT
);

if (!$id) {

    http_response_code(400);
    exit();

}

$stmt = $mysqli->prepare(
    "SELECT capa, capa_tipo
     FROM livro
     WHERE id = ?
     LIMIT 1"
);

$stmt->bind_param("i", $id);

$stmt->execute();

$resultado = $stmt->get_result();

if ($resultado->num_rows === 0) {

    http_response_code(404);
    exit();

}

$livro = $resultado->fetch_assoc();

if (empty($livro["capa"])) {

    http_response_code(404);
    exit();

}

$tipo = trim($livro["capa_tipo"]);

if ($tipo === "") {

    http_response_code(500);
    exit();

}

header("Content-Type: " . $tipo);

header("X-Content-Type-Options: nosniff");

echo $livro["capa"];
