<?php
session_start();

// Mesmo formato de e-mail utilizado no cabeçalho do index.php.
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
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sobre nós | Bricô Editora</title>

    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">
    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">

    <!-- CSS da página inicial: header, footer, faixa e responsividade. -->
    <link rel="stylesheet" href="../../index.css">
    <!-- Estilos exclusivos da página Sobre nós. -->
    <link rel="stylesheet" href="./sobreNos.css?v=3">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
</head>
<body class="pagina-sobre">
    <header class="header">
        <div class="logo-header">
            <a href="../../index.php">
                <img src="../imgs/isotipoPreto.png" alt="Editora Brico" draggable="false">
            </a>
        </div>

        <nav class="menu-principal" aria-label="Navegação principal">
            <a href="../../index.php#livros">livros</a>
            <a href="sobreNos.php" aria-current="page">sobre</a>
            <a href="../autores/autores.php">autores</a>
            <a href="../pedidos/meusPedidos.php">meus pedidos</a>
            <a href="#contato">contato</a>
        </nav>

        <div class="header-direita">
            <?php if (!isset($_SESSION['id'])): ?>
                <a href="../login/login.php" class="login-header">entrar</a>
            <?php else: ?>
                <span class="login-header">
                    olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION['email'] ?? '')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </span>
                <?php if (isset($_SESSION['adm']) && $_SESSION['adm'] == 1): ?>
                    <a href="../admin/admin.php" class="login-header">painel</a>
                <?php endif; ?>
                <?php require __DIR__ . '/../login/botaoSair.php'; ?>
            <?php endif; ?>
        </div>
    </header>

    <main>
        <!-- Título + apresentação -->
        <section class="sobre-topo">
            <h1>sobre nós</h1>

            <p class="sobre-apresentacao">
                <strong>Somos uma editora independente</strong>, dedicada à
                publicação e à divulgação de obras que valorizam a
                diversidade de ideias, a liberdade de pensamento e a
                produção intelectual e literária.
            </p>
        </section>

        <!-- Foto em largura total. Coloque a imagem em Frontend/imgs/sobreNosImg.jpg -->
      

        <!-- Manifesto -->
        <section class="sobre-manifesto">
            <h2>
                acreditamos no poder dos livros de provocar reflexões,
                ampliar horizontes e abrir caminhos para novas perspectivas.
            </h2>

            <p>
                Nosso propósito é dar espaço a vozes, ideias e narrativas
                que contribuam para enriquecer o diálogo cultural e o
                pensamento crítico.
            </p>

        </section>

        <!-- Contato -->
        <section class="sobre-contato" id="contato">
            <h2>entre em contato conosco. será um prazer conversar com você!</h2>

            <div class="sobre-contato-texto">
                <p>
                    Estamos à disposição para conversar com autores, leitores,
                    parceiros e todos aqueles que compartilham conosco o amor
                    pelos livros e pela cultura.
                </p>
                <p>
                    Problemas com o pedido, trocas, devoluções, ou apenas fale
                    conosco pelo
                    <a class="sobre-email" href="mailto:contato@bricoeditora.com.br">contato@bricoeditora.com.br</a>
                </p>

                <a class="sobre-botao" href="mailto:contato@bricoeditora.com.br">
                    contato <span aria-hidden="true">→</span>
                </a>
            </div>
        </section>

        <!-- Faixa em movimento contínuo (estilos no index.css) -->
        <section class="faixa" aria-label="Editora Bricô">
            <div class="faixa-trilho">
                <?php for ($copia = 0; $copia < 2; $copia++): ?>
                    <div class="faixa-conteudo" <?= $copia === 1 ? 'aria-hidden="true"' : '' ?>>
                        <?php for ($indice = 0; $indice < 14; $indice++): ?>
                            <span>editora bricô</span>
                            <b aria-hidden="true">✕</b>
                        <?php endfor; ?>
                    </div>
                <?php endfor; ?>
            </div>
        </section>
    </main>

    <footer>
        <div class="footer-superior">
            <div class="footer-coluna footer-navegacao">
                <span class="footer-titulo">navegue</span>
                <a href="../../index.php#livros">livros</a>
                <a href="sobreNos.php">sobre</a>
                <a href="../autores/autores.php">autores</a>
                <a href="../pedidos/meusPedidos.php">meus pedidos</a>
            </div>

            <div class="footer-coluna footer-atendimento">
                <span class="footer-titulo">atendimento</span>
                <a href="mailto:contato@bricoeditora.com.br">contato@bricoeditora.com.br</a>
            </div>

            <div class="footer-coluna footer-redes">
                <span class="footer-titulo">redes</span>
                <a href="#">instagram</a>
            </div>

            <a href="#" class="voltar-topo">voltar ao topo ↑</a>

            <div class="footer-logo">
                <div class="footer-logo-marca">
                    <img src="../imgs/logoBranco.png" alt="Bricô Editora" draggable="false">
                </div>
            </div>
        </div>

        <div class="footer-final">
            <span>© 2026 bricô. editora</span>
            <span>todos os direitos reservados</span>
        </div>
    </footer>
</body>
</html>
