# Servidor local da Brico Editora com proteção HTTP

O comando **sem** `router.php` ignora as regras `.htaccess` e poderá retornar
HTTP 200 em arquivos internos como `Backend/configNewsletter.php`.
Quando usar o servidor embutido do PHP, execute **na raiz do projeto**:

```bash
php -S localhost:8000 -t . router.php
```

**Importante:** interrompa primeiro o servidor anterior (`Ctrl+C`) para
liberar a porta 8000. Se já tiver um processo usando essa porta, finalize-o
antes de iniciar o novo comando.

## Testes rápidos
- `http://localhost:8000/` — deve abrir o catálogo normalmente, com o banco configurado.
- `http://localhost:8000/Backend/configNewsletter.php` — deve retornar **403**, sem executar esse arquivo pela URL.
- `http://localhost:8000/Backend/conexao.php` — deve retornar **403**.
- `http://localhost:8000/Backend/criarPagamento.php` — deve retornar **503** no modo “Compra em breve”, sem criar Pix.
- `http://localhost:8000/Frontend/imgs/faviconPreto.png` — deve continuar retornando **200**.

O roteador permite endpoints PHP publicamente usados pelo site e bloqueia
acesso direto às bibliotecas e arquivos internos. Não impede que o PHP
inclua esses arquivos internamente com `require`/`include`.

**O router.php é somente para desenvolvimento.** Ele não deve ser exposto em
produção. Na hospedagem, configurar Apache/Nginx e realizar testes HTTP
independentes; o `.htaccess` do Apache não funciona no servidor embutido do
PHP. No CD, só `Backend`, `Frontend`, `vendor` e arquivos principais
são publicados, e o `router.php` fica fora do pacote.
