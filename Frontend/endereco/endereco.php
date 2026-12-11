<?php
require_once __DIR__ . '/../../Backend/modoLancamento.php';
bricoBloquearCheckout();


if (session_status() !== PHP_SESSION_ACTIVE) {

    session_start();

}

$idLivro = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$idLivro) {

    http_response_code(400);

    exit('Livro inválido.');

}

require_once __DIR__ . '/../../Backend/conexao.php';

require_once __DIR__ . '/../../Backend/descontos.php';
require_once __DIR__ . '/../../Backend/nuvemshop.php';
// Com a Nuvemshop, o frete é calculado por ela no pagamento (o site só repassa o endereço).
$freteNaNuvemshop = bricoGatewayPagamento() === 'nuvemshop';

$stmt = $mysqli->prepare('SELECT titulo, preco, desconto_percentual FROM livro WHERE id = ? LIMIT 1');

$stmt->bind_param('i', $idLivro);

$stmt->execute();

$livro = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$livro) {

    http_response_code(404);

    exit('Livro não encontrado.');

}

$precoFinalCentavos = bricoPrecoComDescontoCentavos($livro['preco'], $livro['desconto_percentual']);

$temDesconto = bricoTemDesconto($livro['preco'], $livro['desconto_percentual']);

$_SESSION['csrf_checkout'] ??= bin2hex(random_bytes(32));

// Restaura os campos de um checkout interrompido para autenticação.

$checkoutPendente = $_SESSION['checkout_pendente'] ?? null;

if (is_array($checkoutPendente) && (int) ($checkoutPendente['id_livro'] ?? 0) !== (int) $idLivro) {

    unset($_SESSION['checkout_pendente']);

    $checkoutPendente = null;

}

$camposSalvos = is_array($checkoutPendente)

    && time() - (int) ($checkoutPendente['criado_em'] ?? 0) <= 3600

    && is_array($checkoutPendente['dados'] ?? null)

    ? $checkoutPendente['dados']

    : [];

function valorCampoCheckout(array $dados, string $campo): string

{

    return htmlspecialchars((string) ($dados[$campo] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

}

// Limpa a cotação apenas quando pertence a outro livro.

// Não a apaga ao voltar do login: a validação do frete permanece no servidor.

if (isset($_SESSION['cotacao_frete'])

    && (int) ($_SESSION['cotacao_frete']['livro'] ?? 0) !== (int) $idLivro) {

    unset($_SESSION['cotacao_frete']);

}

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Dados para entrega — Editora Brico</title>

    <link rel="stylesheet" href="endereco.css">

    <link

        rel="icon"

        type="image/png"

        href="../imgs/faviconPreto.png"

        media="(prefers-color-scheme: light)"

    >

    <link

        rel="icon"

        type="image/png"

        href="../imgs/faviconBranco.png"

        media="(prefers-color-scheme: dark)"

    >

    <style>

        /* Este bloco se sobrepõe aos estilos genéricos de endereco.css,

  principalmente às regras dos inputs do formulário. */

      .resumo-frete, .resumo-frete * { box-sizing: border-box; }

      .resumo-frete {

        width: 100%; max-width: 100%; min-width: 0;

        background: #fffdf8; border: 1px solid #decfc6;

        border-top: 4px solid #68002f; border-radius: 12px;

        padding: clamp(16px, 3vw, 22px); margin: 26px 0;

        color: #171820; font-family: Arial, sans-serif;

      }

      .resumo-frete h2 { margin: 0 0 12px; font-size: 20px; }

      #servicosFrete.servicos-frete {

        display: grid; width: 100%; min-width: 0;

        grid-template-columns: minmax(0, 1fr); gap: 10px; margin: 16px 0;

      }

      #servicosFrete label.servico-frete {

        display: grid; grid-template-columns: 20px minmax(0, 1fr) max-content;

        align-items: center; column-gap: 13px; row-gap: 5px;

        width: 100%; max-width: 100%; min-width: 0; min-height: 78px;

        margin: 0; padding: 16px;

        border: 1px solid #d4c6bd; border-radius: 9px;

        background: #fff; cursor: pointer; text-align: left;

        font-family: Arial, sans-serif; color: #171820;

      }

      #servicosFrete label.servico-frete:has(input:checked) {

        border-color: #68002f; outline: 2px solid #68002f;

        outline-offset: -2px; background: #fffafc;

      }

      #servicosFrete label.servico-frete input[type="radio"] {

          /* Override da regra global usada nos inputs do cadastro/endereço. */*

        appearance: auto; -webkit-appearance: radio;

        display: block; width: 19px !important; height: 19px !important;

        min-width: 19px; max-width: 19px; min-height: 19px;

        margin: 0 !important; padding: 0 !important;

        border: 0; border-radius: 50%;

        flex: none; box-shadow: none; accent-color: #68002f;

      }

      #servicosFrete .frete-opcao-info {

        display: block; width: auto; min-width: 0;

        white-space: normal; overflow-wrap: anywhere;

      }

      #servicosFrete .frete-opcao-info strong {

        display: block; font-size: 15px; line-height: 1.3;

      }

      #servicosFrete .frete-opcao-info small {

        display: block; margin-top: 5px; font-size: 12px;

        font-weight: 400; line-height: 1.35; color: #655e5e;

      }

      #servicosFrete .frete-opcao-preco {

        display: block; min-width: 0; text-align: right;

        font-size: 15px; white-space: nowrap;

      }

      .resumo-linha {

        display: flex; align-items: baseline; justify-content: space-between;

        gap: 12px; padding: 9px 0;

      }

      .resumo-linha strong { white-space: nowrap; }

      .resumo-total {

        border-top: 1px solid #decfc6; margin-top: 6px;

        padding-top: 13px; font-size: 18px; font-weight: bold;

      }

      .frete-msg { font-size: 13px; line-height: 1.5; }

      #avancarCheckout:disabled { opacity: .5; cursor: not-allowed; }

      @media (max-width: 430px) {

        #servicosFrete label.servico-frete {

          grid-template-columns: 20px minmax(0, 1fr); padding: 13px;

        }

        #servicosFrete .frete-opcao-preco {

          grid-column: 2; text-align: left; margin-top: 2px;

        }

      }

    </style>

