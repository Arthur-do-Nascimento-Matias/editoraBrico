<?php
declare(strict_types=1);

/**
 * MODELO SEM SEGREDOS — não alterar este arquivo no Git.
 *
 * Copie-o localmente para Backend/conexao.php (nome ignorado pelo Git).
 * A hospedagem precisa fornecer as variáveis de ambiente BRICO_DB_* ao PHP.
 *
 * IMPORTANTE: cada "require" deve criar uma nova conexão em $mysqli, pois
 * algumas rotinas da Brico a reabrem após operações HTTP longas.
 */

$host = trim((string) getenv('BRICO_DB_HOST'));
$banco = trim((string) getenv('BRICO_DB_NAME'));
$usuario = trim((string) getenv('BRICO_DB_USER'));
$senha = getenv('BRICO_DB_PASSWORD');
$portaTexto = (string) (getenv('BRICO_DB_PORT') ?: '3306');

if ($host === '' || $banco === '' || $usuario === '' || !is_string($senha) || $senha === '') {
    throw new RuntimeException('Configuração do banco incompleta (BRICO_DB_*).');
}

if (!ctype_digit($portaTexto) || (int) $portaTexto < 1 || (int) $portaTexto > 65535) {
    throw new RuntimeException('Porta do banco inválida.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $mysqli = new mysqli($host, $usuario, $senha, $banco, (int) $portaTexto);
    $mysqli->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    // Não registrar senha, DSN ou o texto detalhado de erros na resposta HTTP.
    error_log('[BRICO MYSQL] Falha ao estabelecer conexão com o banco.');
    throw new RuntimeException('Banco temporariamente indisponível.');
}
