<?php
declare(strict_types=1);

/**
 * Registra uma campanha e seus destinatários consentidos.
 * Chamador deve executar dentro de uma transação MySQL iniciada antes de cadastrar o autor.
 * Não faz chamadas SMTP; os e-mails ficam na fila para o processador CLI.
 */
function agendarNewsletterNovoAutor(mysqli $db, int $autorId): int
{
    if ($autorId <= 0) {
        throw new InvalidArgumentException('Identificador de autor inválido.');
    }

    $campanha = $db->prepare(
        'INSERT IGNORE INTO newsletter_autor_campanhas (id_autor) VALUES (?)'
    );
    $campanha->bind_param('i', $autorId);
    try {
        $campanha->execute();
    } finally {
        $campanha->close();
    }

    $busca = $db->prepare(
        'SELECT id FROM newsletter_autor_campanhas WHERE id_autor = ? LIMIT 1'
    );
    $busca->bind_param('i', $autorId);
    $busca->execute();
    $dados = $busca->get_result()->fetch_assoc();
    $busca->close();
    $campanhaId = (int) ($dados['id'] ?? 0);
    if ($campanhaId <= 0) {
        throw new RuntimeException('Não foi possível criar a campanha da newsletter.');
    }

    // A coluna newsletter_opt_in já existe no cadastro e é ativada só pelo próprio usuário.
    // A restrição UNIQUE (campanha, usuário) impede envios duplicados na fila.
    $stmt = $db->prepare(
        'INSERT IGNORE INTO newsletter_autor_envios (id_campanha, id_usuario)
         SELECT ?, u.id
         FROM usuarios AS u
         WHERE u.newsletter_opt_in = 1 AND u.email IS NOT NULL AND TRIM(u.email) <> \'\''
    );
    $stmt->bind_param('i', $campanhaId);
    try {
        $stmt->execute();
        return $stmt->affected_rows;
    } finally {
        $stmt->close();
    }
}
