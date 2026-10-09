(() => {
  'use strict';
  for (const form of document.querySelectorAll('[data-status-form]')) {
    const select = form.querySelector('[data-escolha-status]');
    const wrapper = form.querySelector('[data-campo-rastreio]');
    const input = form.querySelector('[data-input-rastreio]');
    const botao = form.querySelector('[data-botao-submit]');
    if (!select || !input || !wrapper) continue;

    function atualizar() {
      const precisaRastreio = select.value === 'ENVIADO';
      wrapper.hidden = !precisaRastreio;
      input.required = precisaRastreio;
      if (!precisaRastreio) input.value = '';
      botao.textContent = select.value === 'ENTREGUE'
        ? 'Confirmar entrega →'
        : select.value === 'ENVIADO'
          ? 'Registrar envio e avisar cliente →'
          : 'Iniciar preparação →';
    }
    select.addEventListener('change', atualizar);
    form.addEventListener('submit', (evento) => {
      if (select.value === 'ENVIADO' && input.value.trim().length < 4) {
        evento.preventDefault();
        input.focus();
        input.reportValidity();
        return;
      }
      if (select.value === 'ENTREGUE' && !window.confirm('Confirma que este pedido foi entregue? O cliente receberá um e-mail.')) {
        evento.preventDefault();
      }
    });
    atualizar();
  }
})();
