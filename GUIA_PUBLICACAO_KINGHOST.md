# CI/CD — Brico Editora (preparação antes de contratar hospedagem)

## Situação atual
- `.github/workflows/ci.yml`: executa verificações de PHP, Composer e arquivos sensíveis.
- `.github/workflows/cd-preparar.yml`: **apenas monta um pacote ZIP (artifact) após um CI aprovado na main**.
- **Não existe publicação automática nem conexão com a KingHost.**
- A execução manual do workflow de preparação também não publica nada.

## Onde baixar o pacote de teste
GitHub > Actions > **CD | Preparar pacote Brico (sem deploy)** > execução > Artifacts > **brico-site**.
O pacote é retido por 7 dias e permite conferir quais arquivos seriam enviados.

## Como ficará o deploy quando houver hospedagem
1. Confirmar o plano KingHost, ambiente Linux/PHP e a versão ativa do PHP.
2. Confirmar suporte a um método de transporte cifrado (SFTP via SSH ou FTPS); **não enviar credenciais por FTP sem criptografia**.
3. Criar banco de dados e instalar as configurações privadas `Backend/conexao.php`, `Backend/config.php`, `Backend/configEmail.php`, `Backend/configFrete.php` diretamente no servidor (idealmente fora da pasta pública, após adaptação do código).
4. Obter o caminho de publicação real do domínio (frequentemente `www/`) e verificar os arquivos que devem ser preservados.
5. Guardar credenciais de publicação como GitHub Actions Secrets e criar um ambiente de produção com aprovação.
6. Adicionar uma etapa de deploy separada, executada **somente após CI aprovado na main**, sem excluir dados dos usuários, fotos, notas fiscais, arquivos enviados ou configuração privada.
7. Fazer um deploy manual controlado, validar o site e só depois habilitar o automático.

## Preparação do MySQL e credenciais
Veja [PREPARAR_MYSQL_PRODUCAO.md](PREPARAR_MYSQL_PRODUCAO.md) para o modelo de conexão sem segredos e o procedimento de rotação de senhas. O arquivo real `Backend/conexao.php` não é publicado pelo CD.

## Antes de ir para produção (obrigatório)
- Rotacionar as credenciais antigas do MySQL, que estiveram no histórico Git. Remover um arquivo via git rm --cached **não apaga o histórico**.
- Revisar senhas, tokens, SMTP, Mercado Pago e endpoints de administração; não usar token real de pagamento nessa primeira versão sem checkout.
- Desativar os fluxos de pagamento e seus endpoints antes de publicar a primeira versão, conforme o plano do projeto.
- Validar PHP, MySQL/MariaDB, regras de URL e envio de e-mails na hospedagem.
- Fazer backup dos dados e ter plano de rollback.
- Não ligar a publicação Git nativa da KingHost em paralelo ao GitHub Actions: seriam dois mecanismos concorrentes.

## Observação técnica
O workflow prepara o código PHP e as dependências Composer. Ele não testa banco de dados, e-mail, checkout, sessão nem o ambiente real da KingHost. O pacote e o processo final de deploy precisarão ser revisados quando a hospedagem estiver ativa.
