<?php
declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responder(int $http, array $dados): never
{
    http_response_code($http);

    echo json_encode(
        $dados,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

// Não exige login para consultar o frete.

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responder(405, [
        'sucesso' => false,
        'mensagem' => 'Método não permitido.'
    ]);
}

$entrada = json_decode(
    file_get_contents('php://input') ?: '',
    true
);

if (!is_array($entrada)) {
    responder(400, [
        'sucesso' => false,
        'mensagem' => 'JSON inválido.'
    ]);
}

$csrfRecebido = (string) ($entrada['csrf'] ?? '');

if (
    $csrfRecebido === '' ||
    !hash_equals(
        (string) ($_SESSION['csrf_checkout'] ?? ''),
        $csrfRecebido
    )
) {
    responder(403, [
        'sucesso' => false,
        'mensagem' => 'Sessão expirada. Recarregue a página.'
    ]);
}

$idLivro = filter_var(
    $entrada['id_livro'] ?? null,
    FILTER_VALIDATE_INT
);

$cep = preg_replace(
    '/\D/',
    '',
    (string) ($entrada['cep'] ?? '')
);

if (!$idLivro || !preg_match('/^\d{8}$/', $cep)) {
    responder(422, [
        'sucesso' => false,
        'mensagem' => 'Informe um livro e um CEP válidos.'
    ]);
}

require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/freteMelhorEnvio.php';

try {
    $livro = bricoLivroParaFrete($mysqli, $idLivro);

    
    $opcoes = bricoCotarFrete($livro, $cep);

    // Mantém apenas serviços dos Correios, exceto SEDEX
    $opcoes = array_values(array_filter(
        $opcoes,
        static function (array $servico): bool {
            return stripos(
                (string) ($servico['transportadora'] ?? ''),
                'Correios'
            ) !== false
            && stripos(
                (string) ($servico['nome'] ?? ''),
                'SEDEX'
            ) === false;
        }
    ));

    // Ordena do mais barato para o mais caro
    usort($opcoes, static fn($a, $b) =>
        $a['valor_centavos'] <=> $b['valor_centavos']
    );

    // Seleciona somente o mais barato
    $opcoes = array_slice($opcoes, 0, 1);


    if ($opcoes === []) {
        unset($_SESSION['cotacao_frete']);

        responder(422, [
            'sucesso' => false,
            'mensagem' => 'Nenhum serviço dos Correios disponível para este CEP.'
        ]);
    }

    // Permite armazenar a cotação mesmo sem usuário autenticado.
    $_SESSION['cotacao_frete'] = [
        'usuario' => isset($_SESSION['id'])
            ? (int) $_SESSION['id']
            : null,

        'livro' => (int) $idLivro,
        'cep' => $cep,
        'criado_em' => time(),
        'opcoes' => $opcoes,
    ];

    responder(200, [
        'sucesso' => true,

        'opcoes' => array_map(
            static fn($s) => [
                'id' => $s['id'],
                'nome' => $s['nome'],
                'transportadora' => $s['transportadora'],
                'valor' => number_format(
                    $s['valor_centavos'] / 100,
                    2,
                    '.',
                    ''
                ),
                'prazo_dias' => $s['prazo_dias'],
            ],
            $opcoes
        ),

        'subtotal' => number_format(
            (float) $livro['preco'],
            2,
            '.',
            ''
        ),
    ]);

} catch (Throwable $e) {
    error_log('Falha cotação frete: ' . $e->getMessage());

    responder(422, [
        'sucesso' => false,
        'mensagem' => $e->getMessage()
    ]);
}
