<?php

session_start();
require_once __DIR__ . '/../../Backend/modoLancamento.php';

// O endpoint de frete existente espera um token CSRF associado à sessão.

if (empty($_SESSION['csrf_checkout'])) {

    $_SESSION['csrf_checkout'] = bin2hex(random_bytes(32));

}

require_once __DIR__ . "/../../Backend/conexao.php";

require_once __DIR__ . "/../../Backend/descontos.php";

require_once __DIR__ . "/../../Backend/nuvemshop.php";

// Com a Nuvemshop, o frete é calculado por ela no pagamento: sem simulador no site.
$freteNaNuvemshop = bricoGatewayPagamento() === 'nuvemshop';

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

$idLivro = $_GET["id"] ?? null;

if (!$idLivro || !is_numeric($idLivro)) {

    die("Livro inválido.");

}

// A coluna id_autor pode não existir em instalações mais antigas.

// Quando disponível, prioriza a relação com autores.id; caso contrário,

// um ID numérico salvo em livro.autor também é reconhecido.

$consultaColunaAutor = $mysqli->query("SHOW COLUMNS FROM livro LIKE 'id_autor'");

$possuiIdAutor = $consultaColunaAutor && $consultaColunaAutor->num_rows > 0;

if ($consultaColunaAutor) {

    $consultaColunaAutor->free();

}

$identificadorAutorSql = $possuiIdAutor

    ? "CASE

        WHEN l.id_autor IS NOT NULL AND l.id_autor > 0 THEN l.id_autor

        WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN CAST(TRIM(l.autor) AS UNSIGNED)

        ELSE NULL

    END"

    : "CASE

        WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN CAST(TRIM(l.autor) AS UNSIGNED)

        ELSE NULL

    END";

// Fallback para livros antigos que armazenavam o nome, não o ID.

$autorPeloNomeSql = "(SELECT a3.id FROM autores AS a3

                     WHERE a3.nome = TRIM(l.autor)

                     ORDER BY a3.id ASC LIMIT 1)";

$stmt = $mysqli->prepare("

    SELECT

        l.id,

        l.titulo,

        l.autor,

        l.preco,

        l.estoque,

        l.oculto_compra,

        l.desconto_percentual,

        l.descricao,

        l.data_lancamento,

        CASE WHEN l.data_lancamento > CURDATE() THEN 1 ELSE 0 END AS pre_lancamento,

        COALESCE(

            NULLIF(TRIM(a.nome), ''),

            NULLIF(TRIM(a_nome.nome), ''),

            CASE

                WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN 'Autor não encontrado'

                ELSE COALESCE(NULLIF(TRIM(l.autor), ''), 'Autoria não informada')

            END

        ) AS nome_autor,

        COALESCE(NULLIF(a.slug, ''), NULLIF(a_nome.slug, '')) AS autor_slug,

        COALESCE(a.id, a_nome.id) AS autor_id

    FROM livro AS l

    LEFT JOIN autores AS a ON a.id = $identificadorAutorSql

    LEFT JOIN autores AS a_nome ON a_nome.id = $autorPeloNomeSql

    WHERE l.id = ?

    LIMIT 1

");

$stmt->bind_param("i", $idLivro);

$stmt->execute();

$resultado = $stmt->get_result();

$livro = $resultado->fetch_assoc();

if (!$livro) {

    die("Livro não encontrado.");

}

// O slug leva diretamente ao perfil do autor. Se estiver vazio, usa o ID.

// Caso o cadastro não exista, permite navegar à página geral de autores.

$nomeAutor = (string) ($livro['nome_autor'] ?? 'Autoria não informada');

$slugAutor = trim((string) ($livro['autor_slug'] ?? ''));

$idAutor = (int) ($livro['autor_id'] ?? 0);

if ($nomeAutor === 'Indefinido') {

    $linkAutor = '';

} elseif ($slugAutor !== '') {

    $linkAutor = '../autores/autor.php?slug=' . rawurlencode($slugAutor);

} elseif ($idAutor > 0) {

    $linkAutor = '../autores/autor.php?id=' . $idAutor;

} else {

    $linkAutor = '../autores/autores.php';

}

$temDesconto = bricoTemDesconto($livro['preco'], $livro['desconto_percentual']);

$precoFinal = bricoPrecoComDesconto($livro['preco'], $livro['desconto_percentual']);

// A disponibilidade é decidida no servidor, não por JavaScript ou pela URL.

$ehPreLancamento = (int) ($livro['pre_lancamento'] ?? 0) === 1;

// Não permitir compras de livros esgotados ou ocultos nem por esta página.

$esgotado = $livro['estoque'] !== null && (int) $livro['estoque'] <= 0;

$ocultoCompra = (int) ($livro['oculto_compra'] ?? 0) === 1;

$dataLancamentoFormatada = '';

$dataLancamentoIso = (string) ($livro['data_lancamento'] ?? '');

if ($ehPreLancamento) {

    $data = DateTimeImmutable::createFromFormat('!Y-m-d', $dataLancamentoIso);

    if ($data !== false && $data->format('Y-m-d') === $dataLancamentoIso) {

        $dataLancamentoFormatada = $data->format('d/m/Y');

    }

}


// Avaliações são públicas somente quando vinculadas a uma compra paga e entregue.
// A identidade e o e-mail do comprador nunca são enviados à página pública.
$avaliacoesLivro = [];
$resumoAvaliacoes = ['total' => 0, 'media' => 0.0, 'distribuicao' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0]];
$erroAvaliacoes = false;
$avaliacoesPorPagina = 6;
$paginaAvaliacoes = filter_input(INPUT_GET, 'pagina_avaliacoes', FILTER_VALIDATE_INT);
$paginaAvaliacoes = ($paginaAvaliacoes !== false && $paginaAvaliacoes !== null && $paginaAvaliacoes >= 1)
    ? min($paginaAvaliacoes, 1000000) : 1;
