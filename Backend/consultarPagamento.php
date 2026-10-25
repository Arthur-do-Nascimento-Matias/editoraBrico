<?php

session_start();



header('Content-Type: application/json; charset=utf-8');

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

header('Pragma: no-cache');

header('X-Content-Type-Options: nosniff');



function responder(int $codigo, array $dados): void

{

    http_response_code($codigo);

    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    exit;

}



/**

 * Converte um valor monetário decimal para centavos sem arredondar floats.

 * Aceita strings como "29.90", "29" e números JSON equivalentes.

 */

function bricoValorEmCentavos($valor): ?int

{

    if ((!is_string($valor) && !is_int($valor) && !is_float($valor)) || !is_numeric($valor)) {

        return null;

    }



    $texto = trim((string) $valor);

    if (!preg_match('/^\d+(?:\\.\d{1,2})?$/', $texto)) {

        return null;

    }



    $partes = explode('.', $texto, 2);

    $inteiro = (int) $partes[0];

    $decimais = (int) str_pad($partes[1] ?? '', 2, '0');

    return $inteiro * 100 + $decimais;

}



if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {

    header('Allow: GET');

    responder(405, ['ok' => false, 'erro' => 'Método não permitido.']);

}



$idUsuario = filter_var($_SESSION['id'] ?? null, FILTER_VALIDATE_INT, [

    'options' => ['min_range' => 1]

]);

if (!is_int($idUsuario)) {

    responder(401, ['ok' => false, 'erro' => 'Sessão expirada.']);

}



$idCompra = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [

    'options' => ['min_range' => 1]

]);

if (!is_int($idCompra)) {

    responder(400, ['ok' => false, 'erro' => 'Compra inválida.']);

}



session_write_close();



