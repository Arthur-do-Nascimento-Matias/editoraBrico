<?php

include "conexao.php";

header("Content-Type: application/json; charset=UTF-8");

$sql = "SELECT * FROM livro";

$resultado = $mysqli->query($sql);

$livros = [];

while ($livro = $resultado->fetch_assoc()) {
    $livros[] = $livro;
}

echo json_encode($livros);
