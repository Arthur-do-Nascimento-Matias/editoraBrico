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

try {
    $stmtLivros = $mysqli->prepare(
        'SELECT id, titulo, autor, preco FROM livro ORDER BY id DESC'
    );
    $stmtLivros->execute();
    $resultadoLivros = $stmtLivros->get_result();

    while ($livro = $resultadoLivros->fetch_assoc()) {
        $livros[] = $livro;
    }

    $stmtLivros->close();
} catch (Throwable $erro) {
    $erroListagem = true;
    error_log('Erro ao listar livros: ' . $erro->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#faf6ec">
    <title>Gerenciar livros — Editora Brico</title>
    <link rel="stylesheet" href="excluirLivro.css">
    <link rel="icon" type="image/png" href="../../faviconPreto.png" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" href="../../faviconBranco.png" media="(prefers-color-scheme: dark)">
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
    </style>
</head>
<body id="topo-pagina" class="pagina-admin">
    <header class="header">
        <div class="logo-header">
            <a href="../../index.php" aria-label="Editora Brico — início">
                <img src="../../isotipoPreto.png" alt="Editora Brico" draggable="false">
                <div class="logo-header-text">
                    <strong>bricô.</strong>
                    <span>editora</span>
                </div>
            </a>
        </div>

        <nav class="menu-principal" aria-label="Navegação principal">
            <a href="../../index.php#livros">livros</a>
            <a href="../sobrenos/sobreNos.php">sobre</a>
            <a href="../../index.php#contato">contato</a>
            <a href="../pedidos/meusPedidos.php">Meus pedidos</a>
        </nav>

        <div class="header-direita">
            <span class="login-header">olá, <?= e(mascararEmail((string) ($_SESSION['email'] ?? ''))) ?></span>
            <a href="admin.php" class="login-header">painel</a>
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
                <p>Cadastre e exclua livros da Editora Brico.</p>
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
                    <article class="livro">
                        <div class="informacoes">
                            <span class="id">#<?= (int) $livro['id'] ?></span>
                            <h2><?= e($livro['titulo']) ?></h2>
                            <p class="autor"><?= e($livro['autor']) ?></p>
                            <span class="preco">
                                <?= $livro['preco'] === null
                                    ? 'Preço não informado'
                                    : 'R$ ' . number_format((float) $livro['preco'], 2, ',', '.') ?>
                            </span>
                        </div>
                        <form action="excluirLivro.php" method="POST" onsubmit="return confirmarExclusao();">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="id" value="<?= (int) $livro['id'] ?>">
                            <button type="submit" class="botaoExcluir">Excluir</button>
                        </form>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>

        <div class="acoes-lista">
            <a href="cadastrarLivro.php" class="botao">+ Cadastrar novo livro</a>
            <a href="../../index.php" class="linkInicio">Página inicial</a>
        </div>
    </main>

    <footer class="rodape-site" id="contato">
        <div class="rodape-superior">
            <div class="rodape-coluna">
                <span class="rodape-titulo">navegue</span>
                <a href="../../index.php#livros">livros</a>
                <a href="../sobrenos/sobreNos.php">sobre</a>
                <a href="../../index.php#contato">contato</a>
                <a href="../pedidos/meusPedidos.php">meus pedidos</a>
            </div>
            <div class="rodape-coluna">
                <span class="rodape-titulo">administração</span>
                <a href="admin.php">painel</a>
                <a href="cadastrarLivro.php">cadastrar livro</a>
                <a href="excluirLivro.php">gerenciar livros</a>
                <a href="compras.php">compras</a>
            </div>
            <a href="#topo-pagina" class="rodape-voltar">voltar ao topo ↑</a>
        </div>
        <div class="rodape-marca">
            <img src="../../logoBranco.png" alt="Editora Brico" loading="lazy">
        </div>
        <div class="rodape-final">
            <span>© <?= date('Y') ?> bricô. editora</span>
            <span>todos os direitos reservados</span>
        </div>
    </footer>

    <script>
        function confirmarExclusao() {
            return confirm('Tem certeza que deseja excluir este livro?\n\nEssa ação não poderá ser desfeita.');
        }
    </script>
</body>
</html>
