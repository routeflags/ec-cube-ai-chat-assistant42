#!/usr/bin/env bash
# ESCI 専用の EC-CUBE 4.2（SQLite）スタックを立ち上げる。
#
# 実体は `bench/scripts/up.sh`（共通）。環境変数でプロジェクト・ポート・
# compose ファイル・EC-CUBE の clone 先だけを ESCI 用に差し替える。
#
#   ESCI_BENCH_PROJECT  既定 eccube-bench-esci
#   ESCI_BENCH_PORT     既定 8093
#   ESCI_BENCH_ECCUBE_DIR 既定 bench/.ec-cube-esci
set -euo pipefail

ESCI_DIR="$(cd "$(dirname "$0")/.." && pwd)"
BENCH_DIR="$(cd "$ESCI_DIR/.." && pwd)"

export BENCH_PROJECT="${ESCI_BENCH_PROJECT:-${BENCH_PROJECT:-eccube-bench-esci}}"
export BENCH_PORT="${ESCI_BENCH_PORT:-${BENCH_PORT:-8093}}"
export BENCH_COMPOSE_FILE="$ESCI_DIR/compose.yml"
export BENCH_ECCUBE_DIR="${ESCI_BENCH_ECCUBE_DIR:-$BENCH_DIR/.ec-cube-esci}"

# compose.yml のポートは ESCI_PORT を読む。export しておく。
export ESCI_PORT="$BENCH_PORT"

"$BENCH_DIR/scripts/up.sh" "$@"

# プラグイン有効化直後の cache:warmup では、プラグインのルート（/mcp,
# /api/ai-chat-assistant/chat 等）がキャッシュに載らないことがあった（実測:
# debug:router に ai_chat が 0 件、oauth/authorize が 404）。有効化後に
# もう一度キャッシュを作り直す。冪等。
docker compose -p "$BENCH_PROJECT" -f "$BENCH_COMPOSE_FILE" exec -T eccube bash -c '
  set -e
  php -d memory_limit=512M bin/console cache:clear --no-warmup >/dev/null 2>&1
  php -d memory_limit=512M bin/console cache:warmup >/dev/null 2>&1
  chown -R www-data:www-data /var/www/html/var /var/www/html/vendor 2>/dev/null || true
'
echo "[esci-up] plugin routes rebuilt"
