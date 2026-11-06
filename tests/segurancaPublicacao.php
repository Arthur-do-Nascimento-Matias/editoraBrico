<?php
declare(strict_types=1);

// Testes estáticos de segurança da publicação, sem acessar banco ou rede.
$root = dirname(__DIR__);
function exigirSeguranca(bool $ok, string $mensagem): void
{
    if ($ok) {
        return;
    }
    fwrite(STDERR, 'FALHA: ' . $mensagem . PHP_EOL);
    exit(1);
}

$apache = file_get_contents($root . '/.htaccess');
$backend = file_get_contents($root . '/Backend/.htaccess');
$cd = file_get_contents($root . '/.github/workflows/cd-preparar.yml');
exigirSeguranca(is_string($apache), '.htaccess ausente');
exigirSeguranca(is_string($backend), 'Backend/.htaccess ausente');
exigirSeguranca(is_string($cd), 'Workflow CD ausente');

exigirSeguranca(str_contains($apache, 'Options -Indexes'), 'listagem de diretorios nao bloqueada');
exigirSeguranca(str_contains($apache, 'vendor|tests'), 'diretorios internos sem bloqueio HTTP');
exigirSeguranca(str_contains($backend, 'conexao|config|configEmail'), 'configs Backend sem regra HTTP');
exigirSeguranca(str_contains($cd, 'cp -a index.php index.css main.js .htaccess Backend Frontend vendor release/'), 'CD nao inclui .htaccess raiz');
exigirSeguranca(str_contains($cd, 'test -f release/Backend/.htaccess'), 'CD nao verifica .htaccess do Backend');
exigirSeguranca(str_contains($cd, 'include-hidden-files: true'), 'upload de artifact nao preserva .htaccess');
foreach (['conexao.php', 'config.php', 'configEmail.php', 'configFrete.php', 'testeMercadoPago.php'] as $name) {
    exigirSeguranca(str_contains($cd, 'rm -f release/Backend/' . $name), 'CD nao remove ' . $name);
}
echo 'OK: protecoes da publicacao previstas no pacote. Validacao HTTP real ainda obrigatoria.' . PHP_EOL;
