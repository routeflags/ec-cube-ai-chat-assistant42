#!/usr/bin/env bash
# bench/.env に LLM の API キー 3 つを書き出す。
#
# 値は標準出力にもログにも出さない（キー名と件数だけ表示する）。
# 生成先: bench/.env（gitignore 済み、パーミッション 600）
#
# Source: 既定はローカル開発機の ai-citation-monitor/.env。
#         BENCH_ENV_SOURCE=/path/to/.env で上書きできる。
#         ソースが無い場合は警告だけ出して成功で終わる（S-01 はキー無しで動く）。
set -euo pipefail

BENCH_DIR="$(cd "$(dirname "$0")/.." && pwd)"
SOURCE_FILE="${BENCH_ENV_SOURCE:-$HOME/OS/home/Codes/github.com/routeflags/ai-citation-monitor/.env}"
OUT_FILE="${BENCH_ENV_OUT:-$BENCH_DIR/.env}"

if [ ! -f "$SOURCE_FILE" ]; then
  echo "bench/scripts/env.sh: source not found: $SOURCE_FILE (bench/.env unchanged)" >&2
  exit 0
fi

TMP_FILE="$(mktemp "${OUT_FILE}.XXXXXX")"
chmod 600 "$TMP_FILE"
trap 'rm -f "$TMP_FILE"' EXIT

count=0
for key in OPENAI_API_KEY ANTHROPIC_API_KEY GEMINI_API_KEY; do
  # 行頭の KEY= だけを拾い、値に = が含まれても欠けないよう -f2- で取る。
  raw="$(grep -E "^${key}=" "$SOURCE_FILE" | tail -n 1 | cut -d= -f2- || true)"
  # 前後の空白と引用符を落とす（値は出力しない）。
  raw="$(printf '%s' "$raw" | tr -d '\r')"
  raw="${raw#"${raw%%[![:space:]]*}"}"
  raw="${raw%"${raw##*[![:space:]]}"}"
  if [[ "$raw" == \"*\" && "$raw" == *\" ]]; then raw="${raw:1:${#raw}-2}"; fi
  if [[ "$raw" == \'*\' && "$raw" == *\' ]]; then raw="${raw:1:${#raw}-2}"; fi
  if [ -n "$raw" ]; then
    printf '%s=%s\n' "$key" "$raw" >> "$TMP_FILE"
    count=$((count + 1))
  fi
done

if [ "$count" -eq 0 ]; then
  echo "bench/scripts/env.sh: no API keys found in $SOURCE_FILE (bench/.env unchanged)" >&2
  exit 0
fi

mv "$TMP_FILE" "$OUT_FILE"
chmod 600 "$OUT_FILE"
trap - EXIT
echo "bench/scripts/env.sh: wrote $count keys to ${OUT_FILE#$BENCH_DIR/}"
