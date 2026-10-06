<?php

session_start();

if (!isset($_SESSION["id"])) {
    header("Location: ../login/login.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: endereco.php");
    exit;
}

require_once __DIR__ . "/../../Backend/conexao.php";


// ========================================
// DADOS RECEBIDOS
// ========================================

$idUsuario = (int) $_SESSION["id"];

$idLivro = filter_input(
    INPUT_POST,
    "id_livro",
    FILTER_VALIDATE_INT
);

$cpf = $_POST["cpf"] ?? "";

$nome = trim(
    $_POST["nome"] ?? ""
);

$telefone = trim(
    $_POST["telefone"] ?? ""
);

$cep = trim(
    $_POST["cep"] ?? ""
);

$rua = trim(
    $_POST["rua"] ?? ""
);

$bairro = trim(
    $_POST["bairro"] ?? ""
);

$cidade = trim(
    $_POST["cidade"] ?? ""
);

$estado = strtoupper(
    trim($_POST["estado"] ?? "")
);

$numero = trim(
    $_POST["numero"] ?? ""
);

$complemento = trim(
    $_POST["complemento"] ?? ""
);


// ========================================
// CPF
// ========================================

// Remove máscara

$cpf = preg_replace(
    "/\D/",
    "",
    $cpf
);


// CPF precisa ter 11 números

if (!preg_match("/^\d{11}$/", $cpf)) {
    exit("CPF inválido.");
}


// Impede CPFs como 11111111111

if (preg_match('/^(\d)\1{10}$/', $cpf)) {
    exit("CPF inválido.");
}


// ========================================
// VALIDAÇÃO DO PRIMEIRO DÍGITO
// ========================================

$soma = 0;

for ($i = 0; $i < 9; $i++) {

    $soma +=
        (int) $cpf[$i] *
        (10 - $i);
}

$resto = $soma % 11;

$digito1 =
    ($resto < 2)
        ? 0
        : 11 - $resto;


if ($digito1 != (int) $cpf[9]) {
    exit("CPF inválido.");
}


// ========================================
// VALIDAÇÃO DO SEGUNDO DÍGITO
// ========================================

$soma = 0;

for ($i = 0; $i < 10; $i++) {

    $soma +=
        (int) $cpf[$i] *
        (11 - $i);
}

$resto = $soma % 11;

$digito2 =
    ($resto < 2)
        ? 0
        : 11 - $resto;


if ($digito2 != (int) $cpf[10]) {
    exit("CPF inválido.");
}


// ========================================
// OUTRAS VALIDAÇÕES
// ========================================

if (!$idLivro) {
    exit("Livro inválido.");
}

if ($nome === "") {
    exit("Nome inválido.");
}

if ($telefone === "") {
    exit("Telefone inválido.");
}


// CEP

$cepNumeros =
    preg_replace(
        "/\D/",
        "",
        $cep
    );

if (!preg_match("/^\d{8}$/", $cepNumeros)) {
    exit("CEP inválido.");
}


if ($rua === "") {
    exit("Rua inválida.");
}

if ($bairro === "") {
    exit("Bairro inválido.");
}

if ($cidade === "") {
    exit("Cidade inválida.");
}


if (!preg_match(
    "/^[A-Z]{2}$/",
    $estado
)) {
    exit("Estado inválido.");
}


if ($numero === "") {
    exit("Número inválido.");
}


// ========================================
// BUSCA O LIVRO
// ========================================

$stmtLivro = $mysqli->prepare(
    "SELECT
        id,
        titulo,
        preco

     FROM livro

     WHERE id = ?

     LIMIT 1"
);

$stmtLivro->bind_param(
    "i",
    $idLivro
);

$stmtLivro->execute();

$resultadoLivro =
    $stmtLivro->get_result();

$livro =
    $resultadoLivro->fetch_assoc();


if (!$livro) {
    exit("Livro não encontrado.");
}


$total =
    (float) $livro["preco"];


// ========================================
// CRIA A COMPRA
// ========================================

$status =
    "PENDENTE";

$statusPagamento =
    "PENDENTE";


$stmtCompra = $mysqli->prepare(
    "INSERT INTO compras
    (
        id_user,
        id_livro,
        data_compra,
        total,
        status,
        status_pagamento
    )

    VALUES
    (
        ?,
        ?,
        CURDATE(),
        ?,
        ?,
        ?
    )"
);


$stmtCompra->bind_param(
    "iidss",
    $idUsuario,
    $idLivro,
    $total,
    $status,
    $statusPagamento
);


if (!$stmtCompra->execute()) {

    exit(
        "Erro ao registrar a compra: "
        . $stmtCompra->error
    );
}


// ========================================
// PEGA O ID DA COMPRA
// ========================================

$idCompra =
    $stmtCompra->insert_id;


if (!$idCompra) {
    exit(
        "Não foi possível obter o ID da compra."
    );
}


// ========================================
// GUARDA CPF TEMPORARIAMENTE
// ========================================

$_SESSION["cpf_pagamento"] =
    $cpf;


// ========================================
// VAI PARA O PAGAMENTO
// ========================================

header(
    "Location: ../../Backend/criarPagamento.php?id="
    . urlencode($idCompra)
);

exit;