$totalPaginasAvaliacoes = 1;

// Confere também o estado mais recente do cancelamento, evitando exibir
// avaliações de compras posteriormente reembolsadas.
$condicaoReviewPublica = "
    FROM avaliacoes_livros AS av
    INNER JOIN compras AS c ON c.id = av.id_compra
    WHERE av.id_livro = ?
      AND c.id_livro = av.id_livro
      AND c.id_user = av.id_usuario
      AND UPPER(TRIM(c.status)) = 'ENTREGUE'
      AND UPPER(TRIM(c.status_pagamento)) = 'APROVADO'
      AND NOT EXISTS (
          SELECT 1
          FROM solicitacoes_cancelamento AS sc
          WHERE sc.id = (
              SELECT MAX(sc2.id) FROM solicitacoes_cancelamento AS sc2
              WHERE sc2.id_compra = c.id
          )
          AND UPPER(TRIM(sc.status)) IN ('SOLICITADO', 'PROCESSANDO', 'REEMBOLSADO')
      )
";

try {
    $idLivroAvaliado = (int) $livro['id'];
    $sqlResumo = "SELECT COUNT(*) AS total, COALESCE(AVG(av.nota), 0) AS media,
        COALESCE(SUM(CASE WHEN av.nota = 1 THEN 1 ELSE 0 END), 0) AS n1,
        COALESCE(SUM(CASE WHEN av.nota = 2 THEN 1 ELSE 0 END), 0) AS n2,
        COALESCE(SUM(CASE WHEN av.nota = 3 THEN 1 ELSE 0 END), 0) AS n3,
        COALESCE(SUM(CASE WHEN av.nota = 4 THEN 1 ELSE 0 END), 0) AS n4,
        COALESCE(SUM(CASE WHEN av.nota = 5 THEN 1 ELSE 0 END), 0) AS n5
        " . $condicaoReviewPublica;
    $stmtResumo = $mysqli->prepare($sqlResumo);
    if (!$stmtResumo) throw new RuntimeException('Falha ao consultar resumo das avaliações.');
    $stmtResumo->bind_param('i', $idLivroAvaliado);
    $stmtResumo->execute();
    $dadosResumo = $stmtResumo->get_result()->fetch_assoc() ?: [];
    $stmtResumo->close();

    $resumoAvaliacoes['total'] = (int) ($dadosResumo['total'] ?? 0);
    $resumoAvaliacoes['media'] = (float) ($dadosResumo['media'] ?? 0);
    for ($estrela = 1; $estrela <= 5; $estrela++) {
        $resumoAvaliacoes['distribuicao'][$estrela] = (int) ($dadosResumo['n' . $estrela] ?? 0);
    }

    $totalPaginasAvaliacoes = max(1, (int) ceil($resumoAvaliacoes['total'] / $avaliacoesPorPagina));
    $paginaAvaliacoes = min($paginaAvaliacoes, $totalPaginasAvaliacoes);
    $offsetAvaliacoes = ($paginaAvaliacoes - 1) * $avaliacoesPorPagina;

    if ($resumoAvaliacoes['total'] > 0) {
        $sqlAvaliacoes = "SELECT av.id, av.nota, av.descricao, av.criada_em, av.nome_publico, av.atualizada_em "
            . $condicaoReviewPublica
            . " ORDER BY av.criada_em DESC, av.id DESC LIMIT ? OFFSET ?";
        $stmtAvaliacoes = $mysqli->prepare($sqlAvaliacoes);
        if (!$stmtAvaliacoes) throw new RuntimeException('Falha ao consultar avaliações.');
        $stmtAvaliacoes->bind_param('iii', $idLivroAvaliado, $avaliacoesPorPagina, $offsetAvaliacoes);
        $stmtAvaliacoes->execute();
        $resultadoAvaliacoes = $stmtAvaliacoes->get_result();
        while ($av = $resultadoAvaliacoes->fetch_assoc()) {
            $av['fotos'] = [];
            $avaliacoesLivro[(int) $av['id']] = $av;
        }
        $stmtAvaliacoes->close();

        // Uma consulta adicional carrega as fotos das avaliações desta página;
        // assim não são executadas consultas repetidas para cada comentário.
        $idsAvaliacoes = array_keys($avaliacoesLivro);
        if ($idsAvaliacoes) {
            $marcadores = implode(', ', array_fill(0, count($idsAvaliacoes), '?'));
            $stmtFotos = $mysqli->prepare(
                "SELECT af.id, af.id_avaliacao
                 FROM avaliacoes_fotos AS af
                 WHERE af.id_avaliacao IN ($marcadores)
                 ORDER BY af.id_avaliacao ASC, af.ordem ASC, af.id ASC"
            );
            if (!$stmtFotos) throw new RuntimeException('Falha ao consultar fotos das avaliações.');
            $stmtFotos->bind_param(str_repeat('i', count($idsAvaliacoes)), ...$idsAvaliacoes);
            $stmtFotos->execute();
            $resultadoFotos = $stmtFotos->get_result();
            while ($foto = $resultadoFotos->fetch_assoc()) {
                $idAvaliacao = (int) $foto['id_avaliacao'];
                if (isset($avaliacoesLivro[$idAvaliacao])) {
                    $avaliacoesLivro[$idAvaliacao]['fotos'][] = (int) $foto['id'];
                }
            }
            $stmtFotos->close();
        }
    }
} catch (Throwable $e) {
    error_log('[BRICO REVIEWS PUBLICAS] ' . $e->getMessage());
    $erroAvaliacoes = true;
    $avaliacoesLivro = [];
    $resumoAvaliacoes = ['total' => 0, 'media' => 0.0, 'distribuicao' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0]];
}

