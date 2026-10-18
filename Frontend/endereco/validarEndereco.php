<?php
session_start();

if (!isset($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: endereco.php');
    exit;
}

require_once __DIR__ . '/../../Backend/conexao.php';
require_once __DIR__ . '/../../Backend/descontos.php';
require_once __DIR__ . '/../../Backend/freteMelhorEnvio.php';

$idUsuario = (int) $_SESSION['id'];
$idLivro = filter_input(INPUT_POST, 'id_livro', FILTER_VALIDATE_INT);
$servicoEscolhido = filter_input(INPUT_POST, 'servico_frete_id', FILTER_VALIDATE_INT);
$precoExibidoCentavos = filter_input(INPUT_POST, 'preco_exibido_centavos', FILTER_VALIDATE_INT);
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
if ($telefone === '' || strlen($telefone) > 30) {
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
if ($numero === '' || strlen($numero) > 30) {
    http_response_code(422);
    exit('Número inválido.');
}
if (strlen($complemento) > 150) {
    http_response_code(422);
    exit('Complemento muito longo.');
}

// Proteção: preço, peso, medidas e CEP vêm do banco/formulário validado.
try {
    $livro = bricoLivroParaFrete($mysqli, (int) $idLivro);
} catch (Throwable $e) {
    http_response_code(422);
    exit(htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}

// Exige uma cotação recente desta sessão, deste usuário e para o mesmo livro/CEP.
$cotacao = $_SESSION['cotacao_frete'] ?? null;
if (!$servicoEscolhido || !is_array($cotacao)
    || ($cotacao['usuario'] ?? 0) !== $idUsuario
    || ($cotacao['livro'] ?? 0) !== (int) $idLivro
    || ($cotacao['cep'] ?? '') !== $cep
    || time() - (int) ($cotacao['criado_em'] ?? 0) > 600) {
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
    http_response_code(409);
    exit('O preço do frete mudou ou o serviço ficou indisponível. Volte e refaça a cotação.');
}

$stmtDesconto = $mysqli->prepare('SELECT preco, desconto_percentual FROM livro WHERE id = ? LIMIT 1');
$stmtDesconto->bind_param('i', $idLivro);
$stmtDesconto->execute();
$valoresLivro = $stmtDesconto->get_result()->fetch_assoc();
$stmtDesconto->close();
if (!$valoresLivro) { http_response_code(404); exit('Livro não encontrado.'); }
$subtotalCentavos = bricoPrecoComDescontoCentavos($valoresLivro['preco'], $valoresLivro['desconto_percentual']);
if ($precoExibidoCentavos === false || $precoExibidoCentavos === null || $subtotalCentavos !== (int) $precoExibidoCentavos) {
    http_response_code(409);
    exit('O preço do livro mudou. Volte à página de entrega, confira o novo valor e faça uma nova cotação antes de pagar.');
}
$freteCentavos = (int) $opcaoAtual['valor_centavos'];
$subtotalLivro = $subtotalCentavos / 100;
$freteValor = $freteCentavos / 100;
$total = ($subtotalCentavos + $freteCentavos) / 100;
$nomeServico = $opcaoAtual['nome'];
$transportadora = $opcaoAtual['transportadora'];
$prazoDias = $opcaoAtual['prazo_dias'];
$idServico = (int) $opcaoAtual['id'];
$status = 'PENDENTE';
$statusPagamento = 'PENDENTE';

try {
    // É importante que compras e enderecos_pedidos utilizem InnoDB.
    // Se o endereço falhar, a compra também deve ser desfeita.
    $mysqli->begin_transaction();

    // Trava o preço durante o registro, impedindo que o desconto mude
    // entre a conferência visual e a criação do pedido.
    $stmtPreco = $mysqli->prepare('SELECT preco, desconto_percentual FROM livro WHERE id = ? FOR UPDATE');
    $stmtPreco->bind_param('i', $idLivro);
    $stmtPreco->execute();
    $precoTravado = $stmtPreco->get_result()->fetch_assoc();
    $stmtPreco->close();
    if (!$precoTravado || bricoPrecoComDescontoCentavos($precoTravado['preco'], $precoTravado['desconto_percentual']) !== $subtotalCentavos) {
        throw new RuntimeException('O preço do livro mudou durante o checkout.');
    }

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
    if ($erro->getMessage() === 'O preço do livro mudou durante o checkout.') {
        http_response_code(409);
        exit('O desconto mudou enquanto você preenchia o pedido. Reabra a página de entrega para conferir o valor.');
    }
    error_log('Falha ao registrar compra e endereço: ' . $erro->getMessage());
    http_response_code(500);
    exit('Não foi possível registrar o pedido. Confira a configuração do banco e tente novamente.');
}

// O CPF é guardado temporariamente para criar o Pix.
// O ID da compra fica APENAS na sessão e não é incluído na URL de criação.
unset($_SESSION['cotacao_frete']);
$_SESSION['cpf_pagamento'] = $cpf;
$_SESSION['brico_compra_pagamento_id'] = $idCompra;

// Grava a sessão antes do redirecionamento HTTP 303.
session_write_close();
header('Location: ../../Backend/criarPagamento.php', true, 303);
exit;
