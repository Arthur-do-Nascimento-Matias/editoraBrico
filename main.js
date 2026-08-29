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

    const botaoExcluir = usuarioEhAdm
    const container = document.querySelector(".livros");

    if (!container) {
        return;
    }

    try {

        const resposta = await fetch(
            "http://localhost:8000/Backend/livros.php"
        );

        if (!resposta.ok) {
            throw new Error(
                `Erro HTTP: ${resposta.status}`
            );
        }

        const livros = await resposta.json();

        console.log("Livros recebidos:", livros);

        container.innerHTML = "";

        livros.forEach((livro, index) => {

            const classe =
                index % 2 === 0 ? "par" : "impar";

            container.innerHTML += `

                <div class="livro ${classe}">

                    <img
                        src="http://localhost:8000/Backend/capa.php?id=${livro.id}"
                        alt="${livro.titulo}"
                    >

                    <div class="infoLivro">

                        <h2>
                            ${livro.titulo}
                        </h2>

                        <p>
                            ${livro.autor}
                        </p>

                        <p>
                            R$ ${livro.preco}
                        </p>

                        <button
                            onclick="window.location.href='./Frontend/comprar/comprar.html?id=${livro.id}'"
                        >
                            Comprar
                        </button>
                        
                    </div>

                </div>

            `
            if(botaoExcluir){

                document.querySelector('.infoLivro').innerHTML += 
                `
                        <form
                            action="./Frontend/admin/excluirLivro.php"
                            method="POST"
                            onsubmit="return confirm('Tem certeza que deseja excluir este livro?')"
                        >

                            <input
                                type="hidden"
                                name="id"
                                value="${livro.id}"
                            >

                            <button type="submit">
                                Excluir
                            </button>

                        </form>
                   
 `
            }

        });

    } catch (erro) {

        console.error(
            "Erro ao buscar livros:",
            erro
        );

    }
}

buscarLivros();


async function carregarLivro() {

    if (!document.querySelector("#tituloLivro")) {
        return;
    }

    const parametros =
        new URLSearchParams(window.location.search);

    const id = parametros.get("id");

    console.log("Livro selecionado:", id);

    if (!id) {

        console.error(
            "Nenhum livro foi selecionado."
        );

        return;
    }

    try {

        const resposta = await fetch(
            `http://localhost:8000/Backend/livro.php?id=${id}`
        );

        if (!resposta.ok) {

            throw new Error(
                `Erro HTTP: ${resposta.status}`
            );

        }

        const livro = await resposta.json();

        console.log(
            "Livro recebido:",
            livro
        );


        document.querySelector(
            "#tituloLivro"
        ).textContent = livro.titulo;


        document.querySelector(
            "#autorLivro"
        ).textContent = livro.autor;


        document.querySelector(
            "#precoLivro"
        ).textContent =
            `R$ ${livro.preco}`;


        /*
         * A capa agora vem do banco através
         * do capa.php
         */

        const capa =
            document.querySelector("#capaLivro");

        capa.src =
            `http://localhost:8000/Backend/capa.php?id=${livro.id}`;

        capa.alt =
            `Capa de ${livro.titulo}`;


    } catch (erro) {

        console.error(
            "Erro ao carregar livro:",
            erro
        );

    }

}

carregarLivro();
