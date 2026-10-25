<?php

declare(strict_types=1);

/**
 * Editora Bricô - avisos de pagamento aprovado.
 * Requer Backend/configEmail.php, ../vendor/autoload.php e a tabela emails_pedido.
 * Nunca use um clique no navegador para "aprovar" ou enviar: a fila só é criada
 * por código que já confirmou o pagamento no Mercado Pago.
 */

function bricoEmailAbrirBanco(): mysqli
{
    // require (não require_once): em cada chamada abre conexão independente.
    require __DIR__ . '/conexao.php';
    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        throw new RuntimeException('Não foi possível abrir o banco para notificação.');
    }
    return $mysqli;
}

/**
 * Chamar depois do UPDATE de status_pagamento = APROVADO,
 * de preferência ANTES do COMMIT, usando a mesma transação.
 * A UNIQUE(id_compra, tipo) impede criar duas notificações iguais.
 */
function bricoEmailCriarFila(mysqli $db, int $idCompra): void
{
    if ($idCompra < 1) {
        throw new InvalidArgumentException('ID de compra inválido.');
    }
    $stmt = $db->prepare(
        "INSERT IGNORE INTO emails_pedido (id_compra, tipo)
         SELECT id, ? FROM compras
         WHERE id = ? AND UPPER(TRIM(status_pagamento)) = 'APROVADO'"
    );
    try {
        foreach (['COMPRADOR', 'LOJA'] as $tipo) {
            $stmt->bind_param('si', $tipo, $idCompra);
            $stmt->execute();
        }
    } finally {
        $stmt->close();
    }
}

function bricoEmailEsc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bricoEmailConteudo(array $compra, string $tipo, bool $temLogo): array
{
    $id = (int) $compra['id'];
    $livro = trim((string) ($compra['titulo'] ?? ''));
    $livro = $livro !== '' ? $livro : 'Livro do pedido';
    $total = 'R$ ' . number_format((float) $compra['total'], 2, ',', '.');
    $pendente = strtoupper(trim((string) $compra['status'])) === 'AGUARDANDO_ESTOQUE';

    $titulo = $tipo === 'LOJA' ? 'Uma nova venda foi confirmada.' : 'Seu pagamento foi confirmado.';
    $rotulo = $tipo === 'LOJA' ? 'NOVA VENDA' : 'PEDIDO CONFIRMADO';
    $assunto = $tipo === 'LOJA'
        ? "[Bricô] Nova venda confirmada #{$id}"
        : "[Bricô] Pagamento confirmado - pedido #{$id}";
    $intro = $tipo === 'LOJA'
        ? 'Um pedido acaba de ter o pagamento confirmado pelo Mercado Pago.'
        : 'Recebemos a confirmação do seu pagamento via Pix. Obrigado por escolher a Editora Bricô!';
    $observacao = $pendente
        ? ($tipo === 'LOJA'
            ? 'ATENÇÃO: o pedido está aguardando estoque. Verifique a reposição antes de preparar o envio.'
            : 'Seu pagamento foi confirmado, mas o pedido está aguardando disponibilidade em estoque. Nossa equipe deverá verificar a situação.')
        : ($tipo === 'LOJA'
            ? 'Confira os detalhes e organize a preparação no painel administrativo.'
            : 'Seu pedido foi registrado e seguirá para preparação. Enviaremos as informações de envio quando disponíveis.');
    $emailComprador = (string) ($compra['email_comprador'] ?? '');

    $logo = $temLogo
        ? '<img src="cid:brico-logo-email" width="36" alt="Editora Bricô" style="width:36px;height:auto;display:block;border:0" />'
        : '<span style="font-size:14px;font-weight:700;color:#171820">Editora Bricô</span>';

    $html = '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"></head>'
        . '<body style="margin:0;background:#faf6ec;font-family:Arial,sans-serif;color:#171820">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 14px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:570px;background:#fffdf8;border:1px solid #e8ded2">'
        . '<tr><td align="left" style="background:#efe6db;padding:10px 18px;border-bottom:1px solid #e8ded2">' . $logo . '</td></tr>'
        . '<tr><td style="padding:30px 30px 26px">'
        . '<p style="color:#68002f;letter-spacing:2px;font-size:11px;font-weight:bold">' . $rotulo . '</p>'
        . '<h1 style="font-size:27px;line-height:1.25;margin:12px 0 18px">' . bricoEmailEsc($titulo) . '</h1>'
        . '<p style="font-size:15px;line-height:1.7">' . bricoEmailEsc($intro) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:22px 0;background:#faf6ec;border:1px solid #e8ded2">'
        . '<tr><td style="padding:18px 20px;font-size:14px;line-height:2">'
        . '<strong>Pedido:</strong> #' . $id . '<br>'
        . '<strong>Livro:</strong> ' . bricoEmailEsc($livro) . '<br>'
        . '<strong>Quantidade:</strong> 1 exemplar<br>'
        . '<strong>Valor pago:</strong> ' . bricoEmailEsc($total) . '<br>'
        . '<strong>Pagamento:</strong> Pix aprovado'
        . ($tipo === 'LOJA' ? '<br><strong>Comprador:</strong> ' . bricoEmailEsc($emailComprador) : '')
        . '</td></tr></table>'
        . '<p style="font-size:14px;line-height:1.7;color:#565656">' . bricoEmailEsc($observacao) . '</p>'
        . '</td></tr>'
        . '<tr><td style="border-top:1px solid #e8ded2;padding:19px 30px;color:#736b65;font-size:12px">Editora Bricô — mensagem automática sobre o pedido.</td></tr>'
        . '</table></td></tr></table></body></html>';

    $texto = "{$rotulo}\n\n{$titulo}\n{$intro}\n\n"
        . "Pedido: #{$id}\nLivro: {$livro}\nQuantidade: 1 exemplar\n"
        . "Valor pago: {$total}\nPagamento: Pix aprovado\n"
        . ($tipo === 'LOJA' ? "Comprador: {$emailComprador}\n" : '')
        . "\n{$observacao}\n\nEditora Bricô";

    return ['assunto' => $assunto, 'html' => $html, 'texto' => $texto];
}

