<?php

session_start();

header('Cache-Control: private, no-store');

require_once __DIR__ . '/../../Backend/conexao.php';

function e($valor): string

{

    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

}

function mascararEmail(string $email): string

{

    $partes = explode('@', trim($email), 2);

    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {

        return '***';

    }

    [$nome, $dominio] = $partes;

    $caracteres = preg_split('//u', $nome, -1, PREG_SPLIT_NO_EMPTY);

    if (!$caracteres) {

        return '***';

    }

    $visiveis = min(4, (int) floor(count($caracteres) / 2));

    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;

}

// Exige login e confirma a permissão de administrador no banco.

if (empty($_SESSION['id'])) {

    header('Location: ../login/login.php');

    exit;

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

// Um token por sessão evita exclusões disparadas por outros sites.

if (empty($_SESSION['csrf_excluir_livro'])) {

    $_SESSION['csrf_excluir_livro'] = bin2hex(random_bytes(32));

}

$csrf = $_SESSION['csrf_excluir_livro'];

// Processa a exclusão ANTES de gerar qualquer HTML.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $tokenRecebido = (string) ($_POST['csrf_token'] ?? '');

    $idLivro = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT, [

        'options' => ['min_range' => 1]

    ]);

    if (!hash_equals($csrf, $tokenRecebido)) {

        $_SESSION['flash_excluir_livro'] = [

            'tipo' => 'erro',

            'texto' => 'Sessão de segurança inválida. Atualize a página e tente novamente.'

        ];

    } elseif ($idLivro === false || $idLivro === null) {

        $_SESSION['flash_excluir_livro'] = [

            'tipo' => 'erro',

            'texto' => 'Identificador do livro inválido.'

        ];

    } else {

        try {

            // Não apaga publicações vinculadas a pedidos, mesmo antigos.

            // Isso preserva o histórico de compras e os comprovantes.

            $stmtCompras = $mysqli->prepare(

                'SELECT COUNT(*) FROM compras WHERE id_livro = ?'

            );

            $stmtCompras->bind_param('i', $idLivro);

            $stmtCompras->execute();

            $stmtCompras->bind_result($quantidadeCompras);

            $stmtCompras->fetch();

            $stmtCompras->close();

            if ((int) $quantidadeCompras > 0) {

                $_SESSION['flash_excluir_livro'] = [

                    'tipo' => 'erro',

                    'texto' => 'Este livro está associado a pedidos. Por segurança, ele não pode ser excluído sem comprometer o histórico de compras.'

                ];

            } else {

                $stmtExcluir = $mysqli->prepare(

                    'DELETE FROM livro WHERE id = ? LIMIT 1'

                );

                $stmtExcluir->bind_param('i', $idLivro);

                $executado = $stmtExcluir->execute();

                $excluidos = $stmtExcluir->affected_rows;

                $stmtExcluir->close();

                $_SESSION['flash_excluir_livro'] = [

                    'tipo' => $executado && $excluidos === 1 ? 'sucesso' : 'erro',

                    'texto' => $executado && $excluidos === 1

                        ? 'Livro excluído com sucesso do catálogo.'

                        : 'O livro não foi encontrado ou já havia sido excluído.'

                ];

            }

        } catch (Throwable $erro) {

            error_log('Erro ao excluir livro #' . $idLivro . ': ' . $erro->getMessage());

            $_SESSION['flash_excluir_livro'] = [

                'tipo' => 'erro',

                'texto' => 'Não foi possível excluir o livro. Verifique se ele está vinculado a outros registros do banco.'

            ];

        }

    }

    // Evita reenviar a exclusão ao atualizar o navegador.

    header('Location: excluirLivro.php', true, 303);

    exit;

}

$mensagem = $_SESSION['flash_excluir_livro'] ?? null;

unset($_SESSION['flash_excluir_livro']);

$livros = [];

$erroListagem = false;

$colunasDisponiveis = [];

$colunasBinarias = [];

$camposAdicionais = [];

/**

 * Mostra o conteúdo de acordo com o banco atual, inclusive colunas opcionais.

 * Os arquivos binários (capas/PDFs) NÃO entram no SELECT da listagem.

 */

