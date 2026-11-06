# Checklist técnico para primeira hospedagem da Brico Editora

## Situação
- CI e criação do artifact de publicação estão configurados.
- Vendas estão **desativadas** por `Backend/modoLancamento.php`.
- Não existe deploy automático na KingHost nem acesso ao banco de produção.
- Este conjunto de configurações foi pensado para **Apache 2.4 com AllowOverride**. Em Nginx, `.htaccess` é ignorado: será preciso configurar regras equivalentes no servidor antes da publicação.

## Antes de contratar a hospedagem
1. Confirmar PHP 8.2 ou versão compatível, `mysqli`, `mbstring`, `curl`, `openssl`, `fileinfo`, armazenamento, limites de upload e MySQL/MariaDB. Se for Apache, confirmar `AllowOverride` habilitado.
2. Confirmar HTTPS, acesso por SFTP/SSH ou FTPS, backups e qual é o diretório público do domínio.
3. Não escolher deploy automático até validar a estrutura de diretórios e garantir que arquivos locais (credenciais e dados de usuários) não sejam sobrescritos.

## Na preparação do servidor
1. Criar usuário e banco próprios; **trocar a senha MySQL anterior** usada no Git histórico. Revisar outras credenciais que possam ter sido versionadas.
2. Instalar manualmente os arquivos privados **fora do Git**, pois o pacote não contém `Backend/conexao.php`, `config.php`, `configEmail.php` nem `configFrete.php`.
3. Publicar somente o artifact `brico-site` validado; não copiar `.git`, `.github`, `tests` ou dumps `.sql`.
4. Definir `BRICO_SITE_URL=https://SEU_DOMINIO` nas variáveis de ambiente do PHP para gerar links corretos das newsletters. Não deixar o localhost de desenvolvimento ativo.
5. Confirmar que `.htaccess` é copiado e interpretado pelo Apache. Verificar no navegador que `/Backend/conexao.php`, `/Backend/config.php`, `/Backend/configNewsletter.php`, `/vendor/autoload.php`, `/.github/workflows/ci.yml` e `/certificados/cacert.pem` **não são acessíveis**. A resposta deve ser 403/404, nunca 200.
6. Testar catálogo, autenticação, painel administrativo (com conta admin e conta comum), recuperação de senha e newsletters em ambiente controlado.
7. Confirmar que `/Backend/criarPagamento.php` e `/Frontend/endereco/endereco.php` recusam acesso sem criar pagamentos ou pedidos.
8. Não habilitar rotinas de reconciliação Pix ou notificações automáticas até revisar pendências reais. O bloqueio de novas vendas não desliga automaticamente todas as rotinas legadas.
9. Backups e rollback testados antes de qualquer migração SQL.

## Limitações dos testes automáticos
`tests/segurancaPublicacao.php` é um teste **estático**. Ele confirma que as regras e exclusões existem no repositório, mas não prova que a KingHost as executará. Os testes HTTP no servidor são obrigatórios. Não confundir CI verde com auditoria completa de segurança.

## Segredos anteriores
Remover um arquivo com `git rm --cached` **não o apaga do histórico Git**. Revogar/rotacionar todos os segredos antigos antes de produção. Caso seja necessário reescrever o histórico, realizar com backup e coordenação de colaboradores para evitar perda de trabalho.
