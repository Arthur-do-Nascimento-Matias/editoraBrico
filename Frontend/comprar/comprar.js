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