try {

    $resultadoEstrutura = $mysqli->query('SHOW COLUMNS FROM livro');

    while ($coluna = $resultadoEstrutura->fetch_assoc()) {

        $nomeColuna = (string) $coluna['Field'];

        $tipoColuna = strtolower((string) $coluna['Type']);

        $colunasDisponiveis[$nomeColuna] = $tipoColuna;

        if (str_contains($tipoColuna, 'blob') || str_contains($tipoColuna, 'binary')) {

            $colunasBinarias[$nomeColuna] = true;

        }

    }

    $resultadoEstrutura->free();

    // Todos os campos textuais/numéricos são lidos, sem transferir grandes BLOBs.

    $selecionar = [];

    foreach ($colunasDisponiveis as $nomeColuna => $tipoColuna) {

        if (!isset($colunasBinarias[$nomeColuna])) {

            $selecionar[] = 'l.`' . str_replace('`', '``', $nomeColuna) . '`';

        } else {

            // Permite exibir presença e tamanho do arquivo, sem baixar o seu conteúdo.

            $selecionar[] = 'OCTET_LENGTH(l.`' . str_replace('`', '``', $nomeColuna)

                . '`) AS `bytes_' . str_replace('`', '``', $nomeColuna) . '`';

        }

    }

    // livro.autor pode ser um ID em texto, e algumas bases também têm id_autor.

    $idAutorLivro = "CASE WHEN TRIM(l.autor) REGEXP '^[0-9]+$' "

        . "THEN CAST(TRIM(l.autor) AS UNSIGNED) ELSE NULL END";

    if (isset($colunasDisponiveis['id_autor'])) {

        $idAutorLivro = 'COALESCE(NULLIF(l.id_autor, 0), ' . $idAutorLivro . ')';

    }

    $sql = 'SELECT ' . implode(', ', $selecionar)

        . ', a.nome AS autor_nome_cadastrado, a.slug AS autor_slug_cadastrado'

        . ' FROM livro AS l'

        . ' LEFT JOIN autores AS a ON ('

        . 'a.id = ' . $idAutorLivro

        . ' OR (' . $idAutorLivro . ' IS NULL AND a.nome = TRIM(l.autor))'

        . ') ORDER BY l.id DESC';

    $stmtLivros = $mysqli->prepare($sql);

    $stmtLivros->execute();

    $resultadoLivros = $stmtLivros->get_result();

    while ($livro = $resultadoLivros->fetch_assoc()) {

        $livros[] = $livro;

    }

    $stmtLivros->close();

    // Se houver novos campos criados no banco, também serão exibidos automaticamente.

    $camposConhecidos = [

        'id', 'titulo', 'autor', 'id_autor', 'preco', 'estoque',

        'data_lancamento', 'descricao', 'chamadaEditorial',

        'peso_kg', 'altura_cm', 'largura_cm', 'comprimento_cm',

        'profundidade_cm', 'capa', 'capa_tipo', 'pdf', 'pdf_tipo'

    ];

    foreach ($colunasDisponiveis as $campo => $_) {

        if (!in_array($campo, $camposConhecidos, true)) {

            $camposAdicionais[] = $campo;

        }

    }

} catch (Throwable $erro) {

    $erroListagem = true;

    error_log('Erro ao listar detalhes dos livros: ' . $erro->getMessage());

}

function valorLivro($valor, string $campo = ''): string

{

    if ($valor === null || trim((string) $valor) === '') {

        return 'Não informado';

    }

    if ($campo === 'preco') {

        return 'R$ ' . number_format((float) $valor, 2, ',', '.');

    }

    if ($campo === 'estoque') {

        return (string) (int) $valor . ' unidade(s)';

    }

    if ($campo === 'peso_kg') {

        return number_format((float) $valor, 3, ',', '.') . ' kg';

    }

    if (in_array($campo, ['altura_cm', 'largura_cm', 'comprimento_cm', 'profundidade_cm'], true)) {

        return number_format((float) $valor, 2, ',', '.') . ' cm';

    }

    if ($campo === 'data_lancamento') {

        try {

            return (new DateTimeImmutable((string) $valor))->format('d/m/Y');

        } catch (Throwable $erro) {

            return (string) $valor;

        }

    }

    return (string) $valor;

}

