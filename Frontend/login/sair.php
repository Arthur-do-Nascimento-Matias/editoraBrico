<?php

declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');

// Só aceita o envio do próprio botão (POST + token), evitando logout forçado por links.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'
    || !hash_equals((string) ($_SESSION['csrf_sair'] ?? ''), (string) ($_POST['csrf_token'] ?? ''))
    || empty($_SESSION['csrf_sair'])) {
    header('Location: ../../index.php', true, 303);
    exit;
}

// 1. Apaga os dados da sessão.
$_SESSION = [];

// 2. Expira o cookie com o token de sessão no navegador.
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 3600,
        'path'     => $p['path'],
        'domain'   => $p['domain'],
        'secure'   => $p['secure'],
        'httponly' => $p['httponly'],
        'samesite' => $p['samesite'] ?: 'Lax',
    ]);
}

// 3. Destrói a sessão no servidor.
session_destroy();

header('Location: ../../index.php', true, 303);
exit;
