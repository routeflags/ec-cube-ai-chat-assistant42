#!/usr/bin/env bash
# bench 専用 EC-CUBE 4.2（SQLite / PHP 8.1）を立ち上げ、インストールと
# プラグイン有効化を済ませて疎通確認する。
#
# 冪等: 既にインストール済み・プラグイン有効化済みならその状態を壊さずに再利用する。
set -euo pipefail

BENCH_DIR="$(cd "$(dirname "$0")/.." && pwd)"
REPO_ROOT="$(cd "$BENCH_DIR/.." && pwd)"
# ESCI など別スタックが同じスクリプトを使えるよう、compose ファイルは
# 環境変数で上書きできる（既定は従来どおり bench/compose.yml）。
COMPOSE_FILE="${BENCH_COMPOSE_FILE:-$BENCH_DIR/compose.yml}"
PROJECT="${BENCH_PROJECT:-eccube-bench}"
SERVICE=eccube
PORT="${BENCH_PORT:-8091}"
export BENCH_PORT="$PORT"
ECCUBE_DIR="${BENCH_ECCUBE_DIR:-$BENCH_DIR/.ec-cube}"

dc() {
  docker compose -p "$PROJECT" -f "$COMPOSE_FILE" "$@"
}

if [ ! -d "$ECCUBE_DIR/.git" ]; then
  echo "[bench-up] cloning EC-CUBE 4.2 -> $ECCUBE_DIR"
  mkdir -p "$BENCH_DIR"
  git clone -b 4.2 --depth 1 https://github.com/EC-CUBE/ec-cube.git "$ECCUBE_DIR"
else
  echo "[bench-up] using existing EC-CUBE clone: $ECCUBE_DIR"
fi

echo "[bench-up] docker compose up -d"
dc up -d

# 初回起動は PHP 拡張のビルドで数分かかる。dbs-wait と同じくポーリングする。
echo "[bench-up] waiting for PHP extensions (intl/zip/pdo_sqlite)..."
for i in $(seq 1 120); do
  if dc exec -T "$SERVICE" php -m 2>/dev/null | grep -qE '^intl$' \
     && dc exec -T "$SERVICE" php -m 2>/dev/null | grep -qE '^zip$' \
     && dc exec -T "$SERVICE" php -m 2>/dev/null | grep -qE '^pdo_sqlite$'; then
    echo "[bench-up] php extensions ready (try $i)"
    break
  fi
  sleep 5
  if [ "$i" -eq 120 ]; then
    echo "[bench-up] ERROR: PHP extensions did not become ready" >&2
    dc logs --tail 50 "$SERVICE" >&2 || true
    exit 1
  fi
done

# .env を毎回決定的に書く。EC-CUBE の bin/console は .env を読むが、Apache/mod_php は
# compose の environment: を PHP に渡さないため、コンテナ内 .env が正本になる。
# 既存の .env（インストーラがデフォルト値に戻したものを含む）は壊れていることがあるので
# bench が使うキーを必ず書き直す。
echo "[bench-up] ensuring /var/www/html/.env"
dc exec -T "$SERVICE" bash -c '
  set -e
  {
    grep -vE "^(APP_ENV|APP_DEBUG|DATABASE_URL|DATABASE_SERVER_VERSION|ECCUBE_AUTH_MAGIC|ECCUBE_ADMIN_ROUTE|TRUSTED_PROXIES)=" /var/www/html/.env.dist || true
    echo "APP_ENV=dev"
    echo "APP_DEBUG=1"
    echo "DATABASE_URL=sqlite:///var/eccube.db"
    echo "DATABASE_SERVER_VERSION=3"
    echo "ECCUBE_AUTH_MAGIC=bench-magic"
    echo "ECCUBE_ADMIN_ROUTE=admin"
    echo "TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR"
  } > /var/www/html/.env.tmp
  mv /var/www/html/.env.tmp /var/www/html/.env
