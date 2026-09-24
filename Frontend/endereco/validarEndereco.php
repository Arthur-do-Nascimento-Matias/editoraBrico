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

$certificado = __DIR__ . "/../certificados/cacert.pem";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: endereco.html");
    exit;
}


// ========================================
// RECEBER DADOS
// ========================================

$cep = trim($_POST["cep"] ?? "");
$rua = trim($_POST["rua"] ?? "");
$bairro = trim($_POST["bairro"] ?? "");
$cidade = trim($_POST["cidade"] ?? "");
$estado = trim($_POST["estado"] ?? "");
$numero = trim($_POST["numero"] ?? "");
$complemento = trim($_POST["complemento"] ?? "");
$nome = trim($_POST["nome"] ?? "");
$telefone = trim($_POST["telefone"] ?? "");

$erros = [];


// ========================================
// LIMPAR CEP
// ========================================

$cepNumeros = preg_replace("/\D/", "", $cep);


// ========================================
// VALIDAR CEP
// ========================================

if (!preg_match("/^\d{8}$/", $cepNumeros)) {

    $erros[] = "O CEP informado é inválido.";

} else {

    // Consulta novamente o ViaCEP
    $url = "https://viacep.com.br/ws/" . $cepNumeros . "/json/";

    $ch = curl_init();

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => "EditoraBrico/1.0",
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CAINFO => $certificado,
    ]);

    $resposta = curl_exec($ch);

    if ($resposta === false) {

        $erros[] = "Não foi possível consultar o CEP.";

    }

    curl_close($ch);

    if ($resposta === false) {

        $erros[] = "Não foi possível consultar o CEP.";

    } else {

        $dadosCEP = json_decode($resposta, true);

        if (!is_array($dadosCEP)) {

            $erros[] = "Resposta inválida da consulta de CEP.";

        } elseif (
            isset($dadosCEP["erro"]) &&
            $dadosCEP["erro"] === true
        ) {

            $erros[] = "O CEP informado não existe.";

        } else {

            // ========================================
            // CONFERIR DADOS DO ENDEREÇO
            // ========================================

            $ruaCEP = trim($dadosCEP["logradouro"] ?? "");
            $bairroCEP = trim($dadosCEP["bairro"] ?? "");
            $cidadeCEP = trim($dadosCEP["localidade"] ?? "");
            $estadoCEP = trim($dadosCEP["uf"] ?? "");


            // Rua
            if (
                $ruaCEP !== "" &&
                mb_strtolower($rua) !== mb_strtolower($ruaCEP)
            ) {

                $erros[] = "A rua não corresponde ao CEP informado.";
            }


            // Bairro
            if (
                $bairroCEP !== "" &&
                mb_strtolower($bairro) !== mb_strtolower($bairroCEP)
            ) {

                $erros[] = "O bairro não corresponde ao CEP informado.";
            }


            // Cidade
            if (
                $cidadeCEP !== "" &&
                mb_strtolower($cidade) !== mb_strtolower($cidadeCEP)
            ) {

                $erros[] = "A cidade não corresponde ao CEP informado.";
            }


            // Estado
            if (
                $estadoCEP !== "" &&
                mb_strtolower($estado) !== mb_strtolower($estadoCEP)
            ) {

                $erros[] = "O estado não corresponde ao CEP informado.";
            }
        }
    }
}


// ========================================
// VALIDAR NOME
// ========================================

if ($nome === "") {

    $erros[] = "Informe seu nome completo.";

} elseif (mb_strlen($nome) < 5) {

    $erros[] = "Informe seu nome completo.";

}


// ========================================
// VALIDAR TELEFONE
// ========================================

$telefoneNumeros = preg_replace("/\D/", "", $telefone);

if (
    strlen($telefoneNumeros) !== 10 &&
    strlen($telefoneNumeros) !== 11
) {

    $erros[] = "Informe um telefone válido.";

}


// ========================================
// VALIDAR NÚMERO
// ========================================

if ($numero === "") {

    $erros[] = "Informe o número da residência.";

}


// ========================================
// VERIFICAR ERROS
// ========================================

if (!empty($erros)) {

    echo "<h1>Não foi possível continuar</h1>";

    echo "<ul>";

    foreach ($erros as $erro) {

        echo "<li>" .
            htmlspecialchars($erro, ENT_QUOTES, "UTF-8") .
            "</li>";
    }

    echo "</ul>";

    echo '<a href="endereco.html">Voltar</a>';

    exit;
}


// ========================================
// DADOS VÁLIDOS
// ========================================

echo "<h1>Endereço validado!</h1>";

echo "<p>Nome: " .
    htmlspecialchars($nome, ENT_QUOTES, "UTF-8") .
    "</p>";

echo "<p>CEP: " .
    htmlspecialchars($cepNumeros, ENT_QUOTES, "UTF-8") .
    "</p>";

echo "<p>Rua: " .
    htmlspecialchars($rua, ENT_QUOTES, "UTF-8") .
    "</p>";

echo "<p>Número: " .
    htmlspecialchars($numero, ENT_QUOTES, "UTF-8") .
    "</p>";

echo "<p>Bairro: " .
    htmlspecialchars($bairro, ENT_QUOTES, "UTF-8") .
    "</p>";

echo "<p>Cidade: " .
    htmlspecialchars($cidade, ENT_QUOTES, "UTF-8") .
    "</p>";

echo "<p>Estado: " .
    htmlspecialchars($estado, ENT_QUOTES, "UTF-8") .
    "</p>";

echo "<p>Telefone: " .
    htmlspecialchars($telefoneNumeros, ENT_QUOTES, "UTF-8") .
    "</p>";

?>
