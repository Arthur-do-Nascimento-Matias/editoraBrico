<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}

require_once __DIR__ . '/../../Backend/conexao.php';
require_once __DIR__ . '/../../Backend/newsletterAutores.php';

function escaparAutorAdmin(?string $texto): string
{
    return htmlspecialchars($texto ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function emailMascaradoAutorAdmin(string $email): string
{
    $partes = explode('@', trim($email), 2);
    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') {
        return '***';
    }

    [$usuario, $dominio] = $partes;
    $letras = preg_split('//u', $usuario, -1, PREG_SPLIT_NO_EMPTY);
    if (!$letras) {
        return '***';
    }
    $visiveis = min(4, (int) floor(count($letras) / 2));
    return implode('', array_slice($letras, 0, $visiveis)) . '***@' . $dominio;
}

function tamanhoTextoAutor(string $texto): int
{
    return function_exists('mb_strlen') ? mb_strlen($texto, 'UTF-8') : strlen($texto);
}

/** Identificador estável e legível; títulos com acentos são transliterados. */
function gerarSlugAutorAdmin(string $nome): string
{
    $nome = trim($nome);
    $nome = strtr($nome, [
        'Á'=>'a', 'À'=>'a', 'Â'=>'a', 'Ã'=>'a', 'Ä'=>'a', 'á'=>'a', 'à'=>'a', 'â'=>'a', 'ã'=>'a', 'ä'=>'a',
        'É'=>'e', 'È'=>'e', 'Ê'=>'e', 'Ë'=>'e', 'é'=>'e', 'è'=>'e', 'ê'=>'e', 'ë'=>'e',
        'Í'=>'i', 'Ì'=>'i', 'Î'=>'i', 'Ï'=>'i', 'í'=>'i', 'ì'=>'i', 'î'=>'i', 'ï'=>'i',
        'Ó'=>'o', 'Ò'=>'o', 'Ô'=>'o', 'Õ'=>'o', 'Ö'=>'o', 'ó'=>'o', 'ò'=>'o', 'ô'=>'o', 'õ'=>'o', 'ö'=>'o',
        'Ú'=>'u', 'Ù'=>'u', 'Û'=>'u', 'Ü'=>'u', 'ú'=>'u', 'ù'=>'u', 'û'=>'u', 'ü'=>'u',
        'Ç'=>'c', 'ç'=>'c', 'Ñ'=>'n', 'ñ'=>'n',
    ]);
    if (function_exists('iconv')) {
        $convertido = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nome);
        if ($convertido !== false) {
            $nome = $convertido;
        }
    }

    $nome = strtolower($nome);
    $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $nome), '-');
    return $slug !== '' ? substr($slug, 0, 220) : 'autor';
}

// Verifica a permissão com os dados atuais do banco, não apenas com a sessão.
$idUsuario = (int) $_SESSION['id'];
$stmtPermissao = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmtPermissao->bind_param('i', $idUsuario);
$stmtPermissao->execute();
$registroUsuario = $stmtPermissao->get_result()->fetch_assoc();
$stmtPermissao->close();

if (!$registroUsuario || (int) $registroUsuario['adm'] !== 1) {
    http_response_code(403);
    exit('Acesso negado.');
}

if (empty($_SESSION['csrf_cadastrar_autor'])) {
    $_SESSION['csrf_cadastrar_autor'] = bin2hex(random_bytes(32));
}

$erro = '';
$sucesso = $_SESSION['flash_cadastrar_autor'] ?? null;
unset($_SESSION['flash_cadastrar_autor']);

