// Consulta de frete da vitrine. Reaproveita o endpoint do checkout.
// Não grava valor/preço no navegador para uso no pagamento.
(() => {
    "use strict";

    const simulador = document.getElementById("simuladorFrete");
    if (!simulador) return;

    const formulario = document.getElementById("formSimuladorFrete");
    const campoCEP = document.getElementById("cepFrete");
    const botao = document.getElementById("btnCalcularFrete");
    const mensagem = document.getElementById("mensagemCalculoFrete");
    const resultados = document.getElementById("opcoesSimuladorFrete");

    const idLivro = Number(simulador.dataset.idLivro);
    const csrf = simulador.dataset.csrf;
    const moeda = (valor) => new Intl.NumberFormat("pt-BR", {
        style: "currency",
        currency: "BRL"
    }).format(valor);

    let controlador = null;
    let versaoConsulta = 0;

    function informar(texto, tipo = "normal") {
        mensagem.textContent = texto;
        mensagem.dataset.tipo = tipo;
    }

    function limparResultados() {
        resultados.replaceChildren();
        resultados.hidden = true;
    }

    campoCEP.addEventListener("input", () => {
        const digitos = campoCEP.value.replace(/\D/g, "").slice(0, 8);
        campoCEP.value = digitos.length > 5
            ? `${digitos.slice(0, 5)}-${digitos.slice(5)}`
            : digitos;

        versaoConsulta++;
        if (controlador) controlador.abort();
        controlador = null;
        botao.disabled = false;
        informar("");
        limparResultados();
    });

    formulario.addEventListener("submit", async (evento) => {
        evento.preventDefault();

        const cep = campoCEP.value.replace(/\D/g, "");
        if (!/^\d{8}$/.test(cep)) {
            limparResultados();
            informar("Informe um CEP válido com 8 números.", "erro");
            campoCEP.focus();
            return;
        }

        versaoConsulta++;
        const atual = versaoConsulta;
        if (controlador) controlador.abort();
        controlador = new AbortController();
        botao.disabled = true;
        limparResultados();
        informar("Consultando preços e prazos dos Correios…");

        try {
            const resposta = await fetch("../../Backend/cotarFrete.php", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json"
                },
                body: JSON.stringify({ cep, id_livro: idLivro, csrf }),
                signal: controlador.signal
            });

            const dados = await resposta.json().catch(() => null);
            if (atual !== versaoConsulta) return;

            if (!resposta.ok || !dados?.sucesso) {
                throw new Error(dados?.mensagem ||
                    (resposta.status === 401 || resposta.status === 403
                        ? "Faça login para consultar o frete."
                        : "Não foi possível calcular o frete. Tente novamente."));
            }

            if (!Array.isArray(dados.opcoes) || dados.opcoes.length === 0) {
                informar("Os Correios não possuem opções de envio para este CEP.");
                return;
            }

            const subtotal = Number(dados.subtotal);
            let exibidas = 0;

            for (const opcao of dados.opcoes) {
                // O próprio backend do checkout já limita os serviços aos Correios.
                const valorFrete = Number(opcao.valor);
                if (!Number.isFinite(valorFrete) || valorFrete < 0) continue;

                const item = document.createElement("div");
                item.className = "simulador-frete-opcao";

                const info = document.createElement("div");
                info.className = "simulador-frete-opcao-info";

                const servico = document.createElement("strong");
                servico.textContent = [opcao.transportadora, opcao.nome]
                    .filter(Boolean).join(" — ") || "Correios";

                const prazo = document.createElement("span");
                const dias = Number(opcao.prazo_dias);
                prazo.textContent = opcao.prazo_dias != null && Number.isFinite(dias)
                    ? `Prazo estimado: ${dias} ${dias === 1 ? "dia" : "dias"}`
                    : "Prazo indisponível";
                info.append(servico, prazo);

                const valores = document.createElement("div");
                valores.className = "simulador-frete-opcao-valores";
                const preco = document.createElement("strong");
                preco.textContent = valorFrete === 0 ? "Grátis" : moeda(valorFrete);
                valores.append(preco);

                if (Number.isFinite(subtotal) && subtotal >= 0) {
                    const total = document.createElement("small");
                    total.textContent = `Total: ${moeda(subtotal + valorFrete)}`;
                    valores.append(total);
                }

                item.append(info, valores);
                resultados.append(item);
                exibidas++;
            }

            resultados.hidden = exibidas === 0;
            informar(exibidas > 0
                ? "Opções disponíveis para o CEP informado:"
                : "Não há opções de envio válidas para este CEP.");
        } catch (erro) {
            if (atual !== versaoConsulta || erro.name === "AbortError") return;
            limparResultados();
            informar(erro.message || "Falha na consulta. Tente novamente.", "erro");
        } finally {
            if (atual === versaoConsulta) {
                botao.disabled = false;
                controlador = null;
            }
        }
    });
})();
