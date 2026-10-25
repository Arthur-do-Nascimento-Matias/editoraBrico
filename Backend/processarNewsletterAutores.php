<?php

declare(strict_types=1);



/**

 * Processador de newsletters de novos autores da Editora Bricô.

 * Execute apenas pelo terminal: php Backend/processarNewsletterAutores.php

 *

 * IMPORTANTE: após entregar uma mensagem ao servidor SMTP, é impossível garantir

 * que o banco gravou ENVIADO caso o MySQL fique indisponível. Por segurança,

 * envios com status ENVIANDO não são automaticamente reenviados: confira-os.

 */

if (PHP_SAPI !== 'cli') {

    http_response_code(404);

    exit;

}



require_once __DIR__ . '/../vendor/autoload.php';



use PHPMailer\PHPMailer\PHPMailer;



/** Cria uma conexão nova, em vez de reutilizar a conexão aberta durante o SMTP. */

function abrirBancoNewsletter(): mysqli

{

    // conexao.php cria a variável $mysqli; o require (não require_once) abre

    // outra conexão a cada chamada, com as mesmas credenciais da loja.

    require __DIR__ . '/conexao.php';



    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {

        throw new RuntimeException('Backend/conexao.php não forneceu uma conexão MySQLi válida.');

    }



    return $mysqli;

}



/** Encerra a conexão, inclusive se o servidor já a tiver derrubado. */

function fecharBancoNewsletter(?mysqli &$db): void

{

    if ($db !== null) {

        try {

            $db->close();

        } catch (Throwable $ignorado) {

            // A conexão já pode estar encerrada.

        }

        $db = null;

    }

}



function atualizarEstadoNewsletter(mysqli $db, int $id, string $status, ?int $proximoAposMinutos = null): void

{

    if ($status === 'ENVIADO') {

        $sql = "UPDATE newsletter_autor_envios

                SET status = 'ENVIADO', enviado_em = NOW(), reservado_em = NULL,

                    proxima_tentativa_em = NULL, ultimo_erro = NULL

                WHERE id = ? AND status = 'ENVIANDO'";

        $stmt = $db->prepare($sql);

        $stmt->bind_param('i', $id);

    } elseif ($status === 'CANCELADO') {

        $sql = "UPDATE newsletter_autor_envios

                SET status = 'CANCELADO', reservado_em = NULL,

                    proxima_tentativa_em = NULL

                WHERE id = ? AND status = 'ENVIANDO'";

        $stmt = $db->prepare($sql);

        $stmt->bind_param('i', $id);

    } elseif ($status === 'ERRO') {

        $sql = "UPDATE newsletter_autor_envios

                SET status = 'ERRO', reservado_em = NULL,

                    proxima_tentativa_em = CASE

                        WHEN ? IS NULL THEN NULL

                        ELSE DATE_ADD(NOW(), INTERVAL ? MINUTE)

                    END,

                    ultimo_erro = 'Falha antes da confirmação SMTP; consulte o log do processador'

                WHERE id = ? AND status = 'ENVIANDO'";

        $stmt = $db->prepare($sql);

        $stmt->bind_param('iii', $proximoAposMinutos, $proximoAposMinutos, $id);

    } else {

        throw new InvalidArgumentException('Status de newsletter inválido.');

    }



    try {

        $stmt->execute();

        if ($stmt->affected_rows !== 1) {

            throw new RuntimeException("O envio {$id} não estava mais no estado ENVIANDO.");

        }

    } finally {

        $stmt->close();

    }

}



/** Atualiza status usando conexão totalmente nova, com uma segunda tentativa. */

function registrarEstadoNewsletter(int $id, string $status, ?int $esperaMinutos = null): bool

{

    for ($tentativa = 1; $tentativa <= 2; $tentativa++) {

        $db = null;

        try {

            $db = abrirBancoNewsletter();

            atualizarEstadoNewsletter($db, $id, $status, $esperaMinutos);

            return true;

        } catch (Throwable $e) {

            fwrite(STDERR, "Falha MySQL ao registrar {$status} no envio {$id} " .

                "(tentativa {$tentativa}/2): " . get_class($e) . "\n");

            error_log('Newsletter: falha no registro de estado do envio ' . $id . ': ' . $e->getMessage());

        } finally {

            fecharBancoNewsletter($db);

        }

        // A espera curta dá tempo ao MySQL para recuperar uma conexão derrubada.

        if ($tentativa === 1) {

            usleep(500000);

        }

    }

    return false;

}



/** Reserva um item e lê os dados numa conexão de curta duração. */

