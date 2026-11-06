# Banco MySQL da Brico — preparação para produção

Esta etapa **não altera o banco atual nem executa migração**. Ela fornece um modelo de conexão e um plano para usar contas e segredos separados na hospedagem.

## 1. Estado atual do projeto

- Os arquivos PHP existentes chamam `require`/`include` de `Backend/conexao.php`, que deve inicializar **`$mysqli`**.
- `Backend/conexao.php` está no `.gitignore` e é retirado do pacote do CD. Ele **não é criado automaticamente** pelo deploy.
- `tests/modelos/conexao.php` é apenas um **modelo sem segredos**, e não entra no pacote de produção.
- O arquivo `Backend/.htaccess` ajuda a negar requisições HTTP diretas quando o servidor é Apache. Em Nginx, é preciso configurar proteção equivalente.

## 2. Desenvolvimento local (Windows / XAMPP)

1. Faça backup de `Backend/conexao.php` e do banco de desenvolvimento antes de qualquer mudança de usuário/senha.
2. **Por ora, preserve a conexão local que já está funcionando.** Não é necessário trocá-la para testar o CI/CD.
3. Quando quiser migrar sua conexão para variáveis de ambiente, copie `tests/modelos/conexao.php` para `Backend/conexao.php` (após guardar seu arquivo original em local privado).
4. Configure no processo PHP as variáveis `BRICO_DB_HOST`, `BRICO_DB_NAME`, `BRICO_DB_USER`, `BRICO_DB_PASSWORD` e opcionalmente `BRICO_DB_PORT` (padrão: 3306). A senha deve ficar no ambiente ou em um cofre seguro, **nunca em um commit**.
5. Reinicie o servidor PHP e teste catálogo, cadastro/login e acesso ao painel. Se falhar, restaure a cópia privada de `conexao.php`; não importe nem modifique tabelas para consertar uma falha de conexão.

O modelo foi feito para recriar `$mysqli` a cada `require`, inclusive quando um arquivo faz `require` dentro de uma função.

## 3. Banco de produção na KingHost

Depois de escolher a hospedagem, confirme no painel **qual é o hostname, a porta, o nome do banco, o usuário de acesso e a versão do MySQL/MariaDB**. Não presuma que a conexão será `localhost`.

- Crie um banco próprio para produção e um usuário da aplicação **que não seja root**.
- Inicialmente, utilize apenas privilégios necessários para o site sobre esse banco (em geral `SELECT`, `INSERT`, `UPDATE` e `DELETE`). Execute alterações de esquema/migrações separadamente usando conta administrativa; reveja permissões se um recurso exigir mais.
- Exija uma senha forte e exclusiva para produção, criada no painel/gerenciador da hospedagem.
- Configure os valores `BRICO_DB_*` no ambiente PHP **se o plano permitir**; confirme isso antes de usar o modelo. Caso o plano não ofereça esse mecanismo, manter um arquivo privado no servidor, fora do Git e preferencialmente fora da raiz pública, com permissões mínimas, e adaptar a leitura da configuração.
- Instale o arquivo real `Backend/conexao.php` no servidor separadamente: o artifact de publicação **não contém esse arquivo nem credenciais**.
- Use HTTPS e teste em produção a negação HTTP (403/404) aos arquivos privados.
- Migre dados somente com backup validado. Não use banco de desenvolvimento diretamente em produção.

## 4. Troca de credenciais antigas

Uma senha de banco já esteve versionada no histórico Git. Remover `Backend/conexao.php` do commit atual **não apaga as versões antigas**.

1. Faça um backup do banco de desenvolvimento e salve suas configurações privadas em local seguro.
2. Crie uma conta nova, com senha nova e permissões apenas no banco que a aplicação utiliza.
3. Atualize o `Backend/conexao.php` privado para a conta nova e teste as principais páginas.
4. Revogue/rotacione a credencial antiga no MySQL após confirmar que nenhuma aplicação depende dela. Não faça essa revogação diretamente em um banco em uso sem verificar dependências.
5. Verifique se outras chaves estiveram expostas (SMTP, frete, Mercado Pago). Revogue-as caso necessário.
6. Se decidir limpar o histórico Git, realize isso **depois** da rotação, com backup e alinhamento de colaboradores. Reescrever o histórico sozinho não invalida uma senha vazada.

**Nunca envie senha do banco, arquivo real `conexao.php`, backups ou chaves de API nesta conversa ou ao GitHub.**

## 5. Checklist de validação

- [ ] Banco de desenvolvimento preservado e com backup
- [ ] Nova credencial local testada, se aplicável
- [ ] Credencial antiga revogada/rotacionada
- [ ] Banco e usuário de produção criados, separados do desenvolvimento
- [ ] Permissões do usuário de produção restritas
- [ ] Configuração privada instalada fora do Git
- [ ] Banco restaurado/migrado somente após backup e teste
- [ ] Catálogo, login e painel funcionando no ambiente de teste
- [ ] Checkout segue desativado (`bricoVendasHabilitadas() === false`)
- [ ] Regras do servidor e endpoints privados testados por HTTP

**Não habilitar o CD de publicação** até concluir os itens aplicáveis.
