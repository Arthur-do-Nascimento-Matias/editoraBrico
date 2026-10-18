<?php

session_start();

header('Cache-Control: private, no-store');



// Exibe o e-mail parcialmente, sem alterar o valor armazenado na sessão.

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



function escapar(string $valor): string

{

    return htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

}



function comprimentoTexto(string $valor): int

{

    return function_exists('mb_strlen') ? mb_strlen($valor, 'UTF-8') : strlen($valor);

}



// Verifica se o decimal cabe no tipo DECIMAL do banco (sem arredondamento silencioso).

function decimalValido(string $valor, int $inteiros, int $decimais): bool

{

    $padrao = '/^[0-9]{1,' . $inteiros . '}(?:\\\\.[0-9]{1,' . $decimais . '})?$/D';

    return preg_match($padrao, $valor) === 1;

}



// ==========================================================

// SEGURANÇA — SOMENTE ADMINISTRADORES

// ==========================================================

if (empty($_SESSION['id'])) {

    header('Location: ../login/login.php');

    exit();

}



require_once __DIR__ . '/../../Backend/conexao.php';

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



if (empty($_SESSION['csrf_cadastro_livro'])) {

    $_SESSION['csrf_cadastro_livro'] = bin2hex(random_bytes(32));

}

$csrf = $_SESSION['csrf_cadastro_livro'];



$sucesso = $_SESSION['flash_cadastro_livro'] ?? '';

unset($_SESSION['flash_cadastro_livro']);

$mensagemErro = '';



$campos = [

    'titulo' => '',

    'autor' => '',

    'data_lancamento' => '',

    'estoque' => '',

    'preco' => '',

    'descricao' => '',

    'chamadaEditorial' => '',

    'peso_kg' => '',

    'altura_cm' => '',

    'largura_cm' => '',

    'comprimento_cm' => '',

];



// ==========================================================

// CADASTRO DO LIVRO — CAMPOS DA TABELA `livro`

