<?php
// Botão "sair" do cabeçalho. Incluir como último item de .header-direita.
if (!empty($_SESSION['id'])):
    if (empty($_SESSION['csrf_sair'])) {
        $_SESSION['csrf_sair'] = bin2hex(random_bytes(32));
    }
?>
<style>
    /* :where não tem prioridade: o visual de .login-header continua valendo. */
    :where(.botao-sair) { 
        background: transparent; 
        border: 0; 
        color: inherit; 
        cursor: pointer;
        font-size: 13px;
    }
    @media (max-width: 900px){
        :where(.botao-sair) { 
            font-size: 10px;
        }
    }
    .header-direita button {
        font: inherit;
        color: inherit;
        line-height: inherit;
    }
</style>
<form method="post" action="<?= htmlspecialchars($caminhoSair ?? '/Frontend/login/sair.php', ENT_QUOTES, 'UTF-8') ?>" style="display: contents">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_sair'], ENT_QUOTES, 'UTF-8') ?>">
    <button type="submit" class="login-header botao-sair">sair</button>
</form>
<?php endif; ?>
