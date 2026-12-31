#!/usr/bin/env bash
# ESCI 専用の EC-CUBE 4.2（PostgreSQL）スタックを立ち上げ、インストールと
# プラグイン有効化を済ませて疎通確認する。
#
# 冪等: 既にインストール済み・プラグイン有効化済みならその状態を壊さずに再利用する。
#
#   ESCI_BENCH_PROJECT    既定 eccube-bench-esci
#   ESCI_BENCH_PORT       既定 8093
#   ESCI_BENCH_ECCUBE_DIR 既定 bench/.ec-cube-esci
set -euo pipefail

ESCI_DIR="$(cd "$(dirname "$0")/.." && pwd)"
BENCH_DIR="$(cd "$ESCI_DIR/.." && pwd)"
PROJECT="${ESCI_BENCH_PROJECT:-${BENCH_PROJECT:-eccube-bench-esci}}"
PORT="${ESCI_BENCH_PORT:-${BENCH_PORT:-8093}}"
COMPOSE_FILE="$ESCI_DIR/compose.yml"
SERVICE=eccube
ECCUBE_DIR="${ESCI_BENCH_ECCUBE_DIR:-$BENCH_DIR/.ec-cube-esci}"
QUERY_PHP=/var/www/html/app/Plugin/AiChatAssistant42/bench/esci/fixtures/query.php.tmpl
DATABASE_URL_LINE='DATABASE_URL=pgsql://eccube:eccube@postgres:5432/eccube?serverVersion=17&charset=utf8'
# APP_ENV: dev は profiler/クエリログ付きで 1 リクエスト 0.8 秒前後。prod + opcache は
# 0.1 秒以下（実測）。S4 の約 52,000 リクエストを回すため prod を選べるようにする。
APP_ENV_VALUE="${ESCI_APP_ENV:-dev}"
APP_DEBUG_VALUE=1
[ "$APP_ENV_VALUE" = "prod" ] && APP_DEBUG_VALUE=0
export ESCI_PORT="$PORT"
# compose.yml の APP_ENV / APP_DEBUG と同じ値にする（.env だけではコンテナの
# 環境変数 $_SERVER['APP_ENV'] が優先される）。
export ESCI_APP_ENV="$APP_ENV_VALUE"
export ESCI_APP_DEBUG="$APP_DEBUG_VALUE"

dc() {
  docker compose -p "$PROJECT" -f "$COMPOSE_FILE" "$@"
}

if [ ! -d "$ECCUBE_DIR/.git" ]; then
  echo "[esci-up] cloning EC-CUBE 4.2 -> $ECCUBE_DIR"
  mkdir -p "$BENCH_DIR"
  git clone -b 4.2 --depth 1 https://github.com/EC-CUBE/ec-cube.git "$ECCUBE_DIR"
else
  echo "[esci-up] using existing EC-CUBE clone: $ECCUBE_DIR"
fi

echo "[esci-up] docker compose up -d"
dc up -d

echo "[esci-up] waiting for PHP extensions (intl/zip/pdo_pgsql)..."
for i in $(seq 1 180); do
  if dc exec -T "$SERVICE" php -m 2>/dev/null | grep -qE '^intl$' \
     && dc exec -T "$SERVICE" php -m 2>/dev/null | grep -qE '^zip$' \
     && dc exec -T "$SERVICE" php -m 2>/dev/null | grep -qE '^pdo_pgsql$'; then
    echo "[esci-up] php extensions ready (try $i)"
    break
  fi
  sleep 5
  if [ "$i" -eq 180 ]; then
    echo "[esci-up] ERROR: PHP extensions did not become ready" >&2
    dc logs --tail 50 "$SERVICE" >&2 || true
    exit 1
  fi
done

echo "[esci-up] ensuring /var/www/html/.env"
dc exec -T "$SERVICE" bash -c '
  set -e
  {
    grep -vE "^(APP_ENV|APP_DEBUG|DATABASE_URL|DATABASE_SERVER_VERSION|ECCUBE_AUTH_MAGIC|ECCUBE_ADMIN_ROUTE|TRUSTED_PROXIES)=" /var/www/html/.env.dist || true
    echo "APP_ENV=dev"
    echo "APP_DEBUG=1"
    echo "'"$DATABASE_URL_LINE"'"
    echo "DATABASE_SERVER_VERSION=17"
    echo "ECCUBE_AUTH_MAGIC=bench-magic"
    echo "ECCUBE_ADMIN_ROUTE=admin"
    echo "TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR"
  } > /var/www/html/.env.tmp
  mv /var/www/html/.env.tmp /var/www/html/.env