// ==========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    foreach ($campos as $nome => $_) {

        $recebido = $_POST[$nome] ?? null;

        $campos[$nome] = is_string($recebido) ? trim($recebido) : '';

    }



    $titulo = $campos['titulo'];

    $autor = $campos['autor'];

    $dataLancamento = $campos['data_lancamento'];

    $estoque = $campos['estoque'];

    $preco = $campos['preco'];

    $descricao = $campos['descricao'];

    $chamadaEditorial = $campos['chamadaEditorial'];

    $pesoKg = $campos['peso_kg'];

    $alturaCm = $campos['altura_cm'];

    $larguraCm = $campos['largura_cm'];

    $comprimentoCm = $campos['comprimento_cm'];



    $tokenRecebido = $_POST['csrf_token'] ?? '';

    if (!is_string($tokenRecebido) || !hash_equals($csrf, $tokenRecebido)) {

        $mensagemErro = 'Sessão inválida. Atualize a página e tente novamente.';

    } elseif ($titulo === '' || comprimentoTexto($titulo) > 100) {

        $mensagemErro = 'Informe um título com até 100 caracteres.';

    } elseif ($autor === '' || comprimentoTexto($autor) > 50) {

        $mensagemErro = 'Informe o autor com até 50 caracteres.';

    } elseif ($descricao === '') {

        $mensagemErro = 'Informe a descrição do livro.';

    } elseif (strlen($descricao) > 65535) {

        // TEXT no MySQL suporta até 65.535 bytes, incluindo caracteres UTF-8 multibyte.

        $mensagemErro = 'A descrição ultrapassa o limite de armazenamento do campo TEXT (65.535 bytes).';

    } elseif ($chamadaEditorial === '') {

        $mensagemErro = 'Informe a chamada editorial do livro.';

    } elseif (!decimalValido($preco, 8, 2)) {

        $mensagemErro = 'Informe um preço válido, com até 8 dígitos inteiros e 2 decimais.';

    } elseif ($dataLancamento !== '' && (

        !($data = DateTimeImmutable::createFromFormat('!Y-m-d', $dataLancamento)) ||

        $data->format('Y-m-d') !== $dataLancamento

    )) {

        $mensagemErro = 'Informe uma data de lançamento válida.';

    } elseif ($estoque !== '' && (

        !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $estoque) ||

        (float) $estoque > 2147483647

    )) {

        $mensagemErro = 'Informe um estoque válido (número inteiro igual ou maior que zero).';

    } elseif ($pesoKg !== '' && (!decimalValido($pesoKg, 5, 3) || (float) $pesoKg <= 0)) {

        $mensagemErro = 'Informe um peso válido em kg, com até 3 casas decimais, maior que zero.';

    } elseif ($alturaCm !== '' && (!decimalValido($alturaCm, 6, 2) || (float) $alturaCm <= 0)) {

        $mensagemErro = 'Informe uma altura válida em cm, com até 2 casas decimais, maior que zero.';

    } elseif ($larguraCm !== '' && (!decimalValido($larguraCm, 6, 2) || (float) $larguraCm <= 0)) {

        $mensagemErro = 'Informe uma largura válida em cm, com até 2 casas decimais, maior que zero.';

    } elseif ($comprimentoCm !== '' && (!decimalValido($comprimentoCm, 6, 2) || (float) $comprimentoCm <= 0)) {

        $mensagemErro = 'Informe um comprimento válido em cm, com até 2 casas decimais, maior que zero.';

    } elseif (!isset($_FILES['capa']) || !is_array($_FILES['capa']) || $_FILES['capa']['error'] !== UPLOAD_ERR_OK) {

        $mensagemErro = 'Selecione uma capa válida. Em caso de erro, confira os limites de upload do PHP.';

    } else {

        // A coluna `id` é AUTO_INCREMENT. `capa_tipo` é determinado pelo MIME real.

        $arquivo = $_FILES['capa'];

        $tamanhoMaximo = 5 * 1024 * 1024;

        $tmp = $arquivo['tmp_name'];



        if (!is_uploaded_file($tmp) || $arquivo['size'] <= 0 || $arquivo['size'] > $tamanhoMaximo) {

            $mensagemErro = 'A capa deve ser uma imagem válida de até 5 MB.';

        } else {

            $tipo = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);

            $tiposPermitidos = ['image/jpeg', 'image/png', 'image/webp'];

            $dimensoesCapa = @getimagesize($tmp);



            if (!in_array($tipo, $tiposPermitidos, true) || $dimensoesCapa === false) {

                $mensagemErro = 'A capa deve ser uma imagem JPG, PNG ou WEBP válida.';

            } else {

                // Campos opcionais em branco são armazenados como NULL.

                $dataLancamento = $dataLancamento !== '' ? $dataLancamento : null;

                $estoque = $estoque !== '' ? (int) $estoque : null;

                $pesoKg = $pesoKg !== '' ? $pesoKg : null;

                $alturaCm = $alturaCm !== '' ? $alturaCm : null;

                $larguraCm = $larguraCm !== '' ? $larguraCm : null;

                $comprimentoCm = $comprimentoCm !== '' ? $comprimentoCm : null;



                $stmtLivro = null;

                $stream = null;

                try {

                    $stmtLivro = $mysqli->prepare(

                        'INSERT INTO livro (

                            titulo, autor, data_lancamento, estoque, preco, descricao, chamadaEditorial,

                            capa, capa_tipo, peso_kg, altura_cm, largura_cm, comprimento_cm

                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'

                    );



                    if (!$stmtLivro) {

                        throw new RuntimeException('Falha ao preparar INSERT de livro.');

                    }



                    $blob = null;

                    // b = BLOB; posição 7 corresponde à capa (índice iniciado em zero).

                    $stmtLivro->bind_param(

                        'sssisssbsssss',

                        $titulo,

                        $autor,

                        $dataLancamento,

                        $estoque,

                        $preco,

                        $descricao,

                        $chamadaEditorial,

                        $blob,

                        $tipo,

                        $pesoKg,

                        $alturaCm,

                        $larguraCm,

                        $comprimentoCm

                    );



                    $stream = fopen($tmp, 'rb');

                    if ($stream === false) {

                        throw new RuntimeException('Não foi possível ler a capa enviada.');

                    }



                    // Envio da imagem em blocos para não montar um único pacote SQL enorme.

                    while (!feof($stream)) {

                        $bloco = fread($stream, 65536);

                        if ($bloco === false) {

                            throw new RuntimeException('Não foi possível terminar de ler a capa.');

                        }

                        if ($bloco !== '' && !$stmtLivro->send_long_data(7, $bloco)) {

                            throw new RuntimeException('Falha no envio binário da capa.');

                        }

                    }



                    if (!$stmtLivro->execute()) {

                        throw new RuntimeException('Falha ao executar INSERT de livro.');

                    }



                    // Redirecionamento evita cadastrar duas vezes ao atualizar a página.

                    $_SESSION['flash_cadastro_livro'] = 'Livro cadastrado com sucesso!';

                    header('Location: cadastrarLivro.php');

                    exit();

                } catch (Throwable $ex) {

                    error_log('Erro ao cadastrar livro: ' . $ex->getMessage());

                    $mensagemErro = 'Não foi possível cadastrar o livro. Confira a conexão e a estrutura da tabela.';

                } finally {

                    if (is_resource($stream)) {

                        fclose($stream);

                    }

                    if ($stmtLivro instanceof mysqli_stmt) {

                        $stmtLivro->close();

                    }

                }

            }

        }

    }

}

?>

<!DOCTYPE html>

