<?php
declare(strict_types=1);

/**
 * Chamado apenas após a promoção ser gravada, dentro da mesma transação MySQL.
 * O envio real é feito por Backend/processarNewsletterPromocoes.php.
 */
function agendarNewsletterPromocao(
    mysqli $db,
    int $idLivro,
    string $precoOriginal,
    float $percentual,
    string $motivo
): int {
    if ($idLivro < 1 || $percentual <= 0 || $percentual >= 100 || $motivo === '') {
        throw new InvalidArgumentException('Parâmetros de campanha promocional inválidos.');
    }

    $stmt = $db->prepare(
        'SELECT l.titulo, a.nome AS autor_nome FROM livro l
         LEFT JOIN autores a ON a.id = l.autor WHERE l.id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $idLivro);
    try {
        $stmt->execute();
        $livro = $stmt->get_result()->fetch_assoc();
    } finally {
        $stmt->close();
    }
    if (!$livro) throw new RuntimeException('Livro da campanha não encontrado.');

    $titulo = (string) $livro['titulo'];
    $autorNome = (string) ($livro['autor_nome'] ?? '');
    $precoPromocional = number_format(
        bricoPrecoComDescontoCentavos($precoOriginal, $percentual) / 100,
        2, '.', ''
    );
    $percentualTexto = number_format($percentual, 2, '.', '');

    $stmt = $db->prepare(
        'INSERT INTO newsletter_promocao_campanhas
         (id_livro, titulo, autor_nome, motivo, percentual, preco_original, preco_promocional)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param(
        'issssss', $idLivro, $titulo, $autorNome, $motivo,
        $percentualTexto, $precoOriginal, $precoPromocional
    );
    try {
        $stmt->execute();
        $campanhaId = (int) $db->insert_id;
    } finally {
        $stmt->close();
    }

    $stmt = $db->prepare(
        "INSERT INTO newsletter_promocao_envios (id_campanha, id_usuario)
         SELECT ?, u.id FROM usuarios u
         WHERE u.newsletter_opt_in = 1 AND u.email IS NOT NULL
         AND TRIM(u.email) <> ''"
    );
    $stmt->bind_param('i', $campanhaId);
    try {
        $stmt->execute();
        return (int) $stmt->affected_rows;
    } finally {
        $stmt->close();
    }
}

/** Cancela envios pendentes antigos quando a oferta é editada/removida. */
function cancelarNewslettersPromocaoPendentes(mysqli $db, int $idLivro): void
{
    $stmt = $db->prepare(
        "UPDATE newsletter_promocao_envios e
         JOIN newsletter_promocao_campanhas c ON c.id = e.id_campanha
         SET e.status = 'CANCELADO', e.reservado_em = NULL,
             e.proxima_tentativa_em = NULL
         WHERE c.id_livro = ? AND e.status IN ('PENDENTE', 'ERRO')"
    );
    $stmt->bind_param('i', $idLivro);
    try { $stmt->execute(); } finally { $stmt->close(); }
}
