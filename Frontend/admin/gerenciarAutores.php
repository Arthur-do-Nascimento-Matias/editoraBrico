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
require_once __DIR__ . '/../../Backend/autoriaIndefinida.php';

function eGerenciarAutor(mixed $valor): string
{
    return htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function mascararEmailGerenciarAutor(string $email): string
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

function contarCaracteresGerenciarAutor(string $texto): int
{
    return function_exists('mb_strlen') ? mb_strlen($texto, 'UTF-8') : count(preg_split('//u', $texto, -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

function verificarFotoGerenciarAutor(): ?array
{
    $arquivo = $_FILES['foto'] ?? null;
    if ($arquivo === null) {
        return null;
    }
    if (!is_array($arquivo)) {
        throw new RuntimeException('Fotografia inválida.');
    }

    $erroUpload = (int) ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($erroUpload === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($erroUpload !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Não foi possível enviar a fotografia. Confira o limite de upload do PHP.');
    }

    $tmp = (string) ($arquivo['tmp_name'] ?? '');
    $tamanho = (int) ($arquivo['size'] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp) || $tamanho < 1 || $tamanho > 5 * 1024 * 1024) {
        throw new RuntimeException('A fotografia deve ser uma imagem válida de até 5 MB.');
    }

    $dimensoes = @getimagesize($tmp);
    $mime = class_exists(finfo::class)
        ? (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp)
        : (string) ($dimensoes['mime'] ?? '');
    if (!$dimensoes || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
        || ($dimensoes['mime'] ?? '') !== $mime) {
        throw new RuntimeException('Use uma fotografia JPG, PNG ou WEBP válida.');
    }
    if (($dimensoes[0] ?? 0) > 10000 || ($dimensoes[1] ?? 0) > 10000) {
        throw new RuntimeException('As dimensões da fotografia são grandes demais.');
    }
    return ['tmp' => $tmp, 'mime' => $mime];
}

function atualizarFotoGerenciarAutor(mysqli $db, int $id, string $nome, string $biografia, array $foto): void
{
    $stmt = $db->prepare('UPDATE autores SET nome = ?, biografia = ?, foto = ?, foto_tipo = ? WHERE id = ?');
    $blob = null;
    $mime = $foto['mime'];
    $stmt->bind_param('ssbsi', $nome, $biografia, $blob, $mime, $id);
    $arquivo = fopen($foto['tmp'], 'rb');
    if ($arquivo === false) {
        $stmt->close();
        throw new RuntimeException('Não foi possível abrir a fotografia para salvar.');
    }
    try {
        while (!feof($arquivo)) {
            $bloco = fread($arquivo, 65536);
            if ($bloco === false) {
                throw new RuntimeException('Erro ao ler a fotografia.');
            }
            if ($bloco !== '') {
                $stmt->send_long_data(2, $bloco);
            }
        }
        $stmt->execute();
    } finally {
        fclose($arquivo);
        $stmt->close();
    }
}

// Permissão sempre consultada no banco; não confia apenas na sessão.
$idUsuario = (int) $_SESSION['id'];
$stmtPermissao = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmtPermissao->bind_param('i', $idUsuario);
$stmtPermissao->execute();
$admin = $stmtPermissao->get_result()->fetch_assoc();
$stmtPermissao->close();
if (!$admin || (int) $admin['adm'] !== 1) {
    http_response_code(403);
    exit('Acesso negado.');
}

if (empty($_SESSION['csrf_gerenciar_autores'])) {
    $_SESSION['csrf_gerenciar_autores'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['csrf_gerenciar_autores'];

$erro = '';
$aviso = $_SESSION['flash_gerenciar_autores'] ?? null;
unset($_SESSION['flash_gerenciar_autores']);

// A instalação pode ter a coluna id_autor além de livro.autor.
$possuiIdAutor = false;
$newsletterAutoresInstalada = false;
try {
    $coluna = $mysqli->query("SHOW COLUMNS FROM livro LIKE 'id_autor'");
    $possuiIdAutor = $coluna->num_rows > 0;
    $coluna->free();
    $tabela = $mysqli->query("SHOW TABLES LIKE 'newsletter_autor_envios'");
    $newsletterAutoresInstalada = $tabela->num_rows > 0;
    $tabela->free();
} catch (Throwable $ex) {
    error_log('Falha ao verificar esquema de gerenciamento de autores: ' . $ex->getMessage());
    http_response_code(503);
    exit('Não foi possível verificar a estrutura do catálogo. Tente novamente.');
}

// Reutilizado na consulta de contagem e no bloqueio de exclusão.
$condicaoLivro = $possuiIdAutor ? '(autor = ? OR id_autor = ?)' : 'autor = ?';

$editarId = filter_input(INPUT_GET, 'editar', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$editarId = is_int($editarId) ? $editarId : 0;
$camposEdicao = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $acao = (string) ($_POST['acao'] ?? '');
    $idAlvo = filter_input(INPUT_POST, 'id_autor', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $idAlvo = is_int($idAlvo) ? $idAlvo : 0;
    $tokenRecebido = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrf, $tokenRecebido)) {
        $erro = 'Sua sessão expirou. Atualize a página e tente novamente.';
    } elseif ($idAlvo < 1 || !in_array($acao, ['editar', 'excluir'], true)) {
        $erro = 'Operação ou autor inválido.';
    } elseif ($acao === 'editar') {
        $editarId = $idAlvo;
        $nome = trim((string) ($_POST['nome'] ?? ''));
        $biografia = trim((string) ($_POST['biografia'] ?? ''));
        $removerFoto = (string) ($_POST['remover_foto'] ?? '') === '1';
        $camposEdicao = ['id' => $idAlvo, 'nome' => $nome, 'biografia' => $biografia];

        if (contarCaracteresGerenciarAutor($nome) < 2 || contarCaracteresGerenciarAutor($nome) > 255) {
            $erro = 'O nome deve ter entre 2 e 255 caracteres.';
        } elseif (strtolower($nome) === 'indefinido') {
            $erro = 'O nome Indefinido é reservado para livros sem autoria cadastrada.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $nome)) {
            $erro = 'O nome contém caracteres inválidos.';
        } elseif (strlen($biografia) > 60000) {
            $erro = 'A biografia pode ter no máximo 60.000 bytes.';
        }

        if ($erro === '') {
            try {
                $foto = verificarFotoGerenciarAutor();
                if ($foto !== null && $removerFoto) {
                    throw new RuntimeException('Escolha entre substituir ou remover a foto, não ambas.');
                }

                $stmt = $mysqli->prepare("SELECT id FROM autores WHERE id = ? AND slug <> 'indefinido' LIMIT 1");
                $stmt->bind_param('i', $idAlvo);
                $stmt->execute();
                $existe = (bool) $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$existe) {
                    throw new RuntimeException('Este autor não existe mais.');
                }

                $stmt = $mysqli->prepare('SELECT id FROM autores WHERE nome = ? AND id <> ? LIMIT 1');
                $stmt->bind_param('si', $nome, $idAlvo);
                $stmt->execute();
                $duplicado = (bool) $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($duplicado) {
                    throw new RuntimeException('Já existe outro autor com este nome.');
                }

                if ($foto !== null) {
                    atualizarFotoGerenciarAutor($mysqli, $idAlvo, $nome, $biografia, $foto);
                } elseif ($removerFoto) {
                    $stmt = $mysqli->prepare('UPDATE autores SET nome = ?, biografia = ?, foto = NULL, foto_tipo = NULL WHERE id = ?');
                    $stmt->bind_param('ssi', $nome, $biografia, $idAlvo);
                    try {
                        $stmt->execute();
                    } finally {
                        $stmt->close();
                    }
                } else {
                    $stmt = $mysqli->prepare('UPDATE autores SET nome = ?, biografia = ? WHERE id = ?');
                    $stmt->bind_param('ssi', $nome, $biografia, $idAlvo);
                    try {
                        $stmt->execute();
                    } finally {
                        $stmt->close();
                    }
                }

                // Mantém o slug: links antigos e links de newsletter continuam válidos.
                $_SESSION['flash_gerenciar_autores'] = ['tipo' => 'sucesso', 'texto' => 'Dados do autor atualizados com sucesso.'];
                $_SESSION['csrf_gerenciar_autores'] = bin2hex(random_bytes(32));
                header('Location: gerenciarAutores.php?editar=' . $idAlvo, true, 303);
                exit;
            } catch (RuntimeException $ex) {
                $erro = $ex->getMessage();
            } catch (mysqli_sql_exception $ex) {
                error_log('Falha SQL na edição do autor ' . $idAlvo . ': ' . $ex->getMessage());
                $erro = (int) $ex->getCode() === 1062
                    ? 'Já existe um autor com este nome.'
                    : 'Não foi possível atualizar o autor no banco de dados.';
            } catch (Throwable $ex) {
                error_log('Falha na edição do autor ' . $idAlvo . ': ' . $ex->getMessage());
                $erro = 'Não foi possível atualizar este autor.';
            }
        }
    } elseif ($acao === 'excluir') {
        $transacao = false;
        try {
            $mysqli->begin_transaction();
            $transacao = true;

            $stmt = $mysqli->prepare('SELECT id, nome, slug FROM autores WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->bind_param('i', $idAlvo);
            $stmt->execute();
            $autor = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$autor) {
                throw new RuntimeException('O autor já foi excluído ou não foi encontrado.');
            }
            if ((string) $autor['slug'] === 'indefinido') {
                throw new RuntimeException('O registro técnico "Indefinido" não pode ser excluído.');
            }

            $stmt = $mysqli->prepare('SELECT COUNT(*) AS total FROM livro WHERE ' . $condicaoLivro);
            if ($possuiIdAutor) {
                $stmt->bind_param('ii', $idAlvo, $idAlvo);
            } else {
                $stmt->bind_param('i', $idAlvo);
            }
            $stmt->execute();
            $totalLivros = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
            $stmt->close();
            // Livros com autoria original são transferidos para o registro
            // reservado "Indefinido" na mesma transação, sem apagar publicações.
            // A transferência acontece DEPOIS das verificações de newsletter.

            if ($newsletterAutoresInstalada) {
                // Se o SMTP está processando o autor, não exclui até a situação ser resolvida.
                $stmt = $mysqli->prepare(
                    "SELECT COUNT(*) AS total FROM newsletter_autor_envios AS e
                     JOIN newsletter_autor_campanhas AS c ON c.id = e.id_campanha
                     WHERE c.id_autor = ? AND e.status = 'ENVIANDO'"
                );
                $stmt->bind_param('i', $idAlvo);
                $stmt->execute();
                $emEnvio = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
                $stmt->close();
                if ($emEnvio > 0) {
                    throw new RuntimeException('Há newsletter(s) deste autor com envio em andamento ou resultado incerto. Confira a fila antes de excluir.');
                }

                // Preserva campanhas já enviadas e seus tokens de descadastramento.
                $stmt = $mysqli->prepare(
                    "UPDATE newsletter_autor_envios AS e
                     JOIN newsletter_autor_campanhas AS c ON c.id = e.id_campanha
                     SET e.status = 'CANCELADO', e.reservado_em = NULL,
                         e.proxima_tentativa_em = NULL
                     WHERE c.id_autor = ? AND e.status IN ('PENDENTE', 'ERRO')"
                );
                $stmt->bind_param('i', $idAlvo);
                $stmt->execute();
                $stmt->close();
            }

            if ($totalLivros > 0) {
                $idIndefinido = bricoObterAutorIndefinido($mysqli);
                if ($idIndefinido === $idAlvo) {
                    throw new RuntimeException('Não é permitido excluir o autor indefinido.');
                }

                // Como ambas as colunas são referências de autor em versões
                // diferentes do banco, sempre as mantemos sincronizadas.
                if ($possuiIdAutor) {
                    $stmt = $mysqli->prepare(
                        'UPDATE livro SET autor = ?, id_autor = ? WHERE autor = ? OR id_autor = ?'
                    );
                    $stmt->bind_param('iiii', $idIndefinido, $idIndefinido, $idAlvo, $idAlvo);
                } else {
                    $stmt = $mysqli->prepare('UPDATE livro SET autor = ? WHERE autor = ?');
                    $stmt->bind_param('ii', $idIndefinido, $idAlvo);
                }
                try {
                    $stmt->execute();
                } finally {
                    $stmt->close();
                }
            }

            $stmt = $mysqli->prepare('DELETE FROM autores WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $idAlvo);
            $stmt->execute();
            $afetados = $stmt->affected_rows;
            $stmt->close();
            if ($afetados !== 1) {
                throw new RuntimeException('O autor não pôde ser excluído.');
            }

            $mysqli->commit();
            $transacao = false;
            $_SESSION['flash_gerenciar_autores'] = [
                'tipo' => 'sucesso',
                'texto' => 'Autor excluído. ' . $totalLivros . ' livro(s) agora possuem autoria "Indefinido". Newsletters pendentes foram canceladas.'
            ];
            $_SESSION['csrf_gerenciar_autores'] = bin2hex(random_bytes(32));
            header('Location: gerenciarAutores.php', true, 303);
            exit;
        } catch (Throwable $ex) {
            if ($transacao) {
                try {
                    $mysqli->rollback();
                } catch (Throwable $ignorado) {
                }
            }
            if ($ex instanceof RuntimeException) {
                $erro = $ex->getMessage();
            } else {
                error_log('Falha ao excluir autor ' . $idAlvo . ': ' . $ex->getMessage());
                $erro = 'Não foi possível excluir este autor. Verifique vínculos ou restrições do banco.';
            }
        }
    }
}

// Dados completos apenas do autor que está sendo editado.
if ($editarId > 0) {
    try {
        $stmt = $mysqli->prepare(
            "SELECT id, nome, slug, biografia,
              CASE WHEN foto IS NOT NULL AND OCTET_LENGTH(foto) > 0 THEN 1 ELSE 0 END AS tem_foto
             FROM autores WHERE id = ? AND slug <> 'indefinido' LIMIT 1"
        );
        $stmt->bind_param('i', $editarId);
        $stmt->execute();
        $registro = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($registro) {
            $camposEdicao = array_merge($registro, $camposEdicao ?? []);
        } else {
            $editarId = 0;
            $camposEdicao = null;
            if ($erro === '') {
                $erro = 'Autor não encontrado.';
            }
        }
    } catch (Throwable $ex) {
        error_log('Erro ao carregar edição de autor: ' . $ex->getMessage());
        $erro = 'Não foi possível carregar os dados do autor.';
    }
}

$autores = [];
try {
    $condicaoLista = $possuiIdAutor
        ? '(l.autor = a.id OR l.id_autor = a.id)'
        : 'l.autor = a.id';
    $resultado = $mysqli->query(
        'SELECT a.id, a.nome, a.slug,
         CASE WHEN a.foto IS NOT NULL AND OCTET_LENGTH(a.foto) > 0 THEN 1 ELSE 0 END AS tem_foto,
         (SELECT COUNT(*) FROM livro AS l WHERE ' . $condicaoLista . ') AS total_livros
         FROM autores AS a WHERE a.slug <> \'indefinido\' ORDER BY a.nome ASC, a.id ASC'
    );
    while ($linha = $resultado->fetch_assoc()) {
        $autores[] = $linha;
    }
    $resultado->free();
} catch (Throwable $ex) {
    error_log('Falha ao listar autores no gerenciamento: ' . $ex->getMessage());
    $erro = 'Não foi possível consultar a lista de autores.';
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#faf6ec">
    <title>Gerenciar autores — Editora Bricô</title>
    <link rel="icon" href="../../faviconPreto.png" type="image/png" media="(prefers-color-scheme: light)">
    <link rel="icon" href="../../faviconBranco.png" type="image/png" media="(prefers-color-scheme: dark)">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="header-index-admin.css?v=3">
    <link rel="stylesheet" href="gerenciarAutores.css?v=1">
</head>
<body class="pagina-admin gerenciar-autores-pagina" id="topo-pagina">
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
        <span class="login-header">olá, <?= eGerenciarAutor(mascararEmailGerenciarAutor((string) ($_SESSION['email'] ?? ''))) ?></span>
        <a href="admin.php" class="login-header">painel</a>
        <?php require __DIR__ . '/../login/botaoSair.php'; ?>
    </div>
</header>
<main class="admin-container admin-conteudo autores-gerenciamento" id="conteudo">
    <div class="admin-retorno"><a href="admin.php" class="voltar-header">← voltar ao painel</a></div>
    <section class="admin-intro" aria-labelledby="titulo-gerenciar-autores">
        <span class="admin-label">administração / catálogo / autores</span>
        <div class="intro-flex">
            <div>
                <h1 id="titulo-gerenciar-autores">gerenciar <em>autores.</em></h1>
                <p>Atualize os autores e exclua cadastros quando necessário. Os livros vinculados passam automaticamente para autoria indefinida.</p>
            </div>
            <span class="edicao" aria-hidden="true">BRICÔ. / AUTORIAS</span>
        </div>
    </section>

    <?php if ($erro !== ''): ?>
        <div class="autores-aviso autores-aviso-erro" role="alert"><?= eGerenciarAutor($erro) ?></div>
    <?php endif; ?>
    <?php if (is_array($aviso)): ?>
        <div class="autores-aviso <?= ($aviso['tipo'] ?? '') === 'sucesso' ? 'autores-aviso-sucesso' : 'autores-aviso-erro' ?>" role="status">
            <?= eGerenciarAutor($aviso['texto'] ?? '') ?>
        </div>
    <?php endif; ?>

    <?php if ($camposEdicao !== null && $editarId > 0): ?>
        <section class="autores-edicao" aria-labelledby="titulo-editar-autor">
            <div class="autores-secao-topo">
                <div><span class="admin-label">edição / autor #<?= $editarId ?></span><h2 id="titulo-editar-autor">editar informações<span>.</span></h2></div>
                <a class="autores-link-simples" href="gerenciarAutores.php">fechar edição ×</a>
            </div>
            <div class="autores-edicao-grid">
                <form method="post" action="gerenciarAutores.php?editar=<?= $editarId ?>" enctype="multipart/form-data" class="autores-form-edicao">
                    <input type="hidden" name="csrf_token" value="<?= eGerenciarAutor($csrf) ?>">
                    <input type="hidden" name="acao" value="editar">
                    <input type="hidden" name="id_autor" value="<?= $editarId ?>">

                    <label for="editar-nome">nome completo *</label>
                    <input id="editar-nome" type="text" name="nome" value="<?= eGerenciarAutor($camposEdicao['nome']) ?>" minlength="2" maxlength="255" required>

                    <label for="editar-slug">identificador do perfil</label>
                    <input id="editar-slug" value="<?= eGerenciarAutor($camposEdicao['slug']) ?>" readonly>
                    <small class="autores-ajuda">O identificador é mantido para preservar links já publicados.</small>

                    <label for="editar-bio">biografia</label>
                    <textarea id="editar-bio" name="biografia" rows="7" placeholder="Trajetória, obras e apresentação do autor..."><?= eGerenciarAutor($camposEdicao['biografia']) ?></textarea>

                    <label for="editar-foto">substituir fotografia (opcional)</label>
                    <input id="editar-foto" type="file" name="foto" accept="image/jpeg,image/png,image/webp">
                    <small class="autores-ajuda">JPG, PNG ou WEBP · até 5 MB. Deixe vazio para manter a imagem atual.</small>
                    <?php if ((int) ($camposEdicao['tem_foto'] ?? 0) === 1): ?>
                        <label class="autores-checkbox" for="remover-foto">
                            <input type="checkbox" id="remover-foto" name="remover_foto" value="1">
                            <span>remover fotografia atual</span>
                        </label>
                    <?php endif; ?>
                    <div class="autores-form-acoes">
                        <a class="autores-botao-secundario" href="gerenciarAutores.php">cancelar</a>
                        <button class="autores-botao-principal" type="submit">salvar alterações →</button>
                    </div>
                </form>
                <aside class="autores-retrato-edicao">
                    <span class="autores-tag">PERFIL / <?= $editarId ?></span>
                    <?php if ((int) ($camposEdicao['tem_foto'] ?? 0) === 1): ?>
                        <img src="../../Backend/fotoAutor.php?id=<?= $editarId ?>&amp;v=<?= time() ?>" alt="Fotografia atual de <?= eGerenciarAutor($camposEdicao['nome']) ?>">
                    <?php else: ?>
                        <div class="autores-sem-foto autores-sem-foto-grande" aria-hidden="true">b.</div>
                    <?php endif; ?>
                    <strong><?= eGerenciarAutor($camposEdicao['nome']) ?></strong>
                    <a href="../autores/autor.php?slug=<?= rawurlencode((string) $camposEdicao['slug']) ?>" target="_blank" rel="noopener">ver perfil público ↗</a>
                </aside>
            </div>
        </section>
    <?php endif; ?>

    <section class="autores-listagem" aria-labelledby="titulo-autores-lista">
        <div class="autores-secao-topo">
            <div><span class="admin-label">catálogo editorial</span><h2 id="titulo-autores-lista">autores cadastrados<span>.</span></h2></div>
            <a class="autores-botao-principal autores-adicionar" href="cadastrarAutor.php">+ cadastrar autor</a>
        </div>
        <div class="autores-filtros">
            <label for="buscar-autor">buscar no catálogo</label>
            <input id="buscar-autor" type="search" placeholder="Digite o nome do autor..." autocomplete="off">
            <span id="contagem-autores"><?= count($autores) ?> autor(es)</span>
        </div>
        <?php if (!$autores): ?>
            <div class="autores-vazio">Nenhum autor cadastrado. <a href="cadastrarAutor.php">Cadastrar o primeiro autor ↗</a></div>
        <?php else: ?>
            <div class="autores-lista" id="lista-autores">
                <?php foreach ($autores as $autor): ?>
                    <article class="autores-item" data-nome="<?= eGerenciarAutor((string) $autor['nome']) ?>">
                        <div class="autores-avatar">
                            <?php if ((int) $autor['tem_foto'] === 1): ?>
                                <img src="../../Backend/fotoAutor.php?id=<?= (int) $autor['id'] ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <span class="autores-sem-foto" aria-hidden="true">b.</span>
                            <?php endif; ?>
                        </div>
                        <div class="autores-dados">
                            <span class="autores-id">AUTOR #<?= (int) $autor['id'] ?></span>
                            <h3><?= eGerenciarAutor((string) $autor['nome']) ?></h3>
                            <div class="autores-meta">
                                <span><?= (int) $autor['total_livros'] ?> livro(s) vinculado(s)</span>
                                <span>·</span>
                                <span>/<?= eGerenciarAutor((string) $autor['slug']) ?></span>
                            </div>
                        </div>
                        <div class="autores-item-acoes">
                            <a class="autores-acessar" href="../autores/autor.php?slug=<?= rawurlencode((string) $autor['slug']) ?>" target="_blank" rel="noopener">ver perfil ↗</a>
                            <a class="autores-editar" href="gerenciarAutores.php?editar=<?= (int) $autor['id'] ?>#titulo-editar-autor">editar</a>
                            <form method="post" action="gerenciarAutores.php" class="form-excluir-autor" data-nome="<?= eGerenciarAutor((string) $autor['nome']) ?>" data-livros="<?= (int) $autor['total_livros'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= eGerenciarAutor($csrf) ?>">
                                    <input type="hidden" name="acao" value="excluir">
                                    <input type="hidden" name="id_autor" value="<?= (int) $autor['id'] ?>">
                                    <button type="submit" class="autores-excluir">excluir</button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <p id="autores-sem-resultados" class="autores-vazio" hidden>Nenhum autor encontrado com essa busca.</p>
        <?php endif; ?>
    </section>
    <div class="admin-rodape-conteudo">
        <span>EDITORA BRICÔ. / GESTÃO EDITORIAL</span>
        <a href="admin.php">voltar ao painel ↗</a>
    </div>
</main>
<script>
(() => {
    const campoBusca = document.getElementById('buscar-autor');
    const itens = [...document.querySelectorAll('.autores-item')];
    const contagem = document.getElementById('contagem-autores');
    const vazio = document.getElementById('autores-sem-resultados');
    if (campoBusca) {
        campoBusca.addEventListener('input', () => {
            const busca = campoBusca.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
            let encontrados = 0;
            for (const item of itens) {
                const nome = (item.dataset.nome || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
                const mostrar = nome.includes(busca);
                item.hidden = !mostrar;
                if (mostrar) encontrados++;
            }
            if (contagem) contagem.textContent = `${encontrados} autor(es)`;
            if (vazio) vazio.hidden = encontrados !== 0;
        });
    }
    document.querySelectorAll('.form-excluir-autor').forEach(form => {
        form.addEventListener('submit', evento => {
            const nome = form.dataset.nome || 'este autor';
            const livros = Number(form.dataset.livros || 0);
            const aviso = livros > 0
                ? `\n\n${livros} livro(s) terão a autoria alterada para \"Indefinido\". Nenhum livro será excluído.`
                : '\n\nEste autor não possui livros vinculados.';
            if (!window.confirm(`Excluir definitivamente ${nome}?${aviso}\n\nEsta ação não pode ser desfeita.`)) {
                evento.preventDefault();
            }
        });
    });
    const foto = document.getElementById('editar-foto');
    const remover = document.getElementById('remover-foto');
    if (foto && remover) {
        foto.addEventListener('change', () => { if (foto.files.length) remover.checked = false; });
        remover.addEventListener('change', () => { if (remover.checked) foto.value = ''; });
    }
})();
</script>
</body>
</html>
