<?php
require_once __DIR__ . '/../../Backend/modoLancamento.php';
bricoBloquearCheckout(strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest');


if (session_status() !== PHP_SESSION_ACTIVE) {

    session_start();

}

// Em requisições do formulário via fetch, devolve o destino sem navegar no fetch.
// No fluxo tradicional (inclusive retomarCheckout.php), mantém o HTTP 303.
function redirecionarCheckout(string $destino): void
{
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode(['redirect' => $destino], JSON_UNESCAPED_SLASHES);
        exit;
    }

    header('Location: ' . $destino, true, 303);
    exit;
}

$retomandoCheckout = defined('BRICO_RETOMANDO_CHECKOUT') && BRICO_RETOMANDO_CHECKOUT === true;

if (!$retomandoCheckout && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {

    header('Location: endereco.php');

    exit;

}

if ($retomandoCheckout) {

    // Dados originados de uma sessão validada no retomarCheckout.php.

    $pendente = $_SESSION['checkout_pendente'] ?? null;

    if (empty($_SESSION['id']) || !is_array($pendente)

        || !is_array($pendente['dados'] ?? null)) {

        http_response_code(403);

        exit('Não há checkout pendente para continuar.');

    }

    $_POST = $pendente['dados'];

}

require_once __DIR__ . '/../../Backend/conexao.php';

require_once __DIR__ . '/../../Backend/freteMelhorEnvio.php';

require_once __DIR__ . '/../../Backend/descontos.php';

require_once __DIR__ . '/../../Backend/nuvemshop.php';

$idUsuario = (int) ($_SESSION['id'] ?? 0);

// Com a Nuvemshop, o frete é calculado por ela no pagamento: o site só repassa o endereço.
$freteNaNuvemshop = bricoGatewayPagamento() === 'nuvemshop';

$idLivro = filter_var($_POST['id_livro'] ?? null, FILTER_VALIDATE_INT);

$servicoEscolhido = filter_var($_POST['servico_frete_id'] ?? null, FILTER_VALIDATE_INT);

$csrf = (string) ($_POST['csrf_token'] ?? '');

if ($csrf === '' || !hash_equals((string) ($_SESSION['csrf_checkout'] ?? ''), $csrf)) {

    http_response_code(403);

    exit('Sessão expirada. Volte à página do endereço e tente novamente.');

}

$cpf = preg_replace('/\D/', '', (string) ($_POST['cpf'] ?? ''));

$nome = trim((string) ($_POST['nome'] ?? ''));

$telefone = trim((string) ($_POST['telefone'] ?? ''));

$cep = preg_replace('/\D/', '', (string) ($_POST['cep'] ?? ''));

$rua = trim((string) ($_POST['rua'] ?? ''));

$bairro = trim((string) ($_POST['bairro'] ?? ''));

$cidade = trim((string) ($_POST['cidade'] ?? ''));

$estado = strtoupper(trim((string) ($_POST['estado'] ?? '')));

$numero = trim((string) ($_POST['numero'] ?? ''));

$complemento = trim((string) ($_POST['complemento'] ?? ''));

// Validar o CPF (mantém a validação do formulário original).

if (!preg_match('/^\d{11}$/', $cpf) || preg_match('/^(\d)\1{10}$/', $cpf)) {

    http_response_code(422);

    exit('CPF inválido.');

}

$soma = 0;

for ($i = 0; $i < 9; $i++) {

    $soma += (int) $cpf[$i] * (10 - $i);

}

$resto = $soma % 11;

$digito1 = $resto < 2 ? 0 : 11 - $resto;

if ($digito1 !== (int) $cpf[9]) {

    http_response_code(422);

    exit('CPF inválido.');

}

$soma = 0;

for ($i = 0; $i < 10; $i++) {

    $soma += (int) $cpf[$i] * (11 - $i);

}

$resto = $soma % 11;

$digito2 = $resto < 2 ? 0 : 11 - $resto;

if ($digito2 !== (int) $cpf[10]) {

    http_response_code(422);

    exit('CPF inválido.');

}

if (!$idLivro || $idLivro < 1) {

    http_response_code(422);

    exit('Livro inválido.');

}

if ($nome === '' || strlen($nome) > 150) {

    http_response_code(422);

    exit('Nome inválido.');

}

$telefoneNumeros = preg_replace('/[()\s-]/', '', $telefone);
if ($telefone === '' || strlen($telefone) > 30
    || !preg_match('/^[0-9()\s-]+$/', $telefone)
    || !preg_match('/^\d{10,11}$/', $telefoneNumeros)) {

    http_response_code(422);

    exit('Telefone inválido.');

}

if (!preg_match('/^\d{8}$/', $cep)) {

    http_response_code(422);

    exit('CEP inválido.');

}

if ($rua === '' || strlen($rua) > 255) {

    http_response_code(422);

    exit('Rua inválida.');

}

if ($bairro === '' || strlen($bairro) > 120) {

    http_response_code(422);

    exit('Bairro inválido.');

}

if ($cidade === '' || strlen($cidade) > 120) {

    http_response_code(422);

    exit('Cidade inválida.');

}

if (!preg_match('/^[A-Z]{2}$/', $estado)) {

    http_response_code(422);

    exit('Estado inválido.');

}

if ($numero === '' || strlen($numero) > 30 || !preg_match('/^\d+$/', $numero)) {

    http_response_code(422);

    exit('Número inválido.');

}

$tamanhoComplemento = function_exists('mb_strlen')
    ? mb_strlen($complemento, 'UTF-8')
    : preg_match_all('/./us', $complemento);
if ($tamanhoComplemento === false || $tamanhoComplemento > 150) {

    http_response_code(422);

    exit('Complemento muito longo.');

}

// Proteção: preço, peso, medidas e CEP vêm do banco/formulário validado.

if (!$freteNaNuvemshop) {
try {

    $livro = bricoLivroParaFrete($mysqli, (int) $idLivro);

} catch (Throwable $e) {

    http_response_code(422);

    exit(htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

}
}

if (!$freteNaNuvemshop) {
// Valida a cotação da sessão mesmo quando ela foi feita antes do login.

$cotacao = $_SESSION['cotacao_frete'] ?? null;

$usuarioDaCotacao = is_array($cotacao) ? ($cotacao['usuario'] ?? null) : null;

$usuarioCompativel = ($usuarioDaCotacao === null)

    || ($idUsuario > 0 && (int) $usuarioDaCotacao === $idUsuario);

if (!$servicoEscolhido || !is_array($cotacao)

    || !$usuarioCompativel

    || ($cotacao['livro'] ?? 0) !== (int) $idLivro

    || ($cotacao['cep'] ?? '') !== $cep

    || time() - (int) ($cotacao['criado_em'] ?? 0) > 600) {

    if ($retomandoCheckout && $idLivro) {

        unset($_SESSION['cotacao_frete']);

        redirecionarCheckout('endereco.php?id=' . (int) $idLivro . '&retomar=1');

    }

    error_log('validarEndereco 409: cotação de frete expirada ou CEP alterado (livro=' . (int) $idLivro . ').');
    http_response_code(409);

    exit('O cálculo de frete expirou ou o CEP foi alterado. Volte e consulte novamente.');

}

$opcaoOferecida = null;

foreach ($cotacao['opcoes'] as $opcao) {

    if ((int) $opcao['id'] === (int) $servicoEscolhido) {

        $opcaoOferecida = $opcao;

        break;

    }

}

if (!$opcaoOferecida) {

    http_response_code(422);

    exit('Escolha um serviço de entrega válido.');

}
}

// Só exige autenticação depois de validar os dados e a cotação.

// Os dados nunca são enviados na URL nem guardados em localStorage.

if ($idUsuario < 1) {

    $camposPermitidos = [

        'csrf_token', 'id_livro', 'servico_frete_id', 'cpf', 'cep',

        'rua', 'bairro', 'cidade', 'estado', 'numero', 'complemento',

        'nome', 'telefone',

    ];

    $dadosParaRetomar = [];

    foreach ($camposPermitidos as $campo) {

        $valor = $_POST[$campo] ?? '';

        if (!is_scalar($valor) || strlen((string) $valor) > 512) {

            http_response_code(422);

            exit('Dados de endereço inválidos.');

        }

        $dadosParaRetomar[$campo] = (string) $valor;

    }

    $_SESSION['checkout_pendente'] = [

        'id_livro' => (int) $idLivro,

        'criado_em' => time(),

        'dados' => $dadosParaRetomar,

    ];

    session_write_close();

    redirecionarCheckout('../login/login.php');

}

if (!$freteNaNuvemshop) {
try {

    // A cotação é refeita NO SERVIDOR antes de criar a compra.

    $opcoesAtuais = bricoCotarFrete($livro, $cep);

} catch (Throwable $e) {

    error_log('Erro na validação final do frete: ' . $e->getMessage());

    http_response_code(503);

    exit('Não foi possível confirmar o frete. Tente novamente.');

}

$opcaoAtual = null;

foreach ($opcoesAtuais as $opcao) {

    if ((int) $opcao['id'] === (int) $servicoEscolhido) {

        $opcaoAtual = $opcao;

        break;

    }

}

if (!$opcaoAtual || $opcaoAtual['valor_centavos'] !== $opcaoOferecida['valor_centavos']) {

    unset($_SESSION['cotacao_frete']);

    if ($retomandoCheckout) {

        redirecionarCheckout('endereco.php?id=' . (int) $idLivro . '&retomar=1');

    }

    error_log('validarEndereco 409: preço do frete mudou ou serviço indisponível (livro=' . (int) $idLivro . ').');
    http_response_code(409);

    exit('O preço do frete mudou ou o serviço ficou indisponível. Volte e refaça a cotação.');

}
}

// Consulta o preço e o desconto atuais no banco (nunca no formulário).

$stmtPreco = $mysqli->prepare(

    'SELECT preco, desconto_percentual FROM livro WHERE id = ? LIMIT 1'

);

$stmtPreco->bind_param('i', $idLivro);

$stmtPreco->execute();

$dadosPreco = $stmtPreco->get_result()->fetch_assoc();

$stmtPreco->close();

if (!$dadosPreco) {

    http_response_code(404);

    exit('Livro não encontrado.');

}

// Pagamento pela Nuvemshop: o livro precisa estar vinculado a um produto/variante dela.
// Confere antes de gravar a compra, para não deixar pedidos pendentes sem como pagar.
if (bricoGatewayPagamento() === 'nuvemshop') {
    $mapaNuvemshop = null;
    try {
        $stmtMapa = $mysqli->prepare(
            'SELECT nuvemshop_product_id, nuvemshop_variant_id FROM livro WHERE id = ? LIMIT 1'
        );
        $stmtMapa->bind_param('i', $idLivro);
        $stmtMapa->execute();
        $mapaNuvemshop = $stmtMapa->get_result()->fetch_assoc();
        $stmtMapa->close();
    } catch (Throwable $erroMapa) {
        error_log('Nuvemshop: colunas de mapeamento ausentes (migração instalada?): ' . $erroMapa->getMessage());
    }
    if (!$mapaNuvemshop
        || !ctype_digit(trim((string) $mapaNuvemshop['nuvemshop_product_id']))
        || !ctype_digit(trim((string) $mapaNuvemshop['nuvemshop_variant_id']))) {
        error_log('validarEndereco 409: livro ' . (int) $idLivro . ' sem vínculo válido com a Nuvemshop (product_id=' . json_encode($mapaNuvemshop['nuvemshop_product_id'] ?? null) . ' variant_id=' . json_encode($mapaNuvemshop['nuvemshop_variant_id'] ?? null) . ').');
        http_response_code(409);
        exit('Este livro ainda não está disponível para pagamento. Tente novamente mais tarde.');
    }
}

$subtotalCentavos = bricoPrecoComDescontoCentavos(

    $dadosPreco['preco'],

    $dadosPreco['desconto_percentual']

);

$freteCentavos = $freteNaNuvemshop ? 0 : (int) $opcaoAtual['valor_centavos'];

$subtotalLivro = $subtotalCentavos / 100;

$freteValor = $freteCentavos / 100;

$total = ($subtotalCentavos + $freteCentavos) / 100;

$nomeServico = $freteNaNuvemshop ? 'Nuvemshop' : $opcaoAtual['nome'];

$transportadora = $freteNaNuvemshop ? 'Nuvemshop' : $opcaoAtual['transportadora'];

$prazoDias = $freteNaNuvemshop ? null : $opcaoAtual['prazo_dias'];

$idServico = $freteNaNuvemshop ? 0 : (int) $opcaoAtual['id'];

$status = 'PENDENTE';

$statusPagamento = 'PENDENTE';

try {

    // É importante que compras e enderecos_pedidos utilizem InnoDB.

    // Se o endereço falhar, a compra também deve ser desfeita.

    $mysqli->begin_transaction();

    $stmtCompra = $mysqli->prepare(

        'INSERT INTO compras

         (id_user, id_livro, data_compra, subtotal_livro, frete_valor,

          frete_servico_id, frete_servico, frete_transportadora, frete_prazo_dias,

          total, status, status_pagamento)

         VALUES (?, ?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?)'

    );

    $stmtCompra->bind_param(

        'iiddissidss',

        $idUsuario, $idLivro, $subtotalLivro, $freteValor, $idServico,

        $nomeServico, $transportadora, $prazoDias,

        $total, $status, $statusPagamento

    );

    if (!$stmtCompra->execute()) {

        throw new RuntimeException('Não foi possível registrar a compra.');

    }

    $idCompra = (int) $mysqli->insert_id;

    $stmtCompra->close();

    if ($idCompra < 1) {

        throw new RuntimeException('Não foi possível identificar a compra.');

    }

    // Uma fotografia do endereço informado nesta compra. Compras futuras podem

    // usar outro endereço sem modificar os pedidos anteriores.

    $stmtEndereco = $mysqli->prepare(

        'INSERT INTO enderecos_pedidos

         (id_compra, nome, telefone, cep, rua, numero, complemento, bairro, cidade, estado)

         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'

    );

    $stmtEndereco->bind_param(

        'isssssssss',

        $idCompra, $nome, $telefone, $cep, $rua, $numero,

        $complemento, $bairro, $cidade, $estado

    );

    if (!$stmtEndereco->execute()) {

        throw new RuntimeException('Não foi possível salvar o endereço da compra.');

    }

    $stmtEndereco->close();

    $mysqli->commit();

} catch (Throwable $erro) {

    try { $mysqli->rollback(); } catch (Throwable $ignorado) {}

    error_log('Falha ao registrar compra e endereço: ' . $erro->getMessage());

    http_response_code(500);

    exit('Não foi possível registrar o pedido. Confira a configuração do banco e tente novamente.');

}

// O CPF é guardado temporariamente para criar o Pix.

// O ID da compra fica APENAS na sessão e não é incluído na URL de criação.

unset($_SESSION['cotacao_frete'], $_SESSION['checkout_pendente']);

$_SESSION['cpf_pagamento'] = $cpf;

$_SESSION['brico_compra_pagamento_id'] = $idCompra;

// Grava a sessão antes do redirecionamento HTTP 303.

session_write_close();

redirecionarCheckout(
    bricoGatewayPagamento() === 'nuvemshop'
        ? '../../Backend/criarPagamentoNuvemshop.php'
        : '../../Backend/criarPagamento.php'
);
