/* Editora Bricô — JavaScript da página inicial.
 * Os livros da home já são carregados no servidor pelo index.php.
 * A faixa "editora bricô" é animada pelo index.css, sem JavaScript.
 */
(() => {
    'use strict';

    // Compatibilidade com cabeçalhos antigos que usam #myHeader.
    const header = document.getElementById('myHeader');
    if (header) {
        const inicio = header.offsetTop;
        const atualizarHeader = () => {
            header.classList.toggle('sticky', window.scrollY > inicio);
        };
        window.addEventListener('scroll', atualizarHeader, { passive: true });
        atualizarHeader();
    }

    // Compatibilidade com o menu antigo; o index atual não usa esses seletores.
    const botaoMenu = document.getElementById('botaoAbreMenu');
    const menu = document.querySelector('.menuAberto');
    if (botaoMenu && menu) {
        botaoMenu.addEventListener('click', (evento) => {
            evento.preventDefault();
            menu.classList.toggle('ativo');
        });
    }

    // O HTML atual não tem .livros, #tituloLivro, #autorLivro ou #precoLivro.
    // Por isso, buscarLivros()/carregarLivro() da antiga versão não são
    // executados aqui: o PHP já entrega esses dados com os links corretos.
})();
