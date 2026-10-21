<?php

declare(strict_types=1);

/** Galeria da Editora Bricô — autores cadastrados no banco. */

if (session_status() !== PHP_SESSION_ACTIVE) {

    session_start();

}

require_once __DIR__ . '/../../Backend/conexao.php';

function escaparAutores($valor): string

{

    return htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

}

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

function chaveNomeAutor(string $nome): string

{

    $nome = trim($nome);

    return function_exists('mb_strtolower') ? mb_strtolower($nome, 'UTF-8') : strtolower($nome);

}

function iniciaisAutor(string $nome): string

{

    $palavras = preg_split('/\s+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];

    $texto = '';

    foreach (array_slice($palavras, 0, 2) as $palavra) {

        $texto .= function_exists('mb_substr') ? mb_substr($palavra, 0, 1, 'UTF-8') : substr($palavra, 0, 1);

    }

    return $texto !== '' ? strtoupper($texto) : 'B.';

}

/** URL do perfil: usa slug ou ID. */

function linkPerfilAutor(array $autor): string

{

    $slug = trim((string) ($autor['slug'] ?? ''));

    if ($slug !== '' && strlen($slug) <= 255 && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {

        return 'autor.php?slug=' . rawurlencode($slug);

    }

    return 'autor.php?id=' . (int) $autor['id'];

}

function chamadaCompleta(string $texto): string

{

    $texto = strip_tags($texto);

    $texto = str_replace(["\r\n", "\r"], "\n", $texto);

    $texto = preg_replace('/[^\S\n]+/u', ' ', $texto) ?? $texto;

    return trim(preg_replace('/\n{3,}/u', "\n\n", $texto) ?? $texto);

}

$autores = [];

$autoresPorId = [];

$autoresPorNome = [];

$chamadasEditoriais = [];

$erroAutores = false;

$erroLivros = false;

$detalheErroAutores = '';

$avisosEstruturaAutores = [];

$bancoAtual = 'não identificado';

$ehAdministrador = (int) ($_SESSION['adm'] ?? 0) === 1;

// Somente informação diagnóstica, não altera nada no banco.

if ($ehAdministrador) {

    try {

        $resultadoBanco = $mysqli->query('SELECT DATABASE() AS banco_atual');

        $bancoAtual = (string) ($resultadoBanco->fetch_assoc()['banco_atual'] ?? 'não selecionado');

        $resultadoBanco->free();

    } catch (Throwable $erro) {

        error_log('Falha ao identificar banco de autores: ' . $erro->getMessage());

    }

}

// Primeiro examina o esquema real da tabela. Isso também identifica tabelas

// parcialmente migradas, sem interromper a listagem quando falta campo opcional.

try {

    $camposEncontrados = [];

    $resultadoCampos = $mysqli->query('SHOW COLUMNS FROM `autores`');

    while ($campo = $resultadoCampos->fetch_assoc()) {

        $camposEncontrados[strtolower((string) $campo['Field'])] = (string) $campo['Type'];

    }

    $resultadoCampos->free();

    if (!isset($camposEncontrados['id'], $camposEncontrados['nome'])) {

        throw new RuntimeException('A tabela autores precisa ter, no mínimo, as colunas id e nome.');

    }

    foreach (['slug', 'biografia', 'foto', 'foto_tipo'] as $campoEsperado) {

        if (!isset($camposEncontrados[$campoEsperado])) {

            $avisosEstruturaAutores[] = 'Coluna ausente: ' . $campoEsperado;

        }

    }

    $fotoBlob = isset($camposEncontrados['foto'])

        && (bool) preg_match('/(?:tinyblob|mediumblob|longblob|blob|varbinary|binary)/i', $camposEncontrados['foto']);

    if (isset($camposEncontrados['foto']) && !$fotoBlob) {

        $avisosEstruturaAutores[] = 'A coluna foto não é binária (' . $camposEncontrados['foto'] . '). Esperado: LONGBLOB.';

    }

    // Não busca bytes dos BLOBs na galeria, apenas informa se existe imagem.

    $camposConsulta = [

        'id',

        'nome',

        isset($camposEncontrados['slug']) ? 'slug' : "'' AS slug",

        isset($camposEncontrados['biografia']) ? 'biografia' : "'' AS biografia",

        ($fotoBlob && isset($camposEncontrados['foto_tipo']))

            ? 'CASE WHEN foto IS NOT NULL AND OCTET_LENGTH(foto) > 0 THEN 1 ELSE 0 END AS tem_foto'

            : '0 AS tem_foto',

    ];

    $sqlAutores = 'SELECT ' . implode(', ', $camposConsulta) . ' FROM `autores` ORDER BY id ASC';

    $consultaAutores = $mysqli->prepare($sqlAutores);

    if (!$consultaAutores) {

        throw new RuntimeException('Falha ao preparar a consulta de autores.');

    }

    $consultaAutores->execute();

    $resultadoAutores = $consultaAutores->get_result();

    while ($registro = $resultadoAutores->fetch_assoc()) {

        $id = (int) $registro['id'];

        $nome = trim((string) $registro['nome']);

        if ($id < 1 || $nome === '') continue;

        $autor = [

            'id' => $id,

            'nome' => $nome,

            'slug' => (string) ($registro['slug'] ?? ''),

            'biografia' => (string) ($registro['biografia'] ?? ''),

            'tem_foto' => (bool) $registro['tem_foto'],

            'iniciais' => iniciaisAutor($nome),

            'livros' => [],

        ];

        $autores[] = $autor;

        $autoresPorId[$id] = count($autores) - 1;

        $autoresPorNome[chaveNomeAutor($nome)] = count($autores) - 1;

    }

    $consultaAutores->close();

} catch (Throwable $erro) {

    // Nunca mostra a mensagem SQL para visitantes; somente administradores logados.

    $detalheErroAutores = $erro->getMessage();

    error_log('Erro na listagem de autores [banco ' . $bancoAtual . ']: ' . $detalheErroAutores);

    $erroAutores = true;

}

try {

    // Durante a migração, livros antigos podem ainda não ter id_autor.

    $coluna = $mysqli->query("SHOW COLUMNS FROM livro LIKE 'id_autor'");

    $possuiIdAutor = $coluna && $coluna->num_rows > 0;

    $campos = 'id, titulo, autor, chamadaEditorial';

    if ($possuiIdAutor) $campos .= ', id_autor';

    $consultaLivros = $mysqli->prepare('SELECT ' . $campos . ' FROM livro ORDER BY id DESC');

    if (!$consultaLivros) throw new RuntimeException('Falha ao preparar a consulta de livros.');

    $consultaLivros->execute();

    $resultadoLivros = $consultaLivros->get_result();

    while ($livro = $resultadoLivros->fetch_assoc()) {

        $idLivro = (int) $livro['id'];

        $nomeLegado = trim((string) ($livro['autor'] ?? ''));

        $idAutor = $possuiIdAutor ? (int) ($livro['id_autor'] ?? 0) : 0;

        // Também reconhece registros antigos em que livro.autor guarda o ID numérico.

        if ($idAutor === 0 && $nomeLegado !== '' && ctype_digit($nomeLegado)) {

            $idAutor = (int) $nomeLegado;

        }

        $indiceAutor = $idAutor > 0 ? ($autoresPorId[$idAutor] ?? null) : null;

        // Só para livros antigos não relacionados: correspondência EXATA do nome.

        if ($indiceAutor === null && $nomeLegado !== '' && !ctype_digit($nomeLegado)) {

            $indiceAutor = $autoresPorNome[chaveNomeAutor($nomeLegado)] ?? null;

        }

        $nomeExibicao = $indiceAutor !== null

            ? $autores[$indiceAutor]['nome']

            : ($nomeLegado !== '' && !ctype_digit($nomeLegado) ? $nomeLegado : 'Editora Bricô');

        if ($indiceAutor !== null) {

            $autores[$indiceAutor]['livros'][] = [

                'id' => $idLivro,

                'titulo' => (string) $livro['titulo'],

            ];

        }

        $chamada = chamadaCompleta((string) ($livro['chamadaEditorial'] ?? ''));

        if ($chamada !== '') {

            $chamadasEditoriais[] = [

                'id' => $idLivro,

                'titulo' => (string) $livro['titulo'],

                'autor' => $nomeExibicao,

                'texto' => $chamada,

            ];

        }

    }

    $consultaLivros->close();

} catch (Throwable $erro) {

    error_log('Erro ao carregar chamadas editoriais: ' . $erro->getMessage());

    $erroLivros = true;

}

$autoresDestaque = array_slice($autores, 0, 2);

$autoresRestantes = array_slice($autores, 2);

$indiceChamadaInicial = 0;

// Preserva a possibilidade de abrir o carrossel em uma chamada específica.

$selecao = $_GET['autor'] ?? null;

if (is_string($selecao) && $selecao !== '') {

    $nomeSelecionado = $selecao;

    foreach ($autores as $autor) {

        if ($autor['slug'] === $selecao || $autor['nome'] === $selecao) {

            $nomeSelecionado = $autor['nome'];

            break;

        }

    }

    foreach ($chamadasEditoriais as $indice => $chamada) {

        if ($chamada['autor'] === $nomeSelecionado) {

            $indiceChamadaInicial = $indice;

            break;

        }

    }

}

$totalChamadas = count($chamadasEditoriais);

?>

<!DOCTYPE html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#faf6ec">

    <meta name="description" content="Conheça os autores e as histórias publicadas pela Editora Bricô.">

    <title>Autores | Bricô Editora</title>

    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">

    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">

    <!-- O mesmo header e footer usados em index.php. -->

    <link rel="stylesheet" href="../../index.css?v=8">

    <link rel="stylesheet" href="autores.css?v=9">

    <script src="autores.js?v=9" defer></script>

    <!-- Aspa de abertura na lateral, sem invadir a primeira linha da citação. -->
    <style>
        .autores-trecho blockquote.autores-citacao {
            display: flex;
            align-items: flex-start;
            gap: .28em;
            white-space: normal;
        }

        .autores-citacao-abertura {
            flex: 0 0 auto;
            line-height: inherit;
            white-space: nowrap;
        }

        .autores-citacao-texto {
            display: block;
            flex: 1 1 auto;
            min-width: 0;
            white-space: pre-line;
            overflow-wrap: anywhere;
            line-height: inherit;
        }
    </style>
</head>

<body id="topo">

    <header class="header">

        <div class="logo-header">

            <a href="../../index.php" aria-label="Página inicial da Editora Bricô">

                <img src="../imgs/isotipoPreto.png" alt="Editora Bricô" draggable="false">

            </a>

        </div>

        <nav class="menu-principal" aria-label="Navegação principal">

            <a href="../../index.php#livros">livros</a>

            <a href="../sobrenos/sobreNos.php">sobre</a>

            <a href="#contato">contato</a>

            <a href="../pedidos/meusPedidos.php">Meus pedidos</a>

            <a href="autores.php" aria-current="page">autores</a>

        </nav>

        <div class="header-direita">

            <?php if (empty($_SESSION['id'])): ?>

                <a href="../login/login.php" class="login-header">entrar</a>

            <?php else: ?>

                <span class="login-header">olá, <?= escaparAutores(mascararEmail((string) ($_SESSION['email'] ?? ''))) ?></span>

                <?php if ((int) ($_SESSION['adm'] ?? 0) === 1): ?>

                    <a href="../admin/admin.php" class="login-header">painel</a>

                <?php endif; ?>

            <?php endif; ?>

        </div>

    </header>

    <main class="pagina-autores">

        <section class="autores-hero" aria-labelledby="titulo-autores">

            <div class="autores-chamada">

                <div class="autores-chamada-base">

                    <span class="autores-chamada-legenda">editora bricô / nosso catálogo</span>

                    <h1 id="titulo-autores">autores<span class="ponto">.</span></h1>

                </div>

            </div>

            <div class="autores-galeria" aria-label="Autores em destaque">

                <?php foreach ($autoresDestaque as $autor): ?>

                    <a class="autor-retrato"

                       href="<?= escaparAutores(linkPerfilAutor($autor)) ?>"

                       aria-label="Conhecer <?= escaparAutores($autor['nome']) ?>">

                        <?php if ($autor['tem_foto']): ?>

                            <img src="../../Backend/fotoAutor.php?id=<?= (int) $autor['id'] ?>"

                                 alt="Foto de <?= escaparAutores($autor['nome']) ?>"

                                 loading="eager" decoding="async">

                        <?php else: ?>

                            <div class="autor-retrato-sem-foto" aria-hidden="true"><span><?= escaparAutores($autor['iniciais']) ?></span></div>

                        <?php endif; ?>

                        <span class="autor-nome">

                            <strong><?= escaparAutores($autor['nome']) ?></strong>

                            <span aria-hidden="true">→</span>

                        </span>

                    </a>

                <?php endforeach; ?>

                <?php for ($vazio = count($autoresDestaque); $vazio < 2; $vazio++): ?>

                    <div class="autor-retrato autor-retrato-vazio" aria-label="Próximos autores da editora">

                        <span class="autor-retrato-vazio-texto"><?= $erroAutores ? 'autores indisponíveis' : 'novas vozes em breve' ?></span>

                    </div>

                <?php endfor; ?>

            </div>

        </section>

        <?php if ($ehAdministrador && ($erroAutores || !$autores || $avisosEstruturaAutores)): ?>

            <aside class="autores-diagnostico" aria-label="Diagnóstico da listagem de autores">

                <strong>diagnóstico do cadastro de autores</strong>

                <p><b>Banco selecionado:</b> <?= escaparAutores($bancoAtual) ?></p>

                <?php if ($erroAutores): ?>

                    <p>A consulta à tabela <code>autores</code> falhou:</p>

                    <code class="autores-erro-sql"><?= escaparAutores($detalheErroAutores) ?></code>

                    <p>Confira a existência da tabela e as colunas no phpMyAdmin. O erro completo também está no log do PHP.</p>

                <?php elseif (!$autores): ?>

                    <p>A consulta funcionou, mas não há autores cadastrados neste banco.</p>

                <?php endif; ?>

                <?php foreach ($avisosEstruturaAutores as $aviso): ?>

                    <p><b>Estrutura incompleta:</b> <?= escaparAutores($aviso) ?></p>

                <?php endforeach; ?>

                <p class="autores-diagnostico-nota">Este diagnóstico é visível somente para administradores autenticados.</p>

            </aside>

        <?php endif; ?>

        <section class="autores-editorial" id="destaque" aria-label="Destaques editoriais dos livros">

            <div class="autores-trecho">

                <span class="autores-trecho-rotulo">destaque / chamada editorial</span>

                <?php if ($totalChamadas > 0): ?>

                    <div class="autores-carrossel"

                         id="carrosselEditorial"

                         role="region"

                         aria-roledescription="carrossel"

                         aria-label="Chamadas editoriais de nossos livros"

                         data-indice-inicial="<?= (int) $indiceChamadaInicial ?>">

                        <div class="autores-carrossel-slides">

                            <?php foreach ($chamadasEditoriais as $indice => $chamada): ?>

                                <article class="autores-slide"

                                         role="group"

                                         aria-roledescription="slide"

                                         aria-label="<?= (int) ($indice + 1) ?> de <?= (int) $totalChamadas ?>"

                                         <?= $indice === $indiceChamadaInicial ? '' : 'hidden' ?>>

                                    <blockquote class="autores-citacao">
                                    <span class="autores-citacao-abertura" aria-hidden="true">“</span>
                                    <span class="autores-citacao-texto"><?= escaparAutores($chamada['texto']) ?>”</span>
                                </blockquote>

                                    <p class="autores-credito">

                                        <strong><?= escaparAutores($chamada['autor']) ?></strong>,

                                        <span><?= escaparAutores($chamada['titulo']) ?></span>

                                    </p>

                                    <a class="autores-conhecer" href="../comprar/comprar.php?id=<?= (int) $chamada['id'] ?>">

                                        conheça o livro <span aria-hidden="true">→</span>

                                    </a>

                                </article>

                            <?php endforeach; ?>

                        </div>

                        <?php if ($totalChamadas > 1): ?>

                            <nav class="autores-carrossel-controles" aria-label="Navegação das chamadas editoriais" hidden>

                                <div class="autores-carrossel-navegacao">

                                    <button type="button" class="autores-carrossel-seta" data-direcao="-1" aria-label="Chamada anterior">←</button>

                                    <span class="autores-carrossel-contador" role="status" aria-live="polite" aria-atomic="true">

                                        <?= sprintf('%02d / %02d', $indiceChamadaInicial + 1, $totalChamadas) ?>

                                    </span>

                                    <button type="button" class="autores-carrossel-seta" data-direcao="1" aria-label="Próxima chamada">→</button>

                                </div>

                                <div class="autores-carrossel-indicadores" aria-label="Escolher chamada">

                                    <?php foreach ($chamadasEditoriais as $indice => $chamada): ?>

                                        <button type="button"

                                                class="autores-carrossel-ponto"

                                                data-indice="<?= (int) $indice ?>"

                                                aria-label="Mostrar chamada de <?= escaparAutores($chamada['titulo']) ?>"

                                                aria-pressed="<?= $indice === $indiceChamadaInicial ? 'true' : 'false' ?>"></button>

                                    <?php endforeach; ?>

                                </div>

                                <button type="button" class="autores-carrossel-pausa" aria-pressed="false" aria-label="Pausar rotação automática">pausar</button>

                            </nav>

                        <?php endif; ?>

                    </div>

                <?php else: ?>

                    <h2 id="titulo-destaque" class="autores-sem-conteudo">

                        <?= $erroLivros ? 'Não foi possível carregar as chamadas editoriais agora.' : 'Toda grande história começa com uma voz.' ?>

                    </h2>

                    <p class="autores-credito">

                        <?= $erroLivros ? 'Tente novamente em alguns instantes.' : 'Em breve, novas chamadas editoriais por aqui.' ?>

                    </p>

                    <a class="autores-conhecer" href="../../index.php#livros">explore nosso catálogo <span aria-hidden="true">→</span></a>

                <?php endif; ?>

            </div>

            <div class="autores-visual" aria-label="Identidade visual da Editora Bricô">

                <div class="autores-visual-filtro"></div>

                <img class="autores-visual-logo" src="../imgs/isotipoBranco.png" alt="Editora Bricô" loading="lazy" decoding="async">

            </div>

        </section>

        <?php if ($autoresRestantes): ?>

            <section class="autores-diretorio" aria-labelledby="titulo-diretorio">

                <div class="autores-diretorio-cabecalho">

                    <span>vozes que publicamos</span>

                    <h2 id="titulo-diretorio">nosso elenco editorial<span>.</span></h2>

                </div>

                <div class="autores-diretorio-grade">

                    <?php foreach ($autoresRestantes as $autor): ?>

                        <a href="<?= escaparAutores(linkPerfilAutor($autor)) ?>" class="autores-diretorio-item">

                            <?php if ($autor['tem_foto']): ?>

                                <img class="autores-diretorio-foto"

                                     src="../../Backend/fotoAutor.php?id=<?= (int) $autor['id'] ?>"

                                     alt="" loading="lazy" decoding="async">

                            <?php else: ?>

                                <span class="autores-diretorio-iniciais" aria-hidden="true"><?= escaparAutores($autor['iniciais']) ?></span>

                            <?php endif; ?>

                            <span class="autores-diretorio-nome"><?= escaparAutores($autor['nome']) ?></span>

                            <small><?= count($autor['livros']) ?> <?= count($autor['livros']) === 1 ? 'livro' : 'livros' ?></small>

                            <span aria-hidden="true">↗</span>

                        </a>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endif; ?>

        <section class="faixa" aria-label="Editora Bricô">

            <div class="faixa-conteudo" aria-hidden="true">

                <?php for ($volta = 0; $volta < 2; $volta++): ?>

                    <div class="faixa-metade">

                        <?php for ($i = 0; $i < 12; $i++): ?>

                            <span>bricô editora</span><b>✹</b>

                        <?php endfor; ?>

                    </div>

                <?php endfor; ?>

            </div>

        </section>

    </main>

    <footer id="contato">

        <div class="footer-superior">

            <div class="footer-coluna footer-navegacao">

                <span class="footer-titulo">navegue</span>

                <a href="../../index.php#livros">livros</a>

                <a href="../sobrenos/sobreNos.php">sobre</a>

                <a href="autores.php" aria-current="page">autores</a>

                <a href="../pedidos/meusPedidos.php">meus pedidos</a>

            </div>

            <div class="footer-coluna footer-atendimento">

                <span class="footer-titulo">atendimento</span>

                <a href="mailto:contato@bricoeditora.com.br">contato@bricoeditora.com.br</a>

                <a href="#contato">[telefone]</a>

            </div>

            <div class="footer-coluna footer-redes">

                <span class="footer-titulo">redes</span>

                <a href="#contato">instagram</a>

            </div>

            <a href="#topo" class="voltar-topo">voltar ao topo ↑</a>

            <div class="footer-logo">

                <div class="footer-logo-marca">

                    <img src="../imgs/logoBranco.png" alt="Bricô Editora" draggable="false" loading="lazy">

                </div>

            </div>

        </div>

        <div class="footer-final">

            <span>© <?= date('Y') ?> bricô. editora</span>

            <span>todos os direitos reservados</span>

        </div>

    </footer>

</body>

</html>
