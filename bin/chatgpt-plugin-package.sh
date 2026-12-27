#!/bin/bash
# ChatGPT プラグイン提出用 ZIP を生成する（#41・G4）。
#
# Usage:
#   ./bin/chatgpt-plugin-package.sh
#   ./bin/chatgpt-plugin-package.sh --output /tmp/chatgpt-plugin.zip
#
# 環境変数で URL・OAuth エンドポイントを差し替えられる（bin/render-chatgpt-plugin.php 参照）。
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$PLUGIN_DIR"

VERSION="$(php -r '$c=json_decode(file_get_contents("composer.json"),true); echo $c["version"] ?? "";')"
if [[ -z "$VERSION" ]]; then
    echo "[ERROR] cannot read version from composer.json" >&2
    exit 1
fi

OUTPUT="AiChatAssistant42-chatgpt-plugin-${VERSION}.zip"
if [[ "${1:-}" == "--output" && -n "${2:-}" ]]; then
    OUTPUT="$2"
fi

if ! command -v zip >/dev/null 2>&1; then
    echo "[ERROR] zip command not found" >&2
    exit 1
fi

STAGE="$(mktemp -d)"
cleanup() { rm -rf "$STAGE"; }
trap cleanup EXIT

php "$PLUGIN_DIR/bin/render-chatgpt-plugin.php" "$STAGE"
mkdir -p "$STAGE/assets"
cp "$PLUGIN_DIR/openai-plugin/assets/icon.png" "$STAGE/assets/icon.png"

if [[ "$OUTPUT" != /* ]]; then
    OUTPUT_ABS="${PLUGIN_DIR}/${OUTPUT}"
else
    OUTPUT_ABS="$OUTPUT"
fi
rm -f "$OUTPUT_ABS"

(cd "$STAGE" && zip -q -X -r "$OUTPUT_ABS" plugin.json mcp.json assets)

LIST="$(unzip -Z1 "$OUTPUT_ABS")"
echo "$LIST"
for required in "plugin.json" "mcp.json" "assets/icon.png"; do
    if ! echo "$LIST" | grep -qx "$required"; then
        echo "[ERROR] missing in archive: $required" >&2
        exit 1
    fi
done

echo "=== ChatGPT plugin package created: ${OUTPUT} ==="
