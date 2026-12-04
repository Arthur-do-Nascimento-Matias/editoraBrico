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

// Compras pagas pela Nuvemshop (coluna criada pela migração da integração).
// Consulta separada e tolerante: sem a migração, o fluxo do Pix segue igual.
$pagoNuvemshop = false;
try {
    $stmtGateway = $mysqli->prepare(
        'SELECT id_pedido_nuvemshop FROM compras WHERE id = ? AND id_user = ? LIMIT 1'
    );
    $stmtGateway->bind_param('ii', $idCompra, $idUsuario);
    $stmtGateway->execute();
    $linhaGateway = $stmtGateway->get_result()->fetch_assoc();
    $stmtGateway->close();
    $pagoNuvemshop = !empty($linhaGateway['id_pedido_nuvemshop']);
} catch (Throwable $ignorado) {
    $pagoNuvemshop = false;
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

    'pagamento' => $pagoNuvemshop ? 'Online (Nuvemshop)' : 'Pix',

    'etapa' => $etapasPorStatus[$statusPedido] ?? 0

];

$links = [

    'inicio' => '../../index.php', 'livros' => '../../index.php#livros',

    'autores' => '../autores/autores.php', 'sobre' => '../sobrenos/sobreNos.php',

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
    $value = trim((string) $value);
    // Somente URLs previstas pelo site, rejeitando barras invertidas e caracteres de controle.
    $caminhoPermitido = preg_match('~^(?:https?://|/(?!/)|\./|\.\./)~i', $value) === 1;
    $temCaracterInvalido = preg_match('~[\x00-\x20\\\\]~', $value) === 1;
    return $caminhoPermitido && !$temCaracterInvalido ? $esc($value) : '#';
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

  <link rel="stylesheet" href="pedido-confirmado.css?v=2">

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

</head>

<body>

<header class="header">
    <div class="logo-header">
        <a href="../../index.php" aria-label="Página inicial da Editora Bricô">
            <img src="../imgs/isotipoPreto.png" alt="Editora Bricô" draggable="false">
        </a>
    </div>

    <nav class="menu-principal" aria-label="Navegação principal">
        <a href="../../index.php#livros">livros</a>
        <a href="../sobrenos/sobreNos.php">sobre</a>
        <a href="../../index.php#contato">contato</a>
        <a href="../pedidos/meusPedidos.php">meus pedidos</a>
        <a href="../autores/autores.php">autores</a>
    </nav>

    <div class="header-direita">
        <?php if (empty($_SESSION['id'])): ?>
            <a class="login-header" href="../login/login.php">entrar</a>
        <?php else: ?>
            <span class="login-header">
                olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION['email'] ?? '')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            </span>
            <?php if ((int) ($_SESSION['adm'] ?? 0) === 1): ?>
                <a class="login-header" href="../admin/admin.php">painel</a>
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

      <p class="aviso-comprovante">Seu comprovante de compra continuará disponível para consulta e impressão em <a href="<?= $url($links['meus_pedidos']) ?>">Meus pedidos</a>, no menu superior, mesmo depois de sair desta página. Você também poderá alterar algumas das informações do endereço de entrega.</p>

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
