<?php

session_start();
require_once __DIR__ . '/Backend/modoLancamento.php';

// Mascara somente a exibição; o e-mail original permanece na sessão.

function mascararEmail(string $email): string

{

    $partes = explode('@', trim($email), 2);

    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {

        return '***';

    }

    [$nome, $dominio] = $partes;

    $caracteres = preg_split('//u', $nome, -1, PREG_SPLIT_NO_EMPTY);

    if (!$caracteres) return '***';

    // Mostra até quatro letras, preservando ao menos metade do nome oculta.

    $visiveis = min(4, (int) floor(count($caracteres) / 2));

    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;

}

include(__DIR__ . "/Backend/conexao.php");

require_once __DIR__ . "/Backend/descontos.php";

// Suporta tanto livros com id_autor quanto cadastros antigos cujo campo autor guarda o ID.

$consultaColuna = $mysqli->query("SHOW COLUMNS FROM livro LIKE 'id_autor'");

$temIdAutor = $consultaColuna && $consultaColuna->num_rows > 0;

if ($consultaColuna) {

    $consultaColuna->free();

}

$identificadorAutor = $temIdAutor

    ? "CASE

           WHEN l.id_autor IS NOT NULL AND l.id_autor > 0 THEN l.id_autor

           WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN CAST(l.autor AS UNSIGNED)

           ELSE NULL

       END"

    : "CASE

           WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN CAST(l.autor AS UNSIGNED)

           ELSE NULL

       END";

// Retorna o nome cadastrado em autores. Se livro.autor já contém um nome,

// continua exibindo-o; se contém um ID inexistente, não exibe o número.

$nomeAutorSql = "CASE

    WHEN a.nome IS NOT NULL AND TRIM(a.nome) <> '' THEN a.nome

    WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN 'Autor não encontrado'

    ELSE COALESCE(NULLIF(TRIM(l.autor), ''), 'Autoria não informada')

END AS autor";

