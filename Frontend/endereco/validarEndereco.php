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


/* ========================================
   CONEXÃO COM BANCO
======================================== */

include(__DIR__ . "/../../Backend/conexao.php");


/* ========================================
   CERTIFICADO
======================================== */

$certificado = __DIR__ . "/../certificados/cacert.pem";


/* ========================================
   RECEBER DADOS
======================================== */

$idUsuario = $_SESSION["id"];

$idLivro = filter_input(
    INPUT_POST,
    "id_livro",
    FILTER_VALIDATE_INT
);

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


/* ========================================
   VALIDAR ID DO LIVRO
======================================== */

if (!$idLivro) {

    $erros[] = "Livro inválido.";

}


/* ========================================
   LIMPAR CEP
======================================== */

$cepNumeros = preg_replace("/\D/", "", $cep);


/* ========================================
   VALIDAR CEP
======================================== */

if (!preg_match("/^\d{8}$/", $cepNumeros)) {

    $erros[] = "O CEP informado é inválido.";

} else {

    $url =
        "https://viacep.com.br/ws/"
        . $cepNumeros
        . "/json/";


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

        CURLOPT_CAINFO => $certificado

    ]);


    $resposta = curl_exec($ch);


    if ($resposta === false) {

        $erros[] =
            "Não foi possível consultar o CEP.";

    }


    curl_close($ch);


    if ($resposta !== false) {

        $dadosCEP =
            json_decode($resposta, true);


        if (!is_array($dadosCEP)) {

            $erros[] =
                "Resposta inválida da consulta de CEP.";

        } elseif (

            isset($dadosCEP["erro"]) &&
            $dadosCEP["erro"] === true

        ) {

            $erros[] =
                "O CEP informado não existe.";

        } else {

            /* ========================================
               DADOS DO CEP
            ======================================== */

            $ruaCEP =
                trim($dadosCEP["logradouro"] ?? "");

            $bairroCEP =
                trim($dadosCEP["bairro"] ?? "");

            $cidadeCEP =
                trim($dadosCEP["localidade"] ?? "");

            $estadoCEP =
                trim($dadosCEP["uf"] ?? "");


            /* Rua */

            if (

                $ruaCEP !== "" &&

                mb_strtolower($rua)
                !==
                mb_strtolower($ruaCEP)

            ) {

                $erros[] =
                    "A rua não corresponde ao CEP informado.";

            }


            /* Bairro */

            if (

                $bairroCEP !== "" &&

                mb_strtolower($bairro)
                !==
                mb_strtolower($bairroCEP)

            ) {

                $erros[] =
                    "O bairro não corresponde ao CEP informado.";

            }


            /* Cidade */

            if (

                $cidadeCEP !== "" &&

                mb_strtolower($cidade)
                !==
                mb_strtolower($cidadeCEP)

            ) {

                $erros[] =
                    "A cidade não corresponde ao CEP informado.";

            }


            /* Estado */

            if (

                $estadoCEP !== "" &&

                mb_strtolower($estado)
                !==
                mb_strtolower($estadoCEP)

            ) {

                $erros[] =
                    "O estado não corresponde ao CEP informado.";

            }

        }

    }

}


/* ========================================
   VALIDAR NOME
======================================== */

if ($nome === "") {

    $erros[] =
        "Informe seu nome completo.";

} elseif (mb_strlen($nome) < 5) {

    $erros[] =
        "Informe seu nome completo.";

}


/* ========================================
   VALIDAR TELEFONE
======================================== */

$telefoneNumeros =
    preg_replace("/\D/", "", $telefone);


if (

    strlen($telefoneNumeros) !== 10 &&
    strlen($telefoneNumeros) !== 11

) {

    $erros[] =
        "Informe um telefone válido.";

}


/* ========================================
   VALIDAR NÚMERO
======================================== */

if ($numero === "") {

    $erros[] =
        "Informe o número da residência.";

}


/* ========================================
   BUSCAR LIVRO
======================================== */

$livro = null;


if ($idLivro) {

    $stmtLivro = $mysqli->prepare(
        "SELECT id, titulo, preco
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

        $erros[] =
            "O livro selecionado não existe.";

    }

}


/* ========================================
   VERIFICAR ERROS
======================================== */

if (!empty($erros)) {

    echo "<h1>Não foi possível continuar</h1>";

    echo "<ul>";

    foreach ($erros as $erro) {

        echo "<li>"
            . htmlspecialchars(
                $erro,
                ENT_QUOTES,
                "UTF-8"
            )
            . "</li>";

    }

    echo "</ul>";

    echo '<a href="javascript:history.back()">
            Voltar
          </a>';

    exit;
}


/* ========================================
   PEGAR PREÇO DO LIVRO
======================================== */

$total = (float) $livro["preco"];


/* ========================================
   DATA DA COMPRA
======================================== */

$dataCompra = date("Y-m-d");


/* ========================================
   STATUS INICIAL
======================================== */

$status = "PENDENTE";


/* ========================================
   CRIAR COMPRA
======================================== */

$stmtCompra = $mysqli->prepare(
    "INSERT INTO compras
    (
        id_user,
        id_livro,
        data_compra,
        total,
        status
    )
    VALUES (?, ?, ?, ?, ?)"
);


$stmtCompra->bind_param(
    "iisds",
    $idUsuario,
    $idLivro,
    $dataCompra,
    $total,
    $status
);


if (!$stmtCompra->execute()) {

    exit(
        "Erro ao criar a compra: "
        . htmlspecialchars(
            $stmtCompra->error,
            ENT_QUOTES,
            "UTF-8"
        )
    );

}


/* ========================================
   ID DA COMPRA
======================================== */

$idCompra = $stmtCompra->insert_id;


/* ========================================
   RESULTADO
======================================== */

echo "<h1>Compra criada!</h1>";

echo "<p>ID da compra: "
    . htmlspecialchars(
        $idCompra,
        ENT_QUOTES,
        "UTF-8"
    )
    . "</p>";

echo "<p>Livro: "
    . htmlspecialchars(
        $livro["titulo"],
        ENT_QUOTES,
        "UTF-8"
    )
    . "</p>";

echo "<p>Total: R$ "
    . number_format(
        $total,
        2,
        ",",
        "."
    )
    . "</p>";

echo "<p>Status: "
    . htmlspecialchars(
        $status,
        ENT_QUOTES,
        "UTF-8"
    )
    . "</p>";

?>
