<?php

header("Content-Type: application/json; charset=UTF-8");

include(__DIR__ . "/conexao.php");

$id = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT
);

if (!$id) {

    http_response_code(400);

    echo json_encode([
        "erro" => "ID inválido"
    ]);

    exit();

}

$stmt = $mysqli->prepare(
    "SELECT id, titulo, autor, preco, descricao
     FROM livro
     WHERE id = ?
     LIMIT 1"
);

$stmt->bind_param("i", $id);

$stmt->execute();

$resultado = $stmt->get_result();

if ($resultado->num_rows === 0) {

    http_response_code(404);

    echo json_encode([
        "erro" => "Livro não encontrado"
    ]);

    exit();

}

$livro = $resultado->fetch_assoc();

echo json_encode(
    $livro,
    JSON_UNESCAPED_UNICODE
);
