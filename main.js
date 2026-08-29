// Quando user fizer scroll executar a myFuntion
window.onscroll = function() {myFunction()};

var header = document.getElementById("myHeader");

var sticky = header.offsetTop;

// Adicionar a classe sticky ao header quando chega à posição de scroll e remover quando sai dessa posição.
function myFunction() {
  if (window.pageYOffset > sticky) {
    header.classList.add("sticky");
  } else {
    header.classList.remove("sticky");
  }
} 

document.querySelector('#botaoAbreMenu').addEventListener('click', () => {
    event.preventDefault()
    document.querySelector('.menuAberto').classList.toggle('ativo')
})


async function buscarLivros() {

    const container = document.querySelector(".livros");

    // Se não estiver na página de livros, não faz nada
    if (!container) {
        return;
    }

    try {

        const resposta = await fetch(
            "http://localhost:8000/Backend/livros.php"
        );

        const livros = await resposta.json();

        livros.forEach((livro, index) => {

            const classe = index % 2 === 0 ? "par" : "impar";

            container.innerHTML += `
                <div class="livro ${classe}">

                    <img 
                        src="${livro.capa || './Frontend/imgs/placeholder.png'}"
                        alt="${livro.titulo}"
                    >

                    <div class="infoLivro">

                        <h2>${livro.titulo}</h2>

                        <p>${livro.autor}</p>

                        <button onclick="window.location.href='./Frontend/comprar/comprar.html?id=${livro.id}'">
                            Comprar
                        </button>

                    </div>

                </div>
            `;
        });

    } catch (erro) {

        console.error("Erro ao buscar livros:", erro);

    }
}

buscarLivros();


async function carregarLivro() {


    if(!document.querySelector("#tituloLivro")) return
    // Pega ?id=2 da URL
    const parametros = new URLSearchParams(window.location.search);

    const id = parametros.get("id");

    console.log("Livro selecionado:", id);

    if (!id) {
        console.error("Nenhum livro foi selecionado.");
        return;
    }

    try {

        const resposta = await fetch(
            `http://localhost:8000/Backend/livro.php?id=${id}`
        );

        const livro = await resposta.json();

        console.log("Livro recebido:", livro);

        // Preenche a página
        document.querySelector("#tituloLivro").textContent =
            livro.titulo;

        document.querySelector("#autorLivro").textContent =
            livro.autor;

        document.querySelector("#precoLivro").textContent =
            `R$ ${livro.preco}`;

        // Capa
        if (livro.capa) {
            document.querySelector("#capaLivro").src =
                livro.capa;
        }

    } catch (erro) {

        console.error("Erro ao carregar livro:", erro);

    }
}

carregarLivro();