/** @return array{0:string, 1:string} */
function situacaoLancamentoLivro($valor): array
{
    $data = trim((string) ($valor ?? ''));
    if ($data === '' || $data === '0000-00-00') {
        return ['indefinido', 'Sem data de lançamento informada.'];
    }

    $dataValida = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
    if (!$dataValida || $dataValida->format('Y-m-d') !== $data) {
        return ['indefinido', 'Data de lançamento inválida.'];
    }

    $hoje = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    $dataLegivel = $dataValida->format('d/m/Y');

    if ($data > $hoje) {
        return ['futuro', 'Pré-lançamento — previsto para ' . $dataLegivel . '.'];
    }
    if ($data === $hoje) {
        return ['hoje', 'Lançamento hoje — ' . $dataLegivel . '.'];
    }
    return ['passado', 'Livro já lançado — ' . $dataLegivel . '.'];
}

function nomeAutorLivro(array $livro): string

{

    if (!empty($livro['autor_nome_cadastrado'])) {

        return (string) $livro['autor_nome_cadastrado'];

    }

    $valor = trim((string) ($livro['autor'] ?? ''));

    if ($valor === '') {

        return 'Autoria não informada';

    }

    return ctype_digit($valor) ? 'Autor não encontrado' : $valor;

}

function nomeCampoLivro(string $campo): string

