<?php
declare(strict_types=1);

/**
 * Roteador de DESENVOLVIMENTO para o servidor embutido do PHP.
 *
 * Inicie na raiz do projeto com:
 * php -S localhost:8000 -t . router.php
 *
 * O servidor embutido IGNORA arquivos .htaccess. Este roteador bloqueia
 * requisições HTTP a arquivos e pastas internas. Ele nao substitui a
 * configuracao segura de Apache/Nginx na hospedagem.
 */

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = parse_url($uri, PHP_URL_PATH);
if (!is_string($path)) {
    http_response_code(400);
    exit('Caminho inválido.');
}

// Decodifica escapes para verificar a rota antes de o servidor servir arquivos.
// Recusa caminhos suspeitos para não depender da normalização do sistema.
$path = rawurldecode($path);
if (str_contains($path, "\0") || str_contains($path, "\\") || str_contains($path, '%')) {
    http_response_code(403);
    exit('Acesso negado.');
}

$segments = explode('/', trim($path, '/'));
foreach ($segments as $segment) {
    if ($segment === '..' || $segment === '.' || str_starts_with($segment, '.')) {
        http_response_code(403);
        exit('Acesso negado.');
    }
}

$normalized = strtolower(trim($path, '/'));
$first = strtolower($segments[0] ?? '');
$last = strtolower((string) end($segments));

// Pastas internas não são públicas, mesmo que contenham PHP ou HTML.
$privateDirectories = ['vendor', 'tests', 'certificados', 'node_modules'];
$privateNames = [
    '.htaccess', '.gitignore', 'router.php', 'composer.json', 'composer.lock',
    'readme.md', 'guia_publicacao_kinghost.md', 'checklist_seguranca_kinghost.md',
    'integracao_nuvemshop.md',
];

$deny = in_array($first, $privateDirectories, true)
    || in_array($normalized, $privateNames, true)
    || preg_match('/\\.(?:sql|bak|backup|old|orig|key|pem|log|ini|lock|dist)(?:\\.|$)/i', $last) === 1
    || preg_match('/^(?:\\.env)(?:\\.|$)/i', $last) === 1;

// Restringe o Backend a endpoints HTTP conhecidos. Todos os outros arquivos
// PHP do Backend são bibliotecas internas e só devem ser usados via include.
if ($first === 'backend') {
    $publicEndpoints = [
        'capa.php',
        'fotoautor.php',
        'livro.php',
        'livros.php',
        'cotarfrete.php',
        'criarpagamento.php',
        'consultarpagamento.php',
        'webhookmercadopago.php',
        'criarpagamentonuvemshop.php',
        'webhooknuvemshop.php',
    ];
    $deny = $deny || count($segments) !== 2 || !in_array($last, $publicEndpoints, true);
}

if ($deny) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    exit('Acesso negado.');
}

// Devolve o processamento para o servidor embutido: PHP, CSS, JS e imagens.
return false;
