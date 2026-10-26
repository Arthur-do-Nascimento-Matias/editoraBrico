<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Método não permitido.');
}
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php');
    exit;
}

require_once __DIR__ . '/../../Backend/conexao.php';
require_once __DIR__ . '/../../Backend/enviarEmailPedido.php';

function voltarCompras(string $tipo, string $mensagem, int $id = 0): void
{
    $_SESSION['retorno_compras_admin'] = ['tipo' => $tipo, 'mensagem' => $mensagem];
    $fragmento = $id > 0 ? '#pedido-' . $id : '';
    header('Location: compras.php' . $fragmento, true, 303);
    exit;
}

// Não confie somente no papel armazenado na sessão.
$idAdmin = (int) $_SESSION['id'];
$stmt = $mysqli->prepare('SELECT adm FROM usuarios WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $idAdmin);
$stmt->execute();
$adm = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$adm || (int) $adm['adm'] !== 1) {
    http_response_code(403);
    exit('Acesso negado.');
}

$token = (string) ($_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf_compras_admin']) ||
    !hash_equals((string) $_SESSION['csrf_compras_admin'], $token)) {
    http_response_code(403);
    exit('Sessão de formulário inválida. Atualize a página e tente novamente.');
}
$idCompra = filter_var($_POST['id_compra'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1]
]);
if ($idCompra === false || $idCompra === null) {
    voltarCompras('erro', 'Selecione um pedido válido.');
}
$acao = (string) ($_POST['acao'] ?? '');

if ($acao === 'reenviar_email') {
    $tipo = (string) ($_POST['tipo_notificacao'] ?? '');
    if (!in_array($tipo, ['ENVIO', 'ENTREGA'], true)) {
        voltarCompras('erro', 'Tipo de notificação inválido.', $idCompra);
    }

    $stmt = $mysqli->prepare(
        'SELECT id, status FROM notificacoes_pedidos WHERE id_compra = ? AND tipo = ? LIMIT 1'
    );
    $stmt->bind_param('is', $idCompra, $tipo);
    $stmt->execute();
    $notificacao = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // NÃO reenviar status NULL ou ENVIANDO sem conferência: o SMTP pode ter aceitado a mensagem.
    if (!$notificacao || !in_array($notificacao['status'], ['PENDENTE', 'ERRO'], true)) {
        voltarCompras('erro', 'Notificação indisponível para reenvio. Verifique o status no banco.', $idCompra);
    }
    try {
        $envio = bricoEnviarNotificacao($mysqli, (int) $notificacao['id']);
        voltarCompras(!empty($envio['ok']) ? 'sucesso' : 'aviso',
            (string) ($envio['mensagem'] ?? 'Não foi possível confirmar o envio.'), $idCompra);
    } catch (Throwable $e) {
        error_log('[BRICO EMAIL] Reenvio do pedido #' . $idCompra . ': ' . $e->getMessage());
        voltarCompras('aviso', 'Não foi possível reenviar o e-mail. Consulte o log do PHP.', $idCompra);
    }
}

if ($acao !== 'alterar_status') {
    voltarCompras('erro', 'Ação inválida.', $idCompra);
}

$novoStatus = (string) ($_POST['novo_status'] ?? '');
if (!in_array($novoStatus, ['EM_PREPARACAO', 'ENVIADO', 'ENTREGUE'], true)) {
    voltarCompras('erro', 'Status de entrega inválido.', $idCompra);
}

$codigoRastreio = trim((string) ($_POST['codigo_rastreio'] ?? ''));
if ($novoStatus === 'ENVIADO' &&
    !preg_match('/^[A-Za-z0-9._\/\- ]{4,100}$/D', $codigoRastreio)) {
    voltarCompras('erro', 'Informe um código de rastreio válido (4 a 100 caracteres).', $idCompra);
}

