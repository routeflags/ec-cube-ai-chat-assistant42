#!/bin/bash
# 本プラグインのローカル検証スクリプト（EC-CUBEなしでも動く簡易チェック）
# Usage: ./bin/verify-plugin.sh
set -e

PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
echo "=== AiChatAssistant42 Plugin Verification ==="
echo "Plugin dir: $PLUGIN_DIR"
echo ""

echo "[1/6] composer.json validate"
composer validate --no-check-publish
echo "  -> OK"
echo ""

# .delta は Delta（並行作業用の worktree）がリポジトリ内に置く複製で、
# 同じファイルをもう一度数えてしまうため対象から外す。
echo "[2/6] PHP syntax check"
# Tests/Docker/dbs は EC-CUBE 実体（make dbs-fetch で取得・git 管理外）のため除外
# bench/ も同じ理由で除外する（bench/.ec-cube に EC-CUBE 実体を clone する）
find "$PLUGIN_DIR" -path "$PLUGIN_DIR/vendor" -prune -o -path "$PLUGIN_DIR/.delta" -prune -o -path "$PLUGIN_DIR/Tests/Docker/dbs" -prune -o -path "$PLUGIN_DIR/bench" -prune -o -name "*.php" -type f -print | while read f; do
  php -l "$f" > /dev/null
done
echo "  -> OK (all php files syntax ok)"
echo ""

echo "[3/6] Hardcode check (thch-vape.shop should be 0)"
count=$(grep -r "thch-vape.shop" "$PLUGIN_DIR" --include="*.php" --exclude-dir=.git --exclude-dir=.delta --exclude-dir=vendor --exclude-dir=bench | grep -v "Documents/plans" | grep -v "artifacts" | grep -v "Tests/" | wc -l | tr -d ' ')
if [ "$count" -eq 0 ]; then
  echo "  -> OK (0 hits)"
else
  echo "  -> NG ($count hits)"
  grep -r "thch-vape.shop" "$PLUGIN_DIR" --include="*.php" | head
  exit 1
fi
echo ""

echo "[4/6] EasyArticle dependency check (plg_ea_article should be 0 in code)"
count=$(grep -r "plg_ea_article" "$PLUGIN_DIR" --include="*.php" --exclude-dir=.git --exclude-dir=.delta --exclude-dir=vendor --exclude-dir=Tests --exclude-dir=bench | wc -l | tr -d ' ')
# コメント1件は許容（旧テーブル参照しない旨のコメント）
if [ "$count" -le 1 ]; then
  echo "  -> OK ($count hits, comment only)"
else
  echo "  -> NG ($count hits)"
  grep -r "plg_ea_article" "$PLUGIN_DIR" --include="*.php"
  exit 1
fi
echo ""

echo "[5/6] Route count check (should be >=28)"
count=$(grep -c "^[a-z_]*:" "$PLUGIN_DIR/Resource/config/routes.yaml")
if [ "$count" -ge 28 ]; then
  echo "  -> OK ($count routes >=28)"
else
  echo "  -> NG ($count routes, expected >=28)"
  exit 1
fi
echo ""

# コーディング規約は失敗条件をエラーに限ってゲートする。既存の警告 56 件は
# 既定の `php vendor/bin/phpcs --standard=phpcs.xml.dist` で常に見える状態に
# しておき、ここでは --warning-severity=0 で判定から外すだけにする。
# vendor/bin/phpcs が無いときに黙ってスキップすると「通った」と誤解されるため、
# その場合は明示的に失敗させる。
echo "[6/6] PHPCS (PSR12, errors only)"
PHPCS_BIN="$PLUGIN_DIR/vendor/bin/phpcs"
if [ ! -x "$PHPCS_BIN" ]; then
  echo "  -> NG (not found: vendor/bin/phpcs)"
  echo "     Run 'composer install' first (skipping this gate silently is worse)."
  exit 1
fi
phpcs_status=0
phpcs_out=$(cd "$PLUGIN_DIR" && "$PHPCS_BIN" --standard=phpcs.xml.dist --warning-severity=0 --report=summary 2>&1) || phpcs_status=$?
if [ "$phpcs_status" -eq 0 ]; then
  echo "  -> OK (0 errors)"
else
  echo "  -> NG (phpcs exit $phpcs_status)"
  echo "$phpcs_out"
  exit 1
fi
echo ""

echo "=== All local checks passed ==="
echo ""
echo "Next: Dockerでの結合検証は Documents/LOCAL_VERIFICATION.md を参照してください。"
echo "  cat Documents/LOCAL_VERIFICATION.md"
