<?php

declare(strict_types=1);



/**

 * Newsletter de promoções: mantém o mesmo mecanismo de agendamento e SMTP

 * utilizado pelos autores. Executável via CLI ou incluído no processador de autores.

 */

if (PHP_SAPI !== 'cli') {

    http_response_code(404);

    exit;

}



require_once __DIR__ . '/../vendor/autoload.php';



use PHPMailer\PHPMailer\PHPMailer;



function promocaoAbrirBancoNewsletter(): mysqli

{

    // require, não require_once, para obter conexão nova após cada SMTP.

    require __DIR__ . '/conexao.php';

    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {

        throw new RuntimeException('conexao.php não criou uma conexão mysqli.');

    }

    return $mysqli;

}



function promocaoFecharBancoNewsletter(?mysqli &$db): void

{

    if ($db instanceof mysqli) {

        try {

            $db->close();

        } catch (Throwable $e) {

        }

    }

    $db = null;

}



function promocaoRegistrarEstado(int $id, string $status, ?int $esperaMinutos = null): bool

{

    for ($tentativa = 1; $tentativa <= 2; $tentativa++) {

        $db = null;

        try {

            $db = promocaoAbrirBancoNewsletter();

            if ($status === 'ENVIADO') {

                $stmt = $db->prepare(

                    "UPDATE newsletter_promocao_envios

                     SET status = 'ENVIADO', enviado_em = NOW(), reservado_em = NULL,

                         proxima_tentativa_em = NULL, ultimo_erro = NULL

                     WHERE id = ? AND status = 'ENVIANDO'"

                );

                $stmt->bind_param('i', $id);

            } elseif ($status === 'CANCELADO') {

                $stmt = $db->prepare(

                    "UPDATE newsletter_promocao_envios

                     SET status = 'CANCELADO', reservado_em = NULL, proxima_tentativa_em = NULL

                     WHERE id = ? AND status = 'ENVIANDO'"

                );

                $stmt->bind_param('i', $id);

            } elseif ($status === 'ERRO') {

                $stmt = $db->prepare(

                    "UPDATE newsletter_promocao_envios

                     SET status = 'ERRO', reservado_em = NULL,

                         proxima_tentativa_em = CASE WHEN ? IS NULL THEN NULL

                              ELSE DATE_ADD(NOW(), INTERVAL ? MINUTE) END,

                         ultimo_erro = 'Falha no envio SMTP; confira o log do processador'

                     WHERE id = ? AND status = 'ENVIANDO'"

                );

                $stmt->bind_param('iii', $esperaMinutos, $esperaMinutos, $id);

            } else {

                throw new InvalidArgumentException('Estado de newsletter inválido.');

            }

            try {

                $stmt->execute();

                if ($stmt->affected_rows !== 1) {

                    throw new RuntimeException('O envio já foi alterado ou cancelado.');

                }

            } finally {

                $stmt->close();

            }

            return true;

        } catch (Throwable $e) {

            error_log('Newsletter promoção ' . $id . ': falha ao registrar ' . $status . ': ' . get_class($e));

            fwrite(STDERR, "Falha ao registrar {$status} no envio de promoção {$id} ({$tentativa}/2).\n");

        } finally {

            promocaoFecharBancoNewsletter($db);

        }

        if ($tentativa === 1) usleep(500000);

    }

    return false;

}



function promocaoListarPendencias(int $tentativasMax, int $limite): array

{

    $db = null;

    try {

        $db = promocaoAbrirBancoNewsletter();

        $stmt = $db->prepare(

            "SELECT id FROM newsletter_promocao_envios

             WHERE tentativas < ? AND (

                 status = 'PENDENTE' OR

                 (status = 'ERRO' AND

                    (proxima_tentativa_em IS NULL OR proxima_tentativa_em <= NOW()))

             ) ORDER BY id ASC LIMIT ?"

        );

        $stmt->bind_param('ii', $tentativasMax, $limite);

        try {

            $stmt->execute();

            $res = $stmt->get_result();

            $ids = [];

            while ($row = $res->fetch_assoc()) {

                $ids[] = (int) $row['id'];

            }

            return $ids;

        } finally {

            $stmt->close();

        }

    } finally {

        promocaoFecharBancoNewsletter($db);

    }

}



function promocaoReservarNewsletter(int $id, int $maxTentativas): ?array