'

# composer が未導入なら入れて、vendor が空なら composer install。
if ! dc exec -T "$SERVICE" test -f /var/www/html/vendor/autoload.php; then
  echo "[bench-up] composer install (vendor volume is empty)"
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

# インストール済み判定: dtb_plugin テーブルが存在し、プラグイン行が読めるか。
db_sql() {
  dc exec -T "$SERVICE" sqlite3 "$1" "$2" 2>/dev/null
}

installed=0
if db_sql /var/www/html/var/eccube.db "SELECT 1 FROM dtb_plugin LIMIT 1;" | grep -q 1; then
  installed=1
fi

if [ "$installed" -eq 0 ]; then
  echo "[bench-up] eccube:install --no-interaction"
  dc exec -T "$SERVICE" php -d memory_limit=512M bin/console eccube:install --no-interaction || {
    echo "[bench-up] install failed; retrying with doctrine database:create + migrations:migrate" >&2
    dc exec -T "$SERVICE" php -d memory_limit=512M bin/console doctrine:database:create --if-not-exists || true
    dc exec -T "$SERVICE" php -d memory_limit=512M bin/console doctrine:migrations:migrate --no-interaction
  }
else
  echo "[bench-up] EC-CUBE schema already installed; skipping eccube:install"
fi

install_plugin_rows="$(db_sql /var/www/html/var/eccube.db "SELECT count(*) FROM dtb_plugin WHERE code='AiChatAssistant42';" || true)"
if [ "${install_plugin_rows:-0}" = "0" ]; then
  echo "[bench-up] eccube:plugin:install --code=AiChatAssistant42"
  dc exec -T "$SERVICE" php -d memory_limit=512M bin/console eccube:plugin:install --code=AiChatAssistant42
else
  echo "[bench-up] plugin already installed; skipping plugin:install"
fi

plugin_enabled="$(db_sql /var/www/html/var/eccube.db "SELECT enabled FROM dtb_plugin WHERE code='AiChatAssistant42';" || true)"
if [ "${plugin_enabled:-0}" != "1" ]; then
  echo "[bench-up] eccube:plugin:enable --code=AiChatAssistant42"
  dc exec -T "$SERVICE" php -d memory_limit=512M bin/console eccube:plugin:enable --code=AiChatAssistant42
else
  echo "[bench-up] plugin already enabled; skipping plugin:enable"
fi

echo "[bench-up] cache:clear / cache:warmup"
dc exec -T "$SERVICE" php -d memory_limit=512M bin/console cache:clear --no-warmup
dc exec -T "$SERVICE" php -d memory_limit=512M bin/console cache:warmup
dc exec -T "$SERVICE" bash -c 'chown -R www-data:www-data /var/www/html/var /var/www/html/vendor 2>/dev/null || true'

# 疎通確認: GET / が 200 または 302 で、500 ではないこと。
echo "[bench-up] probing http://localhost:${PORT}/"
code="000"
for i in $(seq 1 30); do
  code="$(curl -s -o /tmp/bench-home.html -w '%{http_code}' --max-time 10 "http://localhost:${PORT}/" || echo 000)"
  if [ "$code" = "200" ] || [ "$code" = "302" ] || [ "$code" = "303" ]; then
    break
  fi
  if [ "$code" = "500" ]; then
    echo "[bench-up] ERROR: GET / returned 500" >&2
    dc exec -T "$SERVICE" bash -c 'tail -n 80 /var/www/html/var/log/dev.log 2>/dev/null || tail -n 80 /var/www/html/var/log/prod.log 2>/dev/null' >&2 || true
    exit 1
  fi
  sleep 2
done
if [ "$code" != "200" ] && [ "$code" != "302" ] && [ "$code" != "303" ]; then
  echo "[bench-up] ERROR: GET / returned HTTP $code" >&2
  exit 1
fi
echo "[bench-up] OK: GET / => HTTP $code"
