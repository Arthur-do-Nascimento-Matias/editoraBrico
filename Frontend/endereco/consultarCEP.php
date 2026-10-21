<?php

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function responder(int $status, array $dados): void
{
    http_response_code($status);

    echo json_encode(
        $dados,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

// Consulta pública: não exige login ou sessão.

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    responder(405, [
        'sucesso' => false,
        'mensagem' => 'Método não permitido.'
    ]);
}

// Obtém e valida o CEP.
$cepInformado = $_GET['cep'] ?? '';

$cep = is_string($cepInformado)
    ? preg_replace('/\D/', '', $cepInformado)
    : '';

if (!preg_match('/^\d{8}$/', $cep)) {
    responder(400, [
        'sucesso' => false,
        'mensagem' => 'CEP inválido.'
    ]);
}

// URL correta do ViaCEP.
$url = 'https://viacep.com.br/ws/' . $cep . '/json/';

if (!function_exists('curl_init')) {
    responder(500, [
        'sucesso' => false,
        'mensagem' => 'A extensão cURL não está habilitada.'
    ]);
}

$ch = curl_init();

if ($ch === false) {
    responder(500, [
        'sucesso' => false,
        'mensagem' => 'Não foi possível iniciar a consulta.'
    ]);
}

$configuracoes = [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_USERAGENT => 'EditoraBrico/1.0',
];

// Usa certificado personalizado somente se existir.
$certificado = __DIR__ . '/../../certificados/cacert.pem';

if (is_file($certificado) && is_readable($certificado)) {
    $configuracoes[CURLOPT_CAINFO] = $certificado;
}

curl_setopt_array($ch, $configuracoes);

// Executa a consulta.
$resposta = curl_exec($ch);

if ($resposta === false) {
    $erro = curl_error($ch);
    $codigoErro = curl_errno($ch);

    error_log(
        "Erro ViaCEP (cURL {$codigoErro}): {$erro}"
    );

    responder(502, [
        'sucesso' => false,
        'mensagem' => 'Não foi possível consultar o ViaCEP.'
    ]);
}

// Verifica o status HTTP.
$statusHTTP = curl_getinfo(
    $ch,
    CURLINFO_HTTP_CODE
);

if ($statusHTTP !== 200) {
    responder(502, [
        'sucesso' => false,
        'mensagem' => 'O ViaCEP retornou um erro.',
        'http' => $statusHTTP
    ]);
}

// Decodifica a resposta.
$dados = json_decode($resposta, true);

if (!is_array($dados)) {
    responder(502, [
        'sucesso' => false,
        'mensagem' => 'Resposta inválida do ViaCEP.'
    ]);
}

// Verifica se o CEP foi encontrado.
if (!empty($dados['erro'])) {
    responder(404, [
        'sucesso' => false,
        'mensagem' => 'CEP não encontrado.'
    ]);
}

// Retorna os dados do endereço.
responder(200, [
    'sucesso' => true,
    'cep' => $dados['cep'] ?? '',
    'logradouro' => $dados['logradouro'] ?? '',
    'bairro' => $dados['bairro'] ?? '',
    'localidade' => $dados['localidade'] ?? '',
    'uf' => $dados['uf'] ?? ''
]);
