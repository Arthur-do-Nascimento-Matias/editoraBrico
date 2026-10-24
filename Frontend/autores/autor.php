<?php

declare(strict_types=1);

/* Perfil individual: dados, biografia e fotografia vêm de autores. */

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

require_once __DIR__ . '/../../Backend/conexao.php';

function escaparPerfil($valor): string

{

    return htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

}

function mascararEmailPerfil(string $email): string

{

    $partes = explode('@', trim($email), 2);

    if (count($partes) !== 2 || $partes[0] === '' || $partes[1] === '') return '***';

    [$nome, $dominio] = $partes;

    $caracteres = preg_split('//u', $nome, -1, PREG_SPLIT_NO_EMPTY);

    if (!$caracteres) return '***';

    $visiveis = min(4, (int) floor(count($caracteres) / 2));

    return implode('', array_slice($caracteres, 0, $visiveis)) . '***@' . $dominio;

}

$slug = $_GET['slug'] ?? null;

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

if (!is_string($slug) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || strlen($slug) > 255) {

    $slug = null;

}

if ($slug === null && (!$id || $id < 1)) {

    http_response_code(404);

    exit('Autor não encontrado. <a href="autores.php">Voltar aos autores</a>.');

}

try {

    if ($slug !== null) {

        $stmt = $mysqli->prepare(

            'SELECT id, nome, slug, biografia,

                    CASE WHEN foto IS NOT NULL AND OCTET_LENGTH(foto) > 0 THEN 1 ELSE 0 END AS tem_foto

             FROM autores WHERE slug = ? LIMIT 1'

        );

        if (!$stmt) throw new RuntimeException('Não foi possível consultar o autor.');

        $stmt->bind_param('s', $slug);

    } else {

        $stmt = $mysqli->prepare(

            'SELECT id, nome, slug, biografia,

                    CASE WHEN foto IS NOT NULL AND OCTET_LENGTH(foto) > 0 THEN 1 ELSE 0 END AS tem_foto

             FROM autores WHERE id = ? LIMIT 1'

        );

        if (!$stmt) throw new RuntimeException('Não foi possível consultar o autor.');

        $stmt->bind_param('i', $id);

    }

    $stmt->execute();

    $perfil = $stmt->get_result()->fetch_assoc();

    $stmt->close();

} catch (Throwable $erro) {

    error_log('Falha ao abrir perfil do autor: ' . $erro->getMessage());

    http_response_code(500);

    exit('Não foi possível carregar o autor agora.');

}

if (!$perfil) {

    http_response_code(404);

    exit('Autor não encontrado. <a href="autores.php">Voltar aos autores</a>.');

}

$perfil['foto'] = '../../Backend/fotoAutor.php?id=' . (int) $perfil['id'];

$livros = [];

$erroConsulta = false;

try {

    $coluna = $mysqli->query("SHOW COLUMNS FROM livro LIKE 'id_autor'");
    $possuiIdAutor = $coluna && $coluna->num_rows > 0;
    if ($coluna) $coluna->free();

    $idAutor = (int) $perfil['id'];
    $idAutorTexto = (string) $idAutor;
    $nomeAutor = trim((string) $perfil['nome']);

    if ($possuiIdAutor) {
        // Vínculo atual: id_autor. Cadastros antigos: autor guarda ID ou nome.
        $stmt = $mysqli->prepare(
            'SELECT id, titulo, chamadaEditorial FROM livro
             WHERE id_autor = ?
                OR (
                    (id_autor IS NULL OR id_autor = 0)
                    AND (
                        TRIM(autor) = ?
                        OR LOWER(TRIM(autor)) = LOWER(?)
                    )
                )
             ORDER BY id DESC'
        );
        if (!$stmt) throw new RuntimeException('Não foi possível consultar as publicações.');
        $stmt->bind_param('iss', $idAutor, $idAutorTexto, $nomeAutor);
    } else {
        // Sem coluna id_autor: livro.autor pode guardar ID ou nome.
        $stmt = $mysqli->prepare(
            'SELECT id, titulo, chamadaEditorial FROM livro
             WHERE TRIM(autor) = ?
                OR LOWER(TRIM(autor)) = LOWER(?)
             ORDER BY id DESC'
        );
        if (!$stmt) throw new RuntimeException('Não foi possível consultar as publicações.');
        $stmt->bind_param('ss', $idAutorTexto, $nomeAutor);
    }

    if (!$stmt) throw new RuntimeException('Não foi possível consultar as publicações.');

    $stmt->execute();

    $resultado = $stmt->get_result();

    while ($registro = $resultado->fetch_assoc()) {

        $livros[] = [

            'id' => (int) $registro['id'],

            'titulo' => (string) $registro['titulo'],

            'chamada' => trim((string) ($registro['chamadaEditorial'] ?? '')),

        ];

    }

    $stmt->close();

} catch (Throwable $erro) {

    error_log('Falha ao consultar livros do autor: ' . $erro->getMessage());

    $erroConsulta = true;

}

$quantidadeLivros = count($livros);

$bio = trim((string) ($perfil['biografia'] ?? ''));

if ($bio === '') $bio = 'Biografia em breve.';

?>

<!DOCTYPE html>

