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
            // Volta para a própria linha do livro, com o resultado em destaque.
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
    <title>Nuvemshop | Painel | Editora Bricô</title>
    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px 16px 60px; background: #faf6ec; color: #171820; font: 16px/1.5 Arial, Helvetica, sans-serif; }
        main { max-width: 1020px; margin: 0 auto; }
        a { color: #68002f; font-weight: 700; }
        h1 { margin: 12px 0 6px; font-size: 1.9rem; }
        .muted { color: #625e5e; }
        .mensagem { display: flex; gap: 14px; align-items: flex-start; margin: 18px 0; padding: 16px 18px; border: 1px solid #bce5c4; border-left: 6px solid #1f8a3b; border-radius: 8px; background: #edf9ef; color: #17572b; }
        .mensagem .icone { flex: none; display: grid; place-items: center; width: 32px; height: 32px; border-radius: 50%; background: #1f8a3b; color: #fff; font-size: 1.1rem; font-weight: 700; }
        .mensagem strong { display: block; font-size: 1.1rem; }
        .mensagem p { margin: 2px 0 0; }
        .mensagem.removido { border-color: #e4d5a8; border-left-color: #b9860b; background: #fff8df; color: #5f4400; }
        .mensagem.removido .icone { background: #b9860b; }
        .mensagem.erro { border-color: #f2caca; border-left-color: #b42323; background: #fff0f0; color: #852525; }
        .mensagem.erro .icone { background: #b42323; }
        .tabela { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; background: #fffdf8; }
        th, td { padding: 10px 12px; border: 1px solid #d8d0c0; text-align: left; vertical-align: middle; }
        th { background: #171820; color: #faf6ec; font-size: .85rem; letter-spacing: .04em; text-transform: uppercase; }
        td.preco { white-space: nowrap; }
        tr { scroll-margin-top: 20px; }
        tr.destaque td { background: #edf9ef; border-color: #bce5c4; }
        .selo { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: .8rem; font-weight: 700; white-space: nowrap; }
        .selo.ok { background: #d9f2df; color: #17572b; }
        .selo.sem { background: #eee7d8; color: #625e5e; }
        input[type=text] { width: 100%; min-width: 120px; padding: 8px; border: 1px solid #cfc4b9; border-radius: 6px; font: inherit; }
        button { padding: 9px 16px; border: 0; border-radius: 6px; background: #68002f; color: #fff; font-weight: 700; cursor: pointer; }
        button:hover { background: #510025; }
        code { background: #efe8d6; padding: 1px 5px; border-radius: 4px; }
        .botao-link { display: inline-block; padding: 10px 16px; border: 1px solid #68002f; border-radius: 6px; text-decoration: none; }
        .botao-link:hover { background: #68002f; color: #fff; }
    </style>
</head>
<body>
<main>
    <a href="admin.php">← voltar ao painel</a>
    <h1>Pagamento pela Nuvemshop</h1>
    <p class="muted">Vincule cada livro ao produto e à variante correspondentes na sua loja Nuvemshop. O preço e o desconto continuam sendo os do site; a Nuvemshop processa o pagamento.</p>

    <?php if (is_file(__DIR__ . '/produtosNuvemshop.php')): ?>
        <p><a class="botao-link" href="produtosNuvemshop.php">Ver produtos e IDs na Nuvemshop →</a></p>
    <?php endif; ?>

    <?php if ($tipoResultado === 'salvo'): ?>
        <div class="mensagem" role="status">
            <span class="icone" aria-hidden="true">✓</span>
            <div>
                <strong>Vínculo salvo com sucesso!</strong>
                <p>Livro #<?= $idDestaque ?> — <?= eNuvem($livroDestaque['titulo']) ?><br>
                    Produto <code><?= eNuvem($livroDestaque['nuvemshop_product_id']) ?></code> ·
                    Variante <code><?= eNuvem($livroDestaque['nuvemshop_variant_id']) ?></code></p>
            </div>
        </div>
    <?php elseif ($tipoResultado === 'removido'): ?>
        <div class="mensagem removido" role="status">
            <span class="icone" aria-hidden="true">✓</span>
            <div>
                <strong>Vínculo removido.</strong>
                <p>Livro #<?= $idDestaque ?> — <?= eNuvem($livroDestaque['titulo']) ?>. Ele não poderá ser pago pela Nuvemshop até ser vinculado de novo.</p>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($erro !== ''): ?>
        <div class="mensagem erro" role="alert">
            <span class="icone" aria-hidden="true">!</span>
            <div><strong>Não foi possível salvar.</strong><p><?= eNuvem($erro) ?></p></div>
        </div>
    <?php endif; ?>

    <?php if ($migracaoPendente): ?>
        <div class="mensagem erro" role="alert">
            <span class="icone" aria-hidden="true">!</span>
            <div><strong>Banco de dados desatualizado.</strong><p>As colunas da Nuvemshop ainda não existem. Execute a migração descrita em <code>INTEGRACAO_NUVEMSHOP.md</code>.</p></div>
        </div>
    <?php else: ?>
        <div class="tabela">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Livro</th>
                        <th>Preço no site</th>
                        <th>ID do produto</th>
                        <th>ID da variante</th>
                        <th>Situação</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($livros as $idLinha => $livro): ?>
                    <?php
                    $comErro = $erro !== '' && $idComErro === $idLinha;
                    $valorProduto = $comErro ? $enviado['produto'] : (string) ($livro['nuvemshop_product_id'] ?? '');
                    $valorVariante = $comErro ? $enviado['variante'] : (string) ($livro['nuvemshop_variant_id'] ?? '');
                    $vinculado = trim((string) ($livro['nuvemshop_product_id'] ?? '')) !== ''
                        && trim((string) ($livro['nuvemshop_variant_id'] ?? '')) !== '';
                    $precoFinal = bricoPrecoComDesconto($livro['preco'], $livro['desconto_percentual']);
                    ?>
                    <tr id="livro-<?= $idLinha ?>"<?= $idLinha === $idDestaque && $tipoResultado === 'salvo' ? ' class="destaque"' : '' ?>>
                        <td class="preco">#<?= $idLinha ?></td>
                        <td>
                            <form id="form-livro-<?= $idLinha ?>" method="post" action="nuvemshop.php">
                                <input type="hidden" name="csrf_token" value="<?= eNuvem($_SESSION['csrf_nuvemshop']) ?>">
                                <input type="hidden" name="id_livro" value="<?= $idLinha ?>">
                            </form>
                            <?= eNuvem($livro['titulo']) ?>
                        </td>
                        <td class="preco">R$ <?= eNuvem(number_format($precoFinal, 2, ',', '.')) ?></td>
                        <td><input form="form-livro-<?= $idLinha ?>" type="text" name="product_id" inputmode="numeric" maxlength="15" autocomplete="off" aria-label="ID do produto de <?= eNuvem($livro['titulo']) ?>" value="<?= eNuvem($valorProduto) ?>"></td>
                        <td><input form="form-livro-<?= $idLinha ?>" type="text" name="variant_id" inputmode="numeric" maxlength="15" autocomplete="off" aria-label="ID da variante de <?= eNuvem($livro['titulo']) ?>" value="<?= eNuvem($valorVariante) ?>"></td>
                        <td><span class="selo <?= $vinculado ? 'ok' : 'sem' ?>"><?= $vinculado ? '✓ Vinculado' : 'Sem vínculo' ?></span></td>
                        <td><button form="form-livro-<?= $idLinha ?>" type="submit">Salvar</button></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$livros): ?>
                    <tr><td colspan="7">Nenhum livro cadastrado.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="muted">Para remover um vínculo, deixe os dois campos em branco e salve.</p>
    <?php endif; ?>
</main>
</body>
</html>