</head>

<body>

 <div class="content"><div class="conteudo"><div class="dadosParaEntrega">

  <a class="botaoVoltar" href="javascript:history.back()">← Voltar</a>

  <h1>Dados para entrega</h1>

  <?php if ($camposSalvos): ?>

    <p role="status" style="margin:12px 0;line-height:1.5">

      Seus dados de entrega foram recuperados. <?= $freteNaNuvemshop ? 'Confira-os para continuar.' : 'Confirme a opção de frete para continuar.' ?>

    </p>

  <?php endif; ?>

  <form id="formEndereco" action="validarEndereco.php" method="POST">

   <input type="hidden" name="id_livro" value="<?= (int) $idLivro ?>">

   <input type="hidden" name="preco_exibido_centavos" value="<?= (int) $precoFinalCentavos ?>">

   <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_checkout'], ENT_QUOTES, 'UTF-8') ?>">

   <p>CPF:</p>

   <input id="cpf" name="cpf" type="text" placeholder="000.000.000-00" maxlength="14" required value="<?= valorCampoCheckout($camposSalvos, 'cpf') ?>">

   <p>CEP:</p>

   <input id="cep" name="cep" type="text" placeholder="00000-000" maxlength="9" required inputmode="numeric" value="<?= valorCampoCheckout($camposSalvos, 'cep') ?>">

   <button id="consultarCEP" type="button"><?= $freteNaNuvemshop ? 'Consultar CEP' : 'Consultar CEP e frete' ?></button>

   <div id="mensagemCEP" role="status"></div>

   <p>Rua / Avenida:</p><input id="rua" name="rua" type="text" required value="<?= valorCampoCheckout($camposSalvos, 'rua') ?>">

   <p>Bairro:</p><input id="bairro" name="bairro" type="text" required value="<?= valorCampoCheckout($camposSalvos, 'bairro') ?>">

   <p>Cidade:</p><input id="cidade" name="cidade" type="text" required value="<?= valorCampoCheckout($camposSalvos, 'cidade') ?>">

   <p>Estado:</p><input id="estado" name="estado" type="text" required maxlength="2" value="<?= valorCampoCheckout($camposSalvos, 'estado') ?>">

   <p>Número da casa:</p><input id="numero" name="numero" type="text" inputmode="numeric" maxlength="30" required value="<?= valorCampoCheckout($camposSalvos, 'numero') ?>">

   <p>Complemento (opcional):</p><input id="complemento" name="complemento" type="text" value="<?= valorCampoCheckout($camposSalvos, 'complemento') ?>">

   <p>Nome completo:</p><input id="nome" name="nome" type="text" required value="<?= valorCampoCheckout($camposSalvos, 'nome') ?>">

   <p>Número de telefone:</p><input id="telefone" name="telefone" type="text" inputmode="numeric" maxlength="30" placeholder="(00) 00000-0000" required value="<?= valorCampoCheckout($camposSalvos, 'telefone') ?>">

   <section class="resumo-frete" aria-label="Cotação e resumo do pedido">

      <h2>Entrega do pedido</h2>

      <p><strong><?= htmlspecialchars($livro['titulo'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong></p>

      <?php if ($temDesconto): ?>

          <div class="resumo-linha" style="color:#777;font-size:13px"><span>Preço original</span><del>R$ <?= number_format((float) $livro['preco'], 2, ',', '.') ?></del></div>

          <p style="margin:0;color:#68002f;font-weight:700;font-size:13px">Desconto de <?= htmlspecialchars(bricoTextoDesconto($livro['desconto_percentual']), ENT_QUOTES, 'UTF-8') ?>% aplicado</p>

      <?php endif; ?>

      <div class="resumo-linha"><span>Livro</span><strong id="valorLivro">R$ <?= number_format($precoFinalCentavos / 100, 2, ',', '.') ?></strong></div>

      <?php if ($freteNaNuvemshop): ?>
      <p class="frete-msg">O frete é calculado e somado no próximo passo, no pagamento seguro da Nuvemshop, de acordo com o CEP informado.</p>
      <div hidden>
      <?php endif; ?>
      <div id="servicosFrete" class="servicos-frete"><p class="frete-msg">Informe o CEP e clique em “Consultar CEP e frete”.</p></div>

      <div class="resumo-linha"><span>Frete escolhido</span><strong id="valorFrete">—</strong></div>

      <div class="resumo-linha resumo-total"><span>Total no Pix</span><strong id="valorTotal">—</strong></div>

      <p class="frete-msg" id="mensagemFrete" role="status"></p>
      <?php if ($freteNaNuvemshop): ?>
      </div>
      <?php endif; ?>

   </section>

  <strong>

    Em caso de arrependimento a compra poderá ser cancelada pelo site se o pedido ainda estiver em preparação. Caso contrário entre em contato com a editora.

  </strong>

  <br><br>

  <strong>

    <?= $freteNaNuvemshop ? 'Pagamento processado com segurança pela Nuvemshop.' : 'Pagamento exclusivamente por Pix.' ?>

  </strong>

   <?php if ($freteNaNuvemshop): ?>
   <aside class="aviso-acompanhamento" role="note" aria-label="Como acompanhar a entrega">
    <strong>Como acompanhar sua entrega</strong>
    <p>O pagamento deste pedido é feito no ambiente da <b>Nuvemshop</b>. Ao concluir a compra, você receberá a confirmação por e-mail.</p>
    <p>O envio do produto deve ser <b>acompanhado pela Nuvemshop</b>: as atualizações do pedido chegam ao e-mail informado lá. Guarde esse e-mail e, se precisar, consulte o pedido pelo link dele.</p>
   </aside>
   <?php endif; ?>

   <button id="avancarCheckout" type="submit"<?= $freteNaNuvemshop ? '' : ' disabled' ?>>Avançar para pagamento</button>
    <p id="erroEndereco" role="alert" aria-live="polite"
       style="display:none;color:#a61b29;margin:12px 0 0;font-size:14px;line-height:1.5;"></p>

  </form>

 </div></div></div>

 <footer><div class="infoFooter cinzel"><p>Editora Brico</p></div></footer>

 <script src="../../main.js"></script>

 <script>

 const cepInput = document.getElementById('cep');

 const mensagemCEP = document.getElementById('mensagemCEP');

 const mensagemFrete = document.getElementById('mensagemFrete');

 const servicosFrete = document.getElementById('servicosFrete');

 const valorFrete = document.getElementById('valorFrete');

 const valorTotal = document.getElementById('valorTotal');

 const avancar = document.getElementById('avancarCheckout');

 const idLivro = <?= (int) $idLivro ?>;

 const csrf = <?= json_encode($_SESSION['csrf_checkout']) ?>;

 const dadosRecuperados = <?= $camposSalvos ? 'true' : 'false' ?>;
 const freteNoSite = <?= $freteNaNuvemshop ? 'false' : 'true' ?>; // false: o frete é calculado pela Nuvemshop

 const moeda = valor => new Intl.NumberFormat('pt-BR', {style:'currency',currency:'BRL'}).format(valor);

 let sequencia = 0;

 let subtotal = <?= json_encode($precoFinalCentavos / 100) ?>;

 function invalidarFrete(texto = 'Calcule o frete para continuar.') {

   sequencia++;
   if (!freteNoSite) { return; }

   avancar.disabled = true;

   valorFrete.textContent = '—';

   valorTotal.textContent = '—';

   servicosFrete.replaceChildren();

   mensagemFrete.textContent = texto;

 }

 cepInput.addEventListener('input', () => invalidarFrete('O CEP mudou. Faça uma nova cotação.'));

 document.getElementById('consultarCEP').addEventListener('click', async () => {

   const cep = cepInput.value.replace(/\D/g, '');

   invalidarFrete('Consultando PAC dos Correios…');

   const atual = sequencia;

   if (cep.length !== 8) {

     mensagemCEP.textContent = 'Digite um CEP válido de 8 números.';

     mensagemFrete.textContent = '';

     return;

   }

   mensagemCEP.textContent = 'Consultando CEP…';

   try {

     const respEndereco = await fetch('consultarCEP.php?cep=' + encodeURIComponent(cep));

     const dadosEndereco = await respEndereco.json();

     if (atual !== sequencia) return;

     if (dadosEndereco.sucesso) {

       ['rua','bairro','cidade','estado'].forEach((campo, i) => {

         const chaves = ['logradouro','bairro','localidade','uf'];

         const entrada = document.getElementById(campo);

         if (!dadosRecuperados || !entrada.value.trim()) {

           entrada.value = dadosEndereco[chaves[i]] ?? '';

         }

       });

       mensagemCEP.textContent = 'CEP encontrado.';

     } else {

       mensagemCEP.textContent = 'Endereço não encontrado automaticamente. Preencha os campos manualmente.';

     }

   } catch (e) {

     mensagemCEP.textContent = 'Não foi possível preencher o endereço automaticamente.';

   }

   if (!freteNoSite) { return; } // Sem cotação no site: só o endereço foi preenchido.

   try {

     const resposta = await fetch('../../Backend/cotarFrete.php', {

       method: 'POST', credentials: 'same-origin',

       headers: {'Content-Type': 'application/json'},

       body: JSON.stringify({cep, id_livro: idLivro, csrf})

     });

     // Lê o corpo também quando a API devolve um erro HTTP.
     const corpo = await resposta.text();
     let dados;
     try {
       dados = JSON.parse(corpo);
     } catch (_) {
       console.error('[BRICO FRETE] Resposta não JSON:', resposta.status, corpo.slice(0, 500));
       throw new Error('O servidor de frete retornou uma resposta inválida. Consulte o log do PHP.');
     }

     if (atual !== sequencia) return;
     if (!resposta.ok || dados.sucesso !== true) {
       throw new Error(dados.mensagem || 'Não foi possível cotar o frete.');
     }
     if (!Array.isArray(dados.opcoes) || dados.opcoes.length === 0) {
       throw new Error('Não foi possível calcular o PAC para este livro e CEP. Confira as medidas do pacote e tente novamente.');
     }

     servicosFrete.replaceChildren();
     for (const opcao of dados.opcoes) {
       if (!Number.isFinite(Number(opcao.valor)) || Number(opcao.valor) <= 0) {
         throw new Error('O serviço de frete retornou um valor inválido.');
       }
       const label = document.createElement('label');
       label.className = 'servico-frete';
       const radio = document.createElement('input');
       radio.type = 'radio';
       radio.name = 'servico_frete_id';
       radio.value = String(opcao.id);
       radio.required = true;

       const info = document.createElement('span');
       info.className = 'frete-opcao-info';
       const titulo = document.createElement('strong');
       titulo.textContent = opcao.transportadora + ' — ' + opcao.nome;
       const subtitulo = document.createElement('small');
       subtitulo.textContent = opcao.prazo_dias == null
         ? 'Prazo indisponível'
         : 'Previsão: ' + (opcao.prazo_dias + 50) + ' dias';
       info.append(titulo, subtitulo);

       const preco = document.createElement('strong');
       preco.className = 'frete-opcao-preco';
       preco.textContent = moeda(Number(opcao.valor));
       label.append(radio, info, preco);

       radio.addEventListener('change', () => {
         const frete = Number(opcao.valor);
         valorFrete.textContent = moeda(frete);
         valorTotal.textContent = moeda(subtotal + frete);
         avancar.disabled = false;
         mensagemFrete.textContent = 'O valor será conferido novamente no servidor antes do Pix.';
       });
       servicosFrete.append(label);
     }

     // O backend fornece somente o PAC dos Correios.
     // Seleciona automaticamente a opção para o preço e o total aparecerem.
     const primeiraOpcao = servicosFrete.querySelector('input[name="servico_frete_id"]');
     if (primeiraOpcao) {
       primeiraOpcao.checked = true;
       primeiraOpcao.dispatchEvent(new Event('change'));
     }

   } catch (erro) {

     if (atual !== sequencia) return;

     console.error('[BRICO FRETE] Erro ao calcular:', erro);
     const mensagem = erro.message || 'Não foi possível cotar o frete.';
     const aviso = document.createElement('p');
     aviso.className = 'frete-msg';
     aviso.setAttribute('role', 'alert');
     aviso.textContent = mensagem;
     servicosFrete.replaceChildren(aviso);
     mensagemFrete.textContent = '';

   }

 });

 // Se o login demorou e o frete expirou, atualiza automaticamente as opções,

 // mas exige que a pessoa confirme novamente a modalidade de entrega.

 if (dadosRecuperados && cepInput.value.replace(/\D/g, '').length === 8) {

   document.getElementById('consultarCEP').click();

 }

 document.getElementById('cpf').addEventListener('input', function () {

   let cpf = this.value.replace(/\D/g, '').slice(0, 11);

   if (cpf.length > 9) cpf = cpf.replace(/(\d{3})(\d{3})(\d{3})(\d{1,2})/, '$1.$2.$3-$4');

   else if (cpf.length > 6) cpf = cpf.replace(/(\d{3})(\d{3})(\d{1,3})/, '$1.$2.$3');

   else if (cpf.length > 3) cpf = cpf.replace(/(\d{3})(\d{1,3})/, '$1.$2');

   this.value = cpf;

 });

  const formEndereco = document.getElementById('formEndereco');
 const erroEndereco = document.getElementById('erroEndereco');
 let enviandoCheckout = false;

 function mostrarErroEndereco(mensagem) {
   erroEndereco.textContent = mensagem;
   erroEndereco.style.display = 'block';
 }

 formEndereco.addEventListener('submit', async event => {
   event.preventDefault();
   if (enviandoCheckout) return;

   erroEndereco.textContent = '';
   erroEndereco.style.display = 'none';

   if (freteNoSite && !formEndereco.querySelector('input[name="servico_frete_id"]:checked')) {
     mostrarErroEndereco('Selecione o frete antes de avançar.');
     return;
   }

   const complemento = document.getElementById('complemento');
   if (complemento.value.trim().length > 150) {
     mostrarErroEndereco('O complemento deve ter no máximo 150 caracteres.');
     return;
   }

   const numero = document.getElementById('numero').value.trim();
   if (!/^\d+$/.test(numero)) {
     mostrarErroEndereco('O número do endereço deve conter apenas números.');
     return;
   }

   const telefone = document.getElementById('telefone').value.trim();
   const telefoneNumeros = telefone.replace(/[()\s-]/g, '');
   if (!/^[0-9()\s-]+$/.test(telefone) || !/^\d{10,11}$/.test(telefoneNumeros)) {
     mostrarErroEndereco('Informe um telefone válido com DDD (10 ou 11 dígitos).');
     return;
   }

   enviandoCheckout = true;
   avancar.disabled = true;
   const textoBotao = avancar.textContent;
   avancar.textContent = 'Validando endereço...';

   try {
     const resposta = await fetch(formEndereco.action, {
       method: 'POST',
       credentials: 'same-origin',
       redirect: 'error', // Não siga redirecionamentos dentro do fetch.
       headers: { 'X-Requested-With': 'XMLHttpRequest' },
       body: new FormData(formEndereco)
     });

     const texto = await resposta.text();

     if (!resposta.ok) {
       if (resposta.status === 409) {
         invalidarFrete('Recalcule o frete para continuar.');
       }
       throw new Error(texto.trim() || 'Não foi possível validar o endereço.');
     }

     let resultado;
     try {
       resultado = JSON.parse(texto);
     } catch (_) {
       throw new Error('O servidor não retornou uma resposta válida.');
     }

     if (!resultado.redirect) {
       throw new Error('Não foi possível continuar para a próxima etapa.');
     }

     // Login ou pagamento apenas depois da validação bem-sucedida.
     window.location.assign(resultado.redirect);

   } catch (erro) {
     console.error('Erro ao validar endereço:', erro);
     mostrarErroEndereco(erro.message || 'Não foi possível continuar. Tente novamente.');
   } finally {
     enviandoCheckout = false;
     avancar.textContent = textoBotao;
     avancar.disabled = freteNoSite && !formEndereco.querySelector('input[name="servico_frete_id"]:checked');
   }
 });

 </script>

</body>

</html>