<html lang="pt-br">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#faf6ec">

    <meta name="description" content="Conheça <?= escaparPerfil($perfil['nome']) ?> e suas obras na Editora Bricô.">

    <title><?= escaparPerfil($perfil['nome']) ?> | Autores — Bricô Editora</title>

    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">

    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">

    <!-- Cabeçalho e rodapé compartilham os estilos do index. -->

    <link rel="stylesheet" href="../../index.css?v=8">

    <link rel="stylesheet" href="autor.css?v=3">

</head>

<body id="topo" class="pagina-perfil-autor">

    <header class="header">

        <div class="logo-header">

            <a href="../../index.php" aria-label="Ir para o início da Editora Bricô">

                <img src="../imgs/isotipoPreto.png" alt="Editora Bricô" draggable="false">

            </a>

        </div>

        <nav class="menu-principal" aria-label="Navegação principal">

            <a href="../../index.php#livros">livros</a>

            <a href="../sobrenos/sobreNos.php">sobre</a>

            <a href="#contato">contato</a>

            <a href="../pedidos/meusPedidos.php">meus pedidos</a>

            <a href="autores.php" aria-current="page">autores</a>

        </nav>

        <div class="header-direita">

            <?php if (empty($_SESSION['id'])): ?>

                <a href="../login/login.php" class="login-header">entrar</a>

            <?php else: ?>

                <span class="login-header">olá, <?= escaparPerfil(mascararEmailPerfil((string) ($_SESSION['email'] ?? ''))) ?></span>

                <?php if ((int) ($_SESSION['adm'] ?? 0) === 1): ?>

                    <a href="../admin/admin.php" class="login-header">painel</a>

                <?php endif; ?>

            <?php endif; ?>

        </div>

    </header>

    <main class="perfil-main">

        <div class="perfil-container">

            <div class="perfil-topo">

                <h1>autores<span>.</span></h1>

                <a class="perfil-voltar" href="autores.php"><span aria-hidden="true">←</span> todos os autores</a>

            </div>

            <div class="perfil-divisor" aria-hidden="true"></div>

            <section class="perfil-grade" aria-labelledby="nome-autor">

                <div class="perfil-retrato">

                    <?php if ((bool) $perfil['tem_foto']): ?>

                        <img src="<?= escaparPerfil($perfil['foto']) ?>"

                             alt="Retrato de <?= escaparPerfil($perfil['nome']) ?>"

                             loading="eager" decoding="async">

                    <?php else: ?>

                        <div class="perfil-sem-retrato" role="img" aria-label="Autor sem fotografia cadastrada"><span>bricô.</span></div>

                    <?php endif; ?>

                </div>

                <div class="perfil-dados">

                    <div class="perfil-legenda"><span>autor</span><span class="perfil-regua" aria-hidden="true"></span></div>

                    <h2 id="nome-autor"><?= escaparPerfil($perfil['nome']) ?></h2>

                    <p class="perfil-bio"><?= nl2br(escaparPerfil($bio)) ?></p>

                    <div class="perfil-obras" aria-labelledby="titulo-publicacoes">

                        <h3 id="titulo-publicacoes">publicações <span>(<?= (int) $quantidadeLivros ?>)</span></h3>

                        <?php if ($erroConsulta): ?>

                            <p class="perfil-mensagem">Não foi possível carregar as publicações agora. Tente novamente mais tarde.</p>

                        <?php elseif (!$livros): ?>

                            <p class="perfil-mensagem">Em breve, novas publicações deste autor por aqui.</p>

                        <?php else: ?>

                            <div class="perfil-lista-livros">

                                <?php foreach ($livros as $livro): ?>

                                    <article class="perfil-livro">

                                        <a class="perfil-livro-capa" href="../comprar/comprar.php?id=<?= (int) $livro['id'] ?>" aria-label="Conhecer <?= escaparPerfil($livro['titulo']) ?>">

                                            <img src="../../Backend/capa.php?id=<?= (int) $livro['id'] ?>"

                                                 alt="Capa de <?= escaparPerfil($livro['titulo']) ?>"

                                                 loading="lazy" decoding="async">

                                        </a>

                                        <div class="perfil-livro-info">

                                            <a class="perfil-livro-titulo" href="../comprar/comprar.php?id=<?= (int) $livro['id'] ?>"><?= escaparPerfil($livro['titulo']) ?></a>

                                            <?php if ($livro['chamada'] !== ''): ?>

                                                <p class="perfil-livro-chamada"><?= escaparPerfil($livro['chamada']) ?></p>

                                            <?php endif; ?>

                                        </div>

                                        <a class="perfil-livro-seta" href="../comprar/comprar.php?id=<?= (int) $livro['id'] ?>" aria-label="Abrir livro <?= escaparPerfil($livro['titulo']) ?>">↗</a>

                                    </article>

                                <?php endforeach; ?>

                            </div>

                            <a class="perfil-conhecer" href="../comprar/comprar.php?id=<?= (int) $livros[0]['id'] ?>">conheça o livro <span aria-hidden="true">→</span></a>

                        <?php endif; ?>

                    </div>

                </div>

            </section>

        </div>

        <!-- Duas metades idênticas tornam o deslocamento de 50% contínuo, sem saltos. -->

        <section class="faixa" aria-label="Editora Bricô">

            <div class="faixa-conteudo" aria-hidden="true">

                <?php for ($volta = 0; $volta < 2; $volta++): ?>

                    <div class="faixa-metade">

                        <?php for ($i = 0; $i < 24; $i++): ?>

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
