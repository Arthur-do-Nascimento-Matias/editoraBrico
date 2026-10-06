<?php

session_start();

if (!isset($_SESSION["id"])) {

    header("Location: ../login/login.php");

    exit;
}


/* Recebe o ID do livro pela URL */

$idLivro = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT
);

if (!$idLivro) {
    exit("Livro inválido.");
}

?>

<!DOCTYPE html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Comprar</title>

    <link
        rel="stylesheet"
        href="endereco.css"
    >

    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >

    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=Cinzel:wght@400..900&display=swap"
        rel="stylesheet"
    >

</head>

<body>

    <div class="content">

        <div class="conteudo">

            <div class="dadosParaEntrega">

                <a
                    href="javascript:history.back()"
                    class="botaoVoltar"
                >
                    ← Voltar
                </a>

                <h1>
                    Dados para entrega
                </h1>


                <form
                    id="formEndereco"
                    method="POST"
                    action="validarEndereco.php"
                >

                    <!-- ID DO LIVRO -->

                    <input
                        type="hidden"
                        name="id_livro"
                        value="<?= htmlspecialchars($idLivro) ?>"
                    >


                    <!-- CPF -->

                    <p>
                        CPF:
                    </p>

                    <input
                        type="text"
                        id="cpf"
                        name="cpf"
                        placeholder="000.000.000-00"
                        maxlength="14"
                        required
                    >


                    <p>
                        CEP:
                    </p>

                    <input
                        type="text"
                        id="cep"
                        name="cep"
                        placeholder="00000-000"
                        maxlength="9"
                        required
                    >


                    <button
                        type="button"
                        id="consultarCEP"
                    >
                        Consultar CEP
                    </button>


                    <div id="mensagemCEP"></div>


                    <p>
                        Rua / Avenida:
                    </p>

                    <input
                        type="text"
                        id="rua"
                        name="rua"
                        required
                    >


                    <p>
                        Bairro:
                    </p>

                    <input
                        type="text"
                        id="bairro"
                        name="bairro"
                        required
                    >


                    <p>
                        Cidade:
                    </p>

                    <input
                        type="text"
                        id="cidade"
                        name="cidade"
                        required
                    >


                    <p>
                        Estado:
                    </p>

                    <input
                        type="text"
                        id="estado"
                        name="estado"
                        required
                    >


                    <p>
                        Número da casa:
                    </p>

                    <input
                        type="text"
                        id="numero"
                        name="numero"
                        required
                    >


                    <p>
                        Complemento: (opcional)
                    </p>

                    <input
                        type="text"
                        id="complemento"
                        name="complemento"
                    >


                    <p>
                        Nome completo:
                    </p>

                    <input
                        type="text"
                        id="nome"
                        name="nome"
                        required
                    >


                    <p>
                        Número de telefone:
                    </p>

                    <input
                        type="text"
                        id="telefone"
                        name="telefone"
                        placeholder="(00) 00000-0000"
                        required
                    >


                    <br>
                    <br>


                    <button type="submit">
                        Avançar
                    </button>

                </form>

            </div>

        </div>

    </div>


    <footer>

        <div class="infoFooter cinzel">

            <p>
                Contato: asdafafa@gmail.com
            </p>

        </div>

    </footer>


    <script src="../../main.js"></script>


    <script>

        const cepInput =
            document.getElementById("cep");

        const consultarCEP =
            document.getElementById("consultarCEP");

        const rua =
            document.getElementById("rua");

        const bairro =
            document.getElementById("bairro");

        const cidade =
            document.getElementById("cidade");

        const estado =
            document.getElementById("estado");

        const mensagemCEP =
            document.getElementById("mensagemCEP");


        consultarCEP.addEventListener(
            "click",
            async function () {

                /* Remove tudo que não for número */

                const cep =
                    cepInput.value.replace(/\D/g, "");


                /* Verifica se possui 8 números */

                if (cep.length !== 8) {

                    mensagemCEP.textContent =
                        "Digite um CEP válido.";

                    return;
                }


                mensagemCEP.textContent =
                    "Consultando CEP...";


                try {

                    const resposta =
                        await fetch(
                            "consultarCEP.php?cep="
                            + encodeURIComponent(cep)
                        );


                    const dados =
                        await resposta.json();


                    if (!dados.sucesso) {

                        mensagemCEP.textContent =
                            dados.mensagem;

                        rua.value = "";
                        bairro.value = "";
                        cidade.value = "";
                        estado.value = "";

                        return;
                    }


                    /* CEP encontrado */

                    rua.value =
                        dados.logradouro;

                    bairro.value =
                        dados.bairro;

                    cidade.value =
                        dados.localidade;

                    estado.value =
                        dados.uf;


                    mensagemCEP.textContent =
                        "CEP encontrado!";


                } catch (erro) {

                    console.error(erro);

                    mensagemCEP.textContent =
                        "Não foi possível consultar o CEP.";
                }

            }
        );


        // Máscara do CPF

        const cpfInput =
            document.getElementById("cpf");

        cpfInput.addEventListener(
            "input",
            function () {

                let cpf =
                    this.value.replace(/\D/g, "");

                cpf = cpf.substring(0, 11);

                if (cpf.length > 9) {

                    cpf =
                        cpf.replace(
                            /(\d{3})(\d{3})(\d{3})(\d{1,2})/,
                            "$1.$2.$3-$4"
                        );

                } else if (cpf.length > 6) {

                    cpf =
                        cpf.replace(
                            /(\d{3})(\d{3})(\d{1,3})/,
                            "$1.$2.$3"
                        );

                } else if (cpf.length > 3) {

                    cpf =
                        cpf.replace(
                            /(\d{3})(\d{1,3})/,
                            "$1.$2"
                        );

                }

                this.value = cpf;

            }
        );

    </script>

</body>

</html>