try {

    require_once __DIR__ . '/config.php';

    require_once __DIR__ . '/conexao.php';

    require_once __DIR__ . '/expiracaoPix.php';
    require_once __DIR__ . '/notificacoesPedido.php';



    $stmt = $mysqli->prepare(

        'SELECT id, total, status_pagamento, status, pix_expira_em, id_order_mp

         FROM compras

         WHERE id = ? AND id_user = ?

         LIMIT 1'

    );

    $stmt->bind_param('ii', $idCompra, $idUsuario);

    $stmt->execute();

    $compra = $stmt->get_result()->fetch_assoc();

    $stmt->close();



    if (!$compra) {

        responder(404, ['ok' => false, 'erro' => 'Compra não encontrada.']);

    }



    $statusAtual = strtoupper(trim((string) $compra['status_pagamento']));

    $idOrder = trim((string) ($compra['id_order_mp'] ?? ''));

    $consultaMpBemSucedida = false;



    // Enquanto pendente, consultar o estado REAL da cobrança na Orders API.

    if ($statusAtual === 'PENDENTE' && $idOrder !== '') {

        if (!defined('MERCADOPAGO_ACCESS_TOKEN') || trim((string) MERCADOPAGO_ACCESS_TOKEN) === '') {

            throw new RuntimeException('MERCADOPAGO_ACCESS_TOKEN não configurado.');

        }

        if (!function_exists('curl_init')) {

            throw new RuntimeException('Extensão cURL não disponível no PHP.');

        }



        $token = (string) MERCADOPAGO_ACCESS_TOKEN;



        // Evita manter uma conexão MySQL aberta durante a chamada HTTP.

        $mysqli->close();



        $ch = curl_init('https://api.mercadopago.com/v1/orders/' . rawurlencode($idOrder));

        curl_setopt_array($ch, [

            CURLOPT_RETURNTRANSFER => true,

            CURLOPT_HTTPGET => true,

            CURLOPT_CONNECTTIMEOUT => 5,

            CURLOPT_TIMEOUT => 15,

            CURLOPT_SSL_VERIFYPEER => true,

            CURLOPT_SSL_VERIFYHOST => 2,

            CURLOPT_HTTPHEADER => [

                'Authorization: Bearer ' . $token,

                'Accept: application/json'

            ]

        ]);



        $corpo = curl_exec($ch);

        $erroCurl = curl_error($ch);

        $httpMp = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);



        if ($corpo === false) {

            throw new RuntimeException('Falha cURL ao consultar Order: ' . $erroCurl);

        }

        if ($httpMp !== 200) {

            throw new RuntimeException('Mercado Pago retornou HTTP ' . $httpMp . ' ao consultar a Order.');

        }



        $order = json_decode($corpo, true);

        if (!is_array($order) || (string) ($order['id'] ?? '') !== $idOrder) {

            throw new RuntimeException('Resposta inválida ou ID de Order divergente.');

        }



        $consultaMpBemSucedida = true;

        $statusMp = strtolower(trim((string) ($order['status'] ?? '')));

        $detalheMp = strtolower(trim((string) ($order['status_detail'] ?? '')));



        error_log("[BRICO PIX] Compra {$idCompra}; Order {$idOrder}; MP={$statusMp}/{$detalheMp}");



        // Reconectar após a chamada externa. 'require' é intencional aqui.

        $mysqli = null;

        require __DIR__ . '/conexao.php';



        if ($statusMp === 'processed' && $detalheMp === 'accredited') {

            $referencia = trim((string) ($order['external_reference'] ?? ''));



            // Aceita tanto a referência legada (somente ID) quanto o formato

            // usado pelas novas cobranças: brico-{idCompra}-{32 caracteres hex}.

            // O formato é ancorado do início ao fim: a compra 19 não pode

            // validar referências como brico-190-... ou texto adicional.

            $referenciaValida = hash_equals((string) $idCompra, $referencia)

                || preg_match(

                    '/\Abrico-' . preg_quote((string) $idCompra, '/') . '-[a-f0-9]{32}\z/i',

                    $referencia

                ) === 1;



            // Na Orders API o campo é "currency" (não "currency_id").

            // Alguns retornos podem omiti-lo: nesse caso, exigimos BRA e

            // uma transação Pix aprovada para identificar a moeda/forma de pagamento.

            $moeda = strtoupper(trim((string) ($order['currency'] ?? $order['currency_id'] ?? '')));

            $pais = strtoupper(trim((string) ($order['country_code'] ?? '')));



            $centavosLocal = bricoValorEmCentavos($compra['total']);

            $centavosOrder = bricoValorEmCentavos($order['total_amount'] ?? null);

            $centavosPagos = bricoValorEmCentavos($order['total_paid_amount'] ?? null);



            $centavosPixAprovado = 0;

            $pixAprovadoEncontrado = false;

            $pagamentos = $order['transactions']['payments'] ?? [];

            if (is_array($pagamentos)) {

                foreach ($pagamentos as $pagamento) {

                    if (!is_array($pagamento)) {

                        continue;

                    }



                    $metodo = strtolower(trim((string) ($pagamento['payment_method']['id'] ?? '')));

                    $statusTransacao = strtolower(trim((string) ($pagamento['status'] ?? '')));

                    $detalheTransacao = strtolower(trim((string) ($pagamento['status_detail'] ?? '')));

                    if ($metodo === 'pix' && $statusTransacao === 'processed'

                        && $detalheTransacao === 'accredited') {

                        $valorPix = bricoValorEmCentavos($pagamento['amount'] ?? null);

                        if ($valorPix !== null) {

                            $centavosPixAprovado += $valorPix;

                            $pixAprovadoEncontrado = true;

                        }

                    }

                }

            }



            // O log mostra os campos necessários para encontrar a divergência,

            // sem imprimir o token, CPF, e-mail, QR Code ou a resposta completa.

            error_log('[BRICO PIX] Conferência compra ' . $idCompra . ': ' . json_encode([

                'referencia_esperada' => (string) $idCompra . ' ou brico-' . $idCompra . '-[32 hex]',

                'referencia_recebida' => $referencia,

                'referencia_valida' => $referenciaValida,

                'moeda_mp' => $moeda === '' ? '(ausente)' : $moeda,

                'pais_mp' => $pais === '' ? '(ausente)' : $pais,

                'valor_banco_centavos' => $centavosLocal,

                'valor_order_centavos' => $centavosOrder,

                'total_pago_mp_centavos' => $centavosPagos,

                'pix_aprovado_centavos' => $pixAprovadoEncontrado ? $centavosPixAprovado : null

            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));



            $falhas = [];

            if (!$referenciaValida) {

                $falhas[] = 'external_reference não corresponde ao formato da compra';

            }

            if ($moeda !== '' && $moeda !== 'BRL') {

                $falhas[] = 'moeda diferente de BRL';

            }

            if ($moeda === '' && !($pais === 'BRA' && $pixAprovadoEncontrado)) {

                $falhas[] = 'moeda ausente e não foi possível confirmar país BRA e Pix aprovado';

            }

            if ($centavosLocal === null || $centavosLocal <= 0 || $centavosOrder !== $centavosLocal) {

                $falhas[] = 'total_amount da Order diferente do total da compra';

            }



            // Preferimos total_paid_amount quando a API o fornece.

            // Caso ele esteja ausente (não zero), usamos a SOMA de payments.amount

            // das transações Pix efetivamente processadas e acreditadas.

            // Nunca usamos payments.paid_amount como substituto: ele pode ter

            // descontos/taxas e não representar o valor cobrado da compra.

            if ($centavosPagos !== null) {

                if ($centavosLocal === null || $centavosPagos < $centavosLocal) {

                    $falhas[] = 'total_paid_amount inferior ao valor da compra';

                }

            } elseif (!$pixAprovadoEncontrado || $centavosPixAprovado < ($centavosLocal ?? PHP_INT_MAX)) {

                $falhas[] = 'sem total_paid_amount e sem Pix processado que cubra a compra';

            }



            if ($falhas !== []) {

                throw new RuntimeException('Order aprovada, mas validação falhou: ' . implode('; ', $falhas));

            }



            // Confirmar o pagamento e baixar o estoque na MESMA transação.
            // O lock em compras impede descontos duplicados com consultas paralelas
            // e com o webhook que também usa SELECT ... FOR UPDATE.
            $mysqli->begin_transaction();
            try {
                $bloqueio = $mysqli->prepare(
                    'SELECT id, id_livro, status_pagamento, status,
                            estoque_baixado_em, estoque_pendente
                     FROM compras
                     WHERE id = ? AND id_user = ? AND id_order_mp = ?
                     LIMIT 1 FOR UPDATE'
                );
                $bloqueio->bind_param('iis', $idCompra, $idUsuario, $idOrder);
                $bloqueio->execute();
                $compraBloqueada = $bloqueio->get_result()->fetch_assoc();
                $bloqueio->close();

                if (!$compraBloqueada) {
                    throw new RuntimeException('A Order não está mais vinculada à compra.');
                }

                $statusNoBanco = strtoupper(trim((string) $compraBloqueada['status_pagamento']));
                $estoqueBaixado = false;
                $estoquePendente = false;

                if ($statusNoBanco === 'PENDENTE') {
                    $idLivro = (int) ($compraBloqueada['id_livro'] ?? 0);

                    // Se o marcador já existe, nunca diminuir novamente.
                    if (!empty($compraBloqueada['estoque_baixado_em'])) {
                        $atualizarCompra = $mysqli->prepare(
                            "UPDATE compras
                             SET status_pagamento = 'APROVADO'
                             WHERE id = ? AND id_user = ? AND id_order_mp = ?
                             LIMIT 1"
                        );
                        $atualizarCompra->bind_param('iis', $idCompra, $idUsuario, $idOrder);
                        $atualizarCompra->execute();
                        $atualizarCompra->close();
                    } else {
                        if ($idLivro > 0) {
                            // Este checkout vende 1 exemplar por compra.
                            // A condição evita estoque negativo, mesmo sob concorrência.
                            $baixar = $mysqli->prepare(
                                'UPDATE livro SET estoque = estoque - 1
                                 WHERE id = ? AND estoque IS NOT NULL AND estoque >= 1
                                 LIMIT 1'
                            );
                            $baixar->bind_param('i', $idLivro);
                            $baixar->execute();
                            $estoqueBaixado = $baixar->affected_rows === 1;
                            $baixar->close();
                        }

                        if ($estoqueBaixado) {
                            $atualizarCompra = $mysqli->prepare(
                                "UPDATE compras
                                 SET status_pagamento = 'APROVADO',
                                     status = 'CATALOGADO',
                                     estoque_baixado_em = NOW(),
                                     estoque_pendente = 0
                                 WHERE id = ? AND id_user = ? AND id_order_mp = ?
                                   AND estoque_baixado_em IS NULL
                                 LIMIT 1"
                            );
                        } else {
                            // O Pix está pago: registrar a falta física, sem rejeitar o pagamento.
                            $estoquePendente = true;
                            $atualizarCompra = $mysqli->prepare(
                                "UPDATE compras
                                 SET status_pagamento = 'APROVADO',
                                     status = 'AGUARDANDO_ESTOQUE',
                                     estoque_pendente = 1
                                 WHERE id = ? AND id_user = ? AND id_order_mp = ?
                                   AND estoque_baixado_em IS NULL
                                 LIMIT 1"
                            );
                        }

                        $atualizarCompra->bind_param('iis', $idCompra, $idUsuario, $idOrder);
                        $atualizarCompra->execute();
                        if ($atualizarCompra->affected_rows !== 1) {
                            throw new RuntimeException('Falha ao concluir a compra e registrar o estoque.');
                        }
                        $atualizarCompra->close();
                    }
                }

                // Registro único dos avisos, protegido pela mesma transação do pagamento.
                // Só enfileira se a compra realmente estiver APROVADA no banco.
                if ($statusNoBanco === 'PENDENTE') {
                    bricoEmailCriarFila($mysqli, $idCompra);
                }

                // Se o webhook aprovou primeiro, este endpoint não faz outra baixa.
                // Compras históricas já aprovadas precisam de auditoria separada;
                // não descontar seu estoque retroativamente a cada consulta.
                $mysqli->commit();
                error_log('[BRICO PIX] Compra ' . $idCompra
                    . ': status anterior=' . $statusNoBanco
                    . ', estoque=' . ($estoqueBaixado ? 'baixado'
                        : ($estoquePendente ? 'pendente' : 'sem nova baixa')));
            } catch (Throwable $falhaConfirmacao) {
                $mysqli->rollback();
                throw $falhaConfirmacao;
            }

        }

    } elseif ($statusAtual === 'PENDENTE') {

        error_log("[BRICO PIX] Compra {$idCompra} está pendente, mas sem id_order_mp.");

    }



    // Releitura após possível atualização da compra pelo webhook ou pela API.

    $stmt = $mysqli->prepare(

        'SELECT id, total, status_pagamento, status, pix_expira_em, id_order_mp

         FROM compras

         WHERE id = ? AND id_user = ?

         LIMIT 1'

    );

    $stmt->bind_param('ii', $idCompra, $idUsuario);

    $stmt->execute();

    $compra = $stmt->get_result()->fetch_assoc();

    $stmt->close();



    if (!$compra) {

        responder(404, ['ok' => false, 'erro' => 'Compra não encontrada.']);

    }



    $statusAtual = strtoupper(trim((string) $compra['status_pagamento']));

    $expiraEm = $compra['pix_expira_em'] ?? null;

    $expiraUnix = $expiraEm

        ? (new DateTimeImmutable($expiraEm, new DateTimeZone('UTC')))->getTimestamp()

        : null;



    // Jamais expirar uma cobrança sem que a verificação da API tenha funcionado.

    if ($statusAtual === 'PENDENTE' && $consultaMpBemSucedida

        && $expiraUnix !== null && $expiraUnix <= time()) {

        bricoConciliarPixVencido($mysqli, $compra);



        $stmt = $mysqli->prepare(

            'SELECT status_pagamento, status, pix_expira_em

             FROM compras WHERE id = ? AND id_user = ? LIMIT 1'

        );

        $stmt->bind_param('ii', $idCompra, $idUsuario);

        $stmt->execute();

        $compra = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        $statusAtual = strtoupper(trim((string) $compra['status_pagamento']));

    }



    // Envia fora da transação e sem alterar o resultado do pagamento.
    // Se o webhook já enviou, os registros ENVIADO impedem novas mensagens.
    if ($statusAtual === 'APROVADO') {
        try {
            bricoEmailProcessarCompra($idCompra);
        } catch (Throwable $erroEmail) {
            error_log('[BRICO EMAIL] Falha ao processar avisos da compra '
                . $idCompra . ': ' . $erroEmail->getMessage());
        }
    }

    responder(200, [

        'ok' => true,

        'status_pagamento' => $statusAtual,

        'status' => (string) $compra['status'],

        'aprovado' => $statusAtual === 'APROVADO',

        'expira_em_unix' => $expiraUnix,

        'prazo_encerrado' => $statusAtual === 'PENDENTE' && $expiraUnix !== null && $expiraUnix <= time()

    ]);

} catch (Throwable $erro) {

    error_log('[BRICO PIX] Erro na compra ' . $idCompra . ': ' . $erro->getMessage());

    responder(503, [

        'ok' => false,

        'erro' => 'Não foi possível verificar o pagamento agora. A consulta será tentada novamente.'

    ]);

}
