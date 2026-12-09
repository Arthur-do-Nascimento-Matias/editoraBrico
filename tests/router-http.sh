#!/usr/bin/env bash
set -euo pipefail

# Testa requisições HTTP reais no servidor embutido do PHP, sem MySQL.
host="http://127.0.0.1:18083"
php -S 127.0.0.1:18083 -t . router.php > /tmp/brico-router-http-test.log 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true' EXIT

for attempt in $(seq 1 30); do
  if curl --silent --output /dev/null "$host/Frontend/imgs/faviconPreto.png"; then
    break
  fi
  sleep 0.2
done

check() {
  local expected="$1"
  local path="$2"
  local actual
  actual=$(curl --silent --output /dev/null --write-out '%{http_code}' "$host$path")
  if [[ "$actual" != "$expected" ]]; then
    echo "::error::Esperado HTTP $expected em $path, recebido $actual"
    exit 1
  fi
  echo "OK: $path -> $actual"
}

check 403 '/Backend/configNewsletter.php'
check 403 '/Backend/conexao.php'
check 403 '/Backend/modoLancamento.php'
check 403 '/Backend/mercadoPagoReembolso.php'
check 403 '/Backend/nuvemshop.php'
check 403 '/vendor/autoload.php'
check 403 '/.git/config'
check 403 '/.htaccess'
check 403 '/tests/lancamento.php'
check 403 '/certificados/cacert.pem'
check 403 '/composer.json'
check 403 '/router.php'
check 503 '/Backend/criarPagamento.php'
check 503 '/Backend/criarPagamentoNuvemshop.php'
check 503 '/Frontend/pedidoConfirmado/retornoNuvemshop.php'
check 503 '/Frontend/endereco/endereco.php'
check 200 '/Frontend/imgs/faviconPreto.png'

echo 'OK: bloqueio de arquivos internos e pagina publica no servidor PHP.'