{

    $db = null;

    try {

        $db = promocaoAbrirBancoNewsletter();

        // UPDATE atômico impede dois cron jobs de reservarem o mesmo e-mail.

        $stmt = $db->prepare(

            "UPDATE newsletter_promocao_envios

             SET status = 'ENVIANDO', reservado_em = NOW(), tentativas = tentativas + 1

             WHERE id = ? AND tentativas < ? AND (

                status = 'PENDENTE' OR

                (status = 'ERRO' AND

                    (proxima_tentativa_em IS NULL OR proxima_tentativa_em <= NOW()))

             )"

        );

        $stmt->bind_param('ii', $id, $maxTentativas);

        try {

            $stmt->execute();

            if ($stmt->affected_rows !== 1) return null;

        } finally {

            $stmt->close();

        }



        // Snapshot da campanha + estado ATUAL da oferta (nunca anuncia desconto removido).

        $stmt = $db->prepare(

            "SELECT e.tentativas, e.token_cancelamento,

                    u.id AS usuario_id, u.email, u.newsletter_opt_in,

                    c.id_livro AS livro_id, c.titulo, c.autor_nome, c.motivo,

                    c.percentual, c.preco_original, c.preco_promocional,

                    l.id AS livro_atual_id, l.desconto_percentual AS percentual_atual,

                    l.preco AS preco_atual, l.motivo_desconto AS motivo_atual

             FROM newsletter_promocao_envios e

             LEFT JOIN usuarios u ON u.id = e.id_usuario

             LEFT JOIN newsletter_promocao_campanhas c ON c.id = e.id_campanha

             LEFT JOIN livro l ON l.id = c.id_livro

             WHERE e.id = ? AND e.status = 'ENVIANDO' LIMIT 1"

        );

        $stmt->bind_param('i', $id);

        try {

            $stmt->execute();

            $registro = $stmt->get_result()->fetch_assoc();

        } finally {

            $stmt->close();

        }

        if (!$registro) throw new RuntimeException('O envio reservado não foi encontrado.');



        if (empty($registro['token_cancelamento'])) {

            $token = bin2hex(random_bytes(32));

            $stmt = $db->prepare(

                "UPDATE newsletter_promocao_envios SET token_cancelamento = ?

                 WHERE id = ? AND status = 'ENVIANDO' AND token_cancelamento IS NULL"

            );

            $stmt->bind_param('si', $token, $id);

            try {

                $stmt->execute();

                if ($stmt->affected_rows !== 1) {

                    throw new RuntimeException('Falha ao gravar token de descadastramento.');

                }

            } finally {

                $stmt->close();

            }

            $registro['token_cancelamento'] = $token;

        }

        return $registro;

    } finally {

        promocaoFecharBancoNewsletter($db);

    }

}



function promocaoCriarMensagem(array $registro, string $urlBase): array

