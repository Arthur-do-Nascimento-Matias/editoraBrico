<?php

declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {

    session_start();

}

header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');

header('X-Content-Type-Options: nosniff');

if (empty($_SESSION['id'])) {

    header('Location: ../login/login.php');

    exit;

}

require_once __DIR__ . '/../../Backend/conexao.php';

require_once __DIR__ . '/../../Backend/autoriaIndefinida.php';

function eEditar($valor): string

{

    return htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

}

function mascararEmailEditar(string $email): string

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

function colunaEditavel(array $estrutura, string $nome): bool

{

    return isset($estrutura[$nome]);

}

function valorOpcionalEditar(string $campo, string $valor, array $estrutura): ?string

{

    if ($valor !== '') {

        return $valor;

    }

    return ($estrutura[$campo]['Null'] ?? 'YES') === 'YES' ? null : '';

}

function validarDecimalEditar(string $valor, string $tipo, bool $permiteZero): bool

{

    if (!preg_match('/^(?:decimal|numeric)\\((\d+),(\d+)\\)/i', $tipo, $partes)) {

        $inteiros = 8;

        $decimais = 2;

    } else {

        $inteiros = max(1, (int) $partes[1] - (int) $partes[2]);

        $decimais = (int) $partes[2];

    }

    $expressao = '/^\d{1,' . $inteiros . '}' . ($decimais > 0 ? '(?:\.\d{1,' . $decimais . '})?' : '') . '$/D';

    return preg_match($expressao, $valor) === 1 && ($permiteZero || (float) $valor > 0);

}

/** @return array{tmp:string, mime:string}|null */

function verificarArquivoEditar(string $nome, int $limiteBytes): ?array

{

    if (!isset($_FILES[$nome]) || !is_array($_FILES[$nome])) {

        return null;

    }

    $arquivo = $_FILES[$nome];

    $erroUpload = (int) ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($erroUpload === UPLOAD_ERR_NO_FILE) {

        return null;

    }

    if ($erroUpload !== UPLOAD_ERR_OK) {

        throw new RuntimeException('Falha no envio do arquivo ' . $nome . '. Confira os limites de upload do PHP.');

    }

    $tmp = (string) ($arquivo['tmp_name'] ?? '');

    $tamanho = (int) ($arquivo['size'] ?? 0);

    if ($tmp === '' || !is_uploaded_file($tmp) || $tamanho < 1 || $tamanho > $limiteBytes) {

        throw new RuntimeException('O arquivo ' . $nome . ' é inválido ou excede o limite de ' . (int) ($limiteBytes / 1048576) . ' MB.');

    }
 
    if ($nome === 'capa' || $nome === 'contracapa') {

        $imagem = @getimagesize($tmp);

        $mime = class_exists(finfo::class)

            ? (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp)

            : (string) ($imagem['mime'] ?? '');

        if (!$imagem || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) ||

            ($imagem['mime'] ?? '') !== $mime || $imagem[0] > 10000 || $imagem[1] > 10000) {

            throw new RuntimeException('A nova ' . $nome . ' deve ser JPG, PNG ou WEBP válido, com dimensões de até 10.000 px.');

        }

        return ['tmp' => $tmp, 'mime' => $mime];

    }

    $leitor = fopen($tmp, 'rb');

    if ($leitor === false) {

        throw new RuntimeException('Não foi possível verificar o PDF enviado.');

    }

    try {

        $cabecalho = fread($leitor, 5);

    } finally {

        fclose($leitor);

    }

    $mime = class_exists(finfo::class) ? (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp) : 'application/pdf';

    if ($cabecalho !== '%PDF-' || !in_array($mime, ['application/pdf', 'application/octet-stream'], true)) {

        throw new RuntimeException('O arquivo enviado não é um PDF válido.');

    }

    return ['tmp' => $tmp, 'mime' => 'application/pdf'];

}

// Permissão obtida do banco, não somente da sessão.

$stmtAdmin = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');

$idAdmin = (int) $_SESSION['id'];

$stmtAdmin->bind_param('i', $idAdmin);

$stmtAdmin->execute();

$admin = $stmtAdmin->get_result()->fetch_assoc();

$stmtAdmin->close();

if (!$admin || (int) $admin['adm'] !== 1) {

    http_response_code(403);

    exit('Acesso negado.');

}

$idBruto = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['id'] ?? '') : ($_GET['id'] ?? '');