function reservarNewsletter(int $id, int $maxTentativas): ?array

{

    $db = null;

    try {

        $db = abrirBancoNewsletter();



        $claim = $db->prepare(

            "UPDATE newsletter_autor_envios

             SET status = 'ENVIANDO', reservado_em = NOW(), tentativas = tentativas + 1

             WHERE id = ? AND tentativas < ? AND (

                 status = 'PENDENTE' OR

                 (status = 'ERRO' AND

                  (proxima_tentativa_em IS NULL OR proxima_tentativa_em <= NOW()))

             )"

        );

        try {

            $claim->bind_param('ii', $id, $maxTentativas);

            $claim->execute();

            if ($claim->affected_rows !== 1) {

                return null; // Outro processo reservou ou a situação mudou.

            }

        } finally {

            $claim->close();

        }



        $stmt = $db->prepare(

            "SELECT e.token_cancelamento, e.tentativas, u.id AS usuario_id,

                    u.email, u.newsletter_opt_in, a.nome, a.slug, a.biografia

             FROM newsletter_autor_envios AS e

             LEFT JOIN usuarios AS u ON u.id = e.id_usuario

             LEFT JOIN newsletter_autor_campanhas AS c ON c.id = e.id_campanha

             LEFT JOIN autores AS a ON a.id = c.id_autor

             WHERE e.id = ? AND e.status = 'ENVIANDO' LIMIT 1"

        );

        try {

            $stmt->bind_param('i', $id);

            $stmt->execute();

            $registro = $stmt->get_result()->fetch_assoc();

        } finally {

            $stmt->close();

        }

        if (!$registro) {

            throw new RuntimeException('Registro reservado não foi encontrado.');

        }



        if (empty($registro['token_cancelamento'])) {

            $token = bin2hex(random_bytes(32));

            $stmt = $db->prepare(

                "UPDATE newsletter_autor_envios SET token_cancelamento = ?

                 WHERE id = ? AND status = 'ENVIANDO' AND token_cancelamento IS NULL"

            );

            try {

                $stmt->bind_param('si', $token, $id);

                $stmt->execute();

                if ($stmt->affected_rows !== 1) {

                    throw new RuntimeException('Não foi possível gravar o token de descadastramento.');

                }

            } finally {

                $stmt->close();

            }

            $registro['token_cancelamento'] = $token;

        }



        // Confere o consentimento novamente imediatamente antes de liberar o envio.

        if (!empty($registro['usuario_id'])) {

            $stmt = $db->prepare('SELECT newsletter_opt_in FROM usuarios WHERE id = ? LIMIT 1');

            try {

                $usuarioId = (int) $registro['usuario_id'];

                $stmt->bind_param('i', $usuarioId);

                $stmt->execute();

                $registro['newsletter_opt_in'] = (int) (

                    $stmt->get_result()->fetch_assoc()['newsletter_opt_in'] ?? 0

                );

            } finally {

                $stmt->close();

            }

        }



        return $registro;

    } finally {

        fecharBancoNewsletter($db);

    }

}



function listarPendenciasNewsletter(int $maxTentativas, int $limite): array

{

    $db = null;

    try {

        $db = abrirBancoNewsletter();

        $stmt = $db->prepare(

            "SELECT id FROM newsletter_autor_envios

             WHERE tentativas < ? AND (

                 status = 'PENDENTE' OR

                 (status = 'ERRO' AND

                  (proxima_tentativa_em IS NULL OR proxima_tentativa_em <= NOW()))

             ) ORDER BY id ASC LIMIT ?"

        );

        try {

            $stmt->bind_param('ii', $maxTentativas, $limite);

            $stmt->execute();

            $ids = [];

            $resultado = $stmt->get_result();

            while ($linha = $resultado->fetch_assoc()) {

                $ids[] = (int) $linha['id'];

            }

            return $ids;

        } finally {

            $stmt->close();

        }

    } finally {

        fecharBancoNewsletter($db);

    }

}



