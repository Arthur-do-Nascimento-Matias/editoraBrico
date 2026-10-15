<?php

// Arquivo: Frontend/pedidoConfirmado/pedido-confirmado.php.

session_start();

header('Cache-Control: no-store, private');

header('Content-Type: text/html; charset=UTF-8');

if (empty($_SESSION['id'])) {

    header('Location: ../login/login.php', true, 303);

    exit;

}

$idCompra = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$idCompra || $idCompra < 1) {

    http_response_code(400);

    exit('Pedido inválido.');

}

// Mesma exibição de e-mail utilizada no cabeçalho do index.php.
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

$idUsuario = (int) $_SESSION['id'];

session_write_close();

require_once __DIR__ . "/../../Backend/conexao.php";

try {

    // Nunca confia em status, preço ou identificação do comprador vindos da URL.

    $stmt = $mysqli->prepare(

        'SELECT c.id, c.id_livro, c.status_pagamento, c.status, c.subtotal_livro,

                c.frete_valor, c.total, c.frete_prazo_dias,

                l.titulo, l.autor,

                e.rua, e.numero, e.complemento, e.bairro, e.cidade, e.estado, e.cep

         FROM compras c

         LEFT JOIN livro l ON l.id = c.id_livro

         LEFT JOIN enderecos_pedidos e ON e.id_compra = c.id

         WHERE c.id = ? AND c.id_user = ? LIMIT 1'

    );

    if (!$stmt) throw new RuntimeException('Falha ao preparar consulta.');

    $stmt->bind_param('ii', $idCompra, $idUsuario);

    if (!$stmt->execute()) throw new RuntimeException('Falha ao consultar pedido.');

    $compra = $stmt->get_result()->fetch_assoc();

    $stmt->close();

} catch (Throwable $erro) {

    error_log('Erro na confirmação do pedido: ' . $erro->getMessage());

    http_response_code(500);

    exit('Não foi possível carregar o pedido. Tente novamente.');

}

if (!$compra) {

    http_response_code(404);

    exit('Pedido não encontrado.');

}

if (strtoupper(trim((string) $compra['status_pagamento'])) !== 'APROVADO') {

    http_response_code(409);

    exit('Este pedido não possui pagamento aprovado. Volte à tela do Pix para acompanhar a confirmação.');

}

$partesEndereco = array_filter([

    $compra['rua'], $compra['numero'], $compra['complemento'],

    $compra['bairro'], $compra['cidade'], $compra['estado'],

    empty($compra['cep']) ? null : 'CEP ' . $compra['cep']

], static function ($valor) { return $valor !== null && $valor !== ''; });

$centavos = static function ($valor) { return (int) round((float) $valor * 100); };

// Apenas estados de entrega reconhecidos avançam a trilha; aprovação não significa envio.

$etapasPorStatus = ['EM PREPARAÇÃO'=>1, 'EM PREPARACAO'=>1, 'EM_PREPARACAO'=>1,

    'PREPARANDO'=>1, 'ENVIADO'=>2, 'ENTREGUE'=>3];

$statusPedido = strtoupper(trim((string) $compra['status']));

$pedido = [

    'numero' => $compra['id'],

    'email_confirmacao_enviado' => false,

    'itens' => [[

        'titulo' => $compra['titulo'] ?? 'Livro adquirido',

        'autor' => $compra['autor'] ?? '',

        'quantidade' => 1,

        'total_centavos' => $centavos($compra['subtotal_livro']),

        // Mesma rota de imagem utilizada em Frontend/comprar/comprar.php.
        // A capa é carregada pelo ID do livro associado à compra.
        'capa_url' => (int) ($compra['id_livro'] ?? 0) > 0
            ? '../../Backend/capa.php?id=' . (int) $compra['id_livro']
            : ''

    ]],

    'subtotal_centavos' => $centavos($compra['subtotal_livro']),

    'frete_centavos' => $centavos($compra['frete_valor']),

    'total_centavos' => $centavos($compra['total']),

    'endereco' => $partesEndereco ? implode(', ', $partesEndereco) : 'Endereço não disponível.',

    'previsao' => $compra['frete_prazo_dias'] === null

        ? 'a informar' : $compra['frete_prazo_dias'] . ' dias (prazo estimado na cotação)',

    'pagamento' => 'Pix',

    'etapa' => $etapasPorStatus[$statusPedido] ?? 0

];

