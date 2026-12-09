<?php

declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

// Somente administradores autenticados (mesmo padrão de admin.php).
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}

require_once __DIR__ . '/../../Backend/conexao.php';
require_once __DIR__ . '/../../Backend/nuvemshop.php';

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

function eProd($texto): string
{
    return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Campos traduzíveis da Nuvemshop vêm como {"pt": "...", "es": "..."}. */
function textoNuvemshop(mixed $valor): string
{
    if (is_string($valor) || is_int($valor) || is_float($valor)) {
        return trim((string) $valor);
    }
    if (is_array($valor)) {
        foreach (['pt', 'pt-BR', 'pt_BR'] as $idioma) {
            if (isset($valor[$idioma]) && is_string($valor[$idioma]) && trim($valor[$idioma]) !== '') {
                return trim($valor[$idioma]);
            }
        }
        foreach ($valor as $item) {
            if (is_string($item) && trim($item) !== '') {
                return trim($item);
            }
        }
    }
    return '';
}

/** Apenas IDs numéricos; qualquer outra coisa vira string vazia. */
function idNuvemshop(mixed $valor): string
{
    if (is_int($valor)) {
        return (string) $valor;
    }
    if (is_string($valor) && ctype_digit($valor)) {
        return $valor;
    }
    return '';
}

/**
 * Consulta somente leitura: GET /products, página por página, até acabar.
 *
 * @return array{produtos: array<int,array>, erro: string}
 */
function listarProdutosNuvemshop(): array
{
    try {
        bricoNuvemshopConfig();
    } catch (Throwable $e) {
        return ['produtos' => [], 'erro' => 'A integração com a Nuvemshop não está configurada neste servidor. ' . $e->getMessage()];
    }

    $porPagina = 200; // máximo aceito pela API
    $limitePaginas = 100; // trava de segurança contra laço infinito
    $produtos = [];

    for ($pagina = 1; $pagina <= $limitePaginas; $pagina++) {
        $resposta = bricoNuvemshopChamar(
            'GET',
            'products?page=' . $pagina . '&per_page=' . $porPagina . '&fields=id,name,variants'
        );
        $status = $resposta['status'];
        $dados = $resposta['dados'];

        // A API responde 404 ("Last page is N") ao pedir uma página além do fim.
        if ($status === 404 && is_array($dados)
            && preg_match('/last page/i', (string) ($dados['description'] ?? $dados['message'] ?? ''))) {
            break;
        }
        if ($status === 401 || $status === 403) {
            error_log('[BRICO NUVEMSHOP] Autenticação recusada na listagem. HTTP ' . $status);
            return ['produtos' => [], 'erro' => 'A Nuvemshop recusou a autenticação. Confira o token e o ID da loja configurados no servidor.'];
        }
        if ($status === 429) {
            return ['produtos' => [], 'erro' => 'A Nuvemshop limitou as consultas por excesso de requisições. Aguarde alguns instantes e recarregue.'];
        }
        if ($status < 200 || $status >= 300 || !is_array($dados)) {
            error_log('[BRICO NUVEMSHOP] Falha na listagem. HTTP ' . $status . ' ' . $resposta['erro']);
            return ['produtos' => [], 'erro' => 'Não foi possível consultar a API da Nuvemshop agora. Tente novamente em instantes.'];
        }

        foreach ($dados as $produto) {
            if (is_array($produto)) {
                $produtos[] = $produto;
            }
        }
        if (count($dados) < $porPagina) {
            break;
        }
    }

    return ['produtos' => $produtos, 'erro' => ''];
}

$consulta = listarProdutosNuvemshop();
$erro = $consulta['erro'];

// Uma linha por variante; produto sem variantes aparece em uma linha sem Variant ID.
$linhas = [];
$totalVariantes = 0;
foreach ($consulta['produtos'] as $produto) {
    $idProduto = idNuvemshop($produto['id'] ?? null);
    if ($idProduto === '') {
        continue;
    }
    $nomeProduto = textoNuvemshop($produto['name'] ?? null);
    $variantes = is_array($produto['variants'] ?? null) ? $produto['variants'] : [];
    $temVariante = false;
    foreach ($variantes as $variante) {
        if (!is_array($variante)) {
            continue;
        }
        $idVariante = idNuvemshop($variante['id'] ?? null);
        if ($idVariante === '') {
            continue;
        }
        $valores = [];
        foreach (is_array($variante['values'] ?? null) ? $variante['values'] : [] as $valor) {
            $texto = textoNuvemshop($valor);
            if ($texto !== '') {
                $valores[] = $texto;
            }
        }
        $linhas[] = [
            'produto' => $nomeProduto,
            'produto_id' => $idProduto,
            'variante' => $valores ? implode(' / ', $valores) : 'Variante única',
            'variante_id' => $idVariante,
        ];
        $temVariante = true;
        $totalVariantes++;
    }
    if (!$temVariante) {
        $linhas[] = [
            'produto' => $nomeProduto,
            'produto_id' => $idProduto,
            'variante' => '—',
            'variante_id' => '',
        ];
    }
}
$totalProdutos = count($consulta['produtos']);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Produtos Nuvemshop | Painel | Editora Bricô</title>
    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px 16px 60px; background: #faf6ec; color: #171820; font: 16px/1.5 Arial, Helvetica, sans-serif; }
        main { max-width: 980px; margin: 0 auto; }
        a { color: #68002f; font-weight: 700; }
        h1 { margin: 12px 0 6px; font-size: 1.9rem; }
        .muted { color: #625e5e; }
        .resumo { margin: 18px 0; padding: 12px 16px; border: 1px solid #d8d0c0; background: #fffdf8; font-weight: 700; }
        .mensagem { margin: 16px 0; padding: 12px 16px; border: 1px solid #bce5c4; background: #edf9ef; color: #17572b; }
        .mensagem.erro { border-color: #f2caca; background: #fff0f0; color: #852525; }
        .tabela { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; background: #fffdf8; }
        th, td { padding: 10px 12px; border: 1px solid #d8d0c0; text-align: left; vertical-align: middle; }
        th { background: #171820; color: #faf6ec; font-size: .85rem; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        td.id { white-space: nowrap; font-family: "Courier New", monospace; }
        .id-celula { display: flex; align-items: center; gap: 8px; }
        button.copiar { padding: 4px 10px; border: 0; border-radius: 6px; background: #68002f; color: #fff; font: inherit; font-size: .8rem; font-weight: 700; cursor: pointer; }
        button.copiar:hover { background: #510025; }
        button.copiar.copiado { background: #17572b; }
    </style>
</head>
<body>
<main>
    <a href="admin.php">← voltar ao painel</a>
    <h1>Produtos da Nuvemshop</h1>
    <p class="muted">Consulta direta à API da Nuvemshop, atualizada a cada carregamento da página. Somente leitura: nada é salvo no site.</p>

    <?php if ($erro !== ''): ?>
        <div class="mensagem erro" role="alert"><?= eProd($erro) ?></div>
    <?php elseif ($totalProdutos === 0): ?>
        <div class="mensagem" role="status">Nenhum produto encontrado na loja da Nuvemshop.</div>
    <?php else: ?>
        <p class="resumo" role="status">
            <?= $totalProdutos ?> <?= $totalProdutos === 1 ? 'produto encontrado' : 'produtos encontrados' ?>
            (<?= $totalVariantes ?> <?= $totalVariantes === 1 ? 'variante' : 'variantes' ?>)
        </p>
        <div class="tabela">
            <table>
                <thead>
                    <tr>
                        <th>Produto</th>
                        <th>Product ID</th>
                        <th>Variante</th>
                        <th>Variant ID</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($linhas as $linha): ?>
                    <tr>
                        <td><?= eProd($linha['produto'] !== '' ? $linha['produto'] : '(sem nome)') ?></td>
                        <td class="id">
                            <div class="id-celula">
                                <span><?= eProd($linha['produto_id']) ?></span>
                                <button type="button" class="copiar" data-copiar="<?= eProd($linha['produto_id']) ?>" aria-label="Copiar Product ID <?= eProd($linha['produto_id']) ?>">Copiar</button>
                            </div>
                        </td>
                        <td><?= eProd($linha['variante']) ?></td>
                        <td class="id">
                            <?php if ($linha['variante_id'] !== ''): ?>
                                <div class="id-celula">
                                    <span><?= eProd($linha['variante_id']) ?></span>
                                    <button type="button" class="copiar" data-copiar="<?= eProd($linha['variante_id']) ?>" aria-label="Copiar Variant ID <?= eProd($linha['variante_id']) ?>">Copiar</button>
                                </div>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</main>
<script>
(() => {
    "use strict";

    async function copiarTexto(texto) {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(texto);
            return;
        }
        const campo = document.createElement("textarea");
        campo.value = texto;
        campo.setAttribute("readonly", "");
        campo.style.position = "fixed";
        campo.style.opacity = "0";
        document.body.append(campo);
        campo.select();
        const ok = document.execCommand("copy");
        campo.remove();
        if (!ok) throw new Error("copy failed");
    }

    document.addEventListener("click", async (evento) => {
        const botao = evento.target.closest("button.copiar");
        if (!botao) return;
        const original = botao.textContent;
        try {
            await copiarTexto(botao.dataset.copiar || "");
            botao.textContent = "Copiado!";
            botao.classList.add("copiado");
        } catch (_) {
            botao.textContent = "Falhou";
        }
        setTimeout(() => {
            botao.textContent = original;
            botao.classList.remove("copiado");
        }, 1500);
    });
})();
</script>
</body>
</html>