/**
 * Reserva atomicamente e envia as notificações PENDENTE/ERRO da compra.
 * Não altera estoque/status de compra. Não chama o Mercado Pago.
 * ENVIANDO fica reservado se o SMTP aceitou a mensagem mas o MySQL caiu:
 * conferir manualmente antes de reenviar (evita reenvio cego).
 */
function bricoEmailProcessarCompra(int $idCompra): void
{
    if ($idCompra < 1) return;

    // Informações carregadas apenas do banco; nenhum dado vem de GET/POST.
    $db = bricoEmailAbrirBanco();
    try {
        $stmt = $db->prepare(
            'SELECT c.id, c.total, c.status, c.status_pagamento, l.titulo,
                    u.email AS email_comprador
             FROM compras AS c
             LEFT JOIN livro AS l ON l.id = c.id_livro
             LEFT JOIN usuarios AS u ON u.id = c.id_user
             WHERE c.id = ? LIMIT 1'
        );
        $stmt->bind_param('i', $idCompra);
        $stmt->execute();
        $compra = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } finally {
        $db->close();
    }
    if (!$compra || strtoupper(trim((string) $compra['status_pagamento'])) !== 'APROVADO') {
        return;
    }

    $smtp = require __DIR__ . '/configEmail.php';
    if (!is_array($smtp)) throw new RuntimeException('ConfigEmail.php inválido.');
    foreach (['host', 'port', 'usuario', 'senha', 'remetente_email', 'remetente_nome'] as $campo) {
        if (empty($smtp[$campo])) throw new RuntimeException('Configuração SMTP incompleta.');
    }
    $emailLoja = trim((string) ($smtp['loja_email'] ?? $smtp['remetente_email']));
    if (!filter_var($emailLoja, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail da loja inválido.');

    require_once __DIR__ . '/../vendor/autoload.php';
    $logoArquivo = __DIR__ . '/../Frontend/imgs/isotipoPreto.png';
    $temLogo = is_file($logoArquivo);

    foreach (['COMPRADOR', 'LOJA'] as $tipo) {
        $destino = $tipo === 'COMPRADOR'
            ? trim((string) ($compra['email_comprador'] ?? ''))
            : $emailLoja;

        // Faz a reserva numa conexão curta para não segurar o MySQL durante o SMTP.
        $db = bricoEmailAbrirBanco();
        try {
            $stmt = $db->prepare(
                "UPDATE emails_pedido
                 SET status='ENVIANDO', tentativas=tentativas+1, reservado_em=NOW(), ultimo_erro=NULL
                 WHERE id_compra=? AND tipo=? AND status IN ('PENDENTE','ERRO') AND tentativas < 5"
            );
            $stmt->bind_param('is', $idCompra, $tipo);
            $stmt->execute();
            $reservado = $stmt->affected_rows === 1;
            $stmt->close();
        } finally {
            $db->close();
        }
        if (!$reservado) continue;

        $iniciouSmtp = false;
        try {
            if (!filter_var($destino, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Destinatário inválido ou indisponível.');
            }
            $mensagem = bricoEmailConteudo($compra, $tipo, $temLogo);
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->CharSet = 'UTF-8';
            $mail->isSMTP();
            $mail->Host = (string) $smtp['host'];
            $mail->Port = (int) $smtp['port'];
            $mail->SMTPAuth = true;
            $mail->Username = (string) $smtp['usuario'];
            $mail->Password = (string) $smtp['senha'];
            $mail->Timeout = 8;
            $seguranca = strtolower((string) ($smtp['seguranca'] ?? 'tls'));
            if ($seguranca === 'ssl') {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($seguranca === 'tls') {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }
            $mail->setFrom((string) $smtp['remetente_email'], (string) $smtp['remetente_nome']);
            $mail->addReplyTo($emailLoja, 'Editora Bricô');
            $mail->addAddress($destino);
            if ($temLogo) {
                $mail->addEmbeddedImage($logoArquivo, 'brico-logo-email', 'isotipoPreto.png');
            }
            $mail->isHTML(true);
            $mail->Subject = $mensagem['assunto'];
            $mail->Body = $mensagem['html'];
            $mail->AltBody = $mensagem['texto'];
            $iniciouSmtp = true;
            $mail->send();
            $mail->smtpClose();

            // Conexão NOVA após SMTP. Se cair, fica ENVIANDO para conferência.
            $db = bricoEmailAbrirBanco();
            try {
                $stmt = $db->prepare(
                    "UPDATE emails_pedido
                     SET status='ENVIADO', enviado_em=NOW(), reservado_em=NULL, ultimo_erro=NULL
                     WHERE id_compra=? AND tipo=? AND status='ENVIANDO'"
                );
                $stmt->bind_param('is', $idCompra, $tipo);
                $stmt->execute();
                $stmt->close();
            } finally {
                $db->close();
            }
        } catch (Throwable $e) {
            error_log('[BRICO EMAIL] Compra ' . $idCompra . ' / ' . $tipo . ': ' . $e->getMessage());
            if (!$iniciouSmtp) {
                // Erro ANTES de tentar enviar: seguro deixar uma nova execução tentar.
                try {
                    $db = bricoEmailAbrirBanco();
                    try {
                        $erroResumido = substr($e->getMessage(), 0, 250);
                        $erroStmt = $db->prepare(
                            "UPDATE emails_pedido SET status='ERRO', reservado_em=NULL, ultimo_erro=?
                             WHERE id_compra=? AND tipo=? AND status='ENVIANDO'"
                        );
                        $erroStmt->bind_param('sis', $erroResumido, $idCompra, $tipo);
                        $erroStmt->execute();
                        $erroStmt->close();
                    } finally {
                        $db->close();
                    }
                } catch (Throwable $erroRegistro) {
                    error_log('[BRICO EMAIL] Não foi possível registrar erro de envio: '
                        . $erroRegistro->getMessage());
                }
            }
            // Se o SMTP já foi chamado, o resultado pode ser incerto.
            // NÃO transformar ENVIANDO em ERRO automaticamente (evita duplicação).
        }
    }
}
