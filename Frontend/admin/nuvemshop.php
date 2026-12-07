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
require_once __DIR__ . '/../../Backend/nuvemshop.php';
require_once __DIR__ . '/../../Backend/modoLancamento.php';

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
            header('Location: nuvemshop.php?ok=1&livro=' . $idLivro, true, 303);
            exit;
        }
    }
}

$gatewayAtivo = bricoGatewayPagamento();
$configuracaoOk = true;
$motivoConfiguracao = '';
try {
    bricoNuvemshopConfig();
} catch (Throwable $e) {
    $configuracaoOk = false;
    $motivoConfiguracao = $e->getMessage();
}
// Só o NOME das variáveis e se estão preenchidas; nunca o valor.
$variaveisNuvemshop = [
    'BRICO_NUVEMSHOP_STORE_ID' => 'obrigatória',
    'BRICO_NUVEMSHOP_TOKEN' => 'obrigatória',
    'BRICO_NUVEMSHOP_CONTATO' => 'obrigatória',
    'BRICO_NUVEMSHOP_APP_SECRET' => 'opcional',
    'BRICO_NUVEMSHOP_WEBHOOK_TOKEN' => 'opcional',
    'BRICO_NUVEMSHOP_NOVA_ABA' => 'opcional',
];
$estadoVariaveis = [];
foreach ($variaveisNuvemshop as $nomeVariavel => $tipoVariavel) {
    $estadoVariaveis[$nomeVariavel] = [
        'tipo' => $tipoVariavel,
        'definida' => trim((string) getenv($nomeVariavel)) !== '',
    ];
}

$livros = [];
$migracaoPendente = false;
try {
    $resultado = $mysqli->query(
        'SELECT id, titulo, preco, desconto_percentual, nuvemshop_product_id, nuvemshop_variant_id
         FROM livro ORDER BY titulo ASC'
    );
    while ($linha = $resultado->fetch_assoc()) {
        $livros[] = $linha;
    }
    $resultado->free();
} catch (Throwable $e) {
    $migracaoPendente = true;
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
        main { max-width: 980px; margin: 0 auto; }
        a { color: #68002f; font-weight: 700; }
        h1 { margin: 12px 0 6px; font-size: 1.9rem; }
        .muted { color: #625e5e; }
        .painel { margin: 18px 0; padding: 16px 18px; border: 1px solid #d8d0c0; background: #fffdf8; }
        .painel p { margin: 4px 0; }
        .ok { color: #17572b; font-weight: 700; }
        .alerta { color: #852525; font-weight: 700; }
        .mensagem { margin: 16px 0; padding: 12px 16px; border: 1px solid #bce5c4; background: #edf9ef; color: #17572b; }
        .mensagem.erro { border-color: #f2caca; background: #fff0f0; color: #852525; }
        table { width: 100%; border-collapse: collapse; background: #fffdf8; }
        th, td { padding: 10px 12px; border: 1px solid #d8d0c0; text-align: left; vertical-align: middle; }
        th { background: #171820; color: #faf6ec; font-size: .85rem; letter-spacing: .04em; text-transform: uppercase; }
        td.preco { white-space: nowrap; }
        input[type=text] { width: 100%; min-width: 120px; padding: 8px; border: 1px solid #cfc4b9; border-radius: 6px; font: inherit; }
        button { padding: 9px 16px; border: 0; border-radius: 6px; background: #68002f; color: #fff; font-weight: 700; cursor: pointer; }
        button:hover { background: #510025; }
        .tabela { overflow-x: auto; }
        code { background: #efe8d6; padding: 1px 5px; border-radius: 4px; }
    </style>
</head>
<body>
<main>
    <a href="admin.php">← voltar ao painel</a>
    <h1>Pagamento pela Nuvemshop</h1>
    <p class="muted">Vincule cada livro ao produto e à variante correspondentes na sua loja Nuvemshop. O preço e o desconto continuam sendo os do site; a Nuvemshop processa o pagamento.</p>

    <section class="painel" aria-label="Situação da integração">
        <p>Gateway ativo no checkout:
            <strong class="<?= $gatewayAtivo === 'nuvemshop' ? 'ok' : 'alerta' ?>"><?= $gatewayAtivo === 'nuvemshop' ? 'Nuvemshop' : 'Mercado Pago' ?></strong>
            <span class="muted">(variável <code>BRICO_GATEWAY_PAGAMENTO</code>)</span></p>
        <p>Credenciais da Nuvemshop no servidor:
            <strong class="<?= $configuracaoOk ? 'ok' : 'alerta' ?>"><?= $configuracaoOk ? 'completas' : 'incompletas' ?></strong>
            <span class="muted">(variáveis <code>BRICO_NUVEMSHOP_*</code>)</span></p>
        <?php if (!$configuracaoOk): ?>
            <p class="muted">Motivo: <?= eNuvem($motivoConfiguracao) ?></p>
        <?php endif; ?>
        <ul class="muted">
            <?php foreach ($estadoVariaveis as $nomeVariavel => $info): ?>
                <li><code><?= eNuvem($nomeVariavel) ?></code> (<?= eNuvem($info['tipo']) ?>):
                    <strong class="<?= $info['definida'] ? 'ok' : ($info['tipo'] === 'obrigatória' ? 'alerta' : 'muted') ?>"><?= $info['definida'] ? 'definida' : 'ausente' ?></strong></li>
            <?php endforeach; ?>
        </ul>
        <p>Vendas no site:
            <strong class="<?= bricoVendasHabilitadas() ? 'ok' : 'alerta' ?>"><?= bricoVendasHabilitadas() ? 'habilitadas' : 'desabilitadas (modo catálogo)' ?></strong>
            <span class="muted">(<code>Backend/modoLancamento.php</code>)</span></p>
    </section>

    <?php if (isset($_GET['ok'])): ?>
        <div class="mensagem" role="status">Vínculo salvo para o livro #<?= (int) ($_GET['livro'] ?? 0) ?>.</div>
    <?php endif; ?>
    <?php if ($erro !== ''): ?>
        <div class="mensagem erro" role="alert"><?= eNuvem($erro) ?></div>
    <?php endif; ?>

    <?php if ($migracaoPendente): ?>
        <div class="mensagem erro" role="alert">As colunas da Nuvemshop ainda não existem no banco. Execute a migração descrita em <code>INTEGRACAO_NUVEMSHOP.md</code>.</div>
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
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($livros as $livro): ?>
                    <?php
                    $idLinha = (int) $livro['id'];
                    $comErro = $erro !== '' && $idComErro === $idLinha;
                    $valorProduto = $comErro ? $enviado['produto'] : (string) ($livro['nuvemshop_product_id'] ?? '');
                    $valorVariante = $comErro ? $enviado['variante'] : (string) ($livro['nuvemshop_variant_id'] ?? '');
                    $precoFinal = bricoPrecoComDesconto($livro['preco'], $livro['desconto_percentual']);
                    ?>
                    <tr>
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
                        <td><button form="form-livro-<?= $idLinha ?>" type="submit">Salvar</button></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$livros): ?>
                    <tr><td colspan="6">Nenhum livro cadastrado.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="muted">Dica: no painel da Nuvemshop, abra o produto; o ID aparece na URL. O ID da variante pode ser lido com <code>GET /products/{id}/variants</code> na API.</p>
    <?php endif; ?>
</main>
</body>
</html>
