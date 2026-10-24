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

function eEndereco($valor): string
{
    return htmlspecialchars(
        (string) ($valor ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

// Exibe o e-mail abreviado, como no cabeçalho da loja.
function mascararEmailEndereco(string $email): string
{
    $partes = explode('@', trim($email), 2);

    if (
        count($partes) !== 2 ||
        $partes[0] === '' ||
        $partes[1] === ''
    ) {
        return '***';
    }

    [$nome, $dominio] = $partes;

    $caracteres = preg_split(
        '//u',
        $nome,
        -1,
        PREG_SPLIT_NO_EMPTY
    );

    if (!$caracteres) {
        return '***';
    }

    $visiveis = min(
        4,
        (int) floor(count($caracteres) / 2)
    );

    return implode(
        '',
        array_slice($caracteres, 0, $visiveis)
    ) . '***@' . $dominio;
}

function colunasEndereco(mysqli $db, string $tabela): array
{
    $colunas = [];

    try {
        $resultado = $db->query(
            'SHOW COLUMNS FROM `' . $tabela . '`'
        );

        while ($coluna = $resultado->fetch_assoc()) {
            $colunas[$coluna['Field']] = $coluna;
        }

        $resultado->free();
    } catch (Throwable $erro) {
        return [];
    }

    return $colunas;
}

function campoRealEndereco(
    array $colunas,
    array $alternativas
): ?string {
    foreach ($alternativas as $nome) {
        if (isset($colunas[$nome])) {
            return $nome;
        }
    }

    return null;
}

function enderecoPodeSerEditado(
    array $compra,
    string $statusCancelamento
): bool {
    $status = strtoupper(
        trim((string) ($compra['status'] ?? ''))
    );

    $pagamento = strtoupper(
        trim((string) ($compra['status_pagamento'] ?? ''))
    );

    $cancelamento = strtoupper(
        trim($statusCancelamento)
    );

    $permitidos = [
        'PENDENTE',
        'CATALOGADO',
        'EM_PREPARACAO',
        'EM PREPARACAO',
        'PREPARANDO',
        'CONFIRMADO'
    ];

    if (!in_array($status, $permitidos, true)) {
        return false;
    }

    if (in_array($pagamento, [
        'CANCELADO',
        'ESTORNADO',
        'REJEITADO',
        'REEMBOLSADO'
    ], true)) {
        return false;
    }

    if (
        $cancelamento !== '' &&
        $cancelamento !== 'RECUSADO'
    ) {
        return false;
    }

    if (
        !empty($compra['enviado_em']) ||
        !empty($compra['entregue_em'])
    ) {
        return false;
    }

    if (
        trim((string) ($compra['codigo_rastreio'] ?? '')) !== ''
    ) {
        return false;
    }

    return true;
}

function consultarCompraEndereco(
    mysqli $db,
    int $idCompra,
    int $idUsuario,
    string $colunaUsuario,
    bool $bloquear
): ?array {
    $sql = 'SELECT * FROM compras
            WHERE id = ? AND `' .
            $colunaUsuario . '` = ?
            LIMIT 1';

    if ($bloquear) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $db->prepare($sql);

    $stmt->bind_param(
        'ii',
        $idCompra,
        $idUsuario
    );

    $stmt->execute();

    $registro = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return $registro ?: null;
}

function ultimoCancelamentoEndereco(
    mysqli $db,
    int $idCompra
): string {
    $stmt = $db->prepare(
        'SELECT status
         FROM solicitacoes_cancelamento
         WHERE id_compra = ?
         ORDER BY id DESC
         LIMIT 1'
    );

    $stmt->bind_param('i', $idCompra);
    $stmt->execute();

    $registro = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return (string) ($registro['status'] ?? '');
}

function localizarEnderecoCompra(
    mysqli $db,
    array $compra,
    int $idUsuario,
    array $colunasCompras,
    bool $bloquear
): array {
    // Prioriza o endereço individual salvo junto ao pedido.
    $colunasSnapshot = colunasEndereco(
        $db,
        'enderecos_pedidos'
    );

    if (isset($colunasSnapshot['id_compra'])) {
        $sql = 'SELECT * FROM `enderecos_pedidos`
                WHERE `id_compra` = ?
                LIMIT 1' .
                ($bloquear ? ' FOR UPDATE' : '');

        $stmt = $db->prepare($sql);

        $id = (int) $compra['id'];

        $stmt->bind_param('i', $id);
        $stmt->execute();

        $registro = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if ($registro) {
            return [
                'tabela' => 'enderecos_pedidos',
                'colunas' => $colunasSnapshot,
                'dados' => $registro
            ];
        }
    }

    // Compatibilidade com pedidos que utilizam id_endereco.
    $colunas = colunasEndereco($db, 'enderecos');

    if (
        isset(
            $colunasCompras['id_endereco'],
            $colunas['id'],
            $colunas['id_usuario']
        ) &&
        !empty($compra['id_endereco'])
    ) {
        $sql = 'SELECT * FROM `enderecos`
                WHERE `id` = ?
                AND `id_usuario` = ?
                LIMIT 1' .
                ($bloquear ? ' FOR UPDATE' : '');

        $stmt = $db->prepare($sql);

        $id = (int) $compra['id_endereco'];

        $stmt->bind_param('ii', $id, $idUsuario);
        $stmt->execute();

        $registro = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if ($registro) {
            return [
                'tabela' => 'enderecos',
                'colunas' => $colunas,
                'dados' => $registro
            ];
        }
    }

    throw new RuntimeException(
        'Não foi possível localizar o endereço deste pedido. Entre em contato com a editora.'
    );
}

function executarAtualizacaoEndereco(
    mysqli $db,
    string $sql,
    array $valores,
    string $tipos
): void {
    $stmt = $db->prepare($sql);

    try {
        $referencias = [];

        foreach ($valores as $i => &$valor) {
            $referencias[$i] = &$valor;
        }

        unset($valor);

        $stmt->bind_param($tipos, ...$referencias);
        $stmt->execute();
    } finally {
        $stmt->close();
    }
}

$idUsuario = (int) $_SESSION['id'];

$idBruto = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    ? ($_POST['id_compra'] ?? null)
    : ($_GET['id'] ?? null);

$idCompra = filter_var(
    $idBruto,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if (!$idCompra) {
    http_response_code(400);
    exit('Pedido inválido.');
}

if (empty($_SESSION['csrf_editar_endereco_pedido'])) {
    $_SESSION['csrf_editar_endereco_pedido'] =
        bin2hex(random_bytes(32));
}

$csrf = (string) $_SESSION['csrf_editar_endereco_pedido'];

$nomesAlternativos = [
    'destinatario' => [
        'destinatario',
        'nome_destinatario',
        'destinatario_nome',
        'nome'
    ],
    'telefone' => [
        'telefone',
        'telefone_destinatario',
        'celular'
    ],
    'logradouro' => [
        'logradouro',
        'rua',
        'endereco'
    ],
    'numero' => ['numero'],
    'complemento' => ['complemento'],
    'bairro' => ['bairro'],
    'cep' => ['cep'],
    'cidade' => ['cidade'],
    'estado' => ['estado', 'uf'],
    'documento' => [
        'documento',
        'cpf',
        'cpf_destinatario'
    ],
];

$camposEditaveis = [
    'destinatario',
    'telefone',
    'logradouro',
    'numero',
    'complemento',
    'bairro'
];

$rotulos = [
    'destinatario' => 'Nome do destinatário',
    'telefone' => 'Telefone para entrega',
    'logradouro' => 'Rua / logradouro',
    'numero' => 'Número',
    'complemento' => 'Complemento',
    'bairro' => 'Bairro',
    'cep' => 'CEP',
    'cidade' => 'Cidade',
    'estado' => 'Estado (UF)',
    'documento' => 'Documento'
];

$erro = '';
$compra = null;
$endereco = null;
$mapaCampos = [];
$valoresFormulario = [];
$editavel = false;

try {
    $colunasCompras = colunasEndereco($mysqli, 'compras');

    $colunaUsuario = campoRealEndereco(
        $colunasCompras,
        ['id_user', 'id_usuario']
    );

    if ($colunaUsuario === null) {
        throw new RuntimeException(
            'A estrutura dos pedidos não permite verificar o proprietário.'
        );
    }

    $post = (
        $_SERVER['REQUEST_METHOD'] ?? 'GET'
    ) === 'POST';

    if ($post) {
        $mysqli->begin_transaction();
    }

    try {
        $compra = consultarCompraEndereco(
            $mysqli,
            (int) $idCompra,
            $idUsuario,
            $colunaUsuario,
            $post
        );

        if (!$compra) {
            http_response_code(404);

            throw new RuntimeException(
                'Pedido não encontrado na sua conta.'
            );
        }

        $statusCancelamento = ultimoCancelamentoEndereco(
            $mysqli,
            (int) $idCompra
        );

        $editavel = enderecoPodeSerEditado(
            $compra,
            $statusCancelamento
        );

        $endereco = localizarEnderecoCompra(
            $mysqli,
            $compra,
            $idUsuario,
            $colunasCompras,
            $post
        );

        $colunasEndereco = $endereco['colunas'];

        foreach ($nomesAlternativos as $nome => $possiveis) {
            $coluna = campoRealEndereco(
                $colunasEndereco,
                $possiveis
            );

            if ($coluna !== null) {
                $mapaCampos[$nome] = $coluna;

                $valoresFormulario[$nome] = (string) (
                    $endereco['dados'][$coluna] ?? ''
                );
            }
        }

        if (!isset(
            $mapaCampos['logradouro'],
            $mapaCampos['numero'],
            $mapaCampos['cep']
        )) {
            $editavel = false;

            throw new RuntimeException(
                'O cadastro de endereço deste pedido possui uma estrutura incompleta.'
            );
        }

        if ($post) {
            if (!hash_equals(
                $csrf,
                (string) ($_POST['csrf_token'] ?? '')
            )) {
                throw new RuntimeException(
                    'Sessão de segurança inválida. Atualize a página e tente novamente.'
                );
            }

            if (!$editavel) {
                throw new RuntimeException(
                    'O endereço não pode mais ser alterado: o pedido já foi enviado, cancelado ou está em processamento de cancelamento.'
                );
            }

            $alteracoes = [];

            foreach ($camposEditaveis as $campo) {
                if (!isset($mapaCampos[$campo])) {
                    continue;
                }

                $novo = trim(
                    (string) ($_POST[$campo] ?? '')
                );

                $limites = [
                    'destinatario' => 160,
                    'telefone' => 30,
                    'logradouro' => 255,
                    'numero' => 30,
                    'complemento' => 255,
                    'bairro' => 150
                ];

                $limite = $limites[$campo];

                $tipoSql = (string) (
                    $colunasEndereco[$mapaCampos[$campo]]['Type'] ?? ''
                );

                if (preg_match(
                    '/^varchar\((\d+)\)/i',
                    $tipoSql,
                    $m
                )) {
                    $limite = min(
                        $limite,
                        (int) $m[1]
                    );
                }

                $tamanho = function_exists('mb_strlen')
                    ? mb_strlen($novo, 'UTF-8')
                    : strlen($novo);

                if ($tamanho > $limite) {
                    throw new RuntimeException(
                        $rotulos[$campo] .
                        ' excede o limite de ' .
                        $limite . ' caracteres.'
                    );
                }

                if (
                    $campo !== 'complemento' &&
                    $novo === ''
                ) {
                    throw new RuntimeException(
                        'Preencha o campo ' .
                        $rotulos[$campo] . '.'
                    );
                }

                if (
                    $campo === 'telefone' &&
                    $novo !== ''
                ) {
                    $digitos = preg_replace(
                        '/\D+/',
                        '',
                        $novo
                    );

                    if (
                        strlen($digitos) < 10 ||
                        strlen($digitos) > 13
                    ) {
                        throw new RuntimeException(
                            'Informe um telefone válido com DDD.'
                        );
                    }
                }

                $alteracoes[$mapaCampos[$campo]] =
                    $novo === '' &&
                    $colunasEndereco[$mapaCampos[$campo]]['Null'] === 'YES'
                        ? null
                        : $novo;

                $valoresFormulario[$campo] = $novo;
            }

            if (!$alteracoes) {
                throw new RuntimeException(
                    'Este endereço não possui campos editáveis.'
                );
            }

            $sets = array_map(
                static fn($nome) => '`' . $nome . '` = ?',
                array_keys($alteracoes)
            );

            $valores = array_values($alteracoes);
            $tipos = str_repeat('s', count($valores));

            if ($endereco['tabela'] === 'enderecos_pedidos') {
                // Atualiza o endereço exclusivo deste pedido.
                $where = isset($colunasEndereco['id'])
                    ? '`id` = ? AND `id_compra` = ?'
                    : '`id_compra` = ?';

                if (isset($colunasEndereco['id'])) {
                    $valores[] = (int) $endereco['dados']['id'];
                    $tipos .= 'i';
                }

                $valores[] = (int) $idCompra;
                $tipos .= 'i';

                $sql = 'UPDATE `enderecos_pedidos` SET ' .
                    implode(', ', $sets) .
                    ' WHERE ' . $where . ' LIMIT 1';

                executarAtualizacaoEndereco(
                    $mysqli,
                    $sql,
                    $valores,
                    $tipos
                );
            } else {
                // Copia o endereço para preservar outros pedidos.
                $colunasClonar = [];

                foreach ($colunasEndereco as $nome => $definicao) {
                    $extra = strtoupper(
                        (string) ($definicao['Extra'] ?? '')
                    );

                    if (
                        $nome === 'id' ||
                        str_contains($extra, 'AUTO_INCREMENT') ||
                        str_contains($extra, 'GENERATED')
                    ) {
                        continue;
                    }

                    $colunasClonar[] = '`' . $nome . '`';
                }

                if (!$colunasClonar) {
                    throw new RuntimeException(
                        'Não há campos disponíveis para copiar o endereço.'
                    );
                }

                $lista = implode(', ', $colunasClonar);

                $sqlCopia = 'INSERT INTO `enderecos` (' .
                    $lista . ') SELECT ' . $lista .
                    ' FROM `enderecos`
                      WHERE `id` = ?
                      AND `id_usuario` = ?
                      LIMIT 1';

                executarAtualizacaoEndereco(
                    $mysqli,
                    $sqlCopia,
                    [
                        (int) $endereco['dados']['id'],
                        $idUsuario
                    ],
                    'ii'
                );

                $novoId = (int) $mysqli->insert_id;

                if ($novoId < 1) {
                    throw new RuntimeException(
                        'Não foi possível salvar uma cópia do endereço.'
                    );
                }

                $valores[] = $novoId;
                $tipos .= 'i';

                $sql = 'UPDATE `enderecos` SET ' .
                    implode(', ', $sets) .
                    ' WHERE `id` = ? LIMIT 1';

                executarAtualizacaoEndereco(
                    $mysqli,
                    $sql,
                    $valores,
                    $tipos
                );

                executarAtualizacaoEndereco(
                    $mysqli,
                    'UPDATE `compras`
                     SET `id_endereco` = ?
                     WHERE `id` = ?
                     AND `' . $colunaUsuario . '` = ?
                     LIMIT 1',
                    [
                        $novoId,
                        (int) $idCompra,
                        $idUsuario
                    ],
                    'iii'
                );
            }

            $mysqli->commit();

            $_SESSION['flash_endereco_pedido'] =
                'Endereço de entrega atualizado com sucesso para o pedido #' .
                (int) $idCompra . '.';

            $_SESSION['csrf_editar_endereco_pedido'] =
                bin2hex(random_bytes(32));

            header(
                'Location: meusPedidos.php',
                true,
                303
            );
            exit;
        }
    } catch (Throwable $interno) {
        if ($post) {
            $mysqli->rollback();
        }

        throw $interno;
    }
} catch (RuntimeException $e) {
    $erro = $e->getMessage();

    if (
        ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    ) {
        foreach ($camposEditaveis as $campo) {
            if (isset($mapaCampos[$campo])) {
                $valoresFormulario[$campo] =
                    (string) ($_POST[$campo] ?? '');
            }
        }
    }
} catch (Throwable $e) {
    error_log(
        'Falha na edição do endereço do pedido #' .
        (int) $idCompra . ': ' .
        $e->getMessage()
    );

    $erro =
        'Não foi possível consultar ou salvar o endereço. Verifique a estrutura do banco de dados.';
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >
    <meta name="theme-color" content="#faf6ec">

    <title>
        Editar endereço do pedido #<?= (int) $idCompra ?> | Editora Bricô
    </title>

    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >
    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >
    <link
        href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800&family=Space+Mono:wght@400;700&display=swap"
        rel="stylesheet"
    >

    <!-- Mesmo CSS de header da página inicial. -->
    <link
        rel="stylesheet"
        href="../../index.css?v=header-5-20261017"
    >

    <link
        rel="icon"
        type="image/png"
        href="../imgs/faviconPreto.png"
        media="(prefers-color-scheme: light)"
    >

    <link
        rel="icon"
        type="image/png"
        href="../imgs/faviconBranco.png"
        media="(prefers-color-scheme: dark)"
    >

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #faf6ec;
            color: #171820;
            font-family: Archivo, sans-serif;
        }

        a {
            color: inherit;
        }

        .pagina {
            max-width: 900px;
            margin: 0 auto;
            padding: 55px 24px 95px;
        }

        .sobretitulo {
            font: 700 11px 'Space Mono', monospace;
            letter-spacing: .08em;
            color: #68002f;
        }

        h1 {
            margin: 14px 0 12px;
            font-size: clamp(35px, 6vw, 68px);
            line-height: 1;
            letter-spacing: -.05em;
        }

        .intro {
            max-width: 710px;
            line-height: 1.65;
            color: #4c4c4c;
            margin-bottom: 27px;
        }

        .card {
            padding: clamp(22px, 4vw, 38px);
            background: #fffdf8;
            border: 1px solid #c9c5be;
        }

        .info {
            padding: 15px 18px;
            border-left: 4px solid #68002f;
            background: #f2eae5;
            font-size: 13px;
            line-height: 1.65;
            margin: 0 0 26px;
        }

        .info a {
            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .erro {
            padding: 16px;
            border-left: 4px solid #a33333;
            background: #fff0ed;
            line-height: 1.5;
            margin-bottom: 22px;
        }

        .campos {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 22px;
        }

        .campo {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .campo.largo {
            grid-column: 1 / -1;
        }

        .campo label {
            font: 700 11px 'Space Mono', monospace;
        }

        .campo input {
            width: 100%;
            min-width: 0;
            padding: 13px 14px;
            border: 1px solid #93908a;
            border-radius: 0;
            background: #faf6ec;
            color: #171820;
            font: 500 15px Archivo, sans-serif;
        }

        .campo input:focus {
            outline: 2px solid #68002f;
            outline-offset: 2px;
        }

        .campo input[readonly] {
            background: #eeece6;
            color: #626262;
            cursor: default;
        }

        .campo small {
            line-height: 1.5;
            color: #65605c;
            font-size: 12px;
        }

        .rodape {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            padding-top: 28px;
        }

        .botao {
            padding: 15px 22px;
            background: #68002f;
            color: #faf6ec;
            border: 1px solid #68002f;
            cursor: pointer;
            font: 700 12px 'Space Mono', monospace;
            text-decoration: none;
        }

        .voltar {
            font: 700 12px 'Space Mono', monospace;
            text-decoration: underline;
            text-underline-offset: 4px;
        }

        @media (max-width: 600px) {
            .pagina {
                padding: 38px 18px 70px;
            }

            .campos {
                grid-template-columns: 1fr;
            }

            .campo.largo {
                grid-column: auto;
            }

            .rodape {
                align-items: stretch;
                flex-direction: column;
            }

            .botao {
                text-align: center;
            }
        }
    </style>
</head>

<body>
    <!-- HEADER PADRÃO DA EDITORA BRICÔ -->
    <header class="header">
        <div class="logo-header">
            <a
                href="../../index.php"
                aria-label="Página inicial da Editora Bricô"
            >
                <img
                    src="../imgs/isotipoPreto.png"
                    alt="Editora Bricô"
                    draggable="false"
                >
            </a>
        </div>

        <nav
            class="menu-principal"
            aria-label="Navegação principal"
        >
            <a href="../../index.php#livros">livros</a>
            <a href="../sobrenos/sobreNos.php">sobre</a>
            <a href="../../index.php#contato">contato</a>
            <a href="meusPedidos.php">Meus pedidos</a>
            <a href="../autores/autores.php">autores</a>
        </nav>

        <div class="header-direita">
            <span class="login-header">
                olá,
                <?= eEndereco(
                    mascararEmailEndereco(
                        (string) ($_SESSION['email'] ?? '')
                    )
                ) ?>
            </span>

            <?php if (
                isset($_SESSION['adm']) &&
                (int) $_SESSION['adm'] === 1
            ): ?>
                <a
                    href="../admin/admin.php"
                    class="login-header"
                >
                    painel
                </a>
            <?php endif; ?>
        </div>
    </header>

    <main class="pagina">
        <span class="sobretitulo">
            MINHA CONTA / PEDIDO #<?= (int) $idCompra ?>
        </span>

        <h1>
            Alterar endereço<span style="color:#68002f">.</span>
        </h1>

        <p class="intro">
            Confira as informações para entrega da sua compra.
            É possível corrigir os dados enquanto o pedido
            não tiver sido enviado.
        </p>

        <?php if ($erro !== ''): ?>
            <div class="erro" role="alert">
                <?= eEndereco($erro) ?>
            </div>
        <?php endif; ?>

        <?php if ($endereco !== null): ?>
            <div class="card">
                <div class="info">
                    O <strong>CEP, a cidade, o estado e o documento</strong>
                    são mantidos porque podem interferir no frete
                    e nos dados fiscais.

                    Para alterar esses campos, entre em contato com
                    <a href="mailto:contato@bricoeditora.com.br">
                        contato@bricoeditora.com.br
                    </a>
                    antes do envio.
                </div>

                <?php if (!$editavel): ?>
                    <p class="erro">
                        Este pedido já está em uma etapa que não
                        permite mudanças no endereço.

                        Entre em contato com a editora se precisar de ajuda.
                    </p>
                <?php endif; ?>

                <form
                    method="POST"
                    action="editarEnderecoPedido.php"
                    autocomplete="on"
                >
                    <input
                        type="hidden"
                        name="id_compra"
                        value="<?= (int) $idCompra ?>"
                    >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= eEndereco($csrf) ?>"
                    >

                    <div class="campos">
                        <?php foreach ($rotulos as $campo => $titulo): ?>
                            <?php
                                if (!isset($mapaCampos[$campo])) {
                                    continue;
                                }

                                $somenteLeitura =
                                    !$editavel ||
                                    !in_array(
                                        $campo,
                                        $camposEditaveis,
                                        true
                                    );

                                $obrigatorio =
                                    $campo !== 'complemento' &&
                                    !$somenteLeitura;

                                $largura = in_array(
                                    $campo,
                                    ['logradouro', 'complemento'],
                                    true
                                ) ? ' largo' : '';
                            ?>

                            <div class="campo<?= $largura ?>">
                                <label for="campo-<?= eEndereco($campo) ?>">
                                    <?= eEndereco($titulo) ?>
                                    <?= $obrigatorio ? ' *' : '' ?>
                                </label>

                                <input
                                    id="campo-<?= eEndereco($campo) ?>"
                                    name="<?= eEndereco($campo) ?>"
                                    type="<?= $campo === 'telefone' ? 'tel' : 'text' ?>"
                                    value="<?= eEndereco($valoresFormulario[$campo] ?? '') ?>"
                                    <?= $somenteLeitura ? 'readonly' : '' ?>
                                    <?= $obrigatorio ? 'required' : '' ?>
                                    autocomplete="<?= $campo === 'telefone' ? 'tel' : 'off' ?>"
                                >
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="rodape">
                        <a
                            class="voltar"
                            href="meusPedidos.php"
                        >
                            ← voltar aos meus pedidos
                        </a>

                        <?php if ($editavel): ?>
                            <button
                                class="botao"
                                type="submit"
                            >
                                salvar alterações →
                            </button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        <?php else: ?>
            <a
                class="voltar"
                href="meusPedidos.php"
            >
                ← voltar aos meus pedidos
            </a>
        <?php endif; ?>
    </main>
</body>
</html>
