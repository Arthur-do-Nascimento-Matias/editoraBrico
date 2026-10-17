<?php

declare(strict_types=1);

/*
 * Serve as duas fotografias por PHP. Assim, o navegador não depende
 * da URL estática de arquivos .jpeg e os caminhos são resolvidos no servidor.
 * Exemplo de diagnóstico: autores.php?retrato=nicolas
 */
if (isset($_GET['retrato'])) {
    $chave = $_GET['retrato'];
    $nomesPermitidos = [
        'nicolas' => 'nicolas',
        'luciano' => 'luciano',
    ];

    if (!is_string($chave) || !isset($nomesPermitidos[$chave])) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Retrato não encontrado.');
    }

    // Aceita imagens na pasta da página e nas subpastas comuns do projeto.
    // A pasta acima cobre instalações em uma subpasta criada pelo ZIP.
    $pastas = [
        __DIR__,
        __DIR__ . '/assets',
        __DIR__ . '/assets/autores',
        dirname(__DIR__),
    ];

    $foto = null;
    $mime = null;
    foreach ($pastas as $pasta) {
        if (!is_dir($pasta)) {
            continue;
        }

        foreach (scandir($pasta) ?: [] as $entrada) {
            // Apenas o nome do autor solicitado, sem caminhos vindos do usuário.
            if (!preg_match('/^' . preg_quote($nomesPermitidos[$chave], '/') . '\.(?:jpe?g|png|webp)$/iD', $entrada)) {
                continue;
            }

            $candidato = $pasta . DIRECTORY_SEPARATOR . $entrada;
            if (!is_file($candidato) || !is_readable($candidato)) {
                continue;
            }

            // Detecta o formato REAL, mesmo se a extensão estiver incorreta.
            $detalhes = @getimagesize($candidato);
            $tipo = $detalhes['mime'] ?? null;
            if (!in_array($tipo, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                continue;
            }

            $foto = $candidato;
            $mime = $tipo;
            break 2;
        }
    }

    if ($foto === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        exit('Arquivo de imagem não encontrado ou inválido. Verifique nicolas.jpeg e luciano.jpeg na pasta Frontend/autores/.');
    }

    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=3600');
    header('Content-Length: ' . (string) filesize($foto));
    readfile($foto);
    exit;
}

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
    if (!$caracteres) {
        return '***';
    }

    $visiveis = min(4, (int) floor(count($caracteres) / 2));
    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;
}

/** Gera nomes de arquivo previsíveis: assets/autores/nome-do-autor.jpg. */
function slugAutor(string $nome): string
{
    // Independente de iconv ou das configurações de idioma do servidor.
    // Por exemplo: "Nícolas Gomes Zanatta" -> "nicolas-gomes-zanatta".
    $semAcentos = strtr($nome, [
        'á'=>'a', 'à'=>'a', 'â'=>'a', 'ã'=>'a', 'ä'=>'a', 'Á'=>'A', 'À'=>'A', 'Â'=>'A', 'Ã'=>'A', 'Ä'=>'A',
        'é'=>'e', 'è'=>'e', 'ê'=>'e', 'ë'=>'e', 'É'=>'E', 'È'=>'E', 'Ê'=>'E', 'Ë'=>'E',
        'í'=>'i', 'ì'=>'i', 'î'=>'i', 'ï'=>'i', 'Í'=>'I', 'Ì'=>'I', 'Î'=>'I', 'Ï'=>'I',
        'ó'=>'o', 'ò'=>'o', 'ô'=>'o', 'õ'=>'o', 'ö'=>'o', 'Ó'=>'O', 'Ò'=>'O', 'Ô'=>'O', 'Õ'=>'O', 'Ö'=>'O',
        'ú'=>'u', 'ù'=>'u', 'û'=>'u', 'ü'=>'u', 'Ú'=>'U', 'Ù'=>'U', 'Û'=>'U', 'Ü'=>'U',
        'ç'=>'c', 'Ç'=>'C', 'ñ'=>'n', 'Ñ'=>'N',
    ]);
    $semAcentos = preg_replace('/\p{Mn}+/u', '', $semAcentos) ?? $semAcentos;
    $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $semAcentos));
    return trim($slug, '-') ?: 'autor';
}
/**
 * Procura arquivos de imagem na mesma pasta de autores.php, ou em assets/.
 * Os nomes são fixos; nenhum caminho é recebido da URL ou do banco.
 */
function imagemLocalAutores(string $nomeArquivo, string $subpasta = ''): ?string
{
    $candidatos = [
        $nomeArquivo,
        'assets/' . $nomeArquivo,
    ];
    if ($subpasta !== '') {
        $candidatos[] = 'assets/' . trim($subpasta, '/') . '/' . $nomeArquivo;
    }

    foreach ($candidatos as $arquivo) {
        if (is_file(__DIR__ . '/' . $arquivo)) {
            return $arquivo;
        }
    }
    return null;
}