try {

    $configSmtp = require __DIR__ . '/configEmail.php';

    $configNewsletter = require __DIR__ . '/configNewsletter.php';

    if (!is_array($configSmtp) || !is_array($configNewsletter)) {

        throw new RuntimeException('Configuração de e-mail inválida.');

    }



    $urlBase = rtrim((string) ($configNewsletter['site_url'] ?? ''), '/');

    $host = parse_url($urlBase, PHP_URL_HOST);

    $protocolo = parse_url($urlBase, PHP_URL_SCHEME);

    if (!is_string($host) || !$host || str_contains(strtoupper($host), 'SEU-DOMINIO') ||

        !in_array($protocolo, ['https', 'http'], true) ||

        ($protocolo !== 'https' && !in_array($host, ['localhost', '127.0.0.1'], true))) {

        throw new RuntimeException('Configure a URL da loja em Backend/configNewsletter.php.');

    }



    foreach (['host', 'port', 'usuario', 'senha', 'remetente_email', 'remetente_nome'] as $chave) {

        if (empty($configSmtp[$chave])) {

            throw new RuntimeException('Configuração SMTP incompleta: ' . $chave);

        }

    }



    $maxPorExecucao = max(1, min(100, (int) ($configNewsletter['envios_por_execucao'] ?? 20)));

    $maxTentativas = max(1, min(10, (int) ($configNewsletter['max_tentativas'] ?? 5)));



    $mail = new PHPMailer(true);

    $mail->CharSet = 'UTF-8';

    $mail->isSMTP();

    $mail->Host = (string) $configSmtp['host'];

    $mail->Port = (int) $configSmtp['port'];

    $mail->SMTPAuth = true;

    $mail->Username = (string) $configSmtp['usuario'];

    $mail->Password = (string) $configSmtp['senha'];

    $mail->SMTPKeepAlive = true;

    $mail->Timeout = 20;



    $seguranca = strtolower((string) ($configSmtp['seguranca'] ?? 'tls'));

    if ($seguranca === 'ssl') {

        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;

    } elseif ($seguranca === 'tls') {

        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;

    } else {

        $mail->SMTPSecure = '';

        $mail->SMTPAutoTLS = false;

    }



    $mail->setFrom((string) $configSmtp['remetente_email'], (string) $configSmtp['remetente_nome']);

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



    $ids = listarPendenciasNewsletter($maxTentativas, $maxPorExecucao);

} catch (Throwable $e) {

    fwrite(STDERR, "Não foi possível iniciar a newsletter: {$e->getMessage()}\n");

    exit(1);

}



$sucesso = 0;

$erros = 0;

$cancelados = 0;

$pendentesConferencia = 0;