/** Apenas administradores ativos no banco podem moderar avaliações. */
$podeExcluirReviews = false;
$csrfExcluirReview = '';
if (!empty($_SESSION['id'])) {
    try {
        $idAdminSessao = (int) $_SESSION['id'];
        $stmtAdmin = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
        if ($stmtAdmin) {
            $stmtAdmin->bind_param('i', $idAdminSessao);
            $stmtAdmin->execute();
            $registroAdmin = $stmtAdmin->get_result()->fetch_assoc();
            $stmtAdmin->close();
            $podeExcluirReviews = $registroAdmin && (int) $registroAdmin['adm'] === 1;
        }
        if ($podeExcluirReviews) {
            if (empty($_SESSION['csrf_excluir_review'])) {
                $_SESSION['csrf_excluir_review'] = bin2hex(random_bytes(32));
            }
            $csrfExcluirReview = (string) $_SESSION['csrf_excluir_review'];
        }
    } catch (Throwable $e) {
        error_log('[BRICO ADMIN REVIEW PERMISSAO] ' . $e->getMessage());
    }
}

// A mensagem da exclusão só aparece na página do livro correspondente.
$flashExclusaoReview = $_SESSION['flash_exclusao_review'] ?? null;
unset($_SESSION['flash_exclusao_review']);
if (!is_array($flashExclusaoReview) || (int) ($flashExclusaoReview['id_livro'] ?? 0) !== (int) $livro['id']) {
    $flashExclusaoReview = null;
}

function bricoDataAvaliacao($data): string
{
    try {
        return (new DateTimeImmutable((string) $data))->format('d/m/Y');
    } catch (Throwable $e) {
        return 'Data não informada';
    }
}

?>

