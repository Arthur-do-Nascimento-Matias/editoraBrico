/* Carrossel progressivo das chamadas editoriais da Editora Bricô. */
(() => {
    "use strict";

    const carrossel = document.getElementById("carrosselEditorial");
    if (!carrossel) return;

    const slides = [...carrossel.querySelectorAll(".autores-slide")];
    const controles = carrossel.querySelector(".autores-carrossel-controles");
    if (slides.length < 2 || !controles) return;

    const pontos = [...controles.querySelectorAll(".autores-carrossel-ponto")];
    const contador = controles.querySelector(".autores-carrossel-contador");
    const pausarBotao = controles.querySelector(".autores-carrossel-pausa");
    let indice = Number.parseInt(carrossel.dataset.indiceInicial ?? "0", 10);
    if (!Number.isInteger(indice) || indice < 0 || indice >= slides.length) indice = 0;

    const movimentoReduzido = window.matchMedia("(prefers-reduced-motion: reduce)");
    let pausado = movimentoReduzido.matches;
    let timer = null;

    const doisDigitos = (numero) => String(numero).padStart(2, "0");
    const usuarioLendo = () => carrossel.matches(":hover") || carrossel.contains(document.activeElement);

    function cancelarRotacao() {
        if (timer !== null) {
            window.clearTimeout(timer);
            timer = null;
        }
    }

    function agendarRotacao() {
        cancelarRotacao();
        if (pausado || movimentoReduzido.matches || document.hidden || usuarioLendo()) return;
        // A chamada inteira deve ter tempo para ser lida, mesmo quando longa.
        const tamanho = slides[indice].querySelector("blockquote")?.textContent?.length ?? 0;
        const espera = Math.max(12000, Math.min(45000, tamanho * 90));
        timer = window.setTimeout(() => irPara(indice + 1), espera);
    }

    function irPara(novoIndice) {
        indice = (novoIndice + slides.length) % slides.length;
        slides.forEach((slide, atual) => { slide.hidden = atual !== indice; });
        pontos.forEach((ponto, atual) => {
            ponto.setAttribute("aria-pressed", atual === indice ? "true" : "false");
        });
        contador.textContent = `${doisDigitos(indice + 1)} / ${doisDigitos(slides.length)}`;
        agendarRotacao();
    }

    controles.querySelectorAll("[data-direcao]").forEach(botao => {
        botao.addEventListener("click", () => irPara(indice + Number(botao.dataset.direcao)));
    });
    pontos.forEach((ponto, posicao) => {
        ponto.addEventListener("click", () => irPara(posicao));
    });
    pausarBotao.addEventListener("click", () => {
        pausado = !pausado;
        pausarBotao.textContent = pausado ? "continuar" : "pausar";
        pausarBotao.setAttribute("aria-label", pausado ? "Retomar rotação automática" : "Pausar rotação automática");
        pausarBotao.setAttribute("aria-pressed", pausado ? "true" : "false");
        agendarRotacao();
    });

    carrossel.addEventListener("mouseenter", cancelarRotacao);
    carrossel.addEventListener("mouseleave", agendarRotacao);
    carrossel.addEventListener("focusin", cancelarRotacao);
    carrossel.addEventListener("focusout", () => window.setTimeout(agendarRotacao, 0));
    document.addEventListener("visibilitychange", agendarRotacao);
    movimentoReduzido.addEventListener?.("change", () => {
        if (movimentoReduzido.matches) {
            pausado = true;
            pausarBotao.textContent = "continuar";
            pausarBotao.setAttribute("aria-label", "Retomar rotação automática");
            pausarBotao.setAttribute("aria-pressed", "true");
        }
        agendarRotacao();
    });

    controles.hidden = false;
    irPara(indice);
})();
