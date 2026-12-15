<?php

declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}

require_once __DIR__ . '/../../Backend/conexao.php';
require_once __DIR__ . '/../../Backend/descontos.php';

function eNuvem($texto): string
{
    return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function emailMascaradoNuvem(string $email): string
{
    $partes = explode('@', trim($email), 2);
    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {
        return '***';
    }

    [$usuario, $dominio] = $partes;
    $letras = preg_split('//u', $usuario, -1, PREG_SPLIT_NO_EMPTY);
    if (!$letras) {
        return '***';
    }
    $visiveis = min(4, (int) floor(count($letras) / 2));
    return implode('', array_slice($letras, 0, $visiveis)) . '***@' . $dominio;
}

$idUsuario = (int) $_SESSION['id'];
$stmtUsuario = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmtUsuario->bind_param('i', $idUsuario);
$stmtUsuario->execute();
$usuario = $stmtUsuario->get_result()->fetch_assoc();
$stmtUsuario->close();
if (!$usuario || (int) $usuario['adm'] !== 1) {
    http_response_code(403);
    exit('Acesso negado.');
}

if (empty($_SESSION['csrf_nuvemshop'])) {
    $_SESSION['csrf_nuvemshop'] = bin2hex(random_bytes(32));
}

$erro = '';
$idComErro = 0;
$enviado = ['produto' => '', 'variante' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_nuvemshop'], $token)) {
        http_response_code(403);
        $erro = 'Sessão inválida. Atualize a página e tente novamente.';
    } else {
        $idLivro = filter_var($_POST['id_livro'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $produto = trim((string) ($_POST['product_id'] ?? ''));
        $variante = trim((string) ($_POST['variant_id'] ?? ''));
        $idComErro = is_int($idLivro) ? $idLivro : 0;
        $enviado = ['produto' => $produto, 'variante' => $variante];

        $vazios = $produto === '' && $variante === '';
        $validos = preg_match('/^[1-9][0-9]{0,14}$/D', $produto) === 1
            && preg_match('/^[1-9][0-9]{0,14}$/D', $variante) === 1;

        if (!is_int($idLivro)) {
            $erro = 'Livro inválido.';
        } elseif (!$vazios && !$validos) {
            $erro = 'Informe o ID do produto e o ID da variante (somente números), ou deixe os dois em branco para remover o vínculo.';
        } else {
            $produtoSql = $vazios ? null : $produto;
            $varianteSql = $vazios ? null : $variante;
            $stmt = $mysqli->prepare('UPDATE livro SET nuvemshop_product_id = ?, nuvemshop_variant_id = ? WHERE id = ? LIMIT 1');
            $stmt->bind_param('ssi', $produtoSql, $varianteSql, $idLivro);
            $stmt->execute();
            $stmt->close();
            // Volta para a seção do próprio livro.
            header('Location: nuvemshop.php?resultado=' . ($vazios ? 'removido' : 'salvo') . '&livro=' . $idLivro . '#livro-' . $idLivro, true, 303);
            exit;
        }
    }
}

$livros = [];
$migracaoPendente = false;
try {
    $resultado = $mysqli->query(
        'SELECT id, titulo, preco, desconto_percentual, nuvemshop_product_id, nuvemshop_variant_id
         FROM livro ORDER BY titulo ASC'
    );
    while ($linha = $resultado->fetch_assoc()) {
        $livros[(int) $linha['id']] = $linha;
    }
    $resultado->free();
} catch (Throwable $e) {
    $migracaoPendente = true;
}

// Resultado da última gravação (vem do redirecionamento após salvar).
$tipoResultado = (string) ($_GET['resultado'] ?? '');
$idDestaque = (int) ($_GET['livro'] ?? 0);
$livroDestaque = $livros[$idDestaque] ?? null;
if (!in_array($tipoResultado, ['salvo', 'removido'], true) || $livroDestaque === null) {
    $tipoResultado = '';
    $idDestaque = 0;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#faf6ec">
    <title>Nuvemshop — Editora Bricô</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="cadastrarLivro.css">
    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">
    <link rel="stylesheet" href="header-index-admin.css?v=3">
    <style>
        .form-secao { scroll-margin-top: 20px; }
        .form-nota.ok { color: var(--verde); }
    </style>
</head>
<body id="topo-pagina" class="pagina-admin">

<header class="header">
    <div class="logo-header">
        <a href="../../index.php" aria-label="Página inicial da Editora Bricô">
            <img src="../imgs/isotipoPreto.png" alt="Editora Bricô" draggable="false">
        </a>
    </div>

    <nav class="menu-principal" aria-label="Navegação principal">
        <a href="../../index.php#livros">livros</a>
        <a href="../sobrenos/sobreNos.php">sobre</a>
        <a href="../autores/autores.php">autores</a>
        <a href="../pedidos/meusPedidos.php">meus pedidos</a>
        <a href="../../index.php#contato">contato</a>
    </nav>

    <div class="header-direita">
        <span class="login-header">olá, <?= eNuvem(emailMascaradoNuvem((string) ($_SESSION['email'] ?? ''))) ?></span>
        <a href="admin.php" class="login-header">painel</a>
        <?php require __DIR__ . '/../login/botaoSair.php'; ?>
    </div>
</header>

<main class="cadastro-container admin-conteudo">
    <div class="admin-retorno"><a href="admin.php" class="voltar-header">← voltar ao painel</a></div>

    <section class="cadastro-intro" aria-labelledby="titulo-nuvemshop">
        <span class="cadastro-label">administração / pagamentos</span>
        <h1 id="titulo-nuvemshop">pagamento pela nuvemshop</h1>
        <p>Vincule cada livro ao produto e à variante correspondentes na sua loja Nuvemshop. O preço e o desconto continuam sendo os do site; a Nuvemshop processa o pagamento.</p>
    </section>

    <?php if (is_file(__DIR__ . '/produtosNuvemshop.php')): ?>
        <a class="voltar-header" href="produtosNuvemshop.php">ver produtos e ids na nuvemshop →</a>
    <?php endif; ?>

    <?php if ($tipoResultado === 'salvo'): ?>
        <div class="mensagem sucesso" role="status">
            Vínculo salvo: <?= eNuvem($livroDestaque['titulo']) ?>.
            Produto <?= eNuvem($livroDestaque['nuvemshop_product_id']) ?>,
            variante <?= eNuvem($livroDestaque['nuvemshop_variant_id']) ?>.
        </div>
    <?php elseif ($tipoResultado === 'removido'): ?>
        <div class="mensagem" role="status">
            Vínculo removido: <?= eNuvem($livroDestaque['titulo']) ?>. Ele não poderá ser pago pela Nuvemshop até ser vinculado de novo.
        </div>
    <?php endif; ?>

    <?php if ($erro !== ''): ?>
        <div class="mensagem erro" role="alert">Não foi possível salvar. <?= eNuvem($erro) ?></div>
    <?php endif; ?>

    <?php if ($migracaoPendente): ?>
        <div class="mensagem erro" role="alert">
            Banco de dados desatualizado. Execute a migração descrita em INTEGRACAO_NUVEMSHOP.md.
        </div>
    <?php elseif (!$livros): ?>
        <div class="mensagem" role="status">Nenhum livro cadastrado.</div>
    <?php else: ?>
        <div class="formulario">
            <?php foreach ($livros as $idLinha => $livro): ?>
                <?php
                $comErro = $erro !== '' && $idComErro === $idLinha;
                $valorProduto = $comErro ? $enviado['produto'] : (string) ($livro['nuvemshop_product_id'] ?? '');
                $valorVariante = $comErro ? $enviado['variante'] : (string) ($livro['nuvemshop_variant_id'] ?? '');
                $vinculado = trim((string) ($livro['nuvemshop_product_id'] ?? '')) !== ''
                    && trim((string) ($livro['nuvemshop_variant_id'] ?? '')) !== '';
                $precoFinal = bricoPrecoComDesconto($livro['preco'], $livro['desconto_percentual']);
                ?>
                <form class="form-secao" id="livro-<?= $idLinha ?>" method="post" action="nuvemshop.php">
                    <input type="hidden" name="csrf_token" value="<?= eNuvem($_SESSION['csrf_nuvemshop']) ?>">
                    <input type="hidden" name="id_livro" value="<?= $idLinha ?>">

                    <div class="form-secao-cabecalho">
                        <div>
                            <span class="form-indice">livro #<?= $idLinha ?></span>
                            <h2><?= eNuvem($livro['titulo']) ?></h2>
                        </div>
                        <span class="form-nota<?= $vinculado ? ' ok' : '' ?>"><?= $vinculado ? '✓ vinculado' : 'sem vínculo' ?></span>
                    </div>

                    <p class="form-descricao">Preço no site: R$ <?= eNuvem(number_format($precoFinal, 2, ',', '.')) ?></p>

                    <div class="campos-grade duas-colunas">
                        <div class="campo">
                            <label for="produto-<?= $idLinha ?>">ID do produto</label>
                            <input type="text" id="produto-<?= $idLinha ?>" name="product_id" inputmode="numeric" maxlength="15" autocomplete="off" value="<?= eNuvem($valorProduto) ?>">
                        </div>
                        <div class="campo">
                            <label for="variante-<?= $idLinha ?>">ID da variante</label>
                            <input type="text" id="variante-<?= $idLinha ?>" name="variant_id" inputmode="numeric" maxlength="15" autocomplete="off" value="<?= eNuvem($valorVariante) ?>">
                        </div>
                    </div>

                    <div class="acoes">
                        <small class="campo-ajuda">Para remover o vínculo, deixe os dois campos em branco.</small>
                        <button type="submit" class="botao-cadastrar">salvar vínculo →</button>
                    </div>
                </form>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>

</body>
</html>