$links = [

    'inicio' => '../../index.php', 'livros' => '../../index.php#livros',

    'autores' => '../../index.php#autores', 'sobre' => '../sobrenos/sobreNos.php',

    'contato' => '../../index.php#contato', 'conta' => '../login/login.php',

    // Recarrega os dados e a etapa persistidos deste pedido.

    'acompanhar' => './pedido-confirmado.php?id=' . $idCompra . '#proximos-titulo',

    // O comprovante está na mesma pasta de meusPedidos.php.
    'comprovante' => '../pedidos/comprovante.php?id=' . $idCompra . '&origem=confirmacao',

    'meus_pedidos' => '../pedidos/meusPedidos.php'

];

$esc = static function ($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); };

$moeda = static function ($centavos) { return 'R$ ' . number_format(((int)$centavos) / 100, 2, ',', '.'); };

$url = static function ($value) use ($esc) {

    $value = trim((string)$value);

    if (preg_match('~^(?:https?://|/(?!/)|\\./|\\.\\./)~i', $value) && !preg_match('~[\\\\\\\\\x00-\x20]~', $value)) return $esc($value);

    return '#';

};

$etapa = max(0, min(3, (int)($pedido['etapa'] ?? 0)));

$etapas = ['pedido recebido', 'em preparação', 'enviado', 'entregue'];

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

  <meta charset="UTF-8">

  <meta name="viewport" content="width=device-width, initial-scale=1">

  <meta name="robots" content="noindex, nofollow">

  <title>Pedido confirmado | Editora Bricó</title>

  <style>

    @import url('https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap');

    :root{--papel:#fff8ee;--tinta:#23232d;--vinho:#59062e;--laranja:#ff9500;--linha:#8e8983;--mono:'Space Mono',monospace}

    *{box-sizing:border-box}body{margin:0;background:var(--papel);color:var(--tinta);font-family:'Archivo',Arial,sans-serif}a{color:inherit;text-decoration:none}button{font:inherit}a:focus-visible{outline:3px solid var(--laranja);outline-offset:5px}.container{width:min(100% - 64px,1320px);margin-inline:auto}


    .hero{background:var(--vinho);color:var(--papel);padding:36px 0 42px}.selo{display:flex;align-items:center;gap:13px;font:11px var(--mono);color:#c5a8b8}.selo::after{content:'';height:1px;background:#99617d;flex:1}.check{display:grid;place-items:center;width:28px;height:28px;background:var(--laranja);color:var(--vinho);font:700 19px Arial}.hero h1{font-size:clamp(58px,8.2vw,110px);font-weight:800;line-height:.91;letter-spacing:-.065em;margin:62px 0 27px}.hero h1 span{display:block}.agradecimento{font-size:16px;line-height:1.6;margin:0;overflow-wrap:anywhere}.numero{margin:56px 0 0;font:12px var(--mono);color:#c5a8b8;overflow-wrap:anywhere}

    .conteudo{display:grid;grid-template-columns:minmax(0,1.8fr) minmax(290px,1fr);gap:clamp(35px,8vw,122px);padding-block:66px 80px}.proximos h2{font-size:clamp(29px,3.7vw,47px);letter-spacing:-.055em;line-height:1.1;margin:0 0 32px}.etapas{list-style:none;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;padding:0;margin:0}.etapas li{border-top:1px solid var(--linha);padding-top:14px}.etapas li.concluida{border-color:var(--laranja);border-top-width:3px;padding-top:12px}.etapas strong{font-size:14px;display:block;line-height:1.3}.etapas small{display:block;font:10px/1.6 var(--mono);margin-top:5px}.acoes{display:flex;align-items:center;gap:28px;margin-top:46px;flex-wrap:wrap}.botao{display:inline-flex;align-items:center;justify-content:center;gap:18px;background:var(--vinho);color:var(--papel);padding:17px 22px;font-size:14px;font-weight:700;transition:background .15s}.botao:hover{background:#790e43}.continuar{font-size:14px;font-weight:700;border-bottom:1px solid;padding-block:8px}.continuar:hover{color:var(--vinho)}

    .botao-comprovante{background:transparent;color:var(--vinho);border:1px solid var(--vinho);transition:background .15s,color .15s}
    .botao-comprovante:hover{background:var(--vinho);color:var(--papel)}
    .aviso-comprovante{max-width:610px;margin:20px 0 0;color:#625c5b;font-size:13px;line-height:1.6}
    .aviso-comprovante a{color:var(--vinho);font-weight:700;text-decoration:underline;text-underline-offset:3px}
    @media(max-width:480px){.acoes{gap:14px}.acoes .botao{width:100%}}

    .resumo h2{font-size:28px;letter-spacing:-.05em;margin:0 0 15px}.itens{border-block:1px solid var(--linha)}.item{display:grid;grid-template-columns:56px minmax(0,1fr) auto;gap:13px;padding:17px 0;align-items:start}.item+.item{border-top:1px solid #ddd4cd}.capa{width:56px;height:80px;object-fit:cover;background:#eaded5}.sem-capa{display:grid;place-items:center;color:var(--vinho);font:10px var(--mono);border:1px solid #d6c6bd}.item h3{font:12px/1.5 var(--mono);margin:0 0 4px;overflow-wrap:anywhere}.item p{font-size:12px;line-height:1.5;margin:0}.preco{font-size:12px;font-weight:700;white-space:nowrap}.valores{margin:0}.linha{display:flex;justify-content:space-between;gap:18px;padding:13px 0;border-bottom:1px solid #ddd4cd;font:11px var(--mono)}dt,dd{margin:0}.linha dd{text-align:right}.total{font:700 16px 'Archivo',Arial,sans-serif;border-bottom:1px solid var(--linha)}.total dd{font-size:23px}.detalhes{margin:0;border-bottom:1px solid var(--linha)}.detalhes .linha{display:grid;grid-template-columns:82px minmax(0,1fr);line-height:1.8}.detalhes dd{text-align:left;font:13px/1.6 'Archivo',Arial,sans-serif;overflow-wrap:anywhere}.detalhes small{display:block;font-size:12px}.detalhes .linha:last-child{border-bottom:0}

    @media(min-width:1000px) and (max-height:800px){.hero{padding:25px 0 30px}.hero h1{font-size:88px;margin-top:40px;margin-bottom:22px}.numero{margin-top:38px}.conteudo{padding-top:44px;padding-bottom:35px}.proximos h2{font-size:39px}.acoes{margin-top:35px}}

    @media(max-width:760px){.container{width:calc(100% - 36px)}.hero{padding:28px 0 34px}.hero h1{margin-top:44px;font-size:clamp(52px,11vw,80px)}.numero{margin-top:35px}.conteudo{grid-template-columns:1fr;gap:46px;padding-block:38px 48px}.resumo{max-width:100%}.acoes{margin-top:30px}.etapas{gap:10px}.etapas strong{font-size:12px}.etapas small{font-size:9px}}

    @media(max-width:380px){.etapas{grid-template-columns:repeat(2,minmax(0,1fr));row-gap:24px}.hero h1{font-size:49px}.acoes{gap:16px}.item{grid-template-columns:44px minmax(0,1fr) auto;gap:9px}.capa{width:44px;height:65px}}


    /* Cabeçalho do index: estrutura e estilos reaproveitados sem alterar o index.php/index.css. */
    .header { width:100%; height:70px; background:#faf6ec; display:flex; align-items:center; padding:0 28px; border-bottom:1px solid #171820; position:relative; z-index:100; }
    .logo-header { width:180px; }
    .logo-header a { display:flex; align-items:center; gap:8px; }
    .logo-header img { width:32px; height:32px; object-fit:contain; }
    .logo-header-text { display:flex; flex-direction:column; line-height:.75; }
    .logo-header-text strong { font-size:24px; font-weight:900; letter-spacing:-2px; }
    .logo-header-text span { font-family:'Space Mono',monospace; font-size:12px; margin-top:5px; }
    .menu-principal { display:flex; gap:28px; font-family:'Space Mono',monospace; font-size:11px; text-transform:lowercase; }
    .menu-principal a { transition:opacity 200ms ease; }
    .menu-principal a:hover { opacity:.5; }
    .header-direita { margin-left:auto; display:flex; align-items:center; gap:18px; font-family:'Space Mono',monospace; font-size:11px; }
    .login-header { white-space:nowrap; }
    @media (max-width:900px) {
      .header { padding:0 18px; }
      .logo-header { width:auto; }
      .menu-principal { display:none; }
    }
    @media (max-width:650px) {
      .header { height:60px; padding:0 15px; }
      .logo-header-text strong { font-size:20px; }
      .header-direita { gap:10px; }
    }
    @media (max-width:420px) { .login-header { font-size:9px; } }
    
/* =========================================
   HEADER RESPONSIVO — EDITORA BRICÔ
========================================= */

@media (max-width: 900px) {

    .header {
        height: auto;
        min-height: 70px;
        padding: 12px 18px 0;

        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        grid-template-areas:
            "logo direita"
            "menu menu";

        align-items: center;
        column-gap: 12px;
        row-gap: 12px;
    }

    /* LOGO */

    .logo-header {
        grid-area: logo;
        width: auto;
        min-width: 0;
    }

    .logo-header a {
        width: fit-content;
    }

    /* ÁREA DO USUÁRIO */

    .header-direita {
        grid-area: direita;

        margin-left: 0;
        min-width: 0;

        display: flex;
        align-items: center;
        justify-content: flex-end;
        flex-wrap: wrap;

        gap: 8px 14px;
        font-size: 10px;
    }

    .login-header {
        white-space: normal;
        overflow-wrap: anywhere;
        text-align: right;
    }

    /* NAVEGAÇÃO */

    .menu-principal {
        grid-area: menu;

        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));

        width: calc(100% + 36px);
        margin: 0 -18px;

        gap: 0;
        border-top: 1px solid #171820;
    }

    .menu-principal a {
        display: flex;
        align-items: center;
        justify-content: center;

        min-width: 0;
        min-height: 46px;
        padding: 12px 8px;

        font-size: 11px;
        font-weight: 700;
        text-align: center;
        white-space: normal;

        transition:
            background 200ms ease,
            color 200ms ease;
    }

    .menu-principal a:hover {
        opacity: 1;
        background: #171820;
        color: #faf6ec;
    }

}

/* =========================================
   CELULAR
========================================= */

@media (max-width: 650px) {

    .header {
        min-height: 0;
        padding: 12px 15px 0;
        column-gap: 8px;
        row-gap: 12px;
    }

    .logo-header img {
        width: 28px;
        height: 28px;
    }

    .logo-header-text strong {
        font-size: 21px;
        letter-spacing: -1.5px;
    }

    .logo-header-text span {
        font-size: 10px;
        margin-top: 4px;
    }

    .header-direita {
        gap: 5px 10px;
        font-size: 10px;
    }

    /* Todas as opções em duas colunas */

    .menu-principal {
        grid-template-columns: repeat(2, minmax(0, 1fr));

        width: calc(100% + 30px);
        margin: 0 -15px;
    }

    .menu-principal a {
        min-height: 45px;
        padding: 12px 8px;

        font-size: 10px;
        line-height: 1.4;
    }

    .menu-principal a:nth-child(odd) {
        border-right: 1px solid #171820;
    }

    .menu-principal a:nth-child(n + 3) {
        border-top: 1px solid #171820;
    }

}

/* =========================================
   CELULARES PEQUENOS
========================================= */

@media (max-width: 380px) {

    .header {
        padding-top: 10px;
    }

    .logo-header a {
        gap: 5px;
    }

    .logo-header img {
        width: 25px;
        height: 25px;
    }

    .logo-header-text strong {
        font-size: 19px;
    }

    .logo-header-text span {
        font-size: 9px;
    }

    .header-direita {
        gap: 4px 8px;
        font-size: 9px;
    }

    .menu-principal a {
        min-height: 44px;
        font-size: 10px;
        padding: 10px 6px;
    }

}

  </style>

    <link
        rel="icon"
        type="image/png"
        href="../../faviconPreto.png"
        media="(prefers-color-scheme: light)"
    >
    <link
        rel="icon"
        type="image/png"
        href="../../faviconBranco.png"
        media="(prefers-color-scheme: dark)"
    >

</head>

<body>

<header class="header">
    <div class="logo-header">
        <a href="../../index.php">
            <img src="../../isotipoPreto.png" alt="Editora Brico" draggable="false">
            <div class="logo-header-text">
                <strong>bricô.</strong>
                <span>editora</span>
            </div>
        </a>
    </div>

    <nav class="menu-principal" aria-label="Navegação principal">
        <a href="../../index.php#livros">livros</a>
        <a href="../sobrenos/sobreNos.php">sobre</a>
        <a href="../../index.php#contato">contato</a>
        <a href="../pedidos/meusPedidos.php">Meus pedidos</a>
    </nav>

    <div class="header-direita">
        <?php if (!isset($_SESSION["id"])): ?>
            <a href="../login/login.php" class="login-header">entrar</a>
        <?php else: ?>
            <span class="login-header">
                olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION["email"] ?? "")), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>
            </span>
            <?php if (isset($_SESSION["adm"]) && $_SESSION["adm"] == 1): ?>
                <a href="../admin/admin.php" class="login-header">painel</a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</header>

<main>

  <section class="hero" aria-labelledby="titulo">

    <div class="container">

      <div class="selo"><span class="check" aria-hidden="true">✓</span>compra concluída</div>

      <h1 id="titulo"><span>pedido</span><span>confirmado</span></h1>

      <p class="agradecimento">obrigado! <?php if (!empty($pedido['email_confirmacao_enviado']) && !empty($pedido['email'])): ?>enviamos a confirmação para <?= $esc($pedido['email']) ?>.<?php else: ?>seu pagamento foi confirmado.<?php endif; ?></p>

      <p class="numero">pedido nº <?= $esc($pedido['numero']) ?></p>

    </div>

  </section>

  <div class="container conteudo">

    <section class="proximos" aria-labelledby="proximos-titulo">

      <h2 id="proximos-titulo">próximos passos</h2>

      <ol class="etapas" aria-label="Andamento do pedido">

        <?php foreach ($etapas as $indice => $nome): ?>

        <li class="<?= $indice <= $etapa ? 'concluida' : '' ?>" <?= $indice === $etapa ? 'aria-current="step"' : '' ?>>

          <strong><?= $esc($nome) ?></strong>

          <?php if ($indice < $etapa || ($indice === 0 && $etapa === 0) || ($indice === 3 && $etapa === 3)): ?><small>concluído</small>

          <?php elseif ($indice === $etapa): ?><small>etapa atual</small>

          <?php elseif ($indice === $etapa + 1): ?><small>próxima etapa</small><?php endif; ?>

        </li>

        <?php endforeach; ?>

      </ol>

      <div class="acoes">
        <a class="botao" href="<?= $url($links['acompanhar']) ?>">acompanhar pedido <span aria-hidden="true">→</span></a>
        <a class="botao botao-comprovante" href="<?= $url($links['comprovante']) ?>" aria-label="Ver comprovante da compra <?= (int) $idCompra ?>">ver comprovante <span aria-hidden="true">↗</span></a>
        <a class="continuar" href="<?= $url($links['livros']) ?>">continuar comprando</a>
      </div>
      <p class="aviso-comprovante">Seu comprovante de compra continuará disponível para consulta e impressão em <a href="<?= $url($links['meus_pedidos']) ?>">Meus pedidos</a>, no menu superior, mesmo depois de sair desta página.</p>

    </section>

    <aside class="resumo" aria-labelledby="resumo-titulo">

      <h2 id="resumo-titulo">resumo do pedido</h2>

      <div class="itens">

      <?php foreach ($pedido['itens'] as $item): ?>

        <article class="item">

          <?php if (!empty($item['capa_url']) && $url($item['capa_url']) !== '#'): ?><img class="capa" src="<?= $url($item['capa_url']) ?>" alt="Capa de <?= $esc($item['titulo']) ?>">

          <?php else: ?><span class="capa sem-capa" aria-hidden="true">bricó.</span><?php endif; ?>

          <div><h3><?= $esc($item['titulo']) ?></h3><p><?= $esc($item['autor']) ?></p><p><?= (int)$item['quantidade'] ?> <?= (int)$item['quantidade'] === 1 ? 'unidade' : 'unidades' ?></p></div>

          <span class="preco"><?= $moeda($item['total_centavos']) ?></span>

        </article>

      <?php endforeach; ?>

      </div>

      <dl class="valores">

        <div class="linha"><dt>subtotal</dt><dd><?= $moeda($pedido['subtotal_centavos']) ?></dd></div>

        <div class="linha"><dt>frete</dt><dd><?= (int)$pedido['frete_centavos'] === 0 ? 'grátis' : $moeda($pedido['frete_centavos']) ?></dd></div>

        <div class="linha total"><dt>total</dt><dd><?= $moeda($pedido['total_centavos']) ?></dd></div>

      </dl>

      <dl class="detalhes">

        <div class="linha"><dt>entrega</dt><dd><?= $esc($pedido['endereco']) ?><small>previsão: <?= $esc($pedido['previsao'] ?? 'a informar') ?></small></dd></div>

        <div class="linha"><dt>pagamento</dt><dd><?= $esc($pedido['pagamento']) ?></dd></div>

      </dl>

    </aside>

  </div>

</main>

</body>

</html>
