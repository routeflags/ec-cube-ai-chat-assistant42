#!/usr/bin/env bash
# 固定フィクスチャを EC-CUBE の SQLite DB に投入する（冪等）。
#
# seed の実体は bench/eccube/fixtures/seed.php.tmpl。
# EC-CUBE 4.2 は app/Plugin/* 配下の *.php を Symfony のサービス定義として
# 取り込むため、.php のまま置くとコンテナ起動時の kernel boot が
# seed.php を include してしまう（実測）。拡張子を .tmpl にして置き、
# 実行時だけ /tmp/bench-seed.php に流し込む。
set -euo pipefail

BENCH_DIR="$(cd "$(dirname "$0")/.." && pwd)"
REPO_ROOT="$(cd "$BENCH_DIR/.." && pwd)"
COMPOSE_FILE="$BENCH_DIR/compose.yml"

# LLM キーがあれば bench/.env を更新してからシード（ソースが無ければ何もしない）。
"$BENCH_DIR/scripts/env.sh"

docker compose -p "${BENCH_PROJECT:-eccube-bench}" -f "$COMPOSE_FILE" exec -T eccube bash -c \
  'cat > /tmp/bench-seed.php && php -d memory_limit=512M /tmp/bench-seed.php /var/www/html/app/Plugin/AiChatAssistant42' \
  < "$BENCH_DIR/eccube/fixtures/seed.php.tmpl"