<!DOCTYPE html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta

        name="viewport"

        content="width=device-width, initial-scale=1.0"

    >

    <title>

        <?= htmlspecialchars($livro["titulo"]) ?> | Editora Brico

    </title>

    <link

        rel="stylesheet"

        href="comprar.css?v=4"

    >

    <link rel="stylesheet" href="avaliacoesLivro.css?v=2">

    <link

        rel="preconnect"

        href="https://fonts.googleapis.com"

    >

    <link

        rel="preconnect"

        href="https://fonts.gstatic.com"

        crossorigin

    >

    <link

        href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap"

        rel="stylesheet"

    >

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

.desconto-preco-original {margin:8px 0 4px;color:#777;text-decoration:line-through;font:13px "Space Mono",monospace;}

.desconto-selo-comprar {display:inline-block;width:fit-content;margin:0 0 9px;padding:6px 10px;background:#f39a00;color:#171820;font:700 11px "Space Mono",monospace;}

.autor .link-autor {color:inherit;text-decoration:none;text-underline-offset:4px;}

.autor .link-autor:hover, .autor .link-autor:focus-visible {text-decoration:underline;}

/* Informações e ação indisponível para obras ainda não lançadas. */

.aviso-pre-lancamento-comprar {

    margin: 26px 0 18px;

    padding: 18px 20px;

    border-left: 4px solid #68002f;

    background: #f3eee5;

    color: #171820;

}

.aviso-pre-lancamento-comprar strong {

    display: block;

    margin-bottom: 7px;

    color: #68002f;

    font: 800 16px/1.4 "Archivo", sans-serif;

}

.aviso-pre-lancamento-comprar p {

    margin: 0;

    font: 400 14px/1.6 "Archivo", sans-serif;

}

\#botaoComprar.botao-comprar-indisponivel {

    opacity: .55;

    cursor: not-allowed;

    pointer-events: none;

}

/* Header compartilhado visualmente com o index.php. */

/* Cabeçalho espelhado do index.php (inclusive em telas pequenas). */

.header {

    width: 100%;

    height: 70px;

    background: #faf6ec;

    display: flex;

    align-items: center;

    padding: 0 28px;

    border-bottom: 1px solid #171820;

    position: relative;

    z-index: 100;

}

.logo-header {

    width: auto;

    padding-right: 28px;

}

.logo-header a {

    display: flex;

    align-items: center;

    gap: 8px;

}

.logo-header img {

    width: 32px;

    height: 32px;

    object-fit: contain;

}

.menu-principal {

    display: flex;

    gap: 28px;

    font-family: "Space Mono", monospace;

    font-size: 13px;

    text-transform: lowercase;

}

.menu-principal a {

    transition: opacity 200ms ease;

}

.menu-principal a:hover {

    opacity: .5;

}

.header-direita {

    margin-left: auto;

    display: flex;

    align-items: center;

    gap: 18px;

    font-family: "Space Mono", monospace;

    font-size: 13px;

}

.login-header {

    white-space: nowrap;

}

@media (max-width: 900px) {

.header {

        height: auto;

        min-height: 70px;

        padding: 12px 18px 0;

        display: grid;

        grid-template-columns: repeat(2, minmax(0, 1fr));

        grid-template-areas:

            "logo direita"

            "menu menu";

        column-gap: 12px;

        row-gap: 12px;

    }

.logo-header {

        grid-area: logo;

        min-width: 0;

    }

.logo-header a {

        width: fit-content;

    }

.header-direita {

        grid-area: direita;

        margin-left: 0;

        min-width: 0;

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

        transition: background 200ms ease, color 200ms ease;

    }

.menu-principal a:hover {

        opacity: 1;

        background: #171820;

        color: #faf6ec;

    }

}

@media (max-width: 650px) {

.header {

        min-height: 0;

        padding: 12px 15px 0;

        column-gap: 8px;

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

    }

.menu-principal {

        grid-template-columns: repeat(2, minmax(0, 1fr));

        width: calc(100% + 30px);

        margin: 0 -15px;

    }

.menu-principal a {

        min-height: 45px;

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

@media (max-width: 420px) {

.header-direita .botao-pesquisa {

        display: none;

    }

.login-header {

        font-size: 9px;

    }

}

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

        padding: 10px 6px;

    }

}

</style>

</head>

<body>

<header class="header">

    <div class="logo-header">

        <a href="../../index.php">

            <img

                src="../imgs/isotipoPreto.png"

                alt="Editora Brico"

                draggable="false"

            >

        </a>

    </div>

    <nav class="menu-principal">

        <a href="../../index.php#livros">livros</a>

        <a href="../sobrenos/sobreNos.php">

            sobre

        </a>

        <a href="../../index.php#contato">

            contato

        </a>

        <a href="../pedidos/meusPedidos.php">

            Meus pedidos

        </a>

        <a href="../autores/autores.php">

            autores

        </a>

    </nav>

    <div class="header-direita">

        <?php if (!isset($_SESSION["id"])): ?>

            <a

                href="../login/login.php"

                class="login-header"

            >

                entrar

            </a>

        <?php else: ?>

            <span class="login-header">

                olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION["email"] ?? "")), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>

            </span>

            <?php if (isset($_SESSION["adm"]) && $_SESSION["adm"] == 1): ?>

                <a

                    href="../admin/admin.php"

                    class="login-header"

                >

                    painel

                </a>

            <?php endif; ?>
            <?php require __DIR__ . '/../login/botaoSair.php'; ?>

        <?php endif; ?>

    </div>