// Ler e validar a nota fiscal ANTES da transação. O banco é a única cópia
// persistida do PDF, inclusive para reenvios posteriores da notificação.
$notaPdf = null;
if ($novoStatus === 'ENVIADO') {
    $arquivo = $_FILES['nota_fiscal'] ?? null;
    if (!is_array($arquivo) || ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        voltarCompras('erro', 'Anexe a nota fiscal em PDF antes de enviar o pedido.', $idCompra);
    }
    if (($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        voltarCompras('erro', 'O upload da nota fiscal falhou. Verifique o limite configurado no PHP.', $idCompra);
    }
    $tamanho = (int) ($arquivo['size'] ?? 0);
    $temporario = (string) ($arquivo['tmp_name'] ?? '');
    $nomeOriginal = (string) ($arquivo['name'] ?? '');
    if ($tamanho < 1 || $tamanho > 5 * 1024 * 1024 ||
        !is_uploaded_file($temporario) ||
        strtolower(pathinfo($nomeOriginal, PATHINFO_EXTENSION)) !== 'pdf') {
        voltarCompras('erro', 'A nota fiscal precisa ser um PDF válido de até 5 MB.', $idCompra);
    }
    $cabecalho = file_get_contents($temporario, false, null, 0, 5);
    if ($cabecalho !== '%PDF-') {
        voltarCompras('erro', 'O arquivo enviado não possui o formato PDF esperado.', $idCompra);
    }
    if (class_exists('finfo')) {
        $tipoDetectado = (new finfo(FILEINFO_MIME_TYPE))->file($temporario);
        if (!in_array($tipoDetectado, ['application/pdf', 'application/octet-stream'], true)) {
            voltarCompras('erro', 'O arquivo enviado não é reconhecido como PDF.', $idCompra);
        }
    }
    $notaPdf = file_get_contents($temporario);
    if ($notaPdf === false || strlen($notaPdf) !== $tamanho) {
        voltarCompras('erro', 'Não foi possível ler a nota fiscal enviada.', $idCompra);
    }
}

$idNotificacao = 0;
$temFilaPreparacao = false;

try {
    $mysqli->begin_transaction();

    // Bloqueio de linha evita duas mudanças simultâneas.
    $stmt = $mysqli->prepare(
        'SELECT c.status, c.status_pagamento, c.codigo_rastreio, u.email
         FROM compras AS c
         INNER JOIN usuarios AS u ON u.id = c.id_user
         WHERE c.id = ? LIMIT 1 FOR UPDATE'
    );
    $stmt->bind_param('i', $idCompra);
    $stmt->execute();
    $compra = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$compra) {
        throw new DomainException('Compra não encontrada.');
    }

    $stmtCancelamento = $mysqli->prepare(
        'SELECT status FROM solicitacoes_cancelamento
         WHERE id_compra = ? LIMIT 1 FOR UPDATE'
    );
    $stmtCancelamento->bind_param('i', $idCompra);
    $stmtCancelamento->execute();
    $pedidoCancelamento = $stmtCancelamento->get_result()->fetch_assoc();
    $stmtCancelamento->close();
    if ($pedidoCancelamento && in_array(
        strtoupper((string) $pedidoCancelamento['status']),
        ['SOLICITADO', 'PROCESSANDO', 'REEMBOLSADO'], true
    )) {
        throw new DomainException('Pedido bloqueado por cancelamento ou reembolso.');
    }

    if (strtoupper(trim((string) $compra['status_pagamento'])) !== 'APROVADO') {
        throw new DomainException('A entrega só pode ser gerenciada após a aprovação do pagamento.');
    }

    $atual = strtoupper(trim((string) $compra['status']));
    $transicoes = [
        'CATALOGADO' => ['EM_PREPARACAO', 'ENVIADO'],
        'EM_PREPARACAO' => ['ENVIADO'],
        'ENVIADO' => ['ENTREGUE'],
    ];
    if (!in_array($novoStatus, $transicoes[$atual] ?? [], true)) {
        throw new DomainException('Mudança de status não permitida. Atualize a página.');
    }
    if ($novoStatus === 'ENTREGUE' && trim((string) $compra['codigo_rastreio']) === '') {
        throw new DomainException('Não é possível confirmar a entrega sem código de rastreio.');
    }

    // A nota fiscal é inserida na MESMA transação do status e da fila de e-mail.
    // Se qualquer etapa falhar, nada disso é confirmado isoladamente.
    if ($novoStatus === 'ENVIADO') {
        $nomeArquivoFiscal = 'nota-fiscal-pedido-' . $idCompra . '.pdf';
        $hashFiscal = hash('sha256', $notaPdf);
        $blobFiscal = null;
        $nota = $mysqli->prepare(
            'INSERT INTO notas_fiscais_compras (id_compra, nome_arquivo, arquivo_pdf, sha256)
             VALUES (?, ?, ?, ?)'
        );
        $nota->bind_param('isbs', $idCompra, $nomeArquivoFiscal, $blobFiscal, $hashFiscal);
        $nota->send_long_data(2, $notaPdf);
        $nota->execute();
        $nota->close();
    }

    // Atualização e criação da notificação ocorrem na MESMA transação.
    if ($novoStatus === 'EM_PREPARACAO') {
        $upd = $mysqli->prepare('UPDATE compras SET status = ? WHERE id = ?');
        $upd->bind_param('si', $novoStatus, $idCompra);
    } elseif ($novoStatus === 'ENVIADO') {
        $upd = $mysqli->prepare(
            'UPDATE compras SET status = ?, codigo_rastreio = ?, enviado_em = NOW() WHERE id = ?'
        );
        $upd->bind_param('ssi', $novoStatus, $codigoRastreio, $idCompra);
    } else {
        $upd = $mysqli->prepare('UPDATE compras SET status = ?, entregue_em = NOW() WHERE id = ?');
        $upd->bind_param('si', $novoStatus, $idCompra);
    }
    $upd->execute();
    $upd->close();

    if ($novoStatus === 'EM_PREPARACAO') {
        // Também agenda diretamente; INSERT IGNORE não duplica o trigger já instalado.
        $check = $mysqli->query("SHOW TABLES LIKE 'emails_preparacao_pedido'");
        $temFilaPreparacao = $check && $check->num_rows > 0;
        if ($check) $check->free();
        if ($temFilaPreparacao) {
            $fila = $mysqli->prepare(
                'INSERT IGNORE INTO emails_preparacao_pedido (id_compra) VALUES (?)'
            );
            $fila->bind_param('i', $idCompra);
            $fila->execute();
            $fila->close();
        }
    } else {
        $tipoNotificacao = $novoStatus === 'ENVIADO' ? 'ENVIO' : 'ENTREGA';
        $emailDestino = trim((string) $compra['email']);
        if (!filter_var($emailDestino, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('O e-mail cadastrado para este comprador é inválido.');
        }

        // CRUCIAL: escrever PENDENTE explicitamente; sem isso o banco pode gravar NULL.
        $fila = $mysqli->prepare(
            "INSERT INTO notificacoes_pedidos (id_compra, tipo, email_destino, status)
             VALUES (?, ?, ?, 'PENDENTE')
             ON DUPLICATE KEY UPDATE id = id"
        );
        $fila->bind_param('iss', $idCompra, $tipoNotificacao, $emailDestino);
        $fila->execute();
        $fila->close();

        $stmt = $mysqli->prepare(
            'SELECT id, status FROM notificacoes_pedidos
             WHERE id_compra = ? AND tipo = ? LIMIT 1'
        );
        $stmt->bind_param('is', $idCompra, $tipoNotificacao);
        $stmt->execute();
        $notificacao = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $idNotificacao = (int) ($notificacao['id'] ?? 0);
        if ($idNotificacao < 1 || ($notificacao['status'] ?? null) === null) {
            throw new RuntimeException('A notificação não foi agendada corretamente. Confira a tabela notificacoes_pedidos.');
        }
    }

    $mysqli->commit();
} catch (DomainException $e) {
    try { $mysqli->rollback(); } catch (Throwable $ignorado) {}
    voltarCompras('erro', $e->getMessage(), $idCompra);
} catch (Throwable $e) {
    try { $mysqli->rollback(); } catch (Throwable $ignorado) {}
    error_log('[BRICO ADMIN] Erro no pedido #' . $idCompra . ': ' . $e->getMessage());
    voltarCompras('erro', 'Não foi possível atualizar a compra. Verifique o log do PHP e a estrutura do banco.', $idCompra);
}

// Fora da transação: uma falha no SMTP não desfaz a atualização.
if ($novoStatus === 'EM_PREPARACAO') {
    if (!$temFilaPreparacao) {
        voltarCompras('aviso', 'Pedido em preparação, mas a fila de e-mails não está instalada.', $idCompra);
    }
    $arquivoPreparacao = __DIR__ . '/../../Backend/avisosPreparacao.php';
    if (!is_file($arquivoPreparacao)) {
        voltarCompras('aviso', 'Pedido em preparação; notificação agendada, mas avisosPreparacao.php não foi encontrado.', $idCompra);
    }
    try {
        require_once $arquivoPreparacao;
        bricoEnviarAvisosPreparacao($mysqli, 10);
        $stmt = $mysqli->prepare(
            'SELECT status, ultimo_erro FROM emails_preparacao_pedido WHERE id_compra = ? LIMIT 1'
        );
        $stmt->bind_param('i', $idCompra);
        $stmt->execute();
        $emailPreparacao = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (($emailPreparacao['status'] ?? '') === 'ENVIADO') {
            voltarCompras('sucesso', 'Pedido em preparação e e-mail enviado ao comprador.', $idCompra);
        }
        voltarCompras('aviso', 'Pedido em preparação; e-mail ainda não confirmado. Verifique a fila de preparação.', $idCompra);
    } catch (Throwable $e) {
        error_log('[BRICO PREPARACAO] Pedido #' . $idCompra . ': ' . $e->getMessage());
        voltarCompras('aviso', 'Pedido em preparação; e-mail agendado, mas ocorreu uma falha no envio.', $idCompra);
    }
}

if ($idNotificacao > 0) {
    try {
        $envio = bricoEnviarNotificacao($mysqli, $idNotificacao);
        if (empty($envio['ok'])) {
            error_log('[BRICO EMAIL] Pedido #' . $idCompra . ': ' . (string) ($envio['mensagem'] ?? 'Falha não especificada'));
            voltarCompras('aviso', 'Status salvo, mas o e-mail não foi confirmado. Verifique a notificação no painel.', $idCompra);
        }
        voltarCompras('sucesso', 'Pedido atualizado e e-mail enviado ao comprador.', $idCompra);
    } catch (Throwable $e) {
        error_log('[BRICO EMAIL] Pedido #' . $idCompra . ': ' . $e->getMessage());
        voltarCompras('aviso', 'Status salvo, mas o envio do e-mail falhou. Consulte o log do PHP.', $idCompra);
    }
}

voltarCompras('sucesso', 'Pedido atualizado.', $idCompra);