<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#faf6ec">

    <title>Cadastrar livro — Editora Brico</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="cadastrarLivro.css">

    <link rel="icon" type="image/png" href="../imgs/faviconPreto.png" media="(prefers-color-scheme: light)">

    <link rel="icon" type="image/png" href="../imgs/faviconBranco.png" media="(prefers-color-scheme: dark)">

    <link rel="stylesheet" href="header-index-admin.css?v=3">
</head>

<body id="topo-pagina" class="pagina-admin">

<header class="header">
    <div class="logo-header">
        <a href="../../index.php" aria-label="Página inicial da Editora Bricô">
            <img src="../imgs/isotipoPreto.png" alt="Editora Bricô" draggable="false">
        </a>
    </div>

    <nav class="menu-principal" aria-label="Navegação principal">
        <a href="../../index.php#livros">livros</a>
        <a href="../sobrenos/sobreNos.php">sobre</a>
        <a href="../../index.php#contato">contato</a>
        <a href="../pedidos/meusPedidos.php">Meus pedidos</a>
        <a href="../autores/autores.php">autores</a>
    </nav>

    <div class="header-direita">
        <span class="login-header">olá, <?= htmlspecialchars(mascararEmail((string) ($_SESSION['email'] ?? '')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        <a href="admin.php" class="login-header">painel</a>
    </div>
</header>



    <main class="cadastro-container admin-conteudo">

        <div class="admin-retorno"><a href="admin.php" class="voltar-header">← voltar ao painel</a></div>



        <section class="cadastro-intro" aria-labelledby="titulo-cadastro">

            <span class="cadastro-label">administração / livros</span>

            <h1 id="titulo-cadastro">cadastrar livro</h1>

            <p>Adicione uma nova publicação ao catálogo. Preencha as informações editoriais, comerciais e de envio.</p>

        </section>



        <?php if ($sucesso !== ''): ?>

            <div class="mensagem sucesso" role="status"><?= escapar($sucesso) ?></div>

        <?php endif; ?>



        <?php if ($mensagemErro !== ''): ?>

            <div class="mensagem erro" role="alert"><?= escapar($mensagemErro) ?></div>

        <?php endif; ?>



        <form method="POST" enctype="multipart/form-data" class="formulario" id="form-cadastro">

            <input type="hidden" name="csrf_token" value="<?= escapar($csrf) ?>">



            <section class="form-secao" aria-labelledby="secao-dados">

                <div class="form-secao-cabecalho">

                    <div><span class="form-indice">01 / publicação</span><h2 id="secao-dados">Informações do livro</h2></div>

                    <span class="form-nota">* Campos obrigatórios</span>

                </div>

                <div class="campos-grade duas-colunas">

                    <div class="campo campo-largo">

                        <label for="titulo">Título <span aria-hidden="true">*</span></label>

                        <input type="text" id="titulo" name="titulo" maxlength="100" required autocomplete="off" placeholder="Nome da publicação" value="<?= escapar($campos['titulo']) ?>">

                    </div>

                    <div class="campo">

                        <label for="autor">Autor <span aria-hidden="true">*</span></label>

                        <input type="text" id="autor" name="autor" maxlength="50" required placeholder="Nome do autor" value="<?= escapar($campos['autor']) ?>">

                    </div>

                    <div class="campo">

                        <label for="data_lancamento">Data de lançamento</label>

                        <input type="date" id="data_lancamento" name="data_lancamento" value="<?= escapar($campos['data_lancamento']) ?>">

                    </div>

                </div>

            </section>



            <section class="form-secao" aria-labelledby="secao-comercial">

                <div class="form-secao-cabecalho">

                    <div><span class="form-indice">02 / comercial</span><h2 id="secao-comercial">Preço e estoque</h2></div>

                </div>

                <div class="campos-grade duas-colunas">

                    <div class="campo">

                        <label for="preco">Preço de venda <span aria-hidden="true">*</span></label>

                        <div class="preco-input">

                            <span aria-hidden="true">R$</span>

                            <input type="number" id="preco" name="preco" min="0" max="99999999.99" step="0.01" required inputmode="decimal" placeholder="0,00" value="<?= escapar($campos['preco']) ?>">

                        </div>

                        <small class="campo-ajuda">Use o valor em reais, com até duas casas decimais.</small>

                    </div>

                    <div class="campo">

                        <label for="estoque">Quantidade em estoque</label>

                        <input type="number" id="estoque" name="estoque" min="0" max="2147483647" step="1" inputmode="numeric" placeholder="Ex.: 40" value="<?= escapar($campos['estoque']) ?>">

                        <small class="campo-ajuda">Em branco: sem valor definido. Zero: sem unidades disponíveis.</small>

                    </div>

                </div>

            </section>



            <section class="form-secao" aria-labelledby="secao-logistica">

                <div class="form-secao-cabecalho">

                    <div><span class="form-indice">03 / logística</span><h2 id="secao-logistica">Peso e dimensões</h2></div>

                </div>

                <p class="form-descricao">Informe as medidas do livro embalado, caso sejam usadas no cálculo do frete.</p>

                <div class="campos-grade quatro-colunas">

                    <div class="campo">

                        <label for="peso_kg">Peso (kg)</label>

                        <div class="input-sufixo"><input type="number" id="peso_kg" name="peso_kg" min="0.001" max="99999.999" step="0.001" inputmode="decimal" placeholder="0.350" value="<?= escapar($campos['peso_kg']) ?>"><span>kg</span></div>

                    </div>

                    <div class="campo">

                        <label for="altura_cm">Altura (cm)</label>

                        <div class="input-sufixo"><input type="number" id="altura_cm" name="altura_cm" min="0.01" max="999999.99" step="0.01" inputmode="decimal" placeholder="24.00" value="<?= escapar($campos['altura_cm']) ?>"><span>cm</span></div>

                    </div>

                    <div class="campo">

                        <label for="largura_cm">Largura (cm)</label>

                        <div class="input-sufixo"><input type="number" id="largura_cm" name="largura_cm" min="0.01" max="999999.99" step="0.01" inputmode="decimal" placeholder="16.00" value="<?= escapar($campos['largura_cm']) ?>"><span>cm</span></div>

                    </div>

                    <div class="campo">

                        <label for="comprimento_cm">Comprimento (cm)</label>

                        <div class="input-sufixo"><input type="number" id="comprimento_cm" name="comprimento_cm" min="0.01" max="999999.99" step="0.01" inputmode="decimal" placeholder="3.00" value="<?= escapar($campos['comprimento_cm']) ?>"><span>cm</span></div>

                    </div>

                </div>

            </section>



            <section class="form-secao" aria-labelledby="secao-apresentacao">

                <div class="form-secao-cabecalho">

                    <div><span class="form-indice">04 / catálogo</span><h2 id="secao-apresentacao">Descrição e capa</h2></div>

                </div>

                <div class="campos-grade duas-colunas">

                    <div class="campo campo-largo">

                        <label for="descricao">Descrição <span aria-hidden="true">*</span></label>

                        <textarea id="descricao" name="descricao" rows="7" required placeholder="Apresente o livro, sua proposta e os temas abordados."><?= escapar($campos['descricao']) ?></textarea>

                        <small class="campo-ajuda"><span id="descricao-contagem"><?= comprimentoTexto($campos['descricao']) ?></span> caracteres</small>

                    </div>

                    <div class="campo campo-largo">

                        <label for="chamadaEditorial">Chamada editorial <span aria-hidden="true">*</span></label>

                        <textarea

                            id="chamadaEditorial"

                            name="chamadaEditorial"

                            rows="3"

                            required

                            placeholder="Texto breve de apresentação para aparecer abaixo do autor no catálogo."

                        ><?= escapar($campos['chamadaEditorial']) ?></textarea>

                        <small class="campo-ajuda">Exibida abaixo da autoria na página inicial da editora.</small>

                    </div>

                    <div class="campo">

                        <label for="capa">Capa do livro <span aria-hidden="true">*</span></label>

                        <div class="arquivo-container">

                            <input type="file" id="capa" name="capa" accept="image/jpeg,image/png,image/webp" required>

                            <span>JPG, PNG ou WEBP — máximo de 5 MB.</span>

                        </div>

                    </div>

                    <div class="campo">

                        <label for="capa_tipo">Tipo da capa (MIME)</label>

                        <input type="text" id="capa_tipo" value="Detectado automaticamente" readonly aria-describedby="mime-ajuda">

                        <small class="campo-ajuda" id="mime-ajuda">Valor identificado e validado pelo PHP ao salvar; não precisa ser digitado.</small>

                    </div>

                </div>

            </section>



            <div class="form-rodape">

                <p>O código <strong>ID</strong> do livro é gerado automaticamente pelo banco de dados.</p>

                <div class="acoes">

                    <a href="admin.php" class="botao-voltar">cancelar</a>

                    <button type="submit" class="botao-cadastrar">cadastrar livro →</button>

                </div>

            </div>

        </form>

    </main>



    <script>

        const descricao = document.getElementById('descricao');

        const contador = document.getElementById('descricao-contagem');

        descricao.addEventListener('input', () => {

            contador.textContent = Array.from(descricao.value).length;

        });

        document.getElementById('capa').addEventListener('change', (*event*) => {

            const arquivo = event.target.files[0];

            document.getElementById('capa_tipo').value = arquivo

                ? (arquivo.type || 'Será identificado pelo servidor')

                : 'Detectado automaticamente';

        });

    </script>

</body>

</html>
