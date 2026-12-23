const zoom = document.querySelector(".zoomLivro");
const imagem = document.querySelector("#capaLivro");

zoom.addEventListener("mousemove", (e) => {
    const rect = zoom.getBoundingClientRect();

    const x = ((e.clientX - rect.left) / rect.width) * 100;
    const y = ((e.clientY - rect.top) / rect.height) * 100;

    imagem.style.transformOrigin = `${x}% ${y}%`;
    imagem.style.transform = "scale(1.5)";
});

zoom.addEventListener("mouseleave", () => {
    imagem.style.transform = "scale(1)";
    imagem.style.transformOrigin = "center center";
});

(() => {
    const botao = document.getElementById('botaoContracapa');
    const img = document.getElementById('capaLivro');
    if (!botao || !img) return;

    const capa = { src: img.src, alt: img.alt };
    const contracapa = { src: botao.dataset.src, alt: botao.dataset.alt };
    let virado = false;

    botao.addEventListener('click', async () => {
        const destino = virado ? capa : contracapa;
        botao.disabled = true;
        try {
            // Carrega antes, para não piscar.
            const previa = new Image();
            previa.src = destino.src;
            await previa.decode();

            const saida = img.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 200, fill: 'forwards' });
            await saida.finished;
            img.src = destino.src;
            img.alt = destino.alt;
            await img.decode();
            saida.cancel();
            img.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 250 });

            virado = !virado;
            botao.textContent = virado ? 'ver capa ↻' : 'ver contracapa ↻';
        } catch (erro) {
            console.error('Não foi possível carregar a imagem:', erro);
        } finally {
            botao.disabled = false;
        }
    });
})();
