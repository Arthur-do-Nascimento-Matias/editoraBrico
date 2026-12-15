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

/** E-mail parcialmente oculto, como no cabeçalho do cadastro de livro. */
function emailMascaradoProd(string $email): string
{
    $partes = explode('@', trim($email), 2);
    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {
        return '***';
    }
    $letras = preg_split('//u', $partes[0], -1, PREG_SPLIT_NO_EMPTY);
    if (!$letras) {
        return '***';
    }
    $visiveis = min(4, (int) floor(count($letras) / 2));
    return implode('', array_slice($letras, 0, $visiveis)) . '***@' . $partes[1];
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

// Apenas para exibição: agrupa as variantes de cada produto.
$grupos = [];
foreach ($linhas as $linha) {
    $grupos[$linha['produto_id']][] = $linha;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#faf6ec">
    <title>Produtos Nuvemshop — Editora Bricô</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="cadastrarLivro.css">
    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">
    <link rel="stylesheet" href="header-index-admin.css?v=3">
    <style>
        .input-sufixo .copiar { width: auto; flex: none; }
        .input-sufixo .copiar.copiado { background: var(--verde); border-color: var(--verde); color: var(--papel); }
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
        <span class="login-header">olá, <?= eProd(emailMascaradoProd((string) ($_SESSION['email'] ?? ''))) ?></span>
        <a href="admin.php" class="login-header">painel</a>
        <?php require __DIR__ . '/../login/botaoSair.php'; ?>
    </div>
</header>

<main class="cadastro-container admin-conteudo">
    <div class="admin-retorno"><a href="admin.php" class="voltar-header">← voltar ao painel</a></div>

    <section class="cadastro-intro" aria-labelledby="titulo-produtos">
        <span class="cadastro-label">administração / pagamentos</span>
        <h1 id="titulo-produtos">produtos da nuvemshop</h1>
        <p>Consulta direta à API da Nuvemshop, atualizada a cada carregamento da página. Somente leitura: nada é salvo no site.</p>
    </section>

    <?php if ($erro !== ''): ?>
        <div class="mensagem erro" role="alert"><?= eProd($erro) ?></div>
    <?php elseif ($totalProdutos === 0): ?>
        <div class="mensagem" role="status">Nenhum produto encontrado na loja da Nuvemshop.</div>
    <?php else: ?>
        <div class="mensagem" role="status">
            <?= $totalProdutos ?> <?= $totalProdutos === 1 ? 'produto encontrado' : 'produtos encontrados' ?>
            (<?= $totalVariantes ?> <?= $totalVariantes === 1 ? 'variante' : 'variantes' ?>)
        </div>

        <div class="formulario">
            <?php foreach ($grupos as $idGrupo => $itens): ?>
                <section class="form-secao">
                    <div class="form-secao-cabecalho">
                        <div>
                            <span class="form-indice">produto</span>
                            <h2><?= eProd($itens[0]['produto'] !== '' ? $itens[0]['produto'] : '(sem nome)') ?></h2>
                        </div>
                    </div>

                    <div class="campos-grade duas-colunas">
                        <div class="campo campo-largo">
                            <label for="produto-<?= eProd($idGrupo) ?>">Product ID</label>
                            <div class="input-sufixo">
                                <input type="text" id="produto-<?= eProd($idGrupo) ?>" value="<?= eProd($idGrupo) ?>" readonly>
                                <button type="button" class="botao-voltar copiar" data-copiar="<?= eProd($idGrupo) ?>" aria-label="Copiar Product ID <?= eProd($idGrupo) ?>">Copiar</button>
                            </div>
                        </div>

                        <?php foreach ($itens as $item): ?>
                            <?php if ($item['variante_id'] !== ''): ?>
                                <div class="campo">
                                    <label for="variante-<?= eProd($item['variante_id']) ?>">Variant ID: <?= eProd($item['variante']) ?></label>
                                    <div class="input-sufixo">
                                        <input type="text" id="variante-<?= eProd($item['variante_id']) ?>" value="<?= eProd($item['variante_id']) ?>" readonly>
                                        <button type="button" class="botao-voltar copiar" data-copiar="<?= eProd($item['variante_id']) ?>" aria-label="Copiar Variant ID <?= eProd($item['variante_id']) ?>">Copiar</button>
                                    </div>
                                </div>
                            <?php else: ?>
                                <p class="campo-ajuda">Produto sem variantes.</p>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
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