{

    $rotulos = [

        'capa_tipo' => 'Formato da capa',

        'pdf_tipo' => 'Formato do PDF',

        'id_autor' => 'ID do autor',

    ];

    if (isset($rotulos[$campo])) {

        return $rotulos[$campo];

    }

    return ucfirst(str_replace('_', ' ', $campo));

}

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#faf6ec">

    <title>Gerenciar livros — Editora Brico</title>

    <link rel="stylesheet" href="excluirLivro.css?v=4">

    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">

    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">

    <style>

        /* Apenas avisos de processamento: mantém o CSS existente da página. */

        .mensagem-acao {

            margin: 0 0 28px;

            padding: 17px 20px;

            border-left: 4px solid #68002f;

            background: #f0e6df;

            color: #171820;

            font: 600 13px/1.6 "Archivo", sans-serif;

        }

        .mensagem-acao.sucesso { border-left-color: #24764b; background: #edf6ee; }

        .mensagem-acao.erro { border-left-color: #a83232; background: #fff0ec; }

        /* Situação editorial exibida sob a data de cada livro. */
        .livro-lancamento-status {
            display: block;
            margin-top: 8px;
            padding: 6px 10px;
            border-left: 3px solid #818181;
            background: #f0ede7;
            color: #363636;
            font: 600 12px/1.45 "Archivo", sans-serif;
        }
        .livro-lancamento-futuro { border-left-color: #c17b1d; background: #fff2d9; color: #66410a; }
        .livro-lancamento-hoje { border-left-color: #1e7770; background: #e7f3f0; color: #17564f; }
        .livro-lancamento-passado { border-left-color: #50644a; background: #edf1ea; color: #374b32; }
    </style>

    <link rel="stylesheet" href="header-index-admin.css?v=3">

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

        <span class="login-header">olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION['email'] ?? '')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>

        <a href="admin.php" class="login-header">painel</a>
        <?php require __DIR__ . '/../login/botaoSair.php'; ?>
    </div>

</header>

    <main class="container admin-conteudo">

        <div class="admin-retorno">

            <a href="admin.php" class="voltar-header">← voltar ao painel</a>

        </div>

        <header class="topo">

            <div>

                <span class="subtitulo">ADMINISTRAÇÃO / LIVROS</span>

                <h1>Gerenciar livros</h1>

                <p>Consulte todos os dados editoriais, comerciais e de envio de cada livro cadastrado.</p>

            </div>

            <a href="cadastrarLivro.php" class="botao">+ cadastrar livro</a>

        </header>

        <?php if (is_array($mensagem)): ?>

            <div class="mensagem-acao <?= ($mensagem['tipo'] ?? '') === 'sucesso' ? 'sucesso' : 'erro' ?>" role="status">

                <?= e($mensagem['texto'] ?? '') ?>

            </div>

        <?php endif; ?>

        <section class="lista" aria-label="Livros cadastrados">

            <?php if ($erroListagem): ?>

                <div class="vazio">

                    <h2>Erro ao consultar os livros</h2>

                    <p>Verifique a conexão com o banco de dados.</p>

                </div>

            <?php elseif (!$livros): ?>

                <div class="vazio">

                    <h2>Nenhum livro cadastrado</h2>

                    <p>Cadastre um livro para ele aparecer aqui.</p>

                    <a href="cadastrarLivro.php" class="botao">Cadastrar livro</a>

                </div>

            <?php else: ?>

                <?php foreach ($livros as $livro): ?>

                    <?php

                        $idLivroAtual = (int) $livro['id'];

                        $slugAutor = trim((string) ($livro['autor_slug_cadastrado'] ?? ''));

                        $capaExiste = isset($colunasBinarias['capa'])

                            && (int) ($livro['bytes_capa'] ?? 0) > 0;

                    ?>

                    <article class="livro livro-completo" aria-labelledby="livro-titulo-<?= $idLivroAtual ?>">

                        <div class="livro-capa-area">

                            <?php if ($capaExiste): ?>

                                <img

                                    class="livro-capa"

                                    src="../../Backend/capa.php?id=<?= $idLivroAtual ?>"

                                    alt="Capa de <?= e($livro['titulo']) ?>"

                                    loading="lazy"

                                    decoding="async"

                                >

                            <?php else: ?>

                                <div class="livro-sem-capa">sem capa disponível</div>

                            <?php endif; ?>

                            <span class="id">livro #<?= $idLivroAtual ?></span>

                        </div>

                        <div class="informacoes livro-informacoes">

                            <div class="livro-cabecalho">

                                <span class="subtitulo">CATÁLOGO / PUBLICAÇÃO</span>

                                <h2 id="livro-titulo-<?= $idLivroAtual ?>"><?= e($livro['titulo']) ?></h2>

                                <p class="autor">

                                    <span>autoria</span>

                                    <?php if ($slugAutor !== ''): ?>

                                        <a href="../autores/autor.php?slug=<?= rawurlencode($slugAutor) ?>">

                                            <?= e(nomeAutorLivro($livro)) ?> ↗

                                        </a>

                                    <?php else: ?>

                                        <strong><?= e(nomeAutorLivro($livro)) ?></strong>

                                    <?php endif; ?>

                                </p>

                            </div>

                            <div class="livro-dados-grade" aria-label="Informações comerciais e editoriais">

                                <?php

                                $dadosPrincipais = [

                                    'preco' => 'preço',

                                    'estoque' => 'estoque',

                                    'data_lancamento' => 'lançamento',

                                ];

                                foreach ($dadosPrincipais as $campo => $rotulo):

                                    if (!array_key_exists($campo, $colunasDisponiveis)) continue;

                                ?>

                                    <div class="livro-dado">

                                        <span><?= e($rotulo) ?></span>

                                        <strong><?= e(valorLivro($livro[$campo] ?? null, $campo)) ?></strong>
                                        <?php if ($campo === 'data_lancamento'): ?>
                                            <?php [$tipoLancamento, $textoLancamento] = situacaoLancamentoLivro($livro[$campo] ?? null); ?>
                                            <small class="livro-lancamento-status livro-lancamento-<?= e($tipoLancamento) ?>"><?= e($textoLancamento) ?></small>
                                        <?php endif; ?>

                                    </div>

                                <?php endforeach; ?>

                            </div>

                            <?php if (array_key_exists('chamadaEditorial', $colunasDisponiveis)): ?>

                                <section class="livro-bloco-texto">

                                    <h3>chamada editorial</h3>

                                    <p><?= nl2br(e(valorLivro($livro['chamadaEditorial'] ?? null))) ?></p>

                                </section>

                            <?php endif; ?>

                            <?php if (array_key_exists('descricao', $colunasDisponiveis)): ?>

                                <details class="livro-descricao-expansivel">

                                    <summary>

                                        <span class="livro-descricao-titulo">descrição / sinopse</span>

                                        <span class="livro-descricao-alternar">

                                            <span class="livro-descricao-abrir">expandir +</span>

                                            <span class="livro-descricao-fechar">recolher −</span>

                                        </span>

                                    </summary>

                                    <div class="livro-descricao-conteudo livro-bloco-texto">

                                        <p><?= nl2br(e(valorLivro($livro['descricao'] ?? null))) ?></p>

                                    </div>

                                </details>

                            <?php endif; ?>

                            <div class="livro-dados-grade livro-dados-tecnicos" aria-label="Dimensões, arquivos e dados técnicos">

                                <?php

                                $dadosTecnicos = [

                                    'peso_kg' => 'peso',

                                    'altura_cm' => 'altura',

                                    'largura_cm' => 'largura',

                                    'comprimento_cm' => 'comprimento',

                                    'profundidade_cm' => 'profundidade',

                                    'capa_tipo' => 'tipo da capa',

                                    'pdf_tipo' => 'tipo do PDF',

                                    'id_autor' => 'ID do autor',

                                ];

                                foreach ($dadosTecnicos as $campo => $rotulo):

                                    if (!array_key_exists($campo, $colunasDisponiveis)) continue;

                                ?>

                                    <div class="livro-dado">

                                        <span><?= e($rotulo) ?></span>

                                        <strong><?= e(valorLivro($livro[$campo] ?? null, $campo)) ?></strong>

                                    </div>

                                <?php endforeach; ?>

                                <?php if (isset($colunasBinarias['capa'])): ?>

                                    <div class="livro-dado">

                                        <span>arquivo da capa</span>

                                        <strong><?= $capaExiste ? 'Cadastrado (' . number_format((int) $livro['bytes_capa'] / 1024, 1, ',', '.') . ' KB)' : 'Não cadastrado' ?></strong>

                                    </div>

                                <?php endif; ?>

                                <?php if (isset($colunasBinarias['pdf'])): ?>

                                    <div class="livro-dado">

                                        <span>arquivo PDF</span>

                                        <strong><?= (int) ($livro['bytes_pdf'] ?? 0) > 0 ? 'Cadastrado' : 'Não cadastrado' ?></strong>

                                    </div>

                                <?php endif; ?>

                            </div>

                            <?php if ($camposAdicionais): ?>

                                <section class="livro-outros-dados" aria-label="Outros campos da tabela livro">

                                    <h3>outras informações</h3>

                                    <div class="livro-dados-grade">

                                        <?php foreach ($camposAdicionais as $campo): ?>

                                            <div class="livro-dado">

                                                <span><?= e(nomeCampoLivro($campo)) ?></span>

                                                <strong>

                                                    <?php if (isset($colunasBinarias[$campo])): ?>

                                                        <?= (int) ($livro['bytes_' . $campo] ?? 0) > 0 ? 'Arquivo cadastrado' : 'Não cadastrado' ?>

                                                    <?php else: ?>

                                                        <?= nl2br(e(valorLivro($livro[$campo] ?? null, $campo))) ?>

                                                    <?php endif; ?>

                                                </strong>

                                            </div>

                                        <?php endforeach; ?>

                                    </div>

                                </section>

                            <?php endif; ?>

                            <div class="livro-acoes">

                                <div class="livro-acoes-grupo">

                                    <a class="botao botaoEditar" href="editarLivro.php?id=<?= $idLivroAtual ?>">editar livro ↗</a>

                                    <a class="linkInicio" href="../comprar/comprar.php?id=<?= $idLivroAtual ?>">ver página do livro ↗</a>

                                </div>

                                <form action="excluirLivro.php" method="POST" onsubmit="return confirmarExclusao();">

                                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">

                                    <input type="hidden" name="id" value="<?= $idLivroAtual ?>">

                                    <button type="submit" class="botaoExcluir">excluir livro</button>

                                </form>

                            </div>

                        </div>

                    </article>

                <?php endforeach; ?>

            <?php endif; ?>

        </section>

        <div class="acoes-lista">

            <a href="cadastrarLivro.php" class="botao">+ Cadastrar novo livro</a>

            <a href="../../index.php" class="linkInicio">Página inicial</a>

        </div>

    </main>

    <script>

        function confirmarExclusao() {

            return confirm('Tem certeza que deseja excluir este livro?\n\nEssa ação não poderá ser desfeita.');

        }

    </script>

</body>

</html>