/**
 * Liga as fotos luciano.jpeg e nicolas.jpeg aos autores pelo PRIMEIRO nome.
 * Para outros autores, mantém o padrão assets/autores/nome-completo.jpg.
 */
function fotoAutor(string $nome): ?string
{
    $slug = slugAutor($nome);
    foreach ([
        'nicolas' => 'nicolas.jpeg',
        'luciano' => 'luciano.jpeg',
    ] as $primeiroNome => $foto) {
        if ($slug === $primeiroNome || strncmp($slug, $primeiroNome . '-', strlen($primeiroNome) + 1) === 0) {
            $arquivo = imagemLocalAutores($foto, 'autores');
            if ($arquivo !== null) {
                return $arquivo;
            }
        }
    }

    $base = 'assets/autores/' . $slug;
    foreach (['webp', 'jpg', 'jpeg', 'png'] as $extensao) {
        $arquivo = $base . '.' . $extensao;
        if (is_file(__DIR__ . '/' . $arquivo)) {
            return $arquivo;
        }
    }
    return null;
}

function iniciaisAutor(string $nome): string
{
    $palavras = preg_split('/\s+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$palavras) {
        return 'B.';
    }

    $iniciais = '';
    foreach (array_slice($palavras, 0, 2) as $palavra) {
        $iniciais .= function_exists('mb_substr')
            ? mb_substr($palavra, 0, 1, 'UTF-8')
            : substr($palavra, 0, 1);
    }
    return strtoupper($iniciais);
}

function trechoAutor(string $chamada, string $descricao): string
{
    // Exibe integralmente a chamada editorial; sem limite artificial de caracteres.
    $texto = strip_tags($chamada !== '' ? $chamada : $descricao);
    $texto = str_replace(["\r\n", "\r"], "\n", $texto);
    $texto = preg_replace('/[^\S\n]+/u', ' ', $texto) ?? $texto;
    $texto = preg_replace('/\n{3,}/u', "\n\n", $texto) ?? $texto;
    $texto = trim($texto);

    return $texto !== ''
        ? $texto
        : 'Histórias que encontram pessoas e abrem espaço para novas perspectivas.';
}

$autores = [];
$autoresPorNome = [];
$chamadasEditoriais = [];
$erroConsulta = false;

try {
    // A tabela atual não possui cadastro separado de autores.
    // Cada autor é agrupado pelas publicações existentes no catálogo.
    $consulta = $mysqli->prepare(
        'SELECT id, titulo, autor, chamadaEditorial, descricao
         FROM livro
         ORDER BY id DESC'
    );
    $consulta->execute();
    $resultado = $consulta->get_result();

    while ($livro = $resultado->fetch_assoc()) {
        $nome = trim((string) ($livro['autor'] ?? ''));
        $chamada = trim((string) ($livro['chamadaEditorial'] ?? ''));

        // Um slide por livro cadastrado que tenha chamada editorial preenchida.
        if ($chamada !== '') {
            $chamadasEditoriais[] = [
                'id' => (int) $livro['id'],
                'titulo' => (string) $livro['titulo'],
                'autor' => $nome !== '' ? $nome : 'Editora Bricô',
                'texto' => trechoAutor($chamada, ''),
            ];
        }

        // A galeria de autores continua agrupando apenas nomes válidos.
        if ($nome === '') {
            continue;
        }

        $chave = function_exists('mb_strtolower')
            ? mb_strtolower($nome, 'UTF-8')
            : strtolower($nome);

        if (!isset($autoresPorNome[$chave])) {
            $autoresPorNome[$chave] = [
                'nome' => $nome,
                'foto' => fotoAutor($nome),
                'iniciais' => iniciaisAutor($nome),
                'livros' => [],
            ];
        }
        $autoresPorNome[$chave]['livros'][] = [
            'id' => (int) $livro['id'],
            'titulo' => (string) $livro['titulo'],
            'trecho' => trechoAutor(
                trim((string) ($livro['chamadaEditorial'] ?? '')),
                (string) ($livro['descricao'] ?? '')
            ),
        ];
    }
    $consulta->close();
    $autores = array_values($autoresPorNome);
} catch (Throwable $erro) {
    error_log('Falha ao carregar autores: ' . $erro->getMessage());
    $erroConsulta = true;
}

// Escolha um autor pelo nome (já vindo do catálogo) sem aceitar caminhos nem SQL da URL.
$selecao = $_GET['autor'] ?? null;
$autorDestaque = $autores[0] ?? null;
if (is_string($selecao)) {
    foreach ($autores as $autor) {
        if ($autor['nome'] === $selecao) {
            $autorDestaque = $autor;
            break;
        }
    }
}

