<?php
/** Cria ou edita uma avaliação de uma compra própria entregue. */
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Método não permitido.');
}
if (empty($_SESSION['id'])) {
    header('Location: ../login/login.php', true, 303);
    exit;
}

$idUsuario = (int) $_SESSION['id'];
$idCompra = filter_input(INPUT_POST, 'id_compra', FILTER_VALIDATE_INT);
$idAvaliacao = filter_input(INPUT_POST, 'id_avaliacao', FILTER_VALIDATE_INT);
$acao = $_POST['acao'] ?? 'criar';
$filtro = $_POST['filtro_retorno'] ?? 'todos';
if (!is_string($filtro) || !in_array($filtro, ['todos', 'pendentes', 'aprovados', 'outros'], true)) $filtro = 'todos';
$pagina = filter_var($_POST['pagina_retorno'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$retorno = 'meusPedidos.php?filtro=' . rawurlencode($filtro) . '&pagina=' . $pagina;
$emTransacao = false;
$sucesso = false;
$mensagem = 'Não foi possível salvar sua avaliação.';

try {
    $csrf = $_POST['csrf_avaliacao'] ?? null;
    if (!is_string($csrf) || !is_string($_SESSION['csrf_avaliacao'] ?? null)
        || $_SESSION['csrf_avaliacao'] === '' || !hash_equals($_SESSION['csrf_avaliacao'], $csrf)) {
        throw new InvalidArgumentException('Sessão expirada. Atualize a página e tente novamente.');
    }
    if (!is_int($idCompra) || $idCompra < 1 || !in_array($acao, ['criar', 'editar'], true)) {
        throw new InvalidArgumentException('Formulário inválido.');
    }
    if ($acao === 'editar' && (!is_int($idAvaliacao) || $idAvaliacao < 1)) {
        throw new InvalidArgumentException('Avaliação inválida.');
    }

    $nota = filter_var($_POST['nota'] ?? null, FILTER_VALIDATE_INT);
    if (!is_int($nota) || $nota < 1 || $nota > 5) {
        throw new InvalidArgumentException('Selecione de 1 a 5 estrelas.');
    }
    $texto = $_POST['descricao'] ?? null;
    if (!is_string($texto) || !preg_match('//u', $texto)) {
        throw new InvalidArgumentException('Descrição inválida.');
    }
    $descricao = trim($texto);
    $tam = function_exists('mb_strlen') ? mb_strlen($descricao, 'UTF-8') : preg_match_all('/./us', $descricao);
    if ($tam < 10 || $tam > 1500) {
        throw new InvalidArgumentException('A descrição precisa ter entre 10 e 1.500 caracteres.');
    }

    $nome = $_POST['nome_publico'] ?? '';
    if (!is_string($nome) || !preg_match('//u', $nome)) {
        throw new InvalidArgumentException('Nome para exibição inválido.');
    }
    $nome = trim(preg_replace('/\s+/u', ' ', $nome) ?? $nome);
    $tamNome = function_exists('mb_strlen') ? mb_strlen($nome, 'UTF-8') : preg_match_all('/./us', $nome);
    if ($tamNome > 80 || ($tamNome > 0 && $tamNome < 2) || preg_match('/[\x00-\x1F\x7F]/', $nome)) {
        throw new InvalidArgumentException('O nome deve ter entre 2 e 80 caracteres ou ficar vazio.');
    }
    $nome = $nome !== '' ? $nome : null;

    // Valida quantidade e conteúdo real das imagens antes de iniciar transação.
    $novas = [];
    $arquivos = $_FILES['fotos'] ?? null;
    if ($arquivos !== null) {
        if (!is_array($arquivos) || !isset($arquivos['error'], $arquivos['size'], $arquivos['tmp_name'])
            || !is_array($arquivos['error']) || !is_array($arquivos['size']) || !is_array($arquivos['tmp_name'])) {
            throw new InvalidArgumentException('Lista de fotos inválida.');
        }
        if (count($arquivos['error']) > 5) {
            throw new InvalidArgumentException('Escolha no máximo cinco fotos novas.');
        }
        $mimes = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
        $bytesSomados = 0;
        foreach ($arquivos['error'] as $i => $erro) {
            if (!is_int($i) || is_array($erro)) throw new InvalidArgumentException('Lista de fotos inválida.');
            if ((int) $erro === UPLOAD_ERR_NO_FILE) continue;
            if ((int) $erro !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Falha no upload. Verifique os limites do PHP.');
            }
            $tamanho = $arquivos['size'][$i] ?? null;
            $tmp = $arquivos['tmp_name'][$i] ?? null;
            if (!is_numeric($tamanho) || (int)$tamanho < 1 || (int)$tamanho > 2097152) {
                throw new InvalidArgumentException('Cada foto deve ter no máximo 2 MB.');
            }
            $bytesSomados += (int)$tamanho;
            if ($bytesSomados > 10485760) throw new InvalidArgumentException('O total das fotos não pode ultrapassar 10 MB.');
            if (!is_string($tmp) || !is_uploaded_file($tmp)) {
                throw new InvalidArgumentException('Não foi possível verificar uma das fotos.');
            }
            $info = @getimagesize($tmp);
            $tipo = is_array($info) ? (int)($info[2] ?? 0) : 0;
            if (!isset($mimes[$tipo]) || (int)$info[0] < 1 || (int)$info[1] < 1
                || (int)$info[0] > 6000 || (int)$info[1] > 6000
                || (int)$info[0] * (int)$info[1] > 12000000) {
                throw new InvalidArgumentException('Envie somente fotos JPG, PNG ou WebP válidas (até 12 megapixels).');
            }
            $binario = file_get_contents($tmp);
            if ($binario === false || strlen($binario) < 1 || strlen($binario) > 2097152) {
                throw new InvalidArgumentException('Não foi possível ler uma das fotos.');
            }
            $novas[] = ['foto' => $binario, 'mime' => $mimes[$tipo]];
        }
    }

    $manter = $_POST['manter_fotos'] ?? [];
    if (!is_array($manter) || count($manter) > 5) {
        throw new InvalidArgumentException('Seleção de fotos existentes inválida.');
    }
    $manterIds = [];
    foreach ($manter as $id) {
        if (!is_string($id) || !ctype_digit($id) || (int)$id < 1 || isset($manterIds[(int)$id])) {
            throw new InvalidArgumentException('Seleção de fotos existentes inválida.');
        }
        $manterIds[(int)$id] = true;
    }
    if (count($novas) + count($manterIds) > 5) {
        throw new InvalidArgumentException('São permitidas no máximo 5 fotos por avaliação.');
    }

    require_once __DIR__ . '/../../Backend/conexao.php';
    $mysqli->begin_transaction();
    $emTransacao = true;

    $stmtCompra = $mysqli->prepare(
        'SELECT c.id_livro, c.status, c.status_pagamento, l.id AS livro_existe,
                (SELECT sc.status FROM solicitacoes_cancelamento AS sc
                  WHERE sc.id_compra = c.id ORDER BY sc.id DESC LIMIT 1) AS status_cancelamento
           FROM compras AS c LEFT JOIN livro AS l ON l.id = c.id_livro
          WHERE c.id = ? AND c.id_user = ? LIMIT 1 FOR UPDATE'
    );
    $stmtCompra->bind_param('ii', $idCompra, $idUsuario);
    $stmtCompra->execute();
    $compra = $stmtCompra->get_result()->fetch_assoc();
    $stmtCompra->close();
    if (!$compra) throw new InvalidArgumentException('Pedido não encontrado na sua conta.');
    if (strtoupper(trim((string)$compra['status'])) !== 'ENTREGUE'
        || strtoupper(trim((string)$compra['status_pagamento'])) !== 'APROVADO') {
        throw new InvalidArgumentException('Somente compras pagas e entregues podem ser avaliadas ou editadas.');
    }
    if (in_array(strtoupper(trim((string)$compra['status_cancelamento'])),
        ['SOLICITADO', 'PROCESSANDO', 'REEMBOLSADO'], true)) {
        throw new InvalidArgumentException('Não é possível avaliar uma compra em reembolso.');
    }
    if (empty($compra['livro_existe'])) {
        throw new InvalidArgumentException('Livro indisponível para avaliação.');
    }

    if ($acao === 'criar') {
        $idLivro = (int)$compra['id_livro'];
        $stmt = $mysqli->prepare(
            'INSERT INTO avaliacoes_livros (id_compra, id_usuario, id_livro, nota, descricao, nome_publico)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('iiiiss', $idCompra, $idUsuario, $idLivro, $nota, $descricao, $nome);
        $stmt->execute();
        $idAvaliacao = (int)$mysqli->insert_id;
        $stmt->close();
        if ($manterIds) throw new InvalidArgumentException('Não existem fotos anteriores nesta avaliação.');
        $fotosFinais = $novas;
        $mudouGaleria = !empty($novas);
    } else {
        $stmt = $mysqli->prepare(
            'SELECT id FROM avaliacoes_livros
              WHERE id = ? AND id_compra = ? AND id_usuario = ? AND id_livro = ? LIMIT 1 FOR UPDATE'
        );
        $idLivro = (int)$compra['id_livro'];
        $stmt->bind_param('iiii', $idAvaliacao, $idCompra, $idUsuario, $idLivro);
        $stmt->execute();
        $encontrou = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$encontrou) throw new InvalidArgumentException('Esta avaliação não pertence ao seu pedido ou já foi removida.');

        $stmtFotos = $mysqli->prepare(
            'SELECT id, foto, foto_mime FROM avaliacoes_fotos WHERE id_avaliacao = ? ORDER BY ordem, id FOR UPDATE'
        );
        $stmtFotos->bind_param('i', $idAvaliacao);
        $stmtFotos->execute();
        $resultado = $stmtFotos->get_result();
        $fotosAntigas = [];
        while ($f = $resultado->fetch_assoc()) $fotosAntigas[(int)$f['id']] = $f;
        $stmtFotos->close();
        foreach ($manterIds as $idFoto => $_) {
            if (!isset($fotosAntigas[$idFoto])) {
                throw new InvalidArgumentException('Uma das fotos escolhidas não pertence à sua avaliação.');
            }
        }
        $fotosFinais = [];
        foreach ($fotosAntigas as $idFoto => $f) {
            if (isset($manterIds[$idFoto])) {
                $fotosFinais[] = ['foto' => $f['foto'], 'mime' => $f['foto_mime']];
            }
        }
        $fotosFinais = array_merge($fotosFinais, $novas);
        if (count($fotosFinais) > 5) throw new InvalidArgumentException('Limite de cinco fotos excedido.');
        $mudouGaleria = count($fotosAntigas) !== count($manterIds) || count($novas) > 0;

        $stmt = $mysqli->prepare(
            'UPDATE avaliacoes_livros SET nota = ?, descricao = ?, nome_publico = ?, atualizada_em = NOW()
              WHERE id = ? AND id_compra = ? AND id_usuario = ?'
        );
        $stmt->bind_param('issiii', $nota, $descricao, $nome, $idAvaliacao, $idCompra, $idUsuario);
        $stmt->execute();
        $stmt->close();
    }

    // Recria apenas quando muda o conjunto de fotos; conserva a ordenação solicitada.
    if ($mudouGaleria) {
        if ($acao === 'editar') {
            $del = $mysqli->prepare('DELETE FROM avaliacoes_fotos WHERE id_avaliacao = ?');
            $del->bind_param('i', $idAvaliacao);
            $del->execute();
            $del->close();
        }
        if ($fotosFinais) {
            $ins = $mysqli->prepare(
                'INSERT INTO avaliacoes_fotos (id_avaliacao, ordem, foto, foto_mime) VALUES (?, ?, ?, ?)'
            );
            $ordem = 0;
            $binario = '';
            $mime = '';
            $ins->bind_param('iiss', $idAvaliacao, $ordem, $binario, $mime);
            foreach ($fotosFinais as $i => $foto) {
                $ordem = $i + 1;
                $binario = $foto['foto'];
                $mime = $foto['mime'];
                $ins->execute();
            }
            $ins->close();
        }
    }
    $mysqli->commit();
    $emTransacao = false;
    $sucesso = true;
    $mensagem = $acao === 'editar' ? 'Sua avaliação foi atualizada com sucesso.' : 'Sua avaliação foi publicada com sucesso.';
} catch (InvalidArgumentException $e) {
    $mensagem = $e->getMessage();
} catch (mysqli_sql_exception $e) {
    if ((int)$e->getCode() === 1062) {
        $mensagem = 'Esta compra já possui uma avaliação.';
    } else {
        error_log('[BRICO REVIEW SALVAR] ' . $e->getMessage());
        $mensagem = 'Não foi possível salvar. Confira se executou o SQL de atualização.';
    }
} catch (Throwable $e) {
    error_log('[BRICO REVIEW SALVAR] ' . $e->getMessage());
    $mensagem = 'Não foi possível salvar sua avaliação agora.';
} finally {
    if ($emTransacao && isset($mysqli)) {
        try { $mysqli->rollback(); } catch (Throwable $ignorado) {}
    }
}
$_SESSION['flash_avaliacao'] = ['mensagem' => $mensagem, 'sucesso' => $sucesso, 'id_compra' => $idCompra];
header('Location: ' . $retorno . '#pedido-' . (int)$idCompra, true, 303);
exit;
