<?php
declare(strict_types=1);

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
    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') return '***';
    $letras = preg_split('//u', $partes[0], -1, PREG_SPLIT_NO_EMPTY);
    if (!$letras) return '***';
    $visiveis = min(4, (int) floor(count($letras) / 2));
    return implode('', array_slice($letras, 0, $visiveis)) . '***@' . $partes[1];
}

function iniciaisAutor(string $nome): string
{
    $partes = preg_split('/\s+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $iniciais = '';
    foreach (array_slice($partes, 0, 2) as $parte) {
        $iniciais .= function_exists('mb_substr')
            ? mb_substr($parte, 0, 1, 'UTF-8') : substr($parte, 0, 1);
    }
    return strtoupper($iniciais ?: 'B');
}

function trechoAutor(string $chamada, string $descricao): string
{
    $texto = strip_tags($chamada !== '' ? $chamada : $descricao);
    $texto = str_replace(["\r\n", "\r"], "\n", $texto);
    $texto = preg_replace('/[^\S\n]+/u', ' ', $texto) ?? $texto;
    $texto = preg_replace('/\n{3,}/u', "\n\n", $texto) ?? $texto;
    return trim($texto) ?: 'Histórias que encontram pessoas e abrem espaço para novas perspectivas.';
}

/**
 * Fotos cadastradas no painel vêm de Backend/fotoAutor.php.
 * Imagens antigas em disco são usadas apenas se não existir foto no banco.
 */
function fotoLocalLegadaAutor(string $nome, string $slug): ?string
{
    $slugNormalizado = strtolower($slug);
    $prefixo = null;
    if ($slugNormalizado === 'nicolas' || str_starts_with($slugNormalizado, 'nicolas-')) {
        $prefixo = 'nicolas';
    } elseif ($slugNormalizado === 'luciano' || str_starts_with($slugNormalizado, 'luciano-')) {
        $prefixo = 'luciano';
    }

    $bases = [];
    if ($prefixo !== null) $bases[] = $prefixo;
    if ($slug !== '') $bases[] = $slug;
    foreach (['', 'assets/', 'assets/autores/'] as $pasta) {
        foreach ($bases as $base) {
            foreach (['jpeg', 'jpg', 'png', 'webp'] as $ext) {
                $relativo = $pasta . $base . '.' . $ext;
                if (is_file(__DIR__ . '/' . $relativo)) {
                    // Codifica partes do caminho, sem transformar as barras.
                    return implode('/', array_map('rawurlencode', explode('/', $relativo)));
                }
            }
        }
    }
    return null;
}

$autoresPorId = [];
$chamadasEditoriais = [];
$erroConsulta = false;

try {
    // Inclui também autores que ainda não publicaram livros.
    // O registro técnico "Indefinido" não deve ser mostrado como escritor.
    $consultaAutores = $mysqli->query(
        "SELECT id, nome, slug,
                CASE WHEN foto IS NOT NULL AND OCTET_LENGTH(foto) > 0 THEN 1 ELSE 0 END AS tem_foto
         FROM autores ORDER BY id ASC"
    );
    while ($registro = $consultaAutores->fetch_assoc()) {
        $id = (int) $registro['id'];
        $nome = trim((string) $registro['nome']);
        $slug = trim((string) ($registro['slug'] ?? ''));
        if ($id < 1 || $nome === '' || strcasecmp($nome, 'Indefinido') === 0 || $slug === 'indefinido') {
            continue;
        }
        $temFoto = (int) $registro['tem_foto'] === 1;
        $foto = $temFoto
            ? '../../Backend/fotoAutor.php?id=' . $id
            : fotoLocalLegadaAutor($nome, $slug);
        $autoresPorId[$id] = [
            'id' => $id,
            'nome' => $nome,
            'slug' => $slug,
            'url' => $slug !== ''
                ? 'autor.php?slug=' . rawurlencode($slug)
                : 'autor.php?id=' . $id,
            'foto' => $foto,
            'iniciais' => iniciaisAutor($nome),
            'livros' => [],
        ];
    }
    $consultaAutores->free();

    // livro.autor guarda o ID em instalações atuais; algumas instalações antigas
    // armazenavam o nome. Suporta ambas sem misturar os registros.
    $coluna = $mysqli->query("SHOW COLUMNS FROM livro LIKE 'id_autor'");
    $possuiIdAutor = $coluna && $coluna->num_rows > 0;
    if ($coluna) $coluna->free();

    $idSql = $possuiIdAutor
        ? "COALESCE(NULLIF(l.id_autor, 0), CASE WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN CAST(l.autor AS UNSIGNED) ELSE NULL END)"
        : "CASE WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN CAST(l.autor AS UNSIGNED) ELSE NULL END";

    $sql = "SELECT l.id, l.titulo, l.chamadaEditorial, l.descricao,
                   a.id AS autor_id, a.nome AS autor_nome,
                   CASE WHEN TRIM(l.autor) REGEXP '^[0-9]+$' THEN 'Indefinido'
                        ELSE COALESCE(NULLIF(TRIM(l.autor), ''), 'Indefinido') END AS autor_legado
            FROM livro AS l
            LEFT JOIN autores AS a
              ON a.id = $idSql
                 OR ($idSql IS NULL AND a.nome = TRIM(l.autor))
            ORDER BY l.id DESC";
    $livros = $mysqli->query($sql);
    while ($livro = $livros->fetch_assoc()) {
        $idAutor = (int) ($livro['autor_id'] ?? 0);
        $nomeAutor = trim((string) ($livro['autor_nome'] ?? ''));
        if ($nomeAutor === '') $nomeAutor = trim((string) ($livro['autor_legado'] ?? 'Indefinido'));
        $chamada = trim((string) ($livro['chamadaEditorial'] ?? ''));

        if ($chamada !== '') {
            $chamadasEditoriais[] = [
                'id' => (int) $livro['id'],
                'titulo' => (string) $livro['titulo'],
                'autor' => $nomeAutor,
                'texto' => trechoAutor($chamada, ''),
            ];
        }

        if ($idAutor > 0 && isset($autoresPorId[$idAutor])) {
            $autoresPorId[$idAutor]['livros'][] = [
                'id' => (int) $livro['id'],
                'titulo' => (string) $livro['titulo'],
                'trecho' => trechoAutor($chamada, (string) ($livro['descricao'] ?? '')),
            ];
        }
    }
    $livros->free();
} catch (Throwable $e) {
    error_log('Falha ao carregar catálogo de autores: ' . $e->getMessage());
    $erroConsulta = true;
}

$autores = array_values($autoresPorId);

// Mantém Nícolas e Luciano em destaque quando estiverem cadastrados,
// mas não fabrica perfis inexistentes nem usa fotos estáticas quebradas.
usort($autores, static function (array $a, array $b): int {
    $prioridade = static function (string $slug): int {
        if ($slug === 'nicolas' || str_starts_with($slug, 'nicolas-')) return 0;
        if ($slug === 'luciano' || str_starts_with($slug, 'luciano-')) return 1;
        return 2;
    };
    return ($prioridade($a['slug']) <=> $prioridade($b['slug'])) ?: ($a['id'] <=> $b['id']);
});
$primeirosAutores = array_slice($autores, 0, 2);

// Compatibilidade com links antigos ?autor=Nome (somente destaque editorial).
$selecao = $_GET['autor'] ?? null;
$autorDestaque = $primeirosAutores[0] ?? null;
if (is_string($selecao)) {
    foreach ($autores as $autor) {
        if ($autor['nome'] === $selecao) {
            $autorDestaque = $autor;
            break;
        }
    }
}
$indiceChamadaInicial = 0;
if (is_string($selecao) && $selecao !== '') {
    foreach ($chamadasEditoriais as $indice => $chamada) {
        if ($chamada['autor'] === $selecao) {
            $indiceChamadaInicial = $indice;
            break;
        }
    }
}
$totalChamadas = count($chamadasEditoriais);
$quantidadeAutores = count($autores);
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#faf6ec">
    <meta name="description" content="Conheça os autores e as histórias publicadas pela Editora Bricô.">
    <title>Autores | Editora Bricô</title>

    <link rel="icon" type="image/png" href="../../faviconPreto.png" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" href="../../faviconBranco.png" media="(prefers-color-scheme: dark)">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">

    <!-- O mesmo header e footer usados em index.php. -->
    <link rel="stylesheet" href="../../index.css">
    <link rel="stylesheet" href="autores.css?v=6">
    <script src="autores.js?v=1" defer></script>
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
            <a href="../autores/autores.php">autores</a>
            <a href="../pedidos/meusPedidos.php">meus pedidos</a>
            <a href="#contato">contato</a>
        </nav>

        <div class="header-direita">
            <?php if (empty($_SESSION['id'])): ?>
                <a href="../login/login.php" class="login-header">entrar</a>
            <?php else: ?>
                <span class="login-header">olá, <?= escaparAutores(mascararEmail((string) ($_SESSION['email'] ?? ''))) ?></span>
                <?php if ((int) ($_SESSION['adm'] ?? 0) === 1): ?>
                    <a href="../admin/admin.php" class="login-header">painel</a>
                <?php endif; ?>
                <?php require __DIR__ . '/../login/botaoSair.php'; ?>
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
                <?php foreach ($primeirosAutores as $autor): ?>
                    <?php $selecionado = $autorDestaque !== null && $autorDestaque['id'] === $autor['id']; ?>
                    <a class="autor-retrato<?= $selecionado ? ' autor-retrato-ativo' : '' ?>"
                       href="<?= escaparAutores($autor['url']) ?>"
                       aria-label="Abrir perfil de <?= escaparAutores($autor['nome']) ?>">
                        <?php if ($autor['foto'] !== null): ?>
                            <img src="<?= escaparAutores($autor['foto']) ?>"
                                 alt="Foto de <?= escaparAutores($autor['nome']) ?>"
                                 loading="eager" decoding="async">
                        <?php else: ?>
                            <div class="autor-retrato-sem-foto" role="img"
                                 aria-label="Sem fotografia cadastrada para <?= escaparAutores($autor['nome']) ?>">
                                <span><?= escaparAutores($autor['iniciais']) ?></span>
                            </div>
                        <?php endif; ?>
                        <span class="autor-nome">
                            <strong><?= escaparAutores($autor['nome']) ?></strong>
                            <span aria-hidden="true">→</span>
                        </span>
                    </a>
                <?php endforeach; ?>
                <?php if (!$primeirosAutores): ?>
                    <p class="autores-sem-conteudo" style="padding:30px;color:#faf6ec">
                        Nenhum autor cadastrado até o momento.
                    </p>
                <?php endif; ?>
            </div>
        </section>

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
                                    <blockquote>“<?= escaparAutores($chamada['texto']) ?>”</blockquote>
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
                        <?= $erroConsulta ? 'Não foi possível carregar as chamadas editoriais agora.' : 'Toda grande história começa com uma voz.' ?>
                    </h2>
                    <p class="autores-credito">
                        <?= $erroConsulta ? 'Tente novamente em alguns instantes.' : 'Em breve, novas chamadas editoriais por aqui.' ?>
                    </p>
                    <a class="autores-conhecer" href="../../index.php#livros">explore nosso catálogo <span aria-hidden="true">→</span></a>
                <?php endif; ?>
            </div>
            <div class="autores-visual" aria-label="Identidade visual da Editora Bricô">
                <div class="autores-visual-filtro"></div>
                <img class="autores-visual-logo" src="../imgs/isotipoBranco.png" alt="Editora Bricô" loading="lazy" decoding="async">
            </div>
        </section>

        <?php if (count($autores) > 2): ?>
            <section class="autores-diretorio" aria-labelledby="titulo-diretorio">
                <div class="autores-diretorio-cabecalho">
                    <span>vozes que publicamos</span>
                    <h2 id="titulo-diretorio">nosso elenco editorial<span>.</span></h2>
                </div>
                <div class="autores-diretorio-grade">
                    <?php foreach ($autores as $autor): ?>
                        <a href="<?= escaparAutores($autor['url']) ?>" class="autores-diretorio-item">
                            <span><?= escaparAutores($autor['nome']) ?></span>
                            <small><?= count($autor['livros']) ?> <?= count($autor['livros']) === 1 ? 'livro' : 'livros' ?></small>
                            <span aria-hidden="true">↗</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <section class="faixa" aria-label="Editora Bricô">
            <div class="faixa-conteudo" aria-hidden="true">
                <?php for ($i = 0; $i < 17; $i++): ?>
                    <span>editora bricô</span><b>✹</b>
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
