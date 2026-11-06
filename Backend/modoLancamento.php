<?php
declare(strict_types=1);

/**
 * Modo catálogo da primeira publicação da Brico Editora.
 *
 * INTENCIONALMENTE desativado: a primeira versão não recebe compras.
 * Para habilitar vendas no futuro, é necessário revisar checkout, integrações
 * de pagamento, segurança e realizar uma alteração de código revisada.
 */
function bricoVendasHabilitadas(): bool
{
    return false;
}

/**
 * Bloqueia qualquer requisição de checkout no servidor, mesmo que o visitante
 * tente acessar a URL diretamente, sem passar pelos botões do site.
 */
function bricoBloquearCheckout(bool $respostaJson = false): void
{
    if (bricoVendasHabilitadas()) {
        return;
    }

    http_response_code(503);
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');

    $mensagem = 'As vendas da Brico Editora ainda não estão disponíveis. Conheça nossos livros no catálogo.';

    if ($respostaJson) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(
            ['sucesso' => false, 'erro' => 'VENDAS_INDISPONIVEIS', 'mensagem' => $mensagem],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        exit;
    }

    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Vendas em breve | Brico Editora</title>'
        . '<style>body{margin:0;padding:40px 18px;font:16px/1.6 Arial,sans-serif;background:#faf6ec;color:#171820}'
        . 'main{max-width:620px;margin:50px auto;padding:30px;border:1px solid #d8d0c0;background:#fffdf8}'
        . 'h1{font-size:28px}a{color:#68002f;font-weight:700}</style></head>'
        . '<body><main><h1>Vendas em breve</h1><p>'
        . htmlspecialchars($mensagem, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</p><a href="/index.php#livros">Voltar ao catálogo</a></main></body></html>';
    exit;
}
