<?php

session_start();

if (!isset($_SESSION['id'])) {
    header("Location: ../login/login.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: endereco.php");
    exit;
}

header("Content-Type: application/json; charset=UTF-8");

$cep = $_GET["cep"] ?? "";

$cep = preg_replace("/\D/", "", $cep);

if (!preg_match("/^\d{8}$/", $cep)) {
    echo json_encode([
        "sucesso" => false,
        "mensagem" => "CEP inválido."
    ]);

    exit;
}


$url = "https://viacep.com.br/ws/" . $cep . "/json/";

$ch = curl_init();

curl_setopt_array($ch, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,

    CURLOPT_TIMEOUT => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_FOLLOWLOCATION => true,

    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,

    CURLOPT_CAINFO => __DIR__ . "/../../certificados/cacert.pem",

    CURLOPT_USERAGENT => "EditoraBrico/1.0"
]);

$resposta = curl_exec($ch);


// IMPORTANTE:
// não usamos curl_close() no PHP 8.5


if ($resposta === false) {

    $erro = curl_error($ch);
    $codigoErro = curl_errno($ch);

    echo json_encode([
        "sucesso" => false,
        "mensagem" => "Erro ao consultar o ViaCEP.",
        "codigo_curl" => $codigoErro,
        "erro_curl" => $erro
    ], JSON_UNESCAPED_UNICODE);

    exit;
}


$statusHTTP = curl_getinfo($ch, CURLINFO_HTTP_CODE);


if ($statusHTTP !== 200) {

    echo json_encode([
        "sucesso" => false,
        "mensagem" => "O ViaCEP retornou um erro.",
        "http" => $statusHTTP
    ], JSON_UNESCAPED_UNICODE);

    exit;
}


$dados = json_decode($resposta, true);


if (!is_array($dados)) {

    echo json_encode([
        "sucesso" => false,
        "mensagem" => "A resposta do ViaCEP não é um JSON válido."
    ], JSON_UNESCAPED_UNICODE);

    exit;
}


if (isset($dados["erro"]) && $dados["erro"] === true) {

    echo json_encode([
        "sucesso" => false,
        "mensagem" => "CEP não encontrado."
    ], JSON_UNESCAPED_UNICODE);

    exit;
}


echo json_encode([
    "sucesso" => true,
    "cep" => $dados["cep"] ?? "",
    "logradouro" => $dados["logradouro"] ?? "",
    "bairro" => $dados["bairro"] ?? "",
    "localidade" => $dados["localidade"] ?? "",
    "uf" => $dados["uf"] ?? ""
], JSON_UNESCAPED_UNICODE);
