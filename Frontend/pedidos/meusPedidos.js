(() => {
  'use strict';

  const pedidos = [...document.querySelectorAll('[data-order-id]')];
  const mensagem = document.getElementById('mensagem-atualizacao');
  if (pedidos.length === 0) return;

  const urlConsulta = '../../Backend/consultarPagamento.php';
  let consultando = false;
  let encerrar = false;

  async function verificarPagamentos() {
    if (consultando || encerrar || document.hidden) return;
    consultando = true;

    try {
      for (const pedido of pedidos) {
        const id = pedido.dataset.orderId;
        const resposta = await fetch(`${urlConsulta}?id=${encodeURIComponent(id)}`, {
          credentials: 'same-origin',
          cache: 'no-store',
          headers: { Accept: 'application/json' }
        });

        if (resposta.status === 401) {
          encerrar = true;
          if (mensagem) mensagem.textContent = 'Sua sessão expirou. Entre novamente.';
          break;
        }
        if (!resposta.ok) continue;

        const dados = await resposta.json();
        if (!dados.ok) continue;
        const pagamentoMudou = String(dados.status_pagamento ?? '').trim().toUpperCase() !== pedido.dataset.paymentStatus;
        const entregaMudou = String(dados.status ?? '').trim().toUpperCase() !== pedido.dataset.deliveryStatus;
        if (pagamentoMudou || entregaMudou) {
          encerrar = true;
          if (mensagem) mensagem.textContent = 'Pagamento atualizado! Recarregando…';
          window.location.reload();
          return;
        }
      }
      if (!encerrar && mensagem) {
        mensagem.textContent = 'Acompanhamento automático ativo';
      }
    } catch (erro) {
      if (mensagem) mensagem.textContent = 'Sem conexão para atualizar. Tentaremos novamente.';
    } finally {
      consultando = false;
    }
  }

  verificarPagamentos();
  const intervalo = window.setInterval(verificarPagamentos, 15000);
  window.addEventListener('pagehide', () => window.clearInterval(intervalo), { once: true });
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) verificarPagamentos();
  });
})();
