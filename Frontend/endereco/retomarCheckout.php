<?php
require_once __DIR__ . '/../../Backend/modoLancamento.php';
bricoBloquearCheckout();
require_once __DIR__ . '/../../Backend/nuvemshop.php';

// Frontend/endereco/retomarCheckout.php
// Continua uma compra iniciada antes do login, sem expor CPF/endereço na URL.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    exit('Método não permitido.');
}
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php', true, 302);
    exit;
}
$pendente = $_SESSION['checkout_pendente'] ?? null;
if (!is_array($pendente) || !is_array($pendente['dados'] ?? null)) {
    header('Location: ../../index.php', true, 302);
    exit;
}
$idLivro = filter_var($pendente['id_livro'] ?? null, FILTER_VALIDATE_INT);
if (!$idLivro || $idLivro < 1) {
    unset($_SESSION['checkout_pendente']);
    header('Location: ../../index.php', true, 302);
    exit;
}

// Após longo tempo no login/cadastro, devolve os campos preenchidos para
// nova seleção de frete. Nunca cobra com cotação antiga.
$cotacao = $_SESSION['cotacao_frete'] ?? null;
$pendenteExpirou = time() - (int) ($pendente['criado_em'] ?? 0) > 3600;
// Com a Nuvemshop não há cotação de frete no site, então ela nunca "expira".
$freteExpirou = bricoGatewayPagamento() !== 'nuvemshop'
    && (!is_array($cotacao)
        || (int) ($cotacao['livro'] ?? 0) !== (int) $idLivro
        || time() - (int) ($cotacao['criado_em'] ?? 0) > 600);

if ($pendenteExpirou || $freteExpirou) {
    if ($pendenteExpirou) {
        unset($_SESSION['cotacao_frete']);
    }
    session_write_close();
    header('Location: endereco.php?id=' . (int) $idLivro . '&retomar=1', true, 303);
    exit;
}

// Executa o mesmo validador que recebe o POST original. O validador lê
// os dados exclusivamente da sessão e confirma novamente preço e frete.
define('BRICO_RETOMANDO_CHECKOUT', true);
require __DIR__ . '/validarEndereco.php';
