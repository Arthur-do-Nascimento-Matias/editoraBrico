<?php
declare(strict_types=1);

/**
 * Coloca uma campanha de livro na fila sem enviar e-mails durante o cadastro.
 * Deve ser chamada dentro da mesma transação do INSERT em livro.
 * Retorna a quantidade de destinatários colocados na fila.
 */
function agendarNewsletterNovoLivro(mysqli $db, int $livroId): int
{
    if ($livroId <= 0) {
        throw new InvalidArgumentException('ID do livro inválido para newsletter.');
    }

    $stmt = $db->prepare(
        'INSERT IGNORE INTO newsletter_livro_campanhas (id_livro) VALUES (?)'
    );
    $stmt->bind_param('i', $livroId);
    try {
        $stmt->execute();
    } finally {
        $stmt->close();
    }

    $stmt = $db->prepare(
        'SELECT id FROM newsletter_livro_campanhas WHERE id_livro = ? LIMIT 1'
    );
    $stmt->bind_param('i', $livroId);
    try {
        $stmt->execute();
        $registro = $stmt->get_result()->fetch_assoc();
    } finally {
        $stmt->close();
    }

    $campanhaId = (int) ($registro['id'] ?? 0);
    if ($campanhaId < 1) {
        throw new RuntimeException('Não foi possível localizar a campanha do livro.');
    }

    // A UNIQUE (id_campanha,id_usuario) impede a mesma campanha de entrar duas vezes.
    $stmt = $db->prepare(
        "INSERT IGNORE INTO newsletter_livro_envios (id_campanha, id_usuario)
         SELECT ?, u.id FROM usuarios AS u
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