$idLivro = filter_var($idBruto, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if (!$idLivro) {

    http_response_code(400);

    exit('Livro inválido.');

}

// Detecta as colunas atuais: bases mais antigas podem usar profundidade_cm em vez de comprimento_cm.

$estrutura = [];

$resultadoColunas = $mysqli->query('SHOW COLUMNS FROM livro');

while ($coluna = $resultadoColunas->fetch_assoc()) {

    $estrutura[(string) $coluna['Field']] = $coluna;

}

$resultadoColunas->free();

if (!isset($estrutura['id'], $estrutura['titulo'], $estrutura['autor'])) {

    http_response_code(500);

    exit('A tabela livro está sem campos necessários para edição.');

}

$camposEditaveis = [

    'titulo', 'preco', 'estoque', 'oculto_compra', 'data_lancamento', 'descricao', 'chamadaEditorial',

    'peso_kg', 'altura_cm', 'largura_cm', 'comprimento_cm', 'profundidade_cm'

];

$colunasConsulta = ['`id`', '`autor`'];

foreach ($camposEditaveis as $campo) {

    if (colunaEditavel($estrutura, $campo)) {

        $colunasConsulta[] = '`' . $campo . '`';

    }

}

if (colunaEditavel($estrutura, 'id_autor')) {

    $colunasConsulta[] = '`id_autor`';

}

foreach (['capa', 'contracapa', 'pdf'] as $binario) {
    if (colunaEditavel($estrutura, $binario)) {

        $colunasConsulta[] = 'OCTET_LENGTH(`' . $binario . '`) AS `bytes_' . $binario . '`';

    }

}

$consultaLivro = $mysqli->prepare('SELECT ' . implode(', ', array_unique($colunasConsulta)) . ' FROM livro WHERE id = ? LIMIT 1');

$consultaLivro->bind_param('i', $idLivro);

$consultaLivro->execute();

$livro = $consultaLivro->get_result()->fetch_assoc();

$consultaLivro->close();

if (!$livro) {

    http_response_code(404);

    exit('Livro não encontrado.');

}

$autores = [];

$autoresDisponiveis = false;

try {

    $resultadoAutores = $mysqli->query("SELECT id, nome FROM autores WHERE slug <> 'indefinido' ORDER BY nome ASC");

    while ($registro = $resultadoAutores->fetch_assoc()) {

        $autores[] = $registro;

    }

    $resultadoAutores->free();

    $autoresDisponiveis = true;

} catch (Throwable $ex) {

    error_log('Edição de livros: tabela de autores indisponível: ' . $ex->getMessage());

}

if (empty($_SESSION['csrf_editar_livro'])) {

    $_SESSION['csrf_editar_livro'] = bin2hex(random_bytes(32));

}

$csrf = $_SESSION['csrf_editar_livro'];

$erro = '';

if (!colunaEditavel($estrutura, 'oculto_compra')) {
    $erro = 'A opção de visibilidade ainda não está disponível. Execute no MySQL: ALTER TABLE livro ADD COLUMN oculto_compra TINYINT(1) NOT NULL DEFAULT 0;';
}

$sucesso = $_SESSION['flash_editar_livro'] ?? '';

unset($_SESSION['flash_editar_livro']);

$form = [];

foreach ($camposEditaveis as $campo) {

    if (colunaEditavel($estrutura, $campo)) {

        $form[$campo] = (string) ($livro[$campo] ?? '');

    }

}

$idAutorInicial = (string) ($livro['id_autor'] ?? '');

if ($idAutorInicial === '' && ctype_digit(trim((string) $livro['autor']))) {

    $idAutorInicial = trim((string) $livro['autor']);

}

// Identifica o registro técnico sem criá-lo durante GET.

$idIndefinidoExistente = 0;

try {

    $consultaIndefinido = $mysqli->query("SELECT id FROM autores WHERE slug = 'indefinido' LIMIT 1");

    $registroIndefinido = $consultaIndefinido->fetch_assoc();

    $idIndefinidoExistente = (int) ($registroIndefinido['id'] ?? 0);

    $consultaIndefinido->free();

} catch (Throwable $erroAutorIndefinido) {

    error_log('Edição de livro: falha ao consultar autoria indefinida: ' . $erroAutorIndefinido->getMessage());

}

$form['autor_id'] = $idIndefinidoExistente > 0 && $idAutorInicial === (string) $idIndefinidoExistente

    ? 'indefinido' : $idAutorInicial;

$form['autor_manual'] = (!$autoresDisponiveis || !ctype_digit(trim((string) $livro['autor'])))

    ? (string) $livro['autor'] : '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {

    foreach ($camposEditaveis as $campo) {

        if (isset($form[$campo])) {

            $valorRecebido = trim((string) ($_POST[$campo] ?? ''));

            // Converte a vírgula decimal para ponto antes de validar/gravar no MySQL.
            if ($campo === 'preco' || in_array($campo, [
                'peso_kg', 'altura_cm', 'largura_cm', 'comprimento_cm', 'profundidade_cm'
            ], true)) {
                $valorRecebido = str_replace(',', '.', $valorRecebido);
            }

            $form[$campo] = $valorRecebido;

        }

    }

    $form['autor_id'] = trim((string) ($_POST['autor_id'] ?? ''));

    $form['autor_manual'] = trim((string) ($_POST['autor_manual'] ?? ''));

    try {

        if (!hash_equals($csrf, (string) ($_POST['csrf_token'] ?? ''))) {

            throw new RuntimeException('Sessão de segurança inválida. Atualize a página e tente novamente.');

        }

        if (colunaEditavel($estrutura, 'oculto_compra') &&
            !in_array($form['oculto_compra'] ?? '', ['0', '1'], true)) {
            throw new RuntimeException('Selecione uma opção válida para a visibilidade do livro.');
        }

        if (trim($form['titulo'] ?? '') === '' || strlen($form['titulo']) > 300) {

            throw new RuntimeException('Informe um título válido.');

        }

        if (isset($estrutura['titulo']) && preg_match('/varchar\\((\d+)\\)/i', (string) $estrutura['titulo']['Type'], $m) &&

            (function_exists('mb_strlen') ? mb_strlen($form['titulo'], 'UTF-8') : strlen($form['titulo'])) > (int) $m[1]) {

            throw new RuntimeException('O título ultrapassa o tamanho permitido no banco.');

        }

        if (isset($form['descricao']) && ($form['descricao'] === '' || strlen($form['descricao']) > 60000)) {

            throw new RuntimeException('Informe uma descrição de até 60.000 bytes.');

        }

        if (isset($form['chamadaEditorial']) && $form['chamadaEditorial'] === '') {

            throw new RuntimeException('Informe a chamada editorial.');

        }

        // Impede cortes silenciosos em colunas VARCHAR.

        foreach ($form as $campo => $valor) {

            if (!isset($estrutura[$campo])) {

                continue;

            }

            if (preg_match('/^varchar\\((\d+)\\)/i', (string) $estrutura[$campo]['Type'], $m)) {

                $tamanho = function_exists('mb_strlen') ? mb_strlen($valor, 'UTF-8') : strlen($valor);

                if ($tamanho > (int) $m[1]) {

                    throw new RuntimeException('O campo ' . $campo . ' ultrapassa ' . $m[1] . ' caracteres.');

                }

            }

        }

        if (isset($form['preco']) && !validarDecimalEditar($form['preco'], (string) $estrutura['preco']['Type'], true)) {

            throw new RuntimeException('Informe um preço válido, com as casas decimais permitidas.');

        }

        if (isset($form['estoque']) && $form['estoque'] !== '' &&

            (!preg_match('/^(0|[1-9][0-9]*)$/D', $form['estoque']) || (float) $form['estoque'] > 2147483647)) {

            throw new RuntimeException('Informe uma quantidade válida para o estoque.');

        }

        if (isset($form['data_lancamento']) && $form['data_lancamento'] !== '') {

            $data = DateTimeImmutable::createFromFormat('!Y-m-d', $form['data_lancamento']);

            if (!$data || $data->format('Y-m-d') !== $form['data_lancamento']) {

                throw new RuntimeException('A data de lançamento é inválida.');

            }

        }

        foreach (['peso_kg', 'altura_cm', 'largura_cm', 'comprimento_cm', 'profundidade_cm'] as $medida) {

            if (isset($form[$medida]) && $form[$medida] !== '' &&

                !validarDecimalEditar($form[$medida], (string) $estrutura[$medida]['Type'], false)) {

                throw new RuntimeException('Informe uma medida válida para ' . $medida . '.');

            }

        }

        $autorId = null;

        $valorAutor = $form['autor_manual'];

        if ($form['autor_id'] === 'indefinido') {

            $autorId = bricoObterAutorIndefinido($mysqli);

            $valorAutor = (string) $autorId;

        } elseif ($autoresDisponiveis && $form['autor_id'] !== '') {

            $autorId = filter_var($form['autor_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if (!$autorId) {

                throw new RuntimeException('Selecione um autor válido.');

            }

            $verificarAutor = $mysqli->prepare('SELECT id FROM autores WHERE id = ? LIMIT 1');

            $verificarAutor->bind_param('i', $autorId);

            $verificarAutor->execute();

            $autorEncontrado = $verificarAutor->get_result()->fetch_assoc();

            $verificarAutor->close();

            if (!$autorEncontrado) {

                throw new RuntimeException('O autor selecionado não existe mais.');

            }

            $valorAutor = (string) $autorId; // Mesmo formato já usado no catálogo.

        }

        if ($valorAutor === '') {

            throw new RuntimeException('Selecione um autor cadastrado ou informe um nome.');

        }

        if (isset($estrutura['id_autor']) && $estrutura['id_autor']['Null'] === 'NO' && $autorId === null) {

            throw new RuntimeException('Este banco exige um autor cadastrado. Selecione um autor na lista.');

        }

        if (preg_match('/^varchar\\((\d+)\\)/i', (string) $estrutura['autor']['Type'], $m)) {

            $tamanho = function_exists('mb_strlen') ? mb_strlen($valorAutor, 'UTF-8') : strlen($valorAutor);

            if ($tamanho > (int) $m[1]) {

                throw new RuntimeException('O nome do autor excede o limite do campo autor.');

            }

        }

        $novaCapa = colunaEditavel($estrutura, 'capa') ? verificarArquivoEditar('capa', 5 * 1048576) : null;

        $novaContracapa = colunaEditavel($estrutura, 'contracapa') ? verificarArquivoEditar('contracapa', 5 * 1048576) : null;
        
        $novoPdf = colunaEditavel($estrutura, 'pdf') ? verificarArquivoEditar('pdf', 20 * 1048576) : null;

        $sets = [];

        $tipos = '';

        $valores = [];

        $arquivosParaEnviar = [];

        $sets[] = '`autor` = ?';

        $tipos .= 's';

        $valores[] = $valorAutor;

        if (colunaEditavel($estrutura, 'id_autor')) {

            $sets[] = '`id_autor` = ?';

            $tipos .= 'i';

            $valores[] = $autorId;

        }

        foreach ($camposEditaveis as $campo) {

            if (!isset($form[$campo])) {

                continue;

            }

            if ($form[$campo] === '' && ($estrutura[$campo]['Null'] ?? 'YES') === 'NO') {

                throw new RuntimeException('O campo ' . $campo . ' não pode ficar vazio neste banco.');

            }

            $sets[] = '`' . $campo . '` = ?';

            $tipos .= 's';

            $valores[] = valorOpcionalEditar($campo, $form[$campo], $estrutura);

        }

        foreach (['capa' => $novaCapa, 'contracapa' => $novaContracapa, 'pdf' => $novoPdf] as $campo => $arquivo) {

            if ($arquivo === null) {

                continue;

            }

            $sets[] = '`' . $campo . '` = ?';

            $tipos .= 'b';

            $valores[] = null;

            $arquivosParaEnviar[] = ['indice' => count($valores) - 1, 'tmp' => $arquivo['tmp']];

            $campoMime = $campo . '_tipo';

            if (colunaEditavel($estrutura, $campoMime)) {

                $sets[] = '`' . $campoMime . '` = ?';

                $tipos .= 's';

                $valores[] = $arquivo['mime'];

            }

        }

        $sql = 'UPDATE livro SET ' . implode(', ', $sets) . ' WHERE id = ? LIMIT 1';

        $tipos .= 'i';

        $valores[] = $idLivro;

        $mysqli->begin_transaction();

        try {

            $atualizar = $mysqli->prepare($sql);

            try {

                $referencias = [];

                foreach ($valores as $indice => &$valor) {

                    $referencias[$indice] = &$valor;

                }

                unset($valor);

                $atualizar->bind_param($tipos, ...$referencias);

                foreach ($arquivosParaEnviar as $arquivo) {

                    $leitor = fopen($arquivo['tmp'], 'rb');

                    if (!$leitor) {

                        throw new RuntimeException('Não foi possível ler um arquivo enviado.');

                    }

                    try {

                        while (!feof($leitor)) {

                            $bloco = fread($leitor, 65536);

                            if ($bloco === false) {

                                throw new RuntimeException('Erro durante a leitura do arquivo.');

                            }

                            if ($bloco !== '' && !$atualizar->send_long_data($arquivo['indice'], $bloco)) {

                                throw new RuntimeException('Não foi possível gravar o arquivo no banco.');

                            }

                        }

                    } finally {

                        fclose($leitor);

                    }

                }

                $atualizar->execute();

            } finally {

                $atualizar->close();

            }

            $mysqli->commit();

        } catch (Throwable $falhaGravacao) {

            $mysqli->rollback();

            throw $falhaGravacao;

        }

        $_SESSION['flash_editar_livro'] = 'Alterações salvas com sucesso!';

        $_SESSION['csrf_editar_livro'] = bin2hex(random_bytes(32));

        header('Location: editarLivro.php?id=' . $idLivro . '&salvo=1', true, 303);

        exit;

    } catch (RuntimeException $ex) {

        $erro = $ex->getMessage();

    } catch (Throwable $ex) {

        error_log('Erro ao editar livro #' . $idLivro . ': ' . $ex->getMessage());

        $erro = 'Não foi possível salvar as alterações. Confira os dados e a estrutura da tabela livro.';

    }

}

// Usado somente na visualização da imagem original; não baixa BLOBs neste script.

$capaAtual = (int) ($livro['bytes_capa'] ?? 0) > 0;

$contracapaAtual = (int) ($livro['bytes_contracapa'] ?? 0) > 0;

$pdfAtual = (int) ($livro['bytes_pdf'] ?? 0) > 0;

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#faf6ec">

    <title>Editar <?= eEditar($livro['titulo']) ?> — Editora Bricô</title>

    <link rel="icon" href="../imgs/faviconPreto.png" type="image/png" media="(prefers-color-scheme: light)">

    <link rel="icon" href="../imgs/faviconBranco.png" type="image/png" media="(prefers-color-scheme: dark)">

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="cadastrarLivro.css">

    <link rel="stylesheet" href="editarLivro.css?v=1">

    <link rel="stylesheet" href="header-index-admin.css?v=3">

    <style>

        .status-lancamento {

            margin: 9px 0 0;

            padding: 10px 12px;

            border-left: 3px solid #818181;

            background: #f0ede7;

            color: #363636;

            font-size: 13px;

            line-height: 1.5;

        }

        .status-lancamento-futuro { border-left-color: #c17b1d; background: #fff2d9; color: #66410a; }

        .status-lancamento-hoje { border-left-color: #1e7770; background: #e7f3f0; color: #17564f; }

        .status-lancamento-passado { border-left-color: #50644a; background: #edf1ea; color: #374b32; }

    </style>

</head>

<body id="topo-pagina" class="pagina-admin pagina-editar-livro">

<header class="header">

    <div class="logo-header"><a href="../../index.php" aria-label="Editora Bricô — início"><img src="../imgs/isotipoPreto.png" alt="Editora Bricô" draggable="false"></a></div>

    <nav class="menu-principal" aria-label="Navegação principal">

        <a href="../../index.php#livros">livros</a>

        <a href="../sobrenos/sobreNos.php">sobre</a>

        <a href="../autores/autores.php">autores</a>

        <a href="../pedidos/meusPedidos.php">meus pedidos</a>

        <a href="../../index.php#contato">contato</a>
    </nav>

    <div class="header-direita">

        <span class="login-header">olá, <?= eEditar(mascararEmailEditar((string) ($_SESSION['email'] ?? ''))) ?></span>

        <a href="admin.php" class="login-header">painel</a>
        <?php require __DIR__ . '/../login/botaoSair.php'; ?>
    </div>

</header>

<main class="cadastro-container admin-conteudo editar-livro-container">

    <div class="admin-retorno"><a href="excluirLivro.php" class="voltar-header">← voltar aos livros</a></div>

    <section class="cadastro-intro">

        <span class="cadastro-label">administração / livros / #<?= $idLivro ?></span>

        <h1>editar livro<span class="editar-ponto">.</span></h1>

        <p>Atualize as informações de <strong><?= eEditar($livro['titulo']) ?></strong>. Os arquivos existentes permanecem intactos se você não selecionar novos.</p>

    </section>

    <?php if ($sucesso !== ''): ?><div class="mensagem sucesso" role="status"><?= eEditar($sucesso) ?></div><?php endif; ?>

    <?php if ($erro !== ''): ?><div class="mensagem erro" role="alert"><?= eEditar($erro) ?></div><?php endif; ?>

    <form method="POST" action="editarLivro.php?id=<?= $idLivro ?>" enctype="multipart/form-data" class="formulario editar-livro-form">

        <input type="hidden" name="id" value="<?= $idLivro ?>">

        <input type="hidden" name="csrf_token" value="<?= eEditar($csrf) ?>">

        <section class="form-secao" aria-labelledby="editar-dados">

            <div class="form-secao-cabecalho"><div><span class="form-indice">01 / publicação</span><h2 id="editar-dados">informações do livro</h2></div><span class="form-nota">* Campos obrigatórios</span></div>

            <div class="campos-grade duas-colunas">

                <div class="campo campo-largo"><label for="titulo">Título *</label><input id="titulo" name="titulo" type="text" required maxlength="<?= (int) (preg_match('/varchar\\((\d+)\\)/i', (string) $estrutura['titulo']['Type'], $matchTitulo) ? $matchTitulo[1] : 255) ?>" value="<?= eEditar($form['titulo']) ?>"></div>

                <?php if ($autoresDisponiveis): ?>

                    <div class="campo">

                        <label for="autor_id">Autor cadastrado</label>

                        <select id="autor_id" name="autor_id">

                            <option value="">Outro / nome manual</option>

                            <option value="indefinido" <?= $form['autor_id'] === 'indefinido' ? 'selected' : '' ?>>Indefinido (sem autor informado)</option>

                            <?php foreach ($autores as $autor): ?>

                                <option value="<?= (int) $autor['id'] ?>" <?= (string) $autor['id'] === $form['autor_id'] ? 'selected' : '' ?>><?= eEditar($autor['nome']) ?></option>

                            <?php endforeach; ?>

                        </select>

                        <small class="campo-ajuda">Selecione um autor para manter o vínculo com a página de perfil.</small>

                    </div>

                <?php endif; ?>

                <div class="campo">

                    <label for="autor_manual">Nome manual <?= !$autoresDisponiveis || !$autores ? '*' : '(caso não selecione)' ?></label>

                    <input id="autor_manual" name="autor_manual" type="text" maxlength="<?= (int) (preg_match('/varchar\\((\d+)\\)/i', (string) $estrutura['autor']['Type'], $matchAutor) ? $matchAutor[1] : 50) ?>" value="<?= eEditar($form['autor_manual']) ?>" placeholder="Nome do autor">

                    <small class="campo-ajuda">Será usado somente quando não houver autor selecionado.</small>

                </div>

                <?php if (isset($form['data_lancamento'])): ?>

                    <?php

                        // O status é derivado da data; não precisa de outra coluna no banco.

                        $dataPrevista = trim($form['data_lancamento']);

                        $hojeBrasil = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');

                        $dataLegivel = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataPrevista)

                            ? date('d/m/Y', strtotime($dataPrevista))

                            : '';

                        $estadoLancamento = $dataPrevista === '' ? 'indefinido'

                            : ($dataPrevista > $hojeBrasil ? 'futuro'

                            : ($dataPrevista === $hojeBrasil ? 'hoje' : 'passado'));

                        $textoLancamento = match ($estadoLancamento) {

                            'futuro' => 'Pré-lançamento — previsto para ' . $dataLegivel . '.',

                            'hoje' => 'Lançamento hoje — ' . $dataLegivel . '.',

                            'passado' => 'Livro já lançado — ' . $dataLegivel . '.',

                            default => 'Sem data de lançamento informada.'

                        };

                    ?>

                    <div class="campo">

                        <label for="data_lancamento">Data de lançamento</label>

                        <input id="data_lancamento" name="data_lancamento" type="date" value="<?= eEditar($form['data_lancamento']) ?>" aria-describedby="status-lancamento">

                        <p id="status-lancamento"

                           class="status-lancamento status-lancamento-<?= eEditar($estadoLancamento) ?>"

                           aria-live="polite"><?= eEditar($textoLancamento) ?></p>

                    </div>

                <?php endif; ?>

            </div>

        </section>

        <section class="form-secao" aria-labelledby="editar-comercial">

            <div class="form-secao-cabecalho"><div><span class="form-indice">02 / comercial</span><h2 id="editar-comercial">preço e estoque</h2></div></div>

            <div class="campos-grade duas-colunas">

                <?php if (isset($form['preco'])): ?><div class="campo"><label for="preco">Preço (R$) *</label><input id="preco" type="text" name="preco" inputmode="decimal" autocomplete="off" required placeholder="Ex.: 29,90" value="<?= eEditar(str_replace('.', ',', $form['preco'])) ?>"></div><?php endif; ?>

                <?php if (isset($form['estoque'])): ?><div class="campo"><label for="estoque">Estoque</label><input id="estoque" name="estoque" type="number" min="0" step="1" value="<?= eEditar($form['estoque']) ?>"><small class="campo-ajuda">Zero significa sem unidades; em branco, não informado.</small></div><?php endif; ?>

                <?php if (isset($form['oculto_compra'])): ?>
                    <div class="campo campo-largo">
                        <label for="oculto_compra">Disponibilidade para compra</label>
                        <select id="oculto_compra" name="oculto_compra" required>
                            <option value="0" <?= $form['oculto_compra'] === '0' ? 'selected' : '' ?>>Visível — disponível para compra</option>
                            <option value="1" <?= $form['oculto_compra'] === '1' ? 'selected' : '' ?>>Oculto — suspender novas compras</option>
                        </select>
                        <small class="campo-ajuda">O livro continua cadastrado e pode ser reativado depois. A vitrine e o checkout devem respeitar essa opção.</small>
                    </div>
                <?php endif; ?>

            </div>

        </section>

        <?php $medidas = ['peso_kg' => ['Peso', 'kg', '0.001'], 'altura_cm' => ['Altura', 'cm', '0.01'], 'largura_cm' => ['Largura', 'cm', '0.01'], 'comprimento_cm' => ['Comprimento', 'cm', '0.01'], 'profundidade_cm' => ['Profundidade', 'cm', '0.01']]; ?>

        <?php if (array_intersect(array_keys($medidas), array_keys($form))): ?>

            <section class="form-secao" aria-labelledby="editar-medidas">

                <div class="form-secao-cabecalho"><div><span class="form-indice">03 / logística</span><h2 id="editar-medidas">peso e dimensões</h2></div></div>

                <div class="campos-grade quatro-colunas">

                    <?php foreach ($medidas as $campo => [$tituloMedida, $unidade, $passo]): ?>

                        <?php if (!isset($form[$campo])) continue; ?>

                        <div class="campo"><label for="<?= eEditar($campo) ?>"><?= eEditar($tituloMedida) ?> (<?= $unidade ?>)</label><input id="<?= eEditar($campo) ?>" name="<?= eEditar($campo) ?>" type="text" inputmode="decimal" autocomplete="off" placeholder="Ex.: 0,350" value="<?= eEditar(str_replace('.', ',', $form[$campo])) ?>"></div>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endif; ?>

        <section class="form-secao" aria-labelledby="editar-catalogo">

            <div class="form-secao-cabecalho"><div><span class="form-indice">04 / editorial</span><h2 id="editar-catalogo">textos e arquivos</h2></div></div>

            <div class="campos-grade duas-colunas">

                <?php if (isset($form['descricao'])): ?>

                    <div class="campo campo-largo"><label for="descricao">Descrição / sinopse *</label><textarea id="descricao" name="descricao" required rows="8"><?= eEditar($form['descricao']) ?></textarea><small class="campo-ajuda">Descrição completa exibida no catálogo e na página do livro.</small></div>

                <?php endif; ?>

                <?php if (isset($form['chamadaEditorial'])): ?>

                    <div class="campo campo-largo"><label for="chamadaEditorial">Chamada editorial *</label><textarea id="chamadaEditorial" name="chamadaEditorial" required rows="4"><?= eEditar($form['chamadaEditorial']) ?></textarea><small class="campo-ajuda">Texto curto que aparece abaixo do autor na página inicial.</small></div>

                <?php endif; ?>

                <?php if (isset($estrutura['capa'])): ?>

                    <div class="campo campo-largo">

                        <label for="capa">Trocar capa (opcional)</label>

                        <div class="editar-capa-grade">

                            <div class="editar-capa-atual">

                                <?php if ($capaAtual): ?><img src="../../Backend/capa.php?id=<?= $idLivro ?>" alt="Capa atual de <?= eEditar($livro['titulo']) ?>" loading="lazy"><?php else: ?><span>sem capa</span><?php endif; ?>

                            </div>

                            <div class="arquivo-container"><input type="file" name="capa" id="capa" accept="image/jpeg,image/png,image/webp"><span>JPG, PNG ou WEBP — até 5 MB. Não selecione nada para manter a capa atual.</span></div>

                        </div>

                    </div>

                <?php endif; ?>

                <?php if (isset($estrutura['contracapa'])): ?>
                    <div class="campo campo-largo">
                        <label for="contracapa"><?= $contracapaAtual ? 'Trocar' : 'Adicionar' ?> contracapa (opcional)</label>
                        <div class="editar-capa-grade">
                            <div class="editar-capa-atual">
                                <?php if ($contracapaAtual): ?>
                                    <img src="../../Backend/contracapa.php?id=<?= $idLivro ?>" alt="Contracapa atual de <?= eEditar($livro['titulo']) ?>">
                                <?php else: ?>
                                    <span>sem contracapa</span>
                                <?php endif; ?>
                            </div>
                            <div class="arquivo-container">
                                <input type="file" name="contracapa" id="contracapa" accept="image/jpeg,image/png,image/webp">
                                <span>JPG, PNG ou WEBP, até 5 MB. Não selecione nada para manter como está.</span>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (isset($estrutura['pdf'])): ?>

                    <div class="campo campo-largo">

                        <label for="pdf">Trocar PDF (opcional)</label>

                        <div class="arquivo-container"><input type="file" name="pdf" id="pdf" accept="application/pdf,.pdf"><span><?= $pdfAtual ? 'PDF já cadastrado.' : 'Nenhum PDF cadastrado.' ?> Selecione um novo somente para substituir o existente (até 20 MB).</span></div>

                    </div>

                <?php endif; ?>

            </div>

        </section>

        <div class="form-rodape">

            <p>O ID <strong>#<?= $idLivro ?></strong> será preservado. Salvar alterações não apaga pedidos existentes.</p>

            <div class="acoes"><a href="excluirLivro.php" class="botao-voltar">cancelar</a><button class="botao-cadastrar" type="submit">salvar alterações →</button></div>

        </div>

    </form>

</main>

<script>

    // Atualiza o aviso quando a data mudar, antes mesmo de salvar o formulário.

    (() => {

        const campo = document.getElementById('data_lancamento');

        const aviso = document.getElementById('status-lancamento');

        if (!campo || !aviso) return;

        function atualizarLancamento() {

            const data = campo.value;

            const agora = new Date();

            const partesHoje = Object.fromEntries(

                new Intl.DateTimeFormat('pt-BR', {

                    timeZone: 'America/Sao_Paulo',

                    year: 'numeric', month: '2-digit', day: '2-digit'

                }).formatToParts(agora)

                  .filter((parte) => ['year', 'month', 'day'].includes(parte.type))

                  .map((parte) => [parte.type, parte.value])

            );

            const hoje = `${partesHoje.year}-${partesHoje.month}-${partesHoje.day}`;

            let estado = 'indefinido';

            let texto = 'Sem data de lançamento informada.';

            if (/^\d{4}-\d{2}-\d{2}$/.test(data)) {

                const [ano, mes, dia] = data.split('-');

                const legivel = `${dia}/${mes}/${ano}`;

                if (data > hoje) {

                    estado = 'futuro';

                    texto = `Pré-lançamento — previsto para ${legivel}.`;

                } else if (data === hoje) {

                    estado = 'hoje';

                    texto = `Lançamento hoje — ${legivel}.`;

                } else {

                    estado = 'passado';

                    texto = `Livro já lançado — ${legivel}.`;

                }

            }

            aviso.className = `status-lancamento status-lancamento-${estado}`;

            aviso.textContent = texto;

        }

        campo.addEventListener('input', atualizarLancamento);

        campo.addEventListener('change', atualizarLancamento);

        atualizarLancamento();

    })();


    (() => {
        ['capa', 'contracapa'].forEach((nome) => {
            const input = document.getElementById(nome);
            const quadro = input?.closest('.editar-capa-grade')?.querySelector('.editar-capa-atual');
            if (!quadro) return;

            // Guarda o que já estava no quadro (imagem atual ou "sem capa").
            const original = Array.from(quadro.childNodes);
            let url = null;

            input.addEventListener('change', () => {
                if (url) URL.revokeObjectURL(url);
                url = null;

                const arquivo = input.files[0];

                // Seleção cancelada ou formato não aceito: volta ao original.
                if (!arquivo || !['image/jpeg', 'image/png', 'image/webp'].includes(arquivo.type)) {
                    quadro.replaceChildren(...original);
                    return;
                }

                url = URL.createObjectURL(arquivo);
                const imagem = document.createElement('img');
                imagem.src = url;
                imagem.alt = 'Prévia da nova ' + nome;
                quadro.replaceChildren(imagem);
            });
        });
    })();

</script>

</body>

</html>
