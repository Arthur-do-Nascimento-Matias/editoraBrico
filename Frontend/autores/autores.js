/* Carrossel editorial — Editora Bricô.
   Navegação por setas, indicadores, teclado e swipe; rotação automática.
   A rotação só pausa explicitamente, com a aba oculta ou com movimento reduzido.
*/
(() => {
    "use strict";

    function iniciarCarrossel() {
        const carrossel = document.getElementById("carrosselEditorial");
        if (!carrossel) return;

        const slides = Array.from(carrossel.querySelectorAll(".autores-slide"));
        const controles = carrossel.querySelector(".autores-carrossel-controles");
        if (slides.length < 2 || !controles) return;

        const pontos = Array.from(controles.querySelectorAll(".autores-carrossel-ponto"));
        const contador = controles.querySelector(".autores-carrossel-contador");
        const botaoPausa = controles.querySelector(".autores-carrossel-pausa");
        const movimentoReduzido = window.matchMedia?.("(prefers-reduced-motion: reduce)") ?? { matches: false };

        const inicial = Number.parseInt(carrossel.dataset.indiceInicial || "0", 10);
        let indice = Number.isInteger(inicial) && inicial >= 0 && inicial < slides.length ? inicial : 0;
        let pausado = false;
        let timer = null;
        let inicioToque = null;

        const formatar = (numero) => String(numero).padStart(2, "0");

        function cancelarTimer() {
            if (timer !== null) {
                window.clearTimeout(timer);
                timer = null;
            }
        }

        function atualizarBotaoPausa() {
            if (!botaoPausa) return;
            botaoPausa.hidden = movimentoReduzido.matches;
            botaoPausa.textContent = pausado ? "continuar" : "pausar";
            botaoPausa.setAttribute("aria-pressed", String(pausado));
            botaoPausa.setAttribute("aria-label", pausado ? "Retomar rotação automática" : "Pausar rotação automática");
        }

        function agendar() {
            cancelarTimer();
            if (pausado || movimentoReduzido.matches || document.hidden) return;
            const caracteres = slides[indice].querySelector("blockquote")?.textContent?.length ?? 0;
            const espera = Math.max(8500, Math.min(24000, caracteres * 65));
            timer = window.setTimeout(() => irPara(indice + 1), espera);
        }

        function irPara(posicao) {
            indice = ((posicao % slides.length) + slides.length) % slides.length;
            slides.forEach((slide, pos) => {
                slide.hidden = pos !== indice;
                slide.setAttribute("aria-hidden", String(pos !== indice));
            });
            pontos.forEach((ponto, pos) => {
                ponto.setAttribute("aria-pressed", String(pos === indice));
            });
            if (contador) contador.textContent = `${formatar(indice + 1)} / ${formatar(slides.length)}`;
            agendar();
        }

        controles.querySelectorAll("[data-direcao]").forEach((botao) => {
            botao.addEventListener("click", () => {
                const direcao = Number.parseInt(botao.dataset.direcao || "0", 10);
                if (direcao === -1 || direcao === 1) irPara(indice + direcao);
            });
        });

        pontos.forEach((ponto, pos) => {
            ponto.addEventListener("click", () => irPara(pos));
        });

        botaoPausa?.addEventListener("click", () => {
            pausado = !pausado;
            atualizarBotaoPausa();
            agendar();
        });

        carrossel.addEventListener("keydown", (evento) => {
            if (evento.altKey || evento.ctrlKey || evento.metaKey) return;
            if (evento.key === "ArrowRight") {
                evento.preventDefault();
                irPara(indice + 1);
            } else if (evento.key === "ArrowLeft") {
                evento.preventDefault();
                irPara(indice - 1);
            }
        });

        carrossel.addEventListener("touchstart", (evento) => {
            const toque = evento.changedTouches?.[0];
            if (toque) inicioToque = { x: toque.clientX, y: toque.clientY };
        }, { passive: true });
        carrossel.addEventListener("touchend", (evento) => {
            const toque = evento.changedTouches?.[0];
            if (!toque || !inicioToque) return;
            const deslocamentoX = toque.clientX - inicioToque.x;
            const deslocamentoY = toque.clientY - inicioToque.y;
            inicioToque = null;
            if (Math.abs(deslocamentoX) > 45 && Math.abs(deslocamentoX) > Math.abs(deslocamentoY) * 1.3) {
                irPara(indice + (deslocamentoX < 0 ? 1 : -1));
            }
        }, { passive: true });

        document.addEventListener("visibilitychange", agendar);
        movimentoReduzido.addEventListener?.("change", () => {
            atualizarBotaoPausa();
            agendar();
        });
        window.addEventListener("pagehide", cancelarTimer);

        controles.hidden = false;
        atualizarBotaoPausa();
        irPara(indice);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", iniciarCarrossel, { once: true });
    } else {
        iniciarCarrossel();
    }
})();