$campos = [
    'nome' => '',
    'biografia' => '',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $campos['nome'] = trim((string) ($_POST['nome'] ?? ''));
    $campos['biografia'] = trim((string) ($_POST['biografia'] ?? ''));

    $csrfRecebido = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf_cadastrar_autor'], $csrfRecebido)) {
        $erro = 'Sua sessão expirou. Atualize a página e tente novamente.';
    } elseif (tamanhoTextoAutor($campos['nome']) < 2 || tamanhoTextoAutor($campos['nome']) > 255) {
        $erro = 'Informe um nome de autor entre 2 e 255 caracteres.';
    } elseif (strtolower($campos['nome']) === 'indefinido') {
        $erro = 'O nome Indefinido é reservado para livros sem autoria cadastrada.';
    } elseif (preg_match('/[\x00-\x1F\x7F]/', $campos['nome'])) {
        $erro = 'O nome contém caracteres de controle inválidos.';
    } elseif (strlen($campos['biografia']) > 60000) {
        $erro = 'A biografia é muito longa. Utilize até 60.000 bytes de texto.';
    }

    // Foto opcional: sem arquivo, o site poderá usar as iniciais do autor.
    $arquivo = $_FILES['foto'] ?? null;
    $temFoto = is_array($arquivo) && (int) ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    $caminhoTemporario = null;
    $tipoFoto = null;

    if ($erro === '' && $temFoto) {
        $codigoUpload = (int) ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE);
        $tamanho = (int) ($arquivo['size'] ?? 0);
        $tmp = (string) ($arquivo['tmp_name'] ?? '');

        if ($codigoUpload !== UPLOAD_ERR_OK) {
            $erro = ($codigoUpload === UPLOAD_ERR_INI_SIZE || $codigoUpload === UPLOAD_ERR_FORM_SIZE)
                ? 'A fotografia ultrapassou o limite de upload permitido pelo servidor.'
                : 'Não foi possível receber a fotografia. Tente novamente.';
        } elseif ($tamanho <= 0 || $tamanho > 5 * 1024 * 1024) {
            $erro = 'A fotografia deve ter até 5 MB.';
        } elseif ($tmp === '' || !is_uploaded_file($tmp)) {
            $erro = 'O arquivo enviado não é válido.';
        } else {
            $detalhes = @getimagesize($tmp);
            $tipoDetectado = class_exists(finfo::class)
                ? (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp)
                : (string) ($detalhes['mime'] ?? '');
            $permitidos = ['image/jpeg', 'image/png', 'image/webp'];

            if (!$detalhes || !in_array($tipoDetectado, $permitidos, true) ||
                ($detalhes['mime'] ?? '') !== $tipoDetectado) {
                $erro = 'Envie uma imagem JPG, PNG ou WEBP válida.';
            } elseif (($detalhes[0] ?? 0) > 10000 || ($detalhes[1] ?? 0) > 10000) {
                $erro = 'As dimensões da fotografia são grandes demais.';
            } else {
                $caminhoTemporario = $tmp;
                // Deve salvar exatamente image/jpeg, image/png ou image/webp.
                $tipoFoto = $tipoDetectado;
            }
        }
    }

    if ($erro === '') {
        try {
            // Evita dois cadastros para o mesmo nome.
            $consultaNome = $mysqli->prepare('SELECT id FROM autores WHERE nome = ? LIMIT 1');
            $consultaNome->bind_param('s', $campos['nome']);
            $consultaNome->execute();
            $jaExiste = $consultaNome->get_result()->fetch_assoc();
            $consultaNome->close();

            if ($jaExiste) {
                $erro = 'Já existe um autor cadastrado com esse nome.';
            } else {
                $slugBase = gerarSlugAutorAdmin($campos['nome']);
                $slug = $slugBase;
                $sufixo = 2;

                $consultaSlug = $mysqli->prepare('SELECT id FROM autores WHERE slug = ? LIMIT 1');
                $consultaSlug->bind_param('s', $slug);

                while (true) {
                    $consultaSlug->execute();
                    $slugOcupado = $consultaSlug->get_result()->fetch_assoc();
                    if (!$slugOcupado) {
                        break;
                    }
                    $slug = $slugBase . '-' . $sufixo;
                    $sufixo++;
                }
                $consultaSlug->close();

                $nome = $campos['nome'];
                $biografia = $campos['biografia'];

                // Cadastra autor e destinatários da newsletter juntos, atomicamente.
                $mysqli->begin_transaction();
                $transacaoCadastroAutor = true;

                if ($caminhoTemporario !== null && $tipoFoto !== null) {
                    $inserir = $mysqli->prepare(
                        'INSERT INTO autores (nome, slug, biografia, foto, foto_tipo) VALUES (?, ?, ?, ?, ?)'
                    );
                    $marcadorBlob = null;
                    $inserir->bind_param('sssbs', $nome, $slug, $biografia, $marcadorBlob, $tipoFoto);

                    $leitor = fopen($caminhoTemporario, 'rb');
                    if ($leitor === false) {
                        throw new RuntimeException('Não foi possível ler a fotografia enviada.');
                    }
                    try {
                        while (!feof($leitor)) {
                            $bloco = fread($leitor, 65536);
                            if ($bloco === false) {
                                throw new RuntimeException('Falha ao ler a fotografia.');
                            }
                            if ($bloco !== '') {
                                $inserir->send_long_data(3, $bloco);
                            }
                        }
                        $inserir->execute();
                    } finally {
                        fclose($leitor);
                        $inserir->close();
                    }
                } else {
                    $inserir = $mysqli->prepare(
                        'INSERT INTO autores (nome, slug, biografia, foto, foto_tipo) VALUES (?, ?, ?, NULL, NULL)'
                    );
                    $inserir->bind_param('sss', $nome, $slug, $biografia);
                    try {
                        $inserir->execute();
                    } finally {
                        $inserir->close();
                    }
                }

                // Só é chamado quando o INSERT do novo autor realmente deu certo.
                // A fila é criada sem enviar SMTP durante o cadastro do autor.
                $autorIdNovo = (int) $mysqli->insert_id;
                $destinatariosNewsletter = agendarNewsletterNovoAutor($mysqli, $autorIdNovo);
                $mysqli->commit();
                $transacaoCadastroAutor = false;

                $_SESSION['flash_cadastrar_autor'] = [
                    'nome' => $nome,
                    'slug' => $slug,
                    'newsletter_agendada' => $destinatariosNewsletter,
                ];
                $_SESSION['csrf_cadastrar_autor'] = bin2hex(random_bytes(32));
                header('Location: cadastrarAutor.php?cadastrado=1', true, 303);
                exit;
            }
        } catch (mysqli_sql_exception $ex) {
            if (!empty($transacaoCadastroAutor)) {
                $mysqli->rollback();
                $transacaoCadastroAutor = false;
            }
            error_log('Falha ao cadastrar autor: ' . $ex->getMessage());
            if ((int) $ex->getCode() === 1062) {
                $erro = 'Este autor ou identificador de perfil já está cadastrado.';
            } else {
                $erro = 'O cadastro não pôde ser concluído. Confira a estrutura da tabela autores.';
            }
        } catch (Throwable $ex) {
            if (!empty($transacaoCadastroAutor)) {
                $mysqli->rollback();
                $transacaoCadastroAutor = false;
            }
            error_log('Falha ao cadastrar autor: ' . $ex->getMessage());
            $erro = 'Não foi possível cadastrar o autor agora. Tente novamente.';
        }
    }
}