'
# APP_ENV / APP_DEBUG を ESCI_APP_ENV に合わせる（.env.dist 由来の dev を上書き）。
dc exec -T "$SERVICE" bash -c "sed -i -E 's/^APP_ENV=.*/APP_ENV=${APP_ENV_VALUE}/; s/^APP_DEBUG=.*/APP_DEBUG=${APP_DEBUG_VALUE}/' /var/www/html/.env"

if ! dc exec -T "$SERVICE" test -f /var/www/html/vendor/autoload.php; then
  echo "[esci-up] composer install (vendor volume is empty)"
  dc exec -T "$SERVICE" bash -c '
    set -e
    if [ ! -x /usr/local/bin/composer ]; then
      php -r "copy(\"https://getcomposer.org/installer\", \"/tmp/composer-setup.php\");"
      php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
    fi
    cd /var/www/html
    COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 composer install --no-interaction --no-progress
  '
fi

# SQL はコンテナ内の PHP から実行する（PostgreSQL / .env の DATABASE_URL を読む）。
db_query() {
  printf '%s\n' "$1" | dc exec -T "$SERVICE" php "$QUERY_PHP" 2>/dev/null
}

installed=0
if db_query "SELECT count(*) AS c FROM dtb_plugin;" | grep -q '"c"'; then
  installed=1
fi

if [ "$installed" -eq 0 ]; then
  echo "[esci-up] eccube:install --no-interaction"
  dc exec -T "$SERVICE" php -d memory_limit=512M bin/console eccube:install --no-interaction || {
    echo "[esci-up] install failed; retrying with doctrine database:create + migrations:migrate" >&2
    dc exec -T "$SERVICE" php -d memory_limit=512M bin/console doctrine:database:create --if-not-exists || true
    dc exec -T "$SERVICE" php -d memory_limit=512M bin/console doctrine:migrations:migrate --no-interaction
  }
else
  echo "[esci-up] EC-CUBE schema already installed; skipping eccube:install"
fi

install_plugin_rows="$(db_query "SELECT count(*) AS c FROM dtb_plugin WHERE code='AiChatAssistant42';" | grep -oE '[0-9]+' || true)"
if [ "${install_plugin_rows:-0}" = "0" ]; then
  echo "[esci-up] eccube:plugin:install --code=AiChatAssistant42"
  dc exec -T "$SERVICE" php -d memory_limit=512M bin/console eccube:plugin:install --code=AiChatAssistant42
else
  echo "[esci-up] plugin already installed; skipping plugin:install"
fi

plugin_enabled="$(db_query "SELECT enabled FROM dtb_plugin WHERE code='AiChatAssistant42';" | grep -oE '[0-9]+' || true)"
if [ "${plugin_enabled:-0}" != "1" ]; then
  echo "[esci-up] eccube:plugin:enable --code=AiChatAssistant42"
  dc exec -T "$SERVICE" php -d memory_limit=512M bin/console eccube:plugin:enable --code=AiChatAssistant42
else
  echo "[esci-up] plugin already enabled; skipping plugin:enable"
fi

echo "[esci-up] cache:clear / cache:warmup (APP_ENV=${APP_ENV_VALUE})"
dc exec -T "$SERVICE" php -d memory_limit=512M bin/console cache:clear --no-warmup >/dev/null 2>&1
dc exec -T "$SERVICE" php -d memory_limit=512M bin/console cache:warmup >/dev/null 2>&1
dc exec -T "$SERVICE" bash -c 'chown -R www-data:www-data /var/www/html/var /var/www/html/vendor 2>/dev/null || true'
# プラグインのルート（/mcp, /api/ai-chat-assistant/chat 等）を確実にキャッシュへ載せる。
dc exec -T "$SERVICE" bash -c '
  set -e
  php -d memory_limit=512M bin/console cache:clear --no-warmup >/dev/null 2>&1
  php -d memory_limit=512M bin/console cache:warmup >/dev/null 2>&1
  chown -R www-data:www-data /var/www/html/var /var/www/html/vendor 2>/dev/null || true
'

echo "[esci-up] probing http://localhost:${PORT}/"
code="000"
for i in $(seq 1 30); do
  code="$(curl -s -o /tmp/esci-home.html -w '%{http_code}' --max-time 10 "http://localhost:${PORT}/" || echo 000)"
  if [ "$code" = "200" ] || [ "$code" = "302" ] || [ "$code" = "303" ]; then
    break
  fi
  sleep 2
done
if [ "$code" != "200" ] && [ "$code" != "302" ] && [ "$code" != "303" ]; then
  echo "[esci-up] ERROR: GET / returned HTTP $code" >&2
  exit 1
fi
echo "[esci-up] OK: GET / => HTTP $code"
echo "[esci-up] plugin routes rebuilt"
