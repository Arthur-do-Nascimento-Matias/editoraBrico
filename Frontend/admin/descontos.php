<?php

declare(strict_types=1);

session_start();

header('Cache-Control: private, no-store');

header('X-Content-Type-Options: nosniff');



if (empty($_SESSION['id'])) {

    header('Location: ../login/login.php');

    exit;

}

require_once __DIR__ . '/../../Backend/conexao.php';

require_once __DIR__ . '/../../Backend/descontos.php';
require_once __DIR__ . '/../../Backend/newsletterPromocoes.php';



function eDesconto($texto): string {

    return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

}

function mascararEmail(string $email): string {

    $partes = explode('@', trim($email), 2);

    if (count($partes) !== 2 || !$partes[0] || !$partes[1]) return '***';

    $n = preg_split('//u', $partes[0], -1, PREG_SPLIT_NO_EMPTY);

    if (!$n) return '***';

    return implode('', array_slice($n, 0, min(4, (int) floor(count($n) / 2)))) . '***@' . $partes[1];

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



if (empty($_SESSION['csrf_descontos'])) {

    $_SESSION['csrf_descontos'] = bin2hex(random_bytes(32));

}

$erro = '';

$valoresEnviados = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {

    $token = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals((string) $_SESSION['csrf_descontos'], $token)) {

        http_response_code(403);

        $erro = 'Sessão inválida. Atualize a página e tente novamente.';

    } else {

        $idLivro = filter_var($_POST['id_livro'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $acao = (string) ($_POST['acao'] ?? 'salvar');

        $entrada = trim((string) ($_POST['percentual'] ?? ''));

        $entrada = str_replace(',', '.', $entrada);



        // O motivo identifica a campanha na vitrine (ex.: Pré-venda, Black Friday).

        $motivo = trim((string) ($_POST['motivo_desconto'] ?? ''));

        $motivo = preg_replace('/\s+/u', ' ', $motivo) ?? $motivo;

        if ($acao === 'remover') {

            $entrada = '0';

            $motivo = '';

        }

        if (is_int($idLivro)) {

            $valoresEnviados[$idLivro] = ['percentual' => $entrada, 'motivo' => $motivo];

        }

        if (!is_int($idLivro) || !in_array($acao, ['salvar', 'remover'], true)

            || !preg_match('/^(?:0|[1-9][0-9]?)(?:\.[0-9]{1,2})?$/D', $entrada)

            || (float) $entrada >= 100) {

            $erro = 'Informe um desconto de 0 a 99,99%, com até duas casas decimais.';

        } elseif ((float) $entrada > 0 && $motivo === '') {

            $erro = 'Informe o motivo do desconto, como Pré-venda ou Black Friday.';

        } elseif ((function_exists('mb_strlen') ? mb_strlen($motivo, 'UTF-8') : count(preg_split('//u', $motivo, -1, PREG_SPLIT_NO_EMPTY) ?: [])) > 80) {

            $erro = 'O motivo do desconto deve ter no máximo 80 caracteres.';

        } else {

            $percentual = round((float) $entrada, 2);

            $mysqli->begin_transaction();

            try {

                $stmt = $mysqli->prepare('SELECT preco, desconto_percentual, motivo_desconto FROM livro WHERE id = ? FOR UPDATE');

                $stmt->bind_param('i', $idLivro);

                $stmt->execute();

                $livro = $stmt->get_result()->fetch_assoc();

                $stmt->close();

                if (!$livro) throw new RuntimeException('Livro não encontrado.');

                if ($percentual > 0 && bricoPrecoComDescontoCentavos($livro['preco'], $percentual) < 1) {

                    throw new RuntimeException('O desconto deixaria o preço abaixo de R$ 0,01.');

                }

                // Remover o desconto também remove a identificação da campanha.

                $motivoGravar = $percentual > 0 ? $motivo : null;

                $stmt = $mysqli->prepare('UPDATE livro SET desconto_percentual = ?, motivo_desconto = ? WHERE id = ?');

                $stmt->bind_param('dsi', $percentual, $motivoGravar, $idLivro);

                $stmt->execute();

                $stmt->close();

                // Não altera campanhas em fila quando os valores são iguais.
                $percentualAnterior = round((float) ($livro['desconto_percentual'] ?? 0), 2);
                $motivoAnterior = trim((string) ($livro['motivo_desconto'] ?? ''));
                $alterouOferta = abs($percentual - $percentualAnterior) >= 0.005
                    || $motivoAnterior !== (string) ($motivoGravar ?? '');

                if ($alterouOferta) {
                    // Uma oferta editada ou removida não deve deixar e-mails antigos pendentes.
                    cancelarNewslettersPromocaoPendentes($mysqli, (int) $idLivro);

                    // Novo desconto (0 -> positivo) ou aumento real da porcentagem.
                    // Não dispara outra campanha em simples edição de texto ou redução.
                    if ($percentual > 0 && $percentual > $percentualAnterior + 0.005) {
                        agendarNewsletterPromocao(
                            $mysqli,
                            (int) $idLivro,
                            (string) $livro['preco'],
                            $percentual,
                            (string) $motivoGravar
                        );
                    }
                }

                $mysqli->commit();

                $_SESSION['feedback_descontos'] = $percentual > 0 ? 'Desconto atualizado com sucesso!' : 'Desconto removido com sucesso!';

                header('Location: descontos.php', true, 303);

                exit;

            } catch (Throwable $ex) {

                $mysqli->rollback();

                error_log('Falha no desconto do livro ' . $idLivro . ': ' . $ex->getMessage());

                $erro = $ex instanceof RuntimeException ? $ex->getMessage() : 'Não foi possível salvar o desconto. Confira a migração SQL.';

            }

        }

    }

}



$feedback = (string) ($_SESSION['feedback_descontos'] ?? '');

unset($_SESSION['feedback_descontos']);

$livros = [];

try {

    $resultado = $mysqli->query('SELECT id, titulo, autor, preco, desconto_percentual, motivo_desconto, estoque FROM livro ORDER BY id DESC');

    while ($linha = $resultado->fetch_assoc()) $livros[] = $linha;

    $resultado->free();

} catch (Throwable $ex) {

    error_log('Falha ao listar descontos: ' . $ex->getMessage());

    $erro = 'Não foi possível carregar os livros. Execute Backend/migrar_motivo_desconto.sql no banco de dados.';

}

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1">

<meta name="theme-color" content="#faf6ec">

<title>Gerenciar descontos — Editora Bricô</title>

<link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">

<link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">

<link rel="preconnect" href="https://fonts.googleapis.com">

<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">

<link rel="stylesheet" href="admin.css">

<link rel="stylesheet" href="header-index-admin.css?v=3">

<link rel="stylesheet" href="descontos.css?v=1">

</head>

<body class="pagina-admin pagina-descontos" id="topo-pagina">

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

<main class="admin-container admin-conteudo" id="conteudo">

    <div class="admin-retorno"><a href="admin.php" class="voltar-header">← voltar ao painel</a></div>

    <section class="admin-intro">

        <span class="admin-label">administração / catálogo / promoções</span>

        <div class="intro-flex">

            <div>

                <h1>gerenciar <em>descontos.</em></h1>

                <p>Defina o percentual e identifique a campanha (pré-venda, Black Friday e outras). Ambos aparecerão no site; o preço promocional continua válido no checkout e no Pix.</p>

            </div>

            <span class="edicao" aria-hidden="true">BRICÔ. / OFERTAS</span>

        </div>

    </section>

    <?php if ($erro !== ''): ?><div class="descontos-aviso erro" role="alert"><?= eDesconto($erro) ?></div><?php endif; ?>

    <?php if ($feedback !== ''): ?><div class="descontos-aviso sucesso" role="status"><?= eDesconto($feedback) ?></div><?php endif; ?>

    <div class="menu-cabecalho"><h2>livros do catálogo</h2><span><?= count($livros) ?> PUBLICAÇÕES</span></div>

    <div class="descontos-lista">

        <?php foreach ($livros as $livro): ?>

            <?php

                $percent = (float) $livro['desconto_percentual'];

                $preco = (float) $livro['preco'];

                $emOferta = bricoTemDesconto($preco, $percent);

            ?>

            <article class="descontos-livro">

                <div class="descontos-capa">

                    <img src="../../Backend/capa.php?id=<?= (int) $livro['id'] ?>" alt="Capa de <?= eDesconto($livro['titulo']) ?>" loading="lazy">

                    <?php if ($emOferta): ?><span class="descontos-badge">−<?= eDesconto(bricoTextoDesconto($percent)) ?>%</span><?php endif; ?>

                </div>

                <div class="descontos-info">

                    <span class="descontos-id">LIVRO #<?= (int) $livro['id'] ?> · ESTOQUE <?= (int) $livro['estoque'] ?></span>

                    <h3><?= eDesconto($livro['titulo']) ?></h3>

                    <p><?= eDesconto($livro['autor']) ?></p>

                    <?php if ($emOferta && trim((string) ($livro['motivo_desconto'] ?? '')) !== ''): ?>

                        <span class="descontos-motivo-atual"><?= eDesconto($livro['motivo_desconto']) ?></span>

                    <?php endif; ?>

                    <div class="descontos-precos">

                        <?php if ($emOferta): ?><s>R$ <?= number_format($preco, 2, ',', '.') ?></s><?php endif; ?>

                        <strong>R$ <?= number_format(bricoPrecoComDesconto($preco, $percent), 2, ',', '.') ?></strong>

                    </div>

                </div>

                <form class="descontos-form" method="post" action="descontos.php">

                    <input type="hidden" name="csrf_token" value="<?= eDesconto($_SESSION['csrf_descontos']) ?>">

                    <input type="hidden" name="id_livro" value="<?= (int) $livro['id'] ?>">

                    <label for="percent_<?= (int) $livro['id'] ?>">desconto (%)</label>

                    <div class="descontos-campo">

                        <input id="percent_<?= (int) $livro['id'] ?>" name="percentual" type="number" step="0.01" min="0" max="99.99" value="<?= eDesconto($valoresEnviados[(int) $livro['id']]['percentual'] ?? number_format($percent, 2, '.', '')) ?>" required>

                        <span>%</span>

                    </div>

                    <label for="motivo_<?= (int) $livro['id'] ?>">motivo do desconto</label>

                    <input

                        class="descontos-input-motivo"

                        id="motivo_<?= (int) $livro['id'] ?>"

                        name="motivo_desconto"

                        type="text"

                        maxlength="80"

                        placeholder="Ex.: Pré-venda, Black Friday"

                        value="<?= eDesconto($valoresEnviados[(int) $livro['id']]['motivo'] ?? ($livro['motivo_desconto'] ?? '')) ?>"

                        aria-describedby="motivo_ajuda_<?= (int) $livro['id'] ?>"

                    >

                    <small class="descontos-motivo-ajuda" id="motivo_ajuda_<?= (int) $livro['id'] ?>">Obrigatório para uma promoção ativa.</small>

                    <div class="descontos-botoes">

                        <button type="submit" name="acao" value="salvar">salvar desconto ↗</button>

                        <?php if ($percent > 0): ?><button type="submit" name="acao" value="remover" class="descontos-remover" formnovalidate>remover</button><?php endif; ?>

                    </div>

                </form>

            </article>

        <?php endforeach; ?>

        <?php if (!$livros && !$erro): ?><p class="descontos-vazio">Nenhum livro cadastrado ainda.</p><?php endif; ?>

    </div>

    <div class="admin-rodape-conteudo"><span>ALTERAÇÕES REFLETIDAS NO SITE APÓS SALVAR</span><br><a href="../../index.php#livros">ver vitrine ↗</a></div>

</main>

</body>

</html>
