/* Apenas visual: reorganiza os elementos já existentes. Não altera envio, validação ou fetch. */
(() => {
  const form = document.getElementById('formEndereco');
  if (!form) return;
  const $ = id => document.getElementById(id);
  const el = (tag, classe, ...filhos) => {
    const e = document.createElement(tag);
    e.className = classe;
    e.append(...filhos);
    return e;
  };
  document.body.classList.add('checkout');

  const campo = id => {
    const input = $(id), rotulo = input.previousElementSibling;
    rotulo.textContent = rotulo.textContent.replace(':', '');
    return el('div', 'campo campo-' + id, rotulo, input);
  };
  const c = {};
  // O rótulo do CEP precisa ser capturado antes de mover o campo
  ['nome','cpf','telefone','cep','rua','numero','complemento','bairro','cidade','estado']
    .forEach(id => c[id] = campo(id));
  c.cep.append(el('div', 'linha-cep', $('cep'), $('consultarCEP')), $('mensagemCEP'));

  const esquerda = el('div', 'coluna-dados',
    document.querySelector('.botaoVoltar'), document.querySelector('.dadosParaEntrega h1'));
  const status = document.querySelector('.dadosParaEntrega > p[role="status"]');
  if (status) esquerda.append(status);
  esquerda.append(c.nome, c.cpf, c.telefone, el('hr', ''), c.cep, c.rua, c.numero,
    c.complemento, c.bairro, c.cidade, c.estado);

  const [arrependimento, pagamento] = form.querySelectorAll(':scope > strong');
  arrependimento.className = 'arrependimento';
  pagamento.className = 'seguro';
  const direita = el('div', 'coluna-pedido',
    form.querySelector('.resumo-frete'), $('avancarCheckout'), $('erroEndereco'), pagamento);
  const aviso = form.querySelector('.aviso-acompanhamento');
  if (aviso) direita.append(aviso);
  direita.append(arrependimento);

  form.querySelectorAll(':scope > br').forEach(br => br.remove());
  form.append(esquerda, direita,
    el('div', 'barra-preco', el('span', '', 'livro'), el('strong', '', $('valorLivro').textContent)));

  const topo = el('header', 'topo');
  topo.innerHTML = `
    <div class="logo">
      <svg viewBox="0 0 40 40" aria-hidden="true"><rect width="40" height="40"/>
        <path d="M0 0L40 40M40 0L0 40M20 0V40M0 20H40M10 0L30 40M30 0L10 40M0 10L40 30M0 30L40 10"/>
        <circle cx="20" cy="20" r="3"/></svg>
      <div><b>bricô.</b><span>editora</span></div>
    </div>
    <ol><li aria-current="step"><i>1</i><span>entrega</span></li><li><i>2</i><span>pagamento</span></li></ol>`;
  document.body.prepend(topo);
})();
