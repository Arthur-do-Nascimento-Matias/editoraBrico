<?php
/**
 * Editora Bricô - notificação automática de início de preparação.
 * O gatilho MySQL grava UM evento quando um pedido pago muda para EM_PREPARACAO.
 * Esta rotina envia automaticamente ao carregar o painel de compras (após redirect).
 * Não substitui a rotina de ENVIO/ENTREGA do processarCompra.php atual.
 */
declare(strict_types=1);

function bricoEnviarAvisosPreparacao(mysqli $db, int $limite = 3): void
{
    $tabela = $db->query("SHOW TABLES LIKE 'emails_preparacao_pedido'");
    $disponivel = $tabela && $tabela->num_rows > 0;
    if ($tabela) $tabela->free();
    if (!$disponivel) return;

    $limite = max(1, min(10, $limite));
    $res = $db->query(
        "SELECT id, id_compra FROM emails_preparacao_pedido
         WHERE status IN ('PENDENTE','ERRO') AND tentativas < 5
         ORDER BY id ASC LIMIT {$limite}"
    );
    $eventos = $res->fetch_all(MYSQLI_ASSOC);
    $res->free();
    if (!$eventos) return;

    // A conexão e configuração SMTP existentes são reutilizadas.
    $smtp = require __DIR__ . '/configEmail.php';
    if (!is_array($smtp)) throw new RuntimeException('configEmail.php deve retornar array.');
    foreach (['host','port','usuario','senha','remetente_email','remetente_nome'] as $campo) {
        if (empty($smtp[$campo])) throw new RuntimeException('SMTP incompleto: ' . $campo);
    }
    require_once __DIR__ . '/../vendor/autoload.php';
    $logo = __DIR__ . '/../Frontend/imgs/isotipoPreto.png';
    $temLogo = is_file($logo);

    foreach ($eventos as $evento) {
        $idEvento = (int) $evento['id'];
        $idCompra = (int) $evento['id_compra'];

        // Reserva exclusiva: chamadas simultâneas não enviam em duplicidade.
        $reserva = $db->prepare(
            "UPDATE emails_preparacao_pedido
             SET status='ENVIANDO', tentativas=tentativas+1,
                 reservado_em=NOW(), ultimo_erro=NULL
             WHERE id=? AND status IN ('PENDENTE','ERRO') AND tentativas < 5"
        );
        $reserva->bind_param('i', $idEvento);
        $reserva->execute();
        $reservado = $reserva->affected_rows === 1;
        $reserva->close();
        if (!$reservado) continue;

        $smtpIniciado = false;
        try {
            $stmt = $db->prepare(
                "SELECT c.id, c.status_pagamento, c.total, l.titulo,
                        u.email AS comprador_email
                 FROM compras c
                 INNER JOIN usuarios u ON u.id=c.id_user
                 LEFT JOIN livro l ON l.id=c.id_livro
                 WHERE c.id=? LIMIT 1"
            );
            $stmt->bind_param('i', $idCompra);
            $stmt->execute();
            $compra = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$compra || strtoupper(trim((string)$compra['status_pagamento'])) !== 'APROVADO') {
                throw new RuntimeException('Compra não encontrada ou não paga.');
            }
            $email = trim((string)$compra['comprador_email']);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('E-mail do comprador inválido.');
            }
            $esc = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $titulo = trim((string)($compra['titulo'] ?? '')) ?: 'Livro do pedido';
            $valor = 'R$ ' . number_format((float)$compra['total'], 2, ',', '.');
            $assunto = '[Bricô] Seu pedido #' . $idCompra . ' está em preparação';
            $logoHtml = $temLogo
                ? '<img src="cid:brico-logo" alt="Editora Bricô" width="36" style="display:block;width:36px;height:auto;border:0">'
                : '<strong>Editora Bricô</strong>';
            $html = '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"></head>'
                . '<body style="margin:0;background:#faf6ec;color:#171820;font-family:Arial,sans-serif">'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:30px 12px">'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fffdf8;border:1px solid #e8ded2">'
                . '<tr><td style="padding:10px 18px;background:#efe6db;border-bottom:1px solid #e8ded2">' . $logoHtml . '</td></tr>'
                . '<tr><td style="padding:30px">'
                . '<p style="font-size:11px;letter-spacing:2px;font-weight:700;color:#68002f">ATUALIZAÇÃO DE PEDIDO</p>'
                . '<h1 style="font-size:26px;line-height:1.25">Seu pedido está em preparação.</h1>'
                . '<p style="font-size:15px;line-height:1.7">Temos uma novidade: começamos a preparar seu pedido para envio!</p>'
                . '<div style="padding:18px 20px;background:#faf6ec;border:1px solid #e8ded2;font-size:14px;line-height:2">'
                . '<strong>Pedido:</strong> #' . $idCompra . '<br>'
                . '<strong>Livro:</strong> ' . $esc($titulo) . '<br>'
                . '<strong>Valor:</strong> ' . $esc($valor)
                . '</div><p style="font-size:14px;line-height:1.7">Avisaremos novamente quando o livro for enviado e estiver a caminho.</p>'
                . '</td></tr><tr><td style="padding:16px 30px;border-top:1px solid #e8ded2;font-size:12px;color:#736b65">Editora Bricô — mensagem automática do seu pedido.</td></tr>'
                . '</table></td></tr></table></body></html>';

            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->CharSet = 'UTF-8';
            $mail->isSMTP();
            $mail->Host = (string)$smtp['host'];
            $mail->Port = (int)$smtp['port'];
            $mail->SMTPAuth = true;
            $mail->Username = (string)$smtp['usuario'];
            $mail->Password = (string)$smtp['senha'];
            $mail->Timeout = 8;
            $seg = strtolower((string)($smtp['seguranca'] ?? 'tls'));
            if ($seg === 'ssl') {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($seg === 'tls') {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }
            $mail->setFrom((string)$smtp['remetente_email'], (string)$smtp['remetente_nome']);
            $emailLoja = (string)($smtp['loja_email'] ?? $smtp['remetente_email']);
            if (filter_var($emailLoja, FILTER_VALIDATE_EMAIL)) $mail->addReplyTo($emailLoja, 'Editora Bricô');
            $mail->addAddress($email);
            if ($temLogo) $mail->addEmbeddedImage($logo, 'brico-logo', 'isotipoPreto.png');
            $mail->isHTML(true);
            $mail->Subject = $assunto;
            $mail->Body = $html;
            $mail->AltBody = "Editora Bricô\n\nSeu pedido #{$idCompra} está em preparação!\nLivro: {$titulo}\nValor: {$valor}\nAvisaremos quando ele for enviado.";
            $smtpIniciado = true;
            $mail->send();
            $mail->smtpClose();

            $ok = $db->prepare("UPDATE emails_preparacao_pedido SET status='ENVIADO', enviado_em=NOW(), reservado_em=NULL, ultimo_erro=NULL WHERE id=? AND status='ENVIANDO'");
            $ok->bind_param('i', $idEvento);
            $ok->execute();
            $ok->close();
        } catch (Throwable $e) {
            error_log('[BRICO PREPARACAO] Pedido ' . $idCompra . ': ' . $e->getMessage());
            if (!$smtpIniciado) {
                $msg = substr($e->getMessage(), 0, 255);
                $erro = $db->prepare("UPDATE emails_preparacao_pedido SET status='ERRO', reservado_em=NULL, ultimo_erro=? WHERE id=? AND status='ENVIANDO'");
                $erro->bind_param('si', $msg, $idEvento);
                $erro->execute();
                $erro->close();
            }
            // Falha durante/depois do send é ambígua: mantém ENVIANDO,
            // para conferir manualmente antes de qualquer reenvio.
        }
    }
}
