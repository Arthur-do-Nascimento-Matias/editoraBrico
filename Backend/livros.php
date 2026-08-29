<?php

header("Content-Type: application/json; charset=UTF-8");

include(__DIR__ . "/conexao.php");

$sql = "
    SELECT
        id,
        titulo,
        autor,
        preco,
        descricao
    FROM livro
    ORDER BY id DESC
";

$resultado = $mysqli->query($sql);

if (!$resultado) {

    http_response_code(500);

    echo json_encode([
        "erro" => "Erro ao buscar livros"
    ]);

    exit();
}

$livros = [];

while ($livro = $resultado->fetch_assoc()) {

    $livros[] = $livro;

}

echo json_encode(
    $livros,
    JSON_UNESCAPED_UNICODE
);
