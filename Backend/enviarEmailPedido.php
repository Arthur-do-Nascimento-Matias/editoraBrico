<?php
/**
 * Envia uma notificação da fila (ENVIO ou ENTREGA) por SMTP/PHPMailer.
 * Chamado pelo processarCompra.php após uma mudança de status ou reenvio.
 * Não imprime credenciais nem conteúdo sensível nos erros.
 */

function bricoEsc($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Cada registro do resultado usa conexão NOVA: a conexão anterior pode ter
 * expirado enquanto o SMTP esperava resposta da rede.
 * É compatível com Backend/conexao.php que inicializa $mysqli.
 */
function bricoNotificacaoNovoBanco(): mysqli
{
    $mysqli = null;
    // require intencional (não require_once): precisa abrir OUTRA conexão.
    require __DIR__ . '/conexao.php';
    if (!($mysqli instanceof mysqli)) {
        throw new RuntimeException('Não foi possível abrir nova conexão MySQL para a notificação.');
    }
    return $mysqli;
}

/**
 * Estado persistido em uma conexão curta, com segunda tentativa em caso de
 * falha de comunicação. Nunca usa a conexão antiga do processarCompra.php.
 */
function bricoNotificacaoRegistrarResultado(int $idNotificacao, string $status, string $erro = ''): void
{
    if (!in_array($status, ['ENVIADO', 'ERRO'], true)) {
        throw new InvalidArgumentException('Resultado da notificação inválido.');
    }
    $ultimaFalha = null;
    for ($tentativa = 1; $tentativa <= 2; $tentativa++) {
        $db = null;
        try {
            $db = bricoNotificacaoNovoBanco();
            if ($status === 'ENVIADO') {
                $stmt = $db->prepare(
                    "UPDATE notificacoes_pedidos
                     SET status='ENVIADO', enviado_em=NOW(), ultimo_erro=NULL
                     WHERE id=? AND status='PROCESSANDO'"
                );
                $stmt->bind_param('i', $idNotificacao);
            } else {
                $stmt = $db->prepare(
                    "UPDATE notificacoes_pedidos
                     SET status='ERRO', ultimo_erro=?
                     WHERE id=? AND status='PROCESSANDO'"
                );
                $stmt->bind_param('si', $erro, $idNotificacao);
            }
            $stmt->execute();
            $alterou = $stmt->affected_rows === 1;
            $stmt->close();
            if ($alterou) return;

            // A atualização pode ter sido aplicada antes de cair o ACK do MySQL.
            $check = $db->prepare('SELECT status FROM notificacoes_pedidos WHERE id=? LIMIT 1');
            $check->bind_param('i', $idNotificacao);
            $check->execute();
            $linha = $check->get_result()->fetch_assoc();
            $check->close();
            if (strtoupper((string) ($linha['status'] ?? '')) === $status) return;
            throw new RuntimeException('A notificação não estava mais em PROCESSANDO.');
        } catch (Throwable $e) {
            $ultimaFalha = $e;
        } finally {
            if ($db instanceof mysqli) {
                try { $db->close(); } catch (Throwable $ignored) {}
            }
        }
    }
    throw new RuntimeException('Falha ao registrar ' . $status . ': ' . ($ultimaFalha ? $ultimaFalha->getMessage() : 'erro desconhecido'));
}

/** @return array{ok: bool, mensagem: string} */
function bricoEnviarNotificacao(mysqli $mysqli, int $idNotificacao): array
{
    // Claim atômico: evita envios simultâneos da mesma notificação.
    try {
        $claim = $mysqli->prepare(
            "UPDATE notificacoes_pedidos
             SET status = 'PROCESSANDO',
                 tentativas = tentativas + 1,
                 iniciado_em = NOW(),
                 ultimo_erro = NULL
             WHERE id = ? AND status IN ('PENDENTE', 'ERRO')"
        );
        $claim->bind_param('i', $idNotificacao);
        $claim->execute();
        $assumiu = $claim->affected_rows === 1;
        $claim->close();
    } catch (Throwable $e) {
        error_log('[BRICO EMAIL] Falha ao reservar notificação #' . $idNotificacao . ': ' . $e->getMessage());
        return ['ok' => false, 'mensagem' => 'Não foi possível acessar o banco para iniciar o e-mail.'];
    }

    if (!$assumiu) {
        return [
            'ok' => false,
            'mensagem' => 'O aviso já foi enviado ou está sendo processado.'
        ];
    }

    $iniciouSMTP = false;
    $smtpAceitou = false;
    try {
        $stmt = $mysqli->prepare(
            "SELECT n.tipo, n.email_destino,
                    c.id AS id_compra,
                    c.codigo_rastreio,
                    c.status AS status_entrega,
                    COALESCE(l.titulo, 'seu livro') AS titulo
             FROM notificacoes_pedidos AS n
             INNER JOIN compras AS c ON c.id = n.id_compra
             LEFT JOIN livro AS l ON l.id = c.id_livro
             WHERE n.id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $idNotificacao);
        $stmt->execute();
        $dados = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$dados) {
            throw new RuntimeException('Notificação ou compra não encontrada.');
        }

        $tipo = strtoupper(trim((string) $dados['tipo']));
        if (!in_array($tipo, ['ENVIO', 'ENTREGA'], true)) {
            throw new RuntimeException('Tipo de notificação inválido.');
        }

        // Destinatário é o e-mail registrado para esta notificação, NÃO o objeto PHPMailer.
        $emailDestino = trim((string) ($dados['email_destino'] ?? ''));
        if (!filter_var($emailDestino, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('E-mail do destinatário inválido ou não informado.');
        }

        $codigoRastreio = trim((string) ($dados['codigo_rastreio'] ?? ''));
        if ($tipo === 'ENVIO' && $codigoRastreio === '') {
            throw new RuntimeException('Código de rastreio não informado.');
        }

        // NF armazenada no banco: continua disponível para reenvio do mesmo aviso.
        // Compras antigas (anteriores à implantação) podem não possuir PDF.
        $notaFiscal = null;
        if ($tipo === 'ENVIO') {
            $nf = $mysqli->prepare(
                'SELECT nome_arquivo, arquivo_pdf, sha256
                 FROM notas_fiscais_compras WHERE id_compra = ? LIMIT 1'
            );
            $idNF = (int) $dados['id_compra'];
            $nf->bind_param('i', $idNF);
            $nf->execute();
            $notaFiscal = $nf->get_result()->fetch_assoc() ?: null;
            $nf->close();
            if ($notaFiscal !== null) {
                $conteudoFiscal = (string) $notaFiscal['arquivo_pdf'];
                if (strncmp($conteudoFiscal, '%PDF-', 5) !== 0 ||
                    !hash_equals((string) $notaFiscal['sha256'], hash('sha256', $conteudoFiscal))) {
                    throw new RuntimeException('Nota fiscal armazenada está inválida ou corrompida.');
                }
            }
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

        $idCompra = (int) $dados['id_compra'];
        $ehEnvio = $tipo === 'ENVIO';
        $titulo = bricoEsc($dados['titulo']);
        $rastreio = bricoEsc($codigoRastreio);
        $assunto = $ehEnvio
            ? "Seu pedido #{$idCompra} saiu para entrega | Editora Bricô"
            : "Seu pedido #{$idCompra} foi entregue | Editora Bricô";
        $tituloEmail = $ehEnvio ? 'Seu livro está a caminho!' : 'Seu pedido chegou!';
        $descricao = $ehEnvio
            ? "Seu pedido <strong>#{$idCompra}</strong> referente ao livro <strong>{$titulo}</strong> saiu para entrega."
            : "A entrega do pedido <strong>#{$idCompra}</strong> referente ao livro <strong>{$titulo}</strong> foi registrada como concluída.";
        $blocoRastreio = $rastreio !== ''
            ? '<p style="padding:14px;background:#faf6ec;border:1px solid #e8ded2">'
                . '<strong>Código de rastreio:</strong> ' . $rastreio . '</p>'
            : '';

        $logoArquivo = __DIR__ . '/../Frontend/imgs/isotipoPreto.png';
        $temLogo = is_file($logoArquivo) && is_readable($logoArquivo);
        $cabecalho = $temLogo
            ? '<img src="cid:logo-brico" alt="Editora Bricô" width="40" style="display:block;width:40px;max-width:40px;height:auto;border:0">'
            : '<strong style="font-family:Arial,sans-serif;font-size:16px">bricô. editora</strong>';

        $html = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"></head>'
            . '<body style="margin:0;padding:24px;background:#faf6ec;color:#171820;font-family:Arial,sans-serif">'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" '
            . 'style="width:100%;max-width:570px;margin:0 auto;background:#fffdf8;border-collapse:collapse">'
            . '<tr><td align="left" style="background:#efe6db;padding:10px 18px;border-bottom:1px solid #e8ded2">'
            . $cabecalho . '</td></tr>'
            . '<tr><td style="padding:30px;border-top:4px solid #68002f">'
            . '<h1 style="font-size:25px;margin:0 0 18px">' . $tituloEmail . '</h1>'
            . '<p style="line-height:1.7">' . $descricao . '</p>'
            . $blocoRastreio
            . ($ehEnvio && $notaFiscal !== null
                ? '<p style="line-height:1.7"><strong>Nota fiscal:</strong> o PDF está anexado a este e-mail.</p>'
                : '')
            . '<p style="line-height:1.7">Veja os detalhes na seção <strong>Meus pedidos</strong> do nosso site.</p>'
            . '<p style="font-size:12px;color:#777;margin-top:30px">Mensagem automática da Editora Bricô.</p>'
            . '</td></tr></table></body></html>';

        // Uma única variável para a instância PHPMailer.
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string) $config['host'];
        $mail->Port = (int) $config['port'];
        $mail->SMTPAuth = true;
        $mail->Username = (string) $config['usuario'];
        $mail->Password = (string) $config['senha'];
        $mail->Timeout = 15;
        $seguranca = strtolower((string) ($config['seguranca'] ?? 'tls'));
        if ($seguranca === 'ssl') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($seguranca === 'tls') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        }
        $mail->CharSet = 'UTF-8';
        $mail->setFrom(
            (string) $config['remetente_email'],
            (string) $config['remetente_nome']
        );
        $mail->addReplyTo('contato@bricoeditora.com.br', 'Editora Bricô');
        $mail->addAddress($emailDestino);

        if ($temLogo) {
            $mail->addEmbeddedImage($logoArquivo, 'logo-brico', 'isotipoPreto.png',
                \PHPMailer\PHPMailer\PHPMailer::ENCODING_BASE64, 'image/png');
        }

        if ($ehEnvio && $notaFiscal !== null) {
            $mail->addStringAttachment(
                (string) $notaFiscal['arquivo_pdf'],
                (string) $notaFiscal['nome_arquivo'],
                \PHPMailer\PHPMailer\PHPMailer::ENCODING_BASE64,
                'application/pdf'
            );
        }

        $mail->isHTML(true);
        $mail->Subject = $assunto;
        $mail->Body = $html;
        $mail->AltBody = $ehEnvio
            ? "Editora Bricô: seu pedido #{$idCompra} saiu para entrega. Livro: {$dados['titulo']}. Rastreio: {$codigoRastreio}."
                . ($notaFiscal !== null ? ' Sua nota fiscal está anexada em PDF.' : '')
            : "Editora Bricô: seu pedido #{$idCompra} foi entregue. Livro: {$dados['titulo']}.";
        // Pode levar vários segundos; a conexão MySQL original NÃO é reutilizada depois.
        $iniciouSMTP = true;
        if (!$mail->send()) {
            throw new RuntimeException('O servidor SMTP não confirmou o envio.');
        }
        $smtpAceitou = true;

        // Mesmo se o MySQL derrubar a conexão antiga durante o SMTP, a confirmação
        // é registrada numa conexão recém-aberta.
        bricoNotificacaoRegistrarResultado($idNotificacao, 'ENVIADO');
        error_log('[BRICO EMAIL] Notificação #' . $idNotificacao . ': SMTP aceitou e MySQL confirmou ENVIADO.');
        return ['ok' => true, 'mensagem' => 'E-mail aceito pelo servidor SMTP e registrado como enviado.'];
    } catch (Throwable $e) {
        $erro = substr($e->getMessage(), 0, 450);
        error_log('[BRICO EMAIL] Notificação #' . $idNotificacao . ': ' . $erro);

        if ($smtpAceitou) {
            // ERRO no banco DEPOIS do send() bem-sucedido: pode ter sido entregue.
            // NÃO alterar para ERRO nem liberar reenvio, para não duplicar o aviso.
            error_log('[BRICO EMAIL] AVISO: SMTP aceitou a notificação #' . $idNotificacao
                . ', mas o banco não confirmou o status. Conferir manualmente antes de reenviar.');
            return [
                'ok' => false,
                'mensagem' => 'SMTP aceitou o e-mail, mas o banco não registrou a confirmação. Não reenvie antes de conferir a caixa de saída.'
            ];
        }
        if ($iniciouSMTP) {
            // Uma exceção durante send() não prova que o servidor NÃO aceitou.
            error_log('[BRICO EMAIL] Envio da notificação #' . $idNotificacao
                . ' com resultado incerto: permanece PROCESSANDO para conferência manual.');
            return [
                'ok' => false,
                'mensagem' => 'Resultado do SMTP incerto. Confira se a mensagem chegou antes de qualquer reenvio.'
            ];
        }

        // Falha antes de iniciar SMTP: é seguro marcar ERRO para reenvio.
        try {
            bricoNotificacaoRegistrarResultado($idNotificacao, 'ERRO', $erro);
        } catch (Throwable $registro) {
            error_log('[BRICO EMAIL] Falha ao registrar ERRO da notificação #'
                . $idNotificacao . ': ' . $registro->getMessage());
        }
        return [
            'ok' => false,
            'mensagem' => 'Falha antes do envio SMTP. Corrija o erro e, se a notificação estiver como ERRO, tente reenviar.'
        ];
    }
}