foreach ($ids as $id) {

    $registro = null;

    $smtpAceitou = false;



    try {

        $registro = reservarNewsletter($id, $maxTentativas);

        if ($registro === null) {

            continue;

        }



        if (empty($registro['usuario_id']) || (int) $registro['newsletter_opt_in'] !== 1 ||

            empty($registro['nome']) || empty($registro['slug']) ||

            !filter_var((string) ($registro['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {

            if (!registrarEstadoNewsletter($id, 'CANCELADO')) {

                throw new RuntimeException('Não foi possível registrar o cancelamento do envio.');

            }

            $cancelados++;

            continue;

        }



        $token = (string) $registro['token_cancelamento'];

        $nome = (string) $registro['nome'];

        $slug = (string) $registro['slug'];

        $descricao = trim((string) ($registro['biografia'] ?? ''));

        $descricao = preg_replace('/\s+/u', ' ', $descricao) ?? $descricao;

        $resumo = function_exists('mb_substr')

            ? mb_substr($descricao, 0, 300, 'UTF-8')

            : substr($descricao, 0, 300);



        $nomeHtml = htmlspecialchars($nome, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $resumoHtml = htmlspecialchars($resumo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $perfilUrl = $urlBase . '/Frontend/autores/autor.php?slug=' . rawurlencode($slug);

        $cancelarUrl = $urlBase . '/Frontend/newsletter/cancelar.php?token=' . rawurlencode($token);

        $perfilHtml = htmlspecialchars($perfilUrl, ENT_QUOTES, 'UTF-8');

        $cancelarHtml = htmlspecialchars($cancelarUrl, ENT_QUOTES, 'UTF-8');



        $html = '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"></head>' .

            '<body style="margin:0;background:#faf6ec;color:#171820;font-family:Arial,sans-serif;">' .

            '<table role="presentation" cellpadding="0" cellspacing="0" width="100%"><tr><td align="center" style="padding:35px 16px">' .

            '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="max-width:590px;background:#fffdf8;border:1px solid #e8ded2">' .

            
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


            '<tr><td style="padding:35px 34px">' .

            '<p style="font-size:12px;letter-spacing:2px;color:#68002f;font-weight:bold">UM NOVO AUTOR NO NOSSO CATÁLOGO</p>' .

            '<h1 style="font-size:32px;line-height:1.2;margin:12px 0 20px">Conheça ' . $nomeHtml . '.</h1>' .

            '<p style="font-size:16px;line-height:1.7">Novas histórias começam com novas vozes. ' .

            'A Editora Bricô tem o prazer de apresentar um novo autor.</p>' .

            ($resumoHtml !== '' ? '<p style="color:#565656;font-size:15px;line-height:1.7">' . $resumoHtml . '</p>' : '') .

            '<p style="margin:28px 0"><a href="' . $perfilHtml . '" style="display:inline-block;padding:15px 20px;background:#68002f;color:#fffdf8;text-decoration:none;font-weight:bold">Conhecer o autor &rarr;</a></p>' .

            '</td></tr><tr><td style="border-top:1px solid #e8ded2;padding:20px 34px;color:#666;font-size:12px;line-height:1.7">' .

            'Você recebe este e-mail porque optou por receber novidades da Editora Bricô.<br>' .

            '<a href="' . $cancelarHtml . '" style="color:#68002f">Não quero mais receber newsletters</a>' .

            '</td></tr></table></td></tr></table></body></html>';



        // Nenhuma conexão com o MySQL fica aberta durante a espera do SMTP.

        $mail->clearAllRecipients();

        $mail->clearCustomHeaders();

        $mail->addAddress((string) $registro['email']);

        $mail->Subject = 'Conheça ' . $nome . ' | Novo autor da Editora Bricô';

        $mail->Body = $html;

        $mail->AltBody = "Novo autor na Editora Bricô: {$nome}\n\n" .

            ($resumo !== '' ? "{$resumo}\n\n" : '') .

            "Conheça o autor: {$perfilUrl}\n\n" .

            "Você escolheu receber nossas newsletters. Cancelar recebimento: {$cancelarUrl}";

        $mail->addCustomHeader('List-Unsubscribe', '<' . $cancelarUrl . '>');



        $mail->send();

        $smtpAceitou = true;



        // Reconecta DEPOIS do SMTP. Não reutiliza o MySQL anterior.

        if (!registrarEstadoNewsletter($id, 'ENVIADO')) {

            // NÃO marca como ERRO: a mensagem pode já estar no correio do cliente.

            // ENVIANDO é deixado para conferência manual, sem reenvio automático.

            $pendentesConferencia++;

            fwrite(STDERR, "ATENÇÃO: SMTP aceitou o envio {$id}, mas o MySQL não registrou ENVIADO. " .

                "Conferir manualmente; NÃO reenviar sem verificar.\n");

            continue;

        }

        $sucesso++;

    } catch (Throwable $e) {

        $erros++;

        error_log('Falha no processamento da newsletter (envio ' . $id . '): ' . $e->getMessage());

        fwrite(STDERR, "Newsletter envio {$id}: " . get_class($e) . " (veja o log PHP).\n");

        $mail->smtpClose();



        // Se o MySQL falhou depois do envio SMTP aceito, nunca reenviar automaticamente.

        if ($smtpAceitou) {

            $pendentesConferencia++;

            continue;

        }



        // Se o envio foi tentado e houve erro SMTP, marca como ERRO para

        // nova tentativa controlada. Em erros incertos do transporte,

        // conferir a caixa postal antes de forçar reenvios manuais.

        $tentativas = (int) ($registro['tentativas'] ?? 1);

        $espera = $tentativas >= $maxTentativas

            ? null

            : min(1440, 5 * (2 ** min($tentativas, 8)));

        if (!registrarEstadoNewsletter($id, 'ERRO', $espera)) {

            $pendentesConferencia++;

            fwrite(STDERR, "ATENÇÃO: envio {$id} ficou ENVIANDO; status não foi registrado. " .

                "Conferir manualmente.\n");

        }

    }

}



$mail->smtpClose();

echo "Newsletter de autores: {$sucesso} enviado(s), {$erros} erro(s), " .

    "{$cancelados} cancelado(s), {$pendentesConferencia} para conferência.\n";



// Mantém o cron já existente: o mesmo comando processa autores e livros.

// Mesmo que haja envios de autores pendentes de conferência,

// a newsletter de livros é processada independentemente.

require_once __DIR__ . '/processarNewsletterLivros.php';

$livrosProcessados = executarNewsletterLivros();



// Processa as campanhas de promoção no MESMO cron já existente.

require_once __DIR__ . '/processarNewsletterPromocoes.php';

$promocoesProcessadas = executarNewsletterPromocoes();



if ($pendentesConferencia > 0) {

    fwrite(STDERR, "Existem envios com resultado incerto. " .

        "Confira newsletter_autor_envios no banco e a caixa de e-mail antes de reprogramá-los.\n");

    exit(2);

}



if (!$livrosProcessados || !$promocoesProcessadas) {

    exit(2);

}