/*
 * Dois retratos fixos, SEM depender do número de publicações cadastradas.
 * As fotografias são lidas do disco pelo endpoint ?retrato=...:
 * - nicolas.jpeg
 * - luciano.jpeg
 * O catálogo serve somente para conectar cada retrato aos seus livros.
 */
$retratosFixos = [
    ['chave' => 'nicolas', 'nome' => 'Nícolas Gomes Zanatta', 'foto' => 'autores.php?retrato=nicolas'],
    ['chave' => 'luciano', 'nome' => 'Luciano', 'foto' => 'autores.php?retrato=luciano'],
];

$primeirosAutores = [];
foreach ($retratosFixos as $retrato) {
    $autorCatalogado = null;
    foreach ($autores as $autor) {
        $slug = slugAutor($autor['nome']);
        if ($slug === $retrato['chave'] || str_starts_with($slug, $retrato['chave'] . '-')) {
            $autorCatalogado = $autor;
            break;
        }
    }

    $primeirosAutores[] = [
        'nome' => $autorCatalogado['nome'] ?? $retrato['nome'],
        // Nunca substituir essas duas fotos por iniciais, imagens editoriais
        // nem retratos de outros autores.
        'foto' => $retrato['foto'],
        'livros' => $autorCatalogado['livros'] ?? [],
        'apenasRetrato' => $autorCatalogado === null,
    ];
}

// Seleção inicial: prioriza uma publicação de um dos dois autores retratados.
// Outros autores, se existirem, continuam acessíveis pelo diretório.
if (!is_string($selecao) || $selecao === '') {
    foreach ($primeirosAutores as $retrato) {
        if (!empty($retrato['livros'])) {
            $autorDestaque = $retrato;
            break;
        }
    }
}

$retratoEditorial = imagemLocalAutores('editorial-retrato-exemplo.jpg');
$texturaEditorial = imagemLocalAutores('editorial-textura.jpg');
// O parâmetro ?autor=NOME seleciona a primeira chamada desse autor.
// Sem filtro, começa pela publicação mais recente (ORDER BY id DESC).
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
$quantidadeAutores = count($primeirosAutores); // Dois retratos fixos.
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
    <link rel="stylesheet" href="autores.css?v=5">
    <script src="autores.js?v=1" defer></script>
</head>
<body id="topo">
    <header class="header">
        <div class="logo-header">
            <a href="../../index.php" aria-label="Página inicial da Editora Bricô">
                <img src="../../isotipoPreto.png" alt="Editora Bricô" draggable="false">
            </a>
        </div>

        <nav class="menu-principal" aria-label="Navegação principal">
            <a href="../../index.php#livros">livros</a>
            <a href="../sobrenos/sobreNos.php">sobre</a>
            <a href="#contato">contato</a>
            <a href="../pedidos/meusPedidos.php">meus pedidos</a>
            <a href="../autores/autores.php">autores</a>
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
                <?php foreach ($primeirosAutores as $indice => $autor): ?>
                    <?php
                        $selecionado = $autorDestaque !== null && $autorDestaque['nome'] === $autor['nome'];
                        $apenasRetrato = !empty($autor['apenasRetrato']);
                    ?>
                    <?php if (!$apenasRetrato): ?>
                        <a class="autor-retrato<?= $selecionado ? ' autor-retrato-ativo' : '' ?>"
                           href="?autor=<?= rawurlencode($autor['nome']) ?>#destaque"
                           aria-label="Ver obra de <?= escaparAutores($autor['nome']) ?>"
                           <?= $selecionado ? 'aria-current="true"' : '' ?>>
                    <?php else: ?>
                        <div class="autor-retrato autor-retrato-breve">
                    <?php endif; ?>
                        <img src="<?= escaparAutores($autor['foto']) ?>"
                             alt="Foto de <?= escaparAutores($autor['nome']) ?>"
                             loading="eager" decoding="async">
                        <span class="autor-nome">
                            <strong><?= escaparAutores($autor['nome']) ?><?= $apenasRetrato ? ' · em breve' : '' ?></strong>
                            <span aria-hidden="true"><?= $apenasRetrato ? '✳' : '→' ?></span>
                        </span>
                    <?php if (!$apenasRetrato): ?>
                        </a>
                    <?php else: ?>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>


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
                <img class="autores-visual-logo" src="../../isotipoBranco.png" alt="Editora Bricô" loading="lazy" decoding="async">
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
                        <a href="?autor=<?= rawurlencode($autor['nome']) ?>#destaque" class="autores-diretorio-item">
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
                <a href="#contato">[telefone]</a>
            </div>
            <div class="footer-coluna footer-redes">
                <span class="footer-titulo">redes</span>
                <a href="#contato">instagram</a>
            </div>
            <a href="#topo" class="voltar-topo">voltar ao topo ↑</a>
            <div class="footer-logo">
                <div class="footer-logo-marca">
                    <img src="../../logoBranco.png" alt="Bricô Editora" draggable="false" loading="lazy">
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
