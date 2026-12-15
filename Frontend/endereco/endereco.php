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

function mascararEmail(string $email): string
{
    $partes = explode('@', trim($email), 2);
    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {
        return '***';
    }
    [$nome, $dominio] = $partes;
    $caracteres = preg_split('//u', $nome, -1, PREG_SPLIT_NO_EMPTY);
    if (!$caracteres) return '***';
    $visiveis = min(4, (int) floor(count($caracteres) / 2));
    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;
}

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
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>Dados para entrega — Editora Brico</title>
  <link rel="stylesheet" href="endereco.css?v=3">
  <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">
  <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">
</head>
<body class="checkout">
 <header class="header">
  <div class="logo-header"><a href="/index.php"><img src="/Frontend/imgs/isotipoPreto.png" alt="Editora Brico" draggable="false"></a></div>
  <nav class="menu-principal" aria-label="Navegação principal">
   <a href="/index.php#livros">livros</a>
   <a href="/Frontend/sobrenos/sobreNos.php">sobre</a>
   <a href="/Frontend/autores.php">autores</a>
   <a href="/Frontend/pedidos/meusPedidos.php">Meus pedidos</a>
   <a href="#contato">contato</a>
  </nav>
  <div class="header-direita">
   <?php if (!isset($_SESSION["id"])): ?>
    <a href="/Frontend/login/login.php" class="login-header">entrar</a>
   <?php else: ?>
    <span class="login-header">olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION["email"] ?? "")), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></span>
    <?php if (isset($_SESSION["adm"]) && $_SESSION["adm"] == 1): ?>
     <a href="/Frontend/admin/admin.php" class="login-header">painel</a>
    <?php endif; ?>
    <?php require __DIR__ . '/../login/botaoSair.php'; ?>
   <?php endif; ?>
  </div>
 </header>

 <form id="formEndereco" action="validarEndereco.php" method="POST">
  <input type="hidden" name="id_livro" value="<?= (int) $idLivro ?>">
  <input type="hidden" name="preco_exibido_centavos" value="<?= (int) $precoFinalCentavos ?>">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_checkout'], ENT_QUOTES, 'UTF-8') ?>">

  <div class="coluna-dados">
   <div class="linha-topo"><a class="botaoVoltar" href="javascript:history.back()">← voltar</a><ol class="passos"><li aria-current="step"><i>1</i><span>entrega</span></li><li><i>2</i><span>pagamento</span></li></ol></div>
   <h1>dados para entrega</h1>
   <?php if ($camposSalvos): ?>
    <p role="status">Seus dados de entrega foram recuperados. <?= $freteNaNuvemshop ? 'Confira-os para continuar.' : 'Confirme a opção de frete para continuar.' ?></p>
   <?php endif; ?>

   <div class="campo"><p>nome completo</p><input id="nome" name="nome" type="text" required value="<?= valorCampoCheckout($camposSalvos, 'nome') ?>"></div>
   <div class="campo"><p>cpf</p><input id="cpf" name="cpf" type="text" placeholder="000.000.000-00" maxlength="14" required value="<?= valorCampoCheckout($camposSalvos, 'cpf') ?>"></div>
   <div class="campo"><p>número de telefone</p><input id="telefone" name="telefone" type="text" inputmode="numeric" maxlength="30" placeholder="(00) 00000-0000" required value="<?= valorCampoCheckout($camposSalvos, 'telefone') ?>"></div>
   <hr>
   <div class="campo"><p>cep</p>
    <div class="linha-cep">
     <input id="cep" name="cep" type="text" placeholder="00000-000" maxlength="9" required inputmode="numeric" value="<?= valorCampoCheckout($camposSalvos, 'cep') ?>">
     <button id="consultarCEP" type="button"><?= $freteNaNuvemshop ? 'Consultar CEP' : 'Consultar CEP e frete' ?></button>
    </div>
    <div id="mensagemCEP" role="status"></div>
   </div>
   <div class="campo"><p>rua / avenida</p><input id="rua" name="rua" type="text" required value="<?= valorCampoCheckout($camposSalvos, 'rua') ?>"></div>
   <div class="campo meio"><p>número da casa</p><input id="numero" name="numero" type="text" inputmode="numeric" maxlength="30" required value="<?= valorCampoCheckout($camposSalvos, 'numero') ?>"></div>
   <div class="campo meio"><p>complemento (opcional)</p><input id="complemento" name="complemento" type="text" value="<?= valorCampoCheckout($camposSalvos, 'complemento') ?>"></div>
   <div class="campo"><p>bairro</p><input id="bairro" name="bairro" type="text" required value="<?= valorCampoCheckout($camposSalvos, 'bairro') ?>"></div>
   <div class="campo meio"><p>cidade</p><input id="cidade" name="cidade" type="text" required value="<?= valorCampoCheckout($camposSalvos, 'cidade') ?>"></div>
   <div class="campo meio"><p>estado</p><input id="estado" name="estado" type="text" required maxlength="2" value="<?= valorCampoCheckout($camposSalvos, 'estado') ?>"></div>
  </div>

  <div class="coluna-pedido">
   <section class="resumo-frete" aria-label="Cotação e resumo do pedido">
    <h2>entrega do pedido</h2>
    <p><strong><?= htmlspecialchars($livro['titulo'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong></p>
    <?php if ($temDesconto): ?>
     <div class="resumo-linha original"><span>Preço original</span><del>R$ <?= number_format((float) $livro['preco'], 2, ',', '.') ?></del></div>
     <p class="selo">Desconto de <?= htmlspecialchars(bricoTextoDesconto($livro['desconto_percentual']), ENT_QUOTES, 'UTF-8') ?>% aplicado</p>
    <?php endif; ?>
    <div class="resumo-linha livro"><span>Livro</span><strong id="valorLivro">R$ <?= number_format($precoFinalCentavos / 100, 2, ',', '.') ?></strong></div>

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

   <button id="avancarCheckout" type="submit"<?= $freteNaNuvemshop ? '' : ' disabled' ?>>Avançar para pagamento</button>
   <p id="erroEndereco" role="alert" aria-live="polite" style="display:none"></p>
   <strong class="seguro"><?= $freteNaNuvemshop ? 'Pagamento processado com segurança pela Nuvemshop.' : 'Pagamento exclusivamente por Pix.' ?></strong>

   <?php if ($freteNaNuvemshop): ?>
   <aside class="aviso-acompanhamento" role="note" aria-label="Como acompanhar a entrega">
    <strong>Como acompanhar sua entrega</strong>
    <p>O pagamento deste pedido é feito no ambiente da <b>Nuvemshop</b>. Ao concluir a compra, você receberá a confirmação por e-mail.</p>
    <p>O envio do produto deve ser <b>acompanhado pela Nuvemshop</b>: as atualizações do pedido chegam ao e-mail informado lá. Guarde esse e-mail e, se precisar, consulte o pedido pelo link dele.</p>
   </aside>
   <?php endif; ?>
   <strong class="arrependimento">Em caso de arrependimento a compra poderá ser cancelada pelo site se o pedido ainda estiver em preparação. Caso contrário entre em contato com a editora.</strong>
  </div>

  <div class="barra-preco"><span>livro</span><strong>R$ <?= number_format($precoFinalCentavos / 100, 2, ',', '.') ?></strong></div>
 </form>

 <footer id="contato">
  <div class="footer-superior">
   <div class="footer-coluna footer-navegacao"><span class="footer-titulo">navegue</span>
    <a href="/index.php#livros">livros</a>
    <a href="/Frontend/sobrenos/sobreNos.php">sobre</a>
    <a href="/Frontend/autores/autores.php">autores</a>
    <a href="/Frontend/pedidos/meusPedidos.php">meus pedidos</a>
   </div>
   <div class="footer-coluna footer-atendimento"><span class="footer-titulo">atendimento</span>
    <a href="mailto:contato@bricoeditora.com.br">contato@bricoeditora.com.br</a>
   </div>
   <div class="footer-coluna footer-redes"><span class="footer-titulo">redes</span><a href="#">instagram</a></div>
   <a href="#" class="voltar-topo">voltar ao topo ↑</a>
   <div class="footer-logo"><div class="footer-logo-marca"><img src="/Frontend/imgs/logoBranco.png" alt="Bricô Editora" draggable="false"></div></div>
  </div>
  <div class="footer-final"><span>© 2026 bricô. editora</span><span>todos os direitos reservados</span></div>
 </footer>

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