</header>

<main class="conteudo">

    <div class="caminho">

        <a href="../../index.php">

            livros

        </a>

        <span>/</span>

        <span>

            <?= htmlspecialchars($livro["titulo"]) ?>

        </span>

    </div>

    <section class="produto">

        <div class="area-capa">

            <div class="zoomLivro">

                <img

                    id="capaLivro"

                    src="../../Backend/capa.php?id=<?= $livro["id"] ?>"

                    alt="Capa de <?= htmlspecialchars($livro["titulo"]) ?>"

                    draggable="false"

                >

            </div>

            <?php if (trim((string) ($livro["descricao"] ?? "")) !== ""): ?>

                <section class="sinopse-livro" aria-labelledby="titulo-sinopse">

                    <span class="sinopse-rotulo">EDITORA BRICÔ. / PUBLICAÇÃO</span>

                    <details class="sinopse-dropdown">
                        <summary>
                            <span class="sinopse-summary-textos">
                                <span class="sinopse-titulo" id="titulo-sinopse">sobre o livro<span class="sinopse-ponto">.</span></span>
                                <span class="sinopse-previa"><?= htmlspecialchars(trim(preg_replace('/\s+/u', ' ', (string) $livro['descricao']) ?? (string) $livro['descricao']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                            </span>
                            <span class="sinopse-seta" aria-hidden="true">⌄</span>
                        </summary>
                        <div class="sinopse-dropdown-conteudo">
                            <p class="sinopse-texto"><?= nl2br(htmlspecialchars((string) $livro["descricao"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8")) ?></p>
                        </div>
                    </details>

                </section>

            <?php endif; ?>

        </div>

        <div class="descricao">

            <div class="tipo-livro">

                <span>

                    editora bricô.

                </span>

                <span>

                    publicação

                </span>

            </div>

            <h1>

                <?= htmlspecialchars($livro["titulo"]) ?>

            </h1>

            <?php if (!$erroAvaliacoes): ?>
                <a class="brv-mini" href="#avaliacoes" aria-label="Ver avaliações dos leitores">
                    <?php if ($resumoAvaliacoes['total'] > 0): ?>
                        <span class="brv-mini-estrelas" aria-hidden="true">★</span>
                        <strong><?= number_format($resumoAvaliacoes['media'], 1, ',', '.') ?></strong>
                        <span>(<?= (int) $resumoAvaliacoes['total'] ?> <?= $resumoAvaliacoes['total'] === 1 ? 'avaliação' : 'avaliações' ?>)</span>
                    <?php else: ?>
                        <span>Ainda sem avaliações — veja como avaliar ↓</span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>

            <div class="linha"></div>

            <div class="autor">

                <span>

                    autoria

                </span>

                <strong>

                    <?php if ($linkAutor !== ''): ?>

                        <a class="link-autor"

                           href="<?= htmlspecialchars($linkAutor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"

                           aria-label="Conhecer <?= htmlspecialchars($nomeAutor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"

                        ><?= htmlspecialchars($nomeAutor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a>

                    <?php else: ?>

                        <?= htmlspecialchars($nomeAutor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>

                    <?php endif; ?>

                </strong>

            </div>

            <div class="preco-area">

                <span>preço</span>

                <?php if ($temDesconto): ?>

                    <p class="desconto-preco-original">de R$ <?= number_format((float) $livro['preco'], 2, ',', '.') ?></p>

                    <span class="desconto-selo-comprar">−<?= htmlspecialchars(bricoTextoDesconto($livro['desconto_percentual']), ENT_QUOTES, 'UTF-8') ?>% de desconto</span>

                <?php endif; ?>

                <h2>R$ <?= number_format($precoFinal, 2, ',', '.') ?></h2>

            </div>

            <?php if (!bricoVendasHabilitadas()): ?>
<div class="aviso-pre-lancamento-comprar" role="status">
    <strong>Vendas em breve</strong>
    <p>O catálogo da Brico Editora está disponível para consulta. As compras serão liberadas futuramente.</p>
</div>
<button type="button" id="botaoComprar" class="botao-comprar-indisponivel" disabled aria-disabled="true">compra em breve <span>→</span></button>
<?php elseif ($ocultoCompra): ?>

                <div class="aviso-pre-lancamento-comprar" role="status">

                    <strong>Livro indisponível</strong>

                    <p>Este livro não está disponível para compra no momento.</p>

                </div>

                <button type="button" id="botaoComprar" class="botao-comprar-indisponivel" disabled aria-disabled="true">

                    indisponível <span>→</span>

                </button>

            <?php elseif ($esgotado): ?>

                <div class="aviso-pre-lancamento-comprar" role="status">

                    <strong>Livro esgotado</strong>

                    <p>Não há unidades disponíveis no estoque no momento.</p>

                </div>

                <button type="button" id="botaoComprar" class="botao-comprar-indisponivel" disabled aria-disabled="true">

                    esgotado <span>→</span>

                </button>

            <?php elseif ($ehPreLancamento): ?>

                <div class="aviso-pre-lancamento-comprar" role="status">

                    <strong>Em pré-lançamento</strong>

                    <p>

                        <?php if ($dataLancamentoFormatada !== ''): ?>

                            Disponível para compra a partir de

                            <time datetime="<?= htmlspecialchars($dataLancamentoIso, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"><?= htmlspecialchars($dataLancamentoFormatada, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></time>.

                        <?php else: ?>

                            Este livro ainda não está disponível para compra.

                        <?php endif; ?>

                    </p>

                </div>

                <button type="button" id="botaoComprar" class="botao-comprar-indisponivel" disabled aria-disabled="true">

                    compra em breve <span>→</span>

                </button>

            <?php else: ?>

                <?php if ($freteNaNuvemshop): ?>
                <p class="simulador-frete-aviso">O frete é calculado no pagamento, de acordo com o seu CEP.</p>
            <?php else: ?>
            <!-- Simulador de frete: apenas consulta; escolha definitiva no checkout. -->

            <section

                id="simuladorFrete"

                class="simulador-frete"

                aria-labelledby="tituloFrete"

                data-id-livro="<?= (int) $livro['id'] ?>"

                data-csrf="<?= htmlspecialchars($_SESSION['csrf_checkout'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"

            >

                <div class="simulador-frete-cabecalho">

                    <span class="simulador-frete-rotulo">entrega</span>

                    <h3 id="tituloFrete">calcule seu frete.</h3>

                    <p>Informe o CEP para consultar preços e prazos dos Correios.</p>

                </div>

                <form id="formSimuladorFrete" class="simulador-frete-form" novalidate>

                    <label class="visualmente-oculto" for="cepFrete">CEP para entrega</label>

                    <input

                        id="cepFrete"

                        name="cepFrete"

                        type="text"

                        inputmode="numeric"

                        autocomplete="postal-code"

                        placeholder="00000-000"

                        maxlength="9"

                        aria-describedby="mensagemCalculoFrete"

                        required

                    >

                    <button type="submit" id="btnCalcularFrete">calcular →</button>

                </form>

                <p id="mensagemCalculoFrete" class="simulador-frete-mensagem" role="status" aria-live="polite"></p>

                <div id="opcoesSimuladorFrete" class="simulador-frete-opcoes" hidden></div>

                <p class="simulador-frete-aviso">Cotação estimada. O valor e o prazo serão conferidos novamente no checkout.</p>

            </section>
            <?php endif; ?>

            <form

                action="../endereco/endereco.php"

                method="GET"

            >

                <input

                    type="hidden"

                    name="id"

                    value="<?= $livro["id"] ?>"

                >

                <button

                    type="submit"

                    id="botaoComprar"

                >

                    Comprar agora

                    <span>

                        →

                    </span>

                </button>

            </form>

            <div class="informacoes-compra">

                <div>

                    <span>

                        pagamento

                    </span>

                    <strong>

                        Pix

                    </strong>

                </div>

                <div>

                    <span>

                        envio

                    </span>

                    <strong>

                        para todo o Brasil

                    </strong>

                </div>

                <div>

                    <strong class="arrependimento">

                        Em caso de arrependimento a compra poderá ser cancelada pelo site se o pedido ainda estiver em preparação. Caso contrário entre em contato com a editora.

                    </strong>

                </div>

            </div>

            <?php endif; ?>

        </div>

    </section>

    <!-- Avaliações públicas dos clientes que compraram e receberam este livro. -->
    <section class="brv-avaliacoes" id="avaliacoes" aria-labelledby="brv-titulo">
        <?php if ($flashExclusaoReview !== null): ?>
            <p class="brv-aviso-moderacao" role="status"><?= htmlspecialchars((string) ($flashExclusaoReview['mensagem'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php endif; ?>
        <div class="brv-cabecalho">
            <div>
                <span class="brv-sobretitulo">VOZES DE QUEM LEU / BRICÔ</span>
                <h2 id="brv-titulo">Avaliações dos <em>leitores.</em></h2>
                <p>Histórias que continuam depois da última página. Conheça as opiniões de quem recebeu este livro.</p>
            </div>
            <a class="brv-meus-pedidos" href="../pedidos/meusPedidos.php">Avaliar uma compra entregue <span aria-hidden="true">↗</span></a>
        </div>

        <?php if ($erroAvaliacoes): ?>
            <div class="brv-estado-vazio" role="status">
                <strong>Não foi possível carregar as avaliações.</strong>
                <p>Tente novamente mais tarde.</p>
            </div>
        <?php elseif ($resumoAvaliacoes['total'] < 1): ?>
            <div class="brv-estado-vazio">
                <span aria-hidden="true" class="brv-estado-estrela">☆</span>
                <h3>Este livro ainda não recebeu avaliações.</h3>
                <p>Após receber sua compra, você poderá contar sua experiência e compartilhar até cinco fotos em Meus Pedidos.</p>
            </div>
        <?php else: ?>
            <div class="brv-resumo" aria-label="Resumo das avaliações">
                <div class="brv-resumo-nota">
                    <span class="brv-nota-grande"><?= number_format($resumoAvaliacoes['media'], 1, ',', '.') ?><small>/5</small></span>
                    <span class="brv-estrelas-resumo" aria-hidden="true">
                        <?php $arredondada = max(1, min(5, (int) round($resumoAvaliacoes['media']))); ?>
                        <?= str_repeat('★', $arredondada) ?><span class="brv-estrelas-apagadas"><?= str_repeat('☆', 5 - $arredondada) ?></span>
                    </span>
                    <span class="brv-total-avaliacoes"><?= (int) $resumoAvaliacoes['total'] ?> <?= $resumoAvaliacoes['total'] === 1 ? 'avaliação verificada' : 'avaliações verificadas' ?></span>
                </div>
                <div class="brv-distribuicao" aria-label="Distribuição das notas">
                    <?php for ($estrela = 5; $estrela >= 1; $estrela--): ?>
                        <?php
                        $quantidadeEstrela = $resumoAvaliacoes['distribuicao'][$estrela];
                        $percentualEstrela = $resumoAvaliacoes['total'] > 0
                            ? round(100 * $quantidadeEstrela / $resumoAvaliacoes['total'], 2) : 0;
                        ?>
                        <div class="brv-linha-nota" aria-label="<?= $estrela ?> estrelas: <?= (int) $quantidadeEstrela ?> avaliações">
                            <span class="brv-faixa-numero"><?= $estrela ?> ★</span>
                            <span class="brv-trilho"><span class="brv-preenchimento" style="width: <?= number_format($percentualEstrela, 2, '.', '') ?>%"></span></span>
                            <span class="brv-faixa-total"><?= (int) $quantidadeEstrela ?></span>
                        </div>
                    <?php endfor; ?>
                </div>
            </div>

            <div class="brv-lista" aria-label="Comentários dos leitores">
                <?php foreach ($avaliacoesLivro as $avaliacao): ?>
                    <?php $notaLeitor = max(1, min(5, (int) $avaliacao['nota'])); ?>
                    <article class="brv-card">
                        <div class="brv-card-topo">
                            <span class="brv-comprador">✓ Compra verificada</span>
                            <div class="brv-card-topo-direita">
                                <time datetime="<?= htmlspecialchars(substr((string) $avaliacao['criada_em'], 0, 10), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                                    <?= htmlspecialchars(bricoDataAvaliacao($avaliacao['criada_em']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                                </time>
                                <?php if ($podeExcluirReviews): ?>
                                    <form method="post" action="excluirReview.php" class="brv-form-excluir"
                                          onsubmit="return confirm('Excluir permanentemente esta avaliação e todas as fotos?');">
                                        <input type="hidden" name="csrf_excluir_review" value="<?= htmlspecialchars($csrfExcluirReview, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                                        <input type="hidden" name="id_avaliacao" value="<?= (int) $avaliacao['id'] ?>">
                                        <input type="hidden" name="id_livro" value="<?= (int) $livro['id'] ?>">
                                        <button type="submit" class="brv-btn-excluir" aria-label="Excluir avaliação #<?= (int) $avaliacao['id'] ?>">Excluir avaliação</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <p class="brv-nome"><span aria-hidden="true">✦</span> <?= htmlspecialchars(trim((string) ($avaliacao['nome_publico'] ?? '')) ?: 'Leitor(a) verificado(a)', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
                        <?php if (!empty($avaliacao['atualizada_em'])): ?>
                            <span class="brv-editado">Avaliação editada</span>
                        <?php endif; ?>
                        <div class="brv-card-estrelas" role="img" aria-label="Nota de <?= $notaLeitor ?> de 5 estrelas">
                            <span aria-hidden="true"><?= str_repeat('★', $notaLeitor) ?><span class="brv-estrelas-apagadas"><?= str_repeat('☆', 5 - $notaLeitor) ?></span></span>
                            <span class="brv-card-nota"><?= $notaLeitor ?>/5</span>
                        </div>
                        <p class="brv-descricao"><?= nl2br(htmlspecialchars((string) $avaliacao['descricao'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></p>
                        <?php if (!empty($avaliacao['fotos'])): ?>
                            <div class="brv-galeria" aria-label="Fotos desta avaliação">
                                <?php foreach ($avaliacao['fotos'] as $indice => $idFoto): ?>
                                    <a href="fotoReview.php?id=<?= (int) $idFoto ?>" target="_blank" rel="noopener noreferrer"
                                        aria-label="Abrir foto <?= $indice + 1 ?> desta avaliação em outra aba">
                                        <img src="fotoReview.php?id=<?= (int) $idFoto ?>"
                                            alt="Foto <?= $indice + 1 ?> enviada por um comprador do livro"
                                            loading="lazy" decoding="async">
                                        <span aria-hidden="true">↗</span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($totalPaginasAvaliacoes > 1): ?>
                <nav class="brv-paginacao" aria-label="Páginas de avaliações">
                    <?php if ($paginaAvaliacoes > 1): ?>
                        <a href="?id=<?= (int) $livro['id'] ?>&amp;pagina_avaliacoes=<?= $paginaAvaliacoes - 1 ?>#avaliacoes">← Anterior</a>
                    <?php else: ?>
                        <span aria-disabled="true">← Anterior</span>
                    <?php endif; ?>
                    <span>Página <?= (int) $paginaAvaliacoes ?> de <?= (int) $totalPaginasAvaliacoes ?></span>
                    <?php if ($paginaAvaliacoes < $totalPaginasAvaliacoes): ?>
                        <a href="?id=<?= (int) $livro['id'] ?>&amp;pagina_avaliacoes=<?= $paginaAvaliacoes + 1 ?>#avaliacoes">Próxima →</a>
                    <?php else: ?>
                        <span aria-disabled="true">Próxima →</span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>

</main>

<footer id="contato">

    <div class="footer-superior">

        <div class="footer-coluna">

            <span class="footer-titulo">

                navegue

            </span>

            <a href="../../index.php">

                livros

            </a>

            <a href="#">

                autores

            </a>

            <a href="#">

                sobre

            </a>

            <a href="#contato">

                contato

            </a>

        </div>

        <div class="footer-coluna">

            <span class="footer-titulo">

                atendimento

            </span>

            <a href="mailto:contato@editorabrico.com">

                [e-mail de contato]

            </a>

            <a href="#">

                [telefone]

            </a>

        </div>

        <div class="footer-coluna">

            <span class="footer-titulo">

                redes

            </span>

            <a href="#">

                instagram

            </a>

        </div>

        <a

            href="#"

            class="voltar-topo"

        >

            voltar ao topo ↑

        </a>

    </div>

    <div class="footer-logo">

        <div class="footer-logo-marca">

            <img

                src="../imgs/logoBranco.png"

                alt=""

                draggable="false"

            >

            <div>

            </div>

        </div>

    </div>

    <div class="footer-final">

        <span>

            © 2026 bricô. editora

        </span>

        <span>

            todos os direitos reservados

        </span>

    </div>

</footer>

    <script src="comprar.js"></script>

    <?php if (!$ehPreLancamento && !$esgotado && !$ocultoCompra): ?>

    <?php if (!$freteNaNuvemshop): ?><script src="comprar-frete.js" defer></script><?php endif; ?>

    <?php endif; ?>

</body>

</html>