$autoresExistentes = [];
$erroListagem = false;
try {
    // Não lê os BLOBs na listagem — as fotos são entregues pelo endpoint próprio.
    $resultadoAutores = $mysqli->query(
        'SELECT id, nome, slug, CASE WHEN foto IS NOT NULL AND OCTET_LENGTH(foto) > 0 THEN 1 ELSE 0 END AS tem_foto
         FROM autores ORDER BY id DESC LIMIT 24'
    );
    while ($linha = $resultadoAutores->fetch_assoc()) {
        $autoresExistentes[] = $linha;
    }
    $resultadoAutores->free();
} catch (Throwable $ex) {
    error_log('Falha ao listar autores no painel: ' . $ex->getMessage());
    $erroListagem = true;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#faf6ec">
    <title>Cadastrar autores — Editora Bricô</title>
    <link rel="icon" href="../../faviconPreto.png" type="image/png" media="(prefers-color-scheme: light)">
    <link rel="icon" href="../../faviconBranco.png" type="image/png" media="(prefers-color-scheme: dark)">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="cadastrarAutor.css?v=1">
    <script src="cadastrarAutor.js?v=1" defer></script>
</head>
<body class="pagina-admin pagina-cadastro-autor" id="topo-pagina">
    <header class="header">
        <div class="logo-header">
            <a href="../../index.php" aria-label="Editora Bricô — início">
                <img src="../../isotipoPreto.png" alt="Editora Bricô" draggable="false">
                <div class="logo-header-text"><strong>bricô.</strong><span>editora</span></div>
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
            <span class="login-header">olá, <?= escaparAutorAdmin(emailMascaradoAutorAdmin((string) ($_SESSION['email'] ?? ''))) ?></span>
            <a class="login-header painel-ativo" href="admin.php">painel</a>
            <?php require __DIR__ . '/../login/botaoSair.php'; ?>
        </div>
    </header>

    <main class="admin-container admin-conteudo cadastro-autor-conteudo">
        <div class="admin-retorno"><a class="voltar-header" href="admin.php">← voltar ao painel</a></div>

        <section class="cadastro-autor-intro" aria-labelledby="titulo-cadastro-autor">
            <span class="admin-label">administração / catálogo editorial / autores</span>
            <div class="cadastro-autor-intro-grid">
                <div>
                    <h1 id="titulo-cadastro-autor">cadastrar <em>autor.</em></h1>
                    <p>Registre as pessoas por trás de cada publicação. Nome, biografia e retrato passam a integrar automaticamente a página de autores da Bricô.</p>
                </div>
                <div class="cadastro-autor-selo">BRICÔ.<br>VOZES QUE<br>PUBLICAMOS ✳</div>
            </div>
        </section>

        <?php if (is_array($sucesso)): ?>
            <div class="cadastro-autor-alerta cadastro-autor-alerta-ok" role="status">
                <strong>autor cadastrado com sucesso.</strong>
                <span><?= escaparAutorAdmin((string) ($sucesso['nome'] ?? '')) ?> já está disponível no catálogo.</span>
                <span>Newsletter agendada para <?= (int) ($sucesso['newsletter_agendada'] ?? 0) ?> inscrito(s). O envio será feito pelo processador automático.</span>
                <a href="../autores/autor.php?slug=<?= rawurlencode((string) ($sucesso['slug'] ?? '')) ?>" target="_blank" rel="noopener">ver perfil ↗</a>
            </div>
        <?php endif; ?>
        <?php if ($erro !== ''): ?>
            <div class="cadastro-autor-alerta cadastro-autor-alerta-erro" role="alert"><?= escaparAutorAdmin($erro) ?></div>
        <?php endif; ?>

        <div class="cadastro-autor-grade">
            <form class="cadastro-autor-form" method="POST" action="cadastrarAutor.php" enctype="multipart/form-data" id="form-cadastrar-autor">
                <input type="hidden" name="csrf_token" value="<?= escaparAutorAdmin((string) $_SESSION['csrf_cadastrar_autor']) ?>">

                <div class="cadastro-autor-form-topo">
                    <div><span class="form-indice">01 / dados editoriais</span><h2>informações do autor</h2></div>
                    <small>Campos com * são obrigatórios</small>
                </div>

                <div class="cadastro-autor-campo">
                    <label for="nome">nome completo <span aria-hidden="true">*</span></label>
                    <input name="nome" id="nome" type="text" value="<?= escaparAutorAdmin($campos['nome']) ?>" minlength="2" maxlength="255" required autocomplete="name" placeholder="Ex.: Nícolas Gomes Zanatta">
                </div>

                <div class="cadastro-autor-campo">
                    <label for="slug-exibicao">identificador do perfil (slug)</label>
                    <input id="slug-exibicao" type="text" value="<?= escaparAutorAdmin(gerarSlugAutorAdmin($campos['nome'])) ?>" readonly aria-describedby="slug-ajuda">
                    <small id="slug-ajuda">Gerado automaticamente a partir do nome. Em caso de repetição, um número será adicionado.</small>
                </div>

                <div class="cadastro-autor-campo">
                    <label for="biografia">biografia</label>
                    <textarea id="biografia" name="biografia" rows="7" placeholder="Conte um pouco sobre a trajetória, as obras e a voz desse autor."><?= escaparAutorAdmin($campos['biografia']) ?></textarea>
                    <small>Texto usado na página individual do autor.</small>
                </div>

                <div class="cadastro-autor-campo">
                    <label for="foto">fotografia</label>
                    <label class="cadastro-autor-upload" for="foto">
                        <span class="cadastro-autor-upload-icone" aria-hidden="true">↗</span>
                        <span><strong>selecionar uma fotografia</strong><small id="nome-arquivo">JPG, PNG ou WEBP · até 5 MB</small></span>
                    </label>
                    <input class="cadastro-autor-input-file" id="foto" name="foto" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="ajuda-foto">
                    <small id="ajuda-foto">Opcional. A imagem é armazenada no MySQL (LONGBLOB), sem copiar para a pasta do projeto.</small>
                </div>

                <div class="cadastro-autor-acoes">
                    <a class="cadastro-autor-cancelar" href="admin.php">cancelar</a>
                    <button class="cadastro-autor-enviar" type="submit">cadastrar autor <span aria-hidden="true">→</span></button>
                </div>
            </form>

            <aside class="cadastro-autor-visual" aria-label="Prévia do retrato do autor">
                <div class="cadastro-autor-visual-cabecalho"><span>prévia / retrato</span><span>EDIÇÃO / AUTORIA</span></div>
                <div class="cadastro-autor-moldura">
                    <img id="foto-previa" alt="Prévia da fotografia selecionada" hidden>
                    <div id="foto-vazia" class="cadastro-autor-sem-foto">
                        <span id="iniciais-previa">b.</span>
                        <small>uma nova voz<br>no catálogo.</small>
                    </div>
                </div>
                <p class="cadastro-autor-nome-previa"><span id="nome-previa">nome do autor</span><span>.</span></p>
                <p class="cadastro-autor-visual-legenda">O retrato aparecerá na galeria de autores e no perfil individual.</p>
            </aside>
        </div>

        <section class="cadastro-autor-existentes" aria-labelledby="titulo-autores-existentes">
            <div class="cadastro-autor-existentes-cabecalho">
                <div><span class="admin-label">catálogo / registros recentes</span><h2 id="titulo-autores-existentes">autores cadastrados<span>.</span></h2></div>
                <span><?= count($autoresExistentes) ?> exibidos</span>
            </div>
            <?php if ($erroListagem): ?>
                <p class="cadastro-autor-vazio">Não foi possível carregar os autores agora.</p>
            <?php elseif (!$autoresExistentes): ?>
                <p class="cadastro-autor-vazio">Ainda não há autores cadastrados.</p>
            <?php else: ?>
                <div class="cadastro-autor-lista">
                    <?php foreach ($autoresExistentes as $autor): ?>
                        <a class="cadastro-autor-item" href="../autores/autor.php?slug=<?= rawurlencode((string) $autor['slug']) ?>" target="_blank" rel="noopener">
                            <?php if ((int) $autor['tem_foto'] === 1): ?>
                                <img src="../../Backend/fotoAutor.php?id=<?= (int) $autor['id'] ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <span class="cadastro-autor-lista-sem-foto">✳</span>
                            <?php endif; ?>
                            <span class="cadastro-autor-item-nome"><?= escaparAutorAdmin((string) $autor['nome']) ?></span>
                            <small>#<?= (int) $autor['id'] ?></small>
                            <span aria-hidden="true">↗</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <footer class="rodape-site" id="contato">
        <div class="rodape-superior">
            <div class="rodape-coluna">
                <span class="rodape-titulo">navegue</span>
                <a href="../../index.php#livros">livros</a>
                <a href="../sobrenos/sobreNos.php">sobre</a>
                <a href="../autores/autores.php">autores</a>
                <a href="../pedidos/meusPedidos.php">meus pedidos</a>
            </div>
            <div class="rodape-coluna">
                <span class="rodape-titulo">administração</span>
                <a href="admin.php">painel</a>
                <a href="cadastrarLivro.php">cadastrar livro</a>
                <a href="cadastrarAutor.php" aria-current="page">cadastrar autores</a>
                <a href="excluirLivro.php">gerenciar livros</a>
                <a href="compras.php">compras</a>
                <a href="cancelamentos.php">cancelamentos</a>
            </div>
            <a href="#topo-pagina" class="rodape-voltar">voltar ao topo ↑</a>
        </div>
        <div class="rodape-marca"><img src="../../logoBranco.png" alt="Editora Bricô" loading="lazy"></div>
        <div class="rodape-final"><span>© <?= date('Y') ?> bricô. editora</span><span>todos os direitos reservados</span></div>
    </footer>
</body>
</html>
