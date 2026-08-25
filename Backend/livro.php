<?php

include "conexao.php";

header("Content-Type: application/json; charset=UTF-8");

$id = $_GET["id"];

$sql = "SELECT * FROM livro WHERE id = $id";

$resultado = $mysqli->query($sql);

$livro = $resultado->fetch_assoc();

echo json_encode($livro);
