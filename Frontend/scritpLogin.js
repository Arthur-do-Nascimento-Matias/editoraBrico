const troca = document.querySelector(".troca-cadastro");
const trocaL = document.querySelector(".troca-login");

troca.addEventListener("click", trocaFormularios);
trocaL.addEventListener("click", trocaFormularios);
function trocaFormularios() {
  const cadastrar = document.querySelector(".cadastrar");
  const login = document.querySelector(".login");
  const formularios = document.querySelector(".formularios");
  const card = document.querySelector(".card");
  cadastrar.classList.toggle("none");
  login.classList.toggle("active");
  login.classList.toggle("none");
  formularios.classList.toggle("active");
  card.classList.toggle("active");
}