$stmt = $mysqli->prepare("

    SELECT l.id, l.titulo, $nomeAutorSql,

           COALESCE(

               a.slug,

               (SELECT a2.slug FROM autores AS a2 WHERE a2.nome = TRIM(l.autor) ORDER BY a2.id ASC LIMIT 1)

           ) AS autor_slug, l.preco, l.desconto_percentual, l.motivo_desconto, l.descricao, l.chamadaEditorial,

            l.estoque, l.data_lancamento,

            CASE WHEN l.data_lancamento > CURDATE() THEN 1 ELSE 0 END AS pre_lancamento

    FROM livro AS l

    LEFT JOIN autores AS a ON a.id = $identificadorAutor

    WHERE COALESCE(l.oculto_compra, 0) = 0

    ORDER BY pre_lancamento ASC, l.id DESC

");

$stmt->execute();

$resultadoLivros = $stmt->get_result();

$stmtDestaques = $mysqli->prepare("

    SELECT l.id, l.titulo, $nomeAutorSql,

           COALESCE(

               a.slug,

               (SELECT a2.slug FROM autores AS a2 WHERE a2.nome = TRIM(l.autor) ORDER BY a2.id ASC LIMIT 1)

           ) AS autor_slug, l.preco, l.desconto_percentual, l.motivo_desconto, l.descricao,

            l.estoque, l.data_lancamento,

            CASE WHEN l.data_lancamento > CURDATE() THEN 1 ELSE 0 END AS pre_lancamento

    FROM livro AS l

    LEFT JOIN autores AS a ON a.id = $identificadorAutor

    WHERE COALESCE(l.oculto_compra, 0) = 0

    ORDER BY pre_lancamento ASC, l.id DESC

    LIMIT 2

");

$stmtDestaques->execute();

$destaques = $stmtDestaques->get_result();

?>

<!DOCTYPE html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta

        name="viewport"

        content="width=device-width, initial-scale=1.0"

    >

    <title>Bricô Editora</title>

    <link

        rel="icon"

        type="image/png"

        href="/Frontend/imgs/faviconPreto.png"

        media="(prefers-color-scheme: light)"

    >

    <link

        rel="icon"

        type="image/png"

        href="/Frontend/imgs/faviconBranco.png"

        media="(prefers-color-scheme: dark)"

    >

    <link rel="stylesheet" href="index.css?v=pre-lancamento-layout-2">

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link

        rel="preconnect"

        href="https://fonts.gstatic.com"

        crossorigin

    >

    <link

        href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap"

        rel="stylesheet"

    >

    <style>

        .autor .link-autor {

            color: inherit;

            text-decoration: none;

        }

        .autor .link-autor:hover,

        .autor .link-autor:focus-visible {

            text-decoration: underline;

            text-underline-offset: 4px;

        }

        /* Pré-lançamento: informa a data, sem exibir uma ação de compra. */

        .livro-pre-lancamento .capa-livro {

            position: relative;

        }

        .selo-pre-lancamento {

            position: absolute;

            z-index: 3;

            top: 16px;

            left: 16px;

            display: inline-block;

            max-width: calc(100% - 32px);

            padding: 10px 14px;

            background: #68002f;

            color: #faf6ec;

            font: 700 12px/1.3 "Space Mono", monospace;

            text-transform: uppercase;

            letter-spacing: .04em;

        }

        .aviso-lancamento {

            margin: 0;

            width: 100%;

            max-width: 360px;

            padding: 10px 14px;

            border-left: 3px solid #68002f;

            background: #f3eee5;

            color: #171820;

            font: 500 14px/1.5 "Archivo", sans-serif;

        }

        .aviso-lancamento strong {

            display: block;

            color: #68002f;

            font-weight: 800;

        }

        .acoes-livro .link-livro-indisponivel {

            opacity: .62;

            cursor: not-allowed;

            pointer-events: none;

        }

    </style>

</head>

<body>

<header class="header">

    <div class="logo-header">

        <a href="index.php">

            <img

                src="/Frontend/imgs/isotipoPreto.png"

                alt="Editora Brico"

                draggable="false"

            >

        </a>

    </div>

    <nav class="menu-principal">

        <a href="#livros">livros</a>

        <a href="./Frontend/sobrenos/sobreNos.php">

            sobre

        </a>

        <a href="#contato">

            contato

        </a>

        <a href="Frontend/pedidos/meusPedidos.php">

            Meus pedidos

        </a>

        <a href="./Frontend/autores/autores.php">

            autores

        </a>

    </nav>

    <div class="header-direita">

        <?php if (!isset($_SESSION["id"])): ?>

            <a

                href="Frontend/login/login.php"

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

                    href="Frontend/admin/admin.php"

                    class="login-header"

                >

                    painel

                </a>

            <?php endif; ?>

        <?php endif; ?>

    </div>

</header>

<main>

    <section class="hero">

        <div class="hero-imagem">

            <img

                src="./Frontend/imgs/indexImg.jpeg"

                alt="Editora Brico"

                draggable="false"

            >

        </div>

        <div class="hero-marca">

            <div class="marca-grande">

                <img

                    src="/Frontend/imgs/logoBranco.png"

                    alt=""

                    draggable="false"

                >

            </div>

        </div>

        <div class="hero-textura">

            <span>

                "Existem amores que permanecem conosco mesmo quando deixam de caminhar ao nosso lado"

            </span>

            <span>

                - Luciano Rosa

            </span>

        </div>

    </section>

    <!-- Faixa editorial em movimento contínuo: duas cópias iguais, sem saltos. -->

    <section class="faixa" aria-label="Editora Bricô">

        <div class="faixa-trilho">

            <?php for ($copia = 0; $copia < 2; $copia++): ?>

                <div class="faixa-conteudo" <?= $copia === 1 ? 'aria-hidden="true"' : '' ?>>

                    <?php for ($indice = 0; $indice < 14; $indice++): ?>

                        <span>bricô editora</span>

                        <b aria-hidden="true">✹</b>

                    <?php endfor; ?>

                </div>

            <?php endfor; ?>

        </div>

    </section>

    <section

        class="secao-livros"

        id="livros"

    >

        <div class="titulo-secao">

            <div>

                <h1>Livros</h1>

                <span class="contador-livros">

                    <?php echo $resultadoLivros->num_rows; ?> títulos

                </span>

            </div>

        </div>

        <div class="linha-separadora"></div>

        <?php

        $contador = 0;

        while ($livro = $resultadoLivros->fetch_assoc()):

            $contador++;

            $ehPreLancamento = (int) ($livro['pre_lancamento'] ?? 0) === 1;

            // NULL é estoque não informado; 0 ou menos significa indisponível.
            $esgotado = $livro['estoque'] !== null && (int) $livro['estoque'] <= 0;

            $dataLancamentoFormatada = '';

            if ($ehPreLancamento) {

                $dataInformada = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $livro['data_lancamento']);

                if ($dataInformada !== false) {

                    $dataLancamentoFormatada = $dataInformada->format('d/m/Y');

                }

            }

        ?>

            <article

                class="livro-item <?php echo $contador % 2 === 0 ? 'livro-invertido' : ''; ?><?= $ehPreLancamento ? ' livro-pre-lancamento' : '' ?>"

            >

                <div class="capa-livro">                    <?php if ($ehPreLancamento): ?>

                        <span class="selo-pre-lancamento">pré-lançamento</span>

                    <?php elseif (bricoTemDesconto($livro['preco'], $livro['desconto_percentual'])): ?>

                        <?php $motivoDesconto = trim((string) ($livro['motivo_desconto'] ?? '')); ?>

                        <span class="selo-desconto" aria-label="<?= htmlspecialchars(($motivoDesconto !== '' ? $motivoDesconto . ': ' : '') . bricoTextoDesconto($livro['desconto_percentual']) . ' por cento de desconto', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">

                            <?php if ($motivoDesconto !== ''): ?>

                                <span class="selo-desconto-motivo" title="<?= htmlspecialchars($motivoDesconto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"><?= htmlspecialchars($motivoDesconto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>

                            <?php endif; ?>

                            <strong class="selo-desconto-percentual">−<?= htmlspecialchars(bricoTextoDesconto($livro['desconto_percentual']), ENT_QUOTES, 'UTF-8') ?>%</strong>

                        </span>

                    <?php endif; ?>

                    <img

                        src="./Backend/capa.php?id=<?= $livro["id"] ?>"

                        alt="Capa de <?= htmlspecialchars($livro["titulo"]) ?>"

                        draggable="false"

                    >

                </div>

                <div class="dados-livro">

                    <div class="autor">

                        <span>autoria</span>

                        <strong>

                            <?php if (!empty($livro["autor_slug"])): ?>

                                <a

                                    class="link-autor"

                                    href="Frontend/autores/autor.php?slug=<?= rawurlencode((string) $livro["autor_slug"]) ?>"

                                    aria-label="Conhecer o autor <?= htmlspecialchars((string) $livro["autor"], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"

                                ><?= htmlspecialchars((string) $livro["autor"], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a>

                            <?php else: ?>

                                <?= htmlspecialchars((string) $livro["autor"], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>

                            <?php endif; ?>

                        </strong>

                    </div>

                    <?php if (trim((string) ($livro["chamadaEditorial"] ?? '')) !== ''): ?>

                        <p class="chamada-editorial">

                            <?= nl2br(htmlspecialchars((string) $livro["chamadaEditorial"], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?>

                        </p>

                    <?php endif; ?>

                    <h2>

                        <?= htmlspecialchars($livro["titulo"]) ?>

                    </h2>

                    <p class="texto-livro">

                        Uma publicação da editora bricô.

                    </p>

                    <div class="acoes-livro">

                        <?php if (!$ehPreLancamento && bricoTemDesconto($livro['preco'], $livro['desconto_percentual'])): ?>

                            <div class="preco-oferta-index">

                                <span class="preco-antigo-index">R$ <?= number_format((float) $livro['preco'], 2, ',', '.') ?></span>

                                <strong>R$ <?= number_format(bricoPrecoComDesconto($livro['preco'], $livro['desconto_percentual']), 2, ',', '.') ?></strong>

                            </div>

                        <?php endif; ?>

                        <a

                            href="/Frontend/comprar/comprar.php?id=<?= (int) $livro["id"] ?>"

                            class="link-livro"

                        >

                            conheça o livro

                            <span>→</span>

                        </a>

                        <?php if ($esgotado): ?>

                            <span class="link-livro link-livro-indisponivel" aria-disabled="true" aria-label="Livro esgotado: compra indisponível">

                                esgotado

                                <span>→</span>

                            </span>

                        <?php elseif (!$ehPreLancamento && bricoVendasHabilitadas()): ?>

                            <a

                                href="/Frontend/endereco/endereco.php?id=<?= (int) $livro["id"] ?>"

                                class="link-livro"

                            >

                                comprar agora

                                <span>→</span>

                            </a>

                        <?php else: ?>

                            <span class="link-livro link-livro-indisponivel" aria-label="Compra indisponível até o lançamento">

                                compra em breve

                                <span>→</span>

                            </span>

                        <?php endif; ?>

                        <?php if ($ehPreLancamento): ?>

                            <p class="aviso-lancamento">

                                <strong>Em pré-lançamento</strong>

                                <?php if ($dataLancamentoFormatada !== ''): ?>

                                    Disponível a partir de <?= htmlspecialchars($dataLancamentoFormatada, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.

                                <?php else: ?>

                                    Este livro ainda não está disponível para compra.

                                <?php endif; ?>

                            </p>

                        <?php endif; ?>

                    </div>

                </div>

            </article>

            <div class="linha-separadora"></div>

        <?php endwhile; ?>

    </section>

</main>

<footer id="contato">

    <div class="footer-superior">

        <div class="footer-coluna footer-navegacao">

            <span class="footer-titulo">

                navegue

            </span>

            <a href="#livros">livros</a>

            <a href="./Frontend/sobrenos/sobreNos.php">

                sobre

            </a>

            <a href="#">autores</a>

            <a href="Frontend/pedidos/meusPedidos.php">

                meus pedidos

            </a>

        </div>

        <div class="footer-coluna footer-atendimento">

            <span class="footer-titulo">

                atendimento

            </span>

            <a href="mailto:contato@bricoeditora.com.br">

                contato@bricoeditora.com.br

            </a>

            <a href="#">

                [telefone]

            </a>

        </div>

        <div class="footer-coluna footer-redes">

            <span class="footer-titulo">

                redes

            </span>

            <a href="#">

                instagram

            </a>

        </div>

        <a href="#" class="voltar-topo">

            voltar ao topo ↑

        </a>

        <div class="footer-logo">

            <div class="footer-logo-marca">

                <img

                    src="/Frontend/imgs/logoBranco.png"

                    alt="Bricô Editora"

                    draggable="false"

                >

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

<script>

const usuarioEhAdm = <?php

echo (

    isset($_SESSION["id"]) &&

    isset($_SESSION["adm"]) &&

    $_SESSION["adm"] == 1

) ? "true" : "false";

?>;

</script>

<script src="main.js?v=carrossel2" defer></script>
teste
</body>

</html>