{

    $id = (int) $registro['livro_id'];

    $titulo = (string) $registro['titulo'];

    $autor = (string) ($registro['autor_nome'] ?? '');

    $motivo = (string) $registro['motivo'];

    $percentual = number_format((float) $registro['percentual'], 2, ',', '.');

    $percentual = preg_replace('/,00$/', '', $percentual) ?? $percentual;

    $precoAnterior = 'R$ ' . number_format((float) $registro['preco_original'], 2, ',', '.');

    $precoNovo = 'R$ ' . number_format((float) $registro['preco_promocional'], 2, ',', '.');

    $livroUrl = $urlBase . '/Frontend/comprar/comprar.php?id=' . $id;

    $cancelarUrl = $urlBase . '/Frontend/newsletter/cancelar.php?token=' .

        rawurlencode((string) $registro['token_cancelamento']);

    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');



    // Sem capa: apenas texto e preços, como solicitado.

    $html = '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"></head>' .

        '<body style="margin:0;background:#faf6ec;color:#171820;font-family:Arial,sans-serif">' .

        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:35px 16px">' .

        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:590px;background:#fffdf8;border:1px solid #e8ded2">' .

       
        '<tr>
            <td align="left" style="background:#efe6db;padding:10px 18px;text-align:left;border-bottom:1px solid #e8ded2">
                <img
                    src="cid:logo-brico"
                    alt="Editora Bricô"
                    width="36"
                    style="display:block;width:36px;max-width:36px;height:auto;border:0;margin:0"
                >
            </td>
        </tr>' .


        '<tr><td style="padding:30px 34px">' .

        '<p style="font-size:12px;letter-spacing:2px;color:#68002f;font-weight:bold">OFERTA ESPECIAL · ' . $esc($motivo) . '</p>' .

        '<h1 style="font-size:32px;line-height:1.2;margin:12px 0 10px">Uma nova oferta para sua próxima leitura.</h1>' .

        '<p style="font-size:20px;font-weight:bold;margin:15px 0 8px">' . $esc($titulo) . '</p>' .

        ($autor !== '' ? '<p style="font-size:14px;color:#666;margin:0 0 18px">Por ' . $esc($autor) . '</p>' : '') .

        '<p style="font-size:16px;line-height:1.7">O livro selecionado está com <strong>' . $esc($percentual) . '% de desconto</strong>.</p>' .

        '<p style="margin:14px 0 3px;font-size:15px;color:#706660">De <s>' . $esc($precoAnterior) . '</s></p>' .

        '<p style="margin:0 0 22px;font-size:30px;font-weight:bold;color:#68002f">Por ' . $esc($precoNovo) . '</p>' .

        '<p style="margin:28px 0"><a href="' . $esc($livroUrl) . '" style="display:inline-block;padding:15px 20px;background:#68002f;color:#fffdf8;text-decoration:none;font-weight:bold">Ver oferta &rarr;</a></p>' .

        '<p style="font-size:12px;color:#6f645e">O preço e a disponibilidade devem ser confirmados na loja; a promoção pode ser alterada.</p>' .

        '</td></tr><tr><td style="border-top:1px solid #e8ded2;padding:20px 34px;color:#666;font-size:12px;line-height:1.7">' .

        'Você recebe este e-mail porque optou por receber novidades e promoções da Editora Bricô.<br>' .

        '<a href="' . $esc($cancelarUrl) . '" style="color:#68002f">Cancelar inscrição nas newsletters</a>' .

        '</td></tr></table></td></tr></table></body></html>';



    $texto = "OFERTA ESPECIAL - {$motivo}\n\n{$titulo}\n" .

        ($autor !== '' ? "Por {$autor}\n" : '') .

        "{$percentual}% de desconto!\nDe: {$precoAnterior}\nPor: {$precoNovo}\n\n" .

        "Ver oferta: {$livroUrl}\n\nPreço e disponibilidade sujeitos a confirmação na loja.\n" .

        "Cancelar newsletters: {$cancelarUrl}";



    return [

        'assunto' => 'Oferta: ' . $titulo . ' com ' . $percentual . '% OFF | Bricô',

        'html' => $html,

        'texto' => $texto,

        'cancelar_url' => $cancelarUrl,

    ];

}



/** Retorna true se terminou sem registros de resultado incerto. */

function executarNewsletterPromocoes(): bool

