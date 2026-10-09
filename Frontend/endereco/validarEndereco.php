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

$idUsuario = (int) $_SESSION['id'];
$idLivro = filter_input(INPUT_POST, 'id_livro', FILTER_VALIDATE_INT);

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

// O valor do pedido sempre vem do banco, nunca do campo enviado pelo cliente.
$stmtLivro = $mysqli->prepare('SELECT id, titulo, preco FROM livro WHERE id = ? LIMIT 1');
$stmtLivro->bind_param('i', $idLivro);
$stmtLivro->execute();
$livro = $stmtLivro->get_result()->fetch_assoc();
$stmtLivro->close();
if (!$livro) {
    http_response_code(404);
    exit('Livro não encontrado.');
}
$total = (float) $livro['preco'];
$status = 'PENDENTE';
$statusPagamento = 'PENDENTE';

try {
    // É importante que compras e enderecos_pedidos utilizem InnoDB.
    // Se o endereço falhar, a compra também deve ser desfeita.
    $mysqli->begin_transaction();

    $stmtCompra = $mysqli->prepare(
        'INSERT INTO compras
         (id_user, id_livro, data_compra, total, status, status_pagamento)
         VALUES (?, ?, CURDATE(), ?, ?, ?)'
    );
    $stmtCompra->bind_param('iidss', $idUsuario, $idLivro, $total, $status, $statusPagamento);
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

// CPF apenas temporário; não o gravamos na nova tabela de endereços.
$_SESSION['cpf_pagamento'] = $cpf;
header('Location: ../../Backend/criarPagamento.php?id=' . urlencode((string) $idCompra), true, 303);
exit;
