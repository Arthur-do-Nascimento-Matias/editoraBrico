<?php
/**
 * Envia uma notificação da fila (ENVIO ou ENTREGA) por SMTP/PHPMailer.
 * Somente o admin chama este arquivo via processarCompra.php.
 * Não imprime credenciais ou conteúdo de mensagens em erros.
 */

function bricoEsc($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @return array{ok: bool, mensagem: string} */
function bricoEnviarNotificacao(mysqli $mysqli, int $idNotificacao): array
{
    // 'Claim' atômico evita duas chamadas simultâneas enviando a mesma notificação.
    $claim = $mysqli->prepare(
        "UPDATE notificacoes_pedidos
         SET status = 'PROCESSANDO', tentativas = tentativas + 1,
             iniciado_em = NOW(), ultimo_erro = NULL
         WHERE id = ?
           AND (status IN ('PENDENTE','ERRO')
                OR (status = 'PROCESSANDO' AND iniciado_em < NOW() - INTERVAL 15 MINUTE))"
    );
    $claim->bind_param('i', $idNotificacao);
    $claim->execute();
    $assumiu = $claim->affected_rows === 1;
    $claim->close();

    if (!$assumiu) {
        return ['ok' => false, 'mensagem' => 'O aviso já foi enviado ou está sendo processado.'];
    }

    $erro = '';
    try {
        $stmt = $mysqli->prepare(
            "SELECT n.tipo, n.email_destino, c.id AS id_compra,
                    c.codigo_rastreio, c.status AS status_entrega,
                    COALESCE(l.titulo, 'seu livro') AS titulo
             FROM notificacoes_pedidos n
             INNER JOIN compras c ON c.id = n.id_compra
             LEFT JOIN livro l ON l.id = c.id_livro
             WHERE n.id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $idNotificacao);
        $stmt->execute();
        $dados = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$dados) {
            throw new RuntimeException('Notificação ou compra não encontrada.');
        }

        // Não notifica envio quando o código de rastreio estiver vazio.
        if ($dados['tipo'] === 'ENVIO' && trim((string) $dados['codigo_rastreio']) === '') {
            throw new RuntimeException('Código de rastreio não informado.');
        }

        $configPath = __DIR__ . '/configEmail.php';
        if (!is_file($configPath)) {
            throw new RuntimeException('Configure Backend/configEmail.php para habilitar o envio.');
        }
        $config = require $configPath;
        if (!is_array($config)) {
            throw new RuntimeException('Configuração de e-mail inválida.');
        }
        foreach (['host', 'port', 'usuario', 'senha', 'remetente_email', 'remetente_nome'] as $chave) {
            if (empty($config[$chave])) {
                throw new RuntimeException('Configuração SMTP incompleta: ' . $chave . '.');
            }
        }

        $autoload = __DIR__ . '/../vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('Instale PHPMailer com: composer require phpmailer/phpmailer');
        }
        require_once $autoload;
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            throw new RuntimeException('PHPMailer não está disponível no Composer.');
        }

        $id = (int) $dados['id_compra'];
        $titulo = bricoEsc($dados['titulo']);
        $rastreio = bricoEsc($dados['codigo_rastreio']);
        $ehEnvio = $dados['tipo'] === 'ENVIO';
        $assunto = $ehEnvio
            ? "Seu pedido #{$id} saiu para entrega | Editora Brico"
            : "Seu pedido #{$id} foi entregue | Editora Brico";
        $tituloEmail = $ehEnvio ? 'Seu livro está a caminho!' : 'Seu pedido chegou!';
        $descricao = $ehEnvio
            ? "Seu pedido <strong>#{$id}</strong> referente ao livro <strong>{$titulo}</strong> saiu para entrega."
            : "A entrega do pedido <strong>#{$id}</strong> referente ao livro <strong>{$titulo}</strong> foi registrada como concluída.";
        $blocoRastreio = $rastreio !== ''
            ? '<p style="padding:14px;background:#faf6ec;border:1px solid #e8ded2">'
                . '<strong>Código de rastreio:</strong> ' . $rastreio . '</p>'
            : '';
        $html = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"></head>'
            . '<body style="font-family:Arial,sans-serif;background:#faf6ec;color:#171820;padding:28px">'
            . '<div style="background:#fffdf8;max-width:570px;margin:auto;padding:30px;border-top:5px solid #68002f">'
            . '<p style="font-size:25px;font-weight:bold">bricô. <small style="font-size:12px">editora</small></p>'
            . '<h1 style="font-size:25px">' . $tituloEmail . '</h1>'
            . '<p style="line-height:1.7">' . $descricao . '</p>'
            . $blocoRastreio
            . '<p>Veja os detalhes na seção <strong>Meus pedidos</strong> do nosso site.</p>'
            . '<p style="font-size:12px;color:#777">Mensagem automática da Editora Brico.</p>'
            . '</div></body></html>';

        $email = new \PHPMailer\PHPMailer\PHPMailer(true);
        $email->isSMTP();
        $email->Host = (string) $config['host'];
        $email->Port = (int) $config['port'];
        $email->SMTPAuth = true;
        $email->Username = (string) $config['usuario'];
        $email->Password = (string) $config['senha'];
        $seguranca = strtolower((string) ($config['seguranca'] ?? 'tls'));
        if ($seguranca === 'ssl') {
            $email->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($seguranca === 'tls') {
            $email->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        }
        $email->CharSet = 'UTF-8';
        $mail->setFrom(
            (string) $config['remetente_email'],
            (string) $config['remetente_nome']
        );

        $mail->addReplyTo(
            'contato@bricoeditora.com.br',
            'Editora Brico'
        );

        $mail->addAddress($email);
        $email->isHTML(true);
        $email->Subject = $assunto;
        $email->Body = $html;
        $email->AltBody = $ehEnvio
            ? "Editora Brico: seu pedido #{$id} saiu para entrega. Livro: {$dados['titulo']}. Rastreio: {$dados['codigo_rastreio']}."
            : "Editora Brico: seu pedido #{$id} foi entregue. Livro: {$dados['titulo']}.";
        $email->send();

        $final = $mysqli->prepare(
            "UPDATE notificacoes_pedidos SET status = 'ENVIADO', enviado_em = NOW(),
                    ultimo_erro = NULL WHERE id = ? AND status = 'PROCESSANDO'"
        );
        $final->bind_param('i', $idNotificacao);
        $final->execute();
        $final->close();
        return ['ok' => true, 'mensagem' => 'E-mail aceito pelo servidor SMTP.'];
    } catch (Throwable $e) {
        $erro = substr($e->getMessage(), 0, 450);
        error_log('Falha na notificação de pedido #' . $idNotificacao . ': ' . $erro);
        $final = $mysqli->prepare(
            "UPDATE notificacoes_pedidos SET status = 'ERRO', ultimo_erro = ?
             WHERE id = ? AND status = 'PROCESSANDO'"
        );
        $final->bind_param('si', $erro, $idNotificacao);
        $final->execute();
        $final->close();
        return ['ok' => false, 'mensagem' => 'E-mail não enviado. Confira o SMTP e use "Reenviar e-mail".'];
    }
}