{

    try {

        $smtp = require __DIR__ . '/configEmail.php';

        $config = require __DIR__ . '/configNewsletter.php';

        if (!is_array($smtp) || !is_array($config)) {

            throw new RuntimeException('Configuração SMTP ou newsletter inválida.');

        }

        foreach (['host', 'port', 'usuario', 'senha', 'remetente_email', 'remetente_nome'] as $chave) {

            if (empty($smtp[$chave])) throw new RuntimeException('Configuração SMTP incompleta: ' . $chave);

        }

        $urlBase = rtrim((string) ($config['site_url'] ?? ''), '/');

        $host = parse_url($urlBase, PHP_URL_HOST);

        $scheme = parse_url($urlBase, PHP_URL_SCHEME);

        if (!is_string($host) || $host === '' || str_contains(strtoupper($host), 'SEU-DOMINIO') ||

            !in_array($scheme, ['https', 'http'], true) ||

            ($scheme !== 'https' && !in_array($host, ['localhost', '127.0.0.1'], true))) {

            throw new RuntimeException('Configure a URL em Backend/configNewsletter.php.');

        }

        $limite = max(1, min(100, (int) ($config['envios_por_execucao'] ?? 20)));

        $maxTentativas = max(1, min(10, (int) ($config['max_tentativas'] ?? 5)));

        $ids = promocaoListarPendencias($maxTentativas, $limite);



        $mail = new PHPMailer(true);

        $mail->CharSet = 'UTF-8';

        $mail->isSMTP();

        $mail->Host = (string) $smtp['host'];

        $mail->Port = (int) $smtp['port'];

        $mail->SMTPAuth = true;

        $mail->Username = (string) $smtp['usuario'];

        $mail->Password = (string) $smtp['senha'];

        $mail->Timeout = 20;

        $seguranca = strtolower((string) ($smtp['seguranca'] ?? 'tls'));

        if ($seguranca === 'ssl') {

            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;

        } elseif ($seguranca === 'tls') {

            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;

        } else {

            $mail->SMTPSecure = '';

            $mail->SMTPAutoTLS = false;

        }

        $mail->setFrom((string) $smtp['remetente_email'], (string) $smtp['remetente_nome']);

        $mail->addReplyTo('contato@bricoeditora.com.br', 'Editora Bricô');

        $mail->isHTML(true);

        // Incorpora a logo ao e-mail (dispensa URLs externas).
        $logoArquivo = __DIR__ . '/../Frontend/imgs/isotipoPreto.png';
        if (!is_readable($logoArquivo)) {
            throw new RuntimeException('Logo da newsletter não encontrada: ' . $logoArquivo);
        }
        $mail->addEmbeddedImage(
            $logoArquivo,
            'logo-brico',
            'isotipoPreto.png',
            PHPMailer::ENCODING_BASE64,
            'image/png'
        );

    } catch (Throwable $e) {

        fwrite(STDERR, 'Erro ao iniciar a newsletter de promoções: ' . $e->getMessage() . "\n");

        return false;

    }



    $enviados = 0;

    $erros = 0;

    $cancelados = 0;

    $incertos = 0;

    foreach ($ids as $id) {

        $registro = null;

        $smtpAceitou = false;

        try {

            $registro = promocaoReservarNewsletter($id, $maxTentativas);

            if ($registro === null) continue;



            if (empty($registro['usuario_id']) || (int) ($registro['newsletter_opt_in'] ?? 0) !== 1 ||

                empty($registro['livro_id']) || trim((string) ($registro['titulo'] ?? '')) === '' ||

                !filter_var((string) ($registro['email'] ?? ''), FILTER_VALIDATE_EMAIL) ||

                empty($registro['livro_atual_id']) ||

                abs((float) ($registro['percentual_atual'] ?? 0) - (float) ($registro['percentual'] ?? 0)) > 0.005 ||

                abs((float) ($registro['preco_atual'] ?? 0) - (float) ($registro['preco_original'] ?? 0)) > 0.005 ||

                trim((string) ($registro['motivo_atual'] ?? '')) !== trim((string) ($registro['motivo'] ?? ''))) {

                if (!promocaoRegistrarEstado($id, 'CANCELADO')) {

                    throw new RuntimeException('Falha ao cancelar destinatário sem consentimento.');

                }

                $cancelados++;

                continue;

            }

            $msg = promocaoCriarMensagem($registro, $urlBase);

            $mail->clearAllRecipients();

            $mail->clearCustomHeaders();

            $mail->addAddress((string) $registro['email']);

            $mail->Subject = $msg['assunto'];

            $mail->Body = $msg['html'];

            $mail->AltBody = $msg['texto'];

            $mail->addCustomHeader('List-Unsubscribe', '<' . $msg['cancelar_url'] . '>');

            $mail->send();

            $smtpAceitou = true;



            // Estado salvo em conexão NOVA após chamada SMTP.

            if (!promocaoRegistrarEstado($id, 'ENVIADO')) {

                $incertos++;

                fwrite(STDERR, "SMTP aceitou newsletter da promoção (envio {$id}), mas MySQL não confirmou: conferir, NÃO reenviar.\n");

                continue;

            }

            $enviados++;

        } catch (Throwable $e) {

            $erros++;

            error_log('Newsletter de promoção (envio ' . $id . '): ' . $e->getMessage());

            fwrite(STDERR, 'Falha na newsletter de promoção, envio ' . $id . ': ' . get_class($e) . "\n");

            $mail->smtpClose();

            if ($smtpAceitou) {

                $incertos++;

                continue;

            }

            if ($registro === null) continue;

            $tentativas = (int) ($registro['tentativas'] ?? 1);

            $espera = $tentativas >= $maxTentativas ? null : min(1440, 5 * (2 ** min($tentativas, 8)));

            if (!promocaoRegistrarEstado($id, 'ERRO', $espera)) {

                $incertos++;

                fwrite(STDERR, "Estado da promoção (envio {$id}) incerto: conferir, NÃO reenviar.\n");

            }

        }

    }



    $mail->smtpClose();

    echo "Newsletter de promoções: {$enviados} enviado(s), {$erros} erro(s), {$cancelados} cancelado(s), {$incertos} para conferência.\n";

    return $incertos === 0;

}



// Executado como script independente, mas não ao ser incluído pelo agendador de autores.

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {

    exit(executarNewsletterPromocoes() ? 0 : 2);

}
