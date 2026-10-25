<?php
declare(strict_types=1);

/**
 * Registro técnico de autoria indefinida.
 * Mantém compatibilidade com o FK livro.autor -> autores.id.
 * Deve ser chamado dentro da transação em que se transfere/cadastra o livro.
 */
function bricoObterAutorIndefinido(mysqli $db): int
{
    $slug = 'indefinido';

    $consulta = $db->prepare('SELECT id FROM autores WHERE slug = ? LIMIT 1');
    try {
        $consulta->bind_param('s', $slug);
        $consulta->execute();
        $registro = $consulta->get_result()->fetch_assoc();
    } finally {
        $consulta->close();
    }

    if ($registro) {
        return (int) $registro['id'];
    }

    // O registro não participa do cadastro público nem dispara newsletters de autor.
    $nome = 'Indefinido';
    $bio = 'Autoria ainda não informada.';
    $inserir = $db->prepare(
        'INSERT INTO autores (nome, slug, biografia, foto, foto_tipo) VALUES (?, ?, ?, NULL, NULL)'
    );
    try {
        $inserir->bind_param('sss', $nome, $slug, $bio);
        $inserir->execute();
        $id = (int) $db->insert_id;
        if ($id > 0) {
            return $id;
        }
    } catch (mysqli_sql_exception $erro) {
        // Se outra requisição criou o registro ao mesmo tempo, tenta lê-lo abaixo.
        if ((int) $erro->getCode() !== 1062) {
            throw $erro;
        }
    } finally {
        $inserir->close();
    }

    $consulta = $db->prepare('SELECT id FROM autores WHERE slug = ? LIMIT 1');
    try {
        $consulta->bind_param('s', $slug);
        $consulta->execute();
        $registro = $consulta->get_result()->fetch_assoc();
    } finally {
        $consulta->close();
    }
    if (!$registro) {
        throw new RuntimeException('O nome "Indefinido" já está sendo usado por outro autor. Renomeie esse autor para liberar o registro técnico.');
    }
    return (int) $registro['id'];
}
