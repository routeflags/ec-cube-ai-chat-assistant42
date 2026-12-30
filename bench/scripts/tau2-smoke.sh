#!/usr/bin/env bash
# tau2-bench の retail ドメインで 2 タスクだけ回すスモーク（S-06）。
#
# 本計測（114 件の base split）は別タスク。ここでは
#   - uv 環境に tau2 が入ること
#   - TAU2_DATA_DIR と bench/.env の渡し方
#   - 結果 JSON（results.json）の形と 1 エピソードの実測コスト
# を確かめる。
#
# 出力:
#   ログ  : $TAU2_DATA_DIR/simulations/<save-to>/run.log（画面にも出る）
#   結果  : $TAU2_DATA_DIR/simulations/<save-to>/results.json
# 上書き可能な環境変数: TAU2_SMOKE_TASKS / TAU2_SMOKE_NUM_TRIALS /
#   TAU2_SMOKE_AGENT_LLM / TAU2_SMOKE_USER_LLM / TAU2_SMOKE_SAVE_TO /
#   TAU2_SMOKE_MAX_CONCURRENCY
set -euo pipefail

BENCH_DIR="$(cd "$(dirname "$0")/.." && pwd)"

# 既定のタスクは retail base split の先頭 2 件。どちらも 5 アクションの交換フローで、
# ユーザーシミュレータ・ツール呼び出し・評価器の全経路を通る。
TASKS_STR="${TAU2_SMOKE_TASKS:-0 1}"
read -r -a TASK_IDS <<< "$TASKS_STR"
NUM_TRIALS="${TAU2_SMOKE_NUM_TRIALS:-1}"
# 既定モデルは上流の既定（gpt-4.1-2025-04-14）のまま。本計測ではここを揃える。
AGENT_LLM="${TAU2_SMOKE_AGENT_LLM:-gpt-4.1-2025-04-14}"
USER_LLM="${TAU2_SMOKE_USER_LLM:-gpt-4.1-2025-04-14}"
SAVE_TO="${TAU2_SMOKE_SAVE_TO:-smoke-retail}"
MAX_CONCURRENCY="${TAU2_SMOKE_MAX_CONCURRENCY:-2}"
LOG_LEVEL="${TAU2_SMOKE_LOG_LEVEL:-WARNING}"

DATA_DIR="$("$BENCH_DIR/scripts/tau2-data.sh" --quiet)"
export TAU2_DATA_DIR="$DATA_DIR"

# tau2 は import 時に python-dotenv で「カレントディレクトリの」.env を読む。
# bench/.env は bench 直下にあるので、ここで export もしておく（値は出力しない）。
ENV_FILE="$BENCH_DIR/.env"
if [ -f "$ENV_FILE" ]; then
  set -a
  # shellcheck disable=SC1090
  . "$ENV_FILE"
  set +a
else
  echo "[tau2-smoke] warning: $ENV_FILE not found (run bench/scripts/env.sh)" >&2
fi

if [ -z "${OPENAI_API_KEY:-}" ] && [ -z "${ANTHROPIC_API_KEY:-}" ]; then
  echo "[tau2-smoke] no LLM API key in environment; run bench/scripts/env.sh" >&2
  exit 1
fi

SIM_DIR="$DATA_DIR/simulations/$SAVE_TO"
RESULTS="$SIM_DIR/results.json"

# 同名の前回結果があると tau2 が再開プロンプトで止まるので、退避してから回す。
if [ -e "$RESULTS" ]; then
  BACKUP="${SIM_DIR}.$(date +%Y%m%d-%H%M%S).bak"
  echo "[tau2-smoke] previous results -> $BACKUP" >&2
  mv "$SIM_DIR" "$BACKUP"
fi
mkdir -p "$SIM_DIR"

# tau2 の load_dotenv() に任せる余地を残して cwd も bench にしておく。
cd "$BENCH_DIR"

set +e
uv run --project "$BENCH_DIR" tau2 run \
  --domain retail \
  --task-split-name base \
  --task-ids "${TASK_IDS[@]}" \
  --num-trials "$NUM_TRIALS" \
  --agent llm_agent \
  --user user_simulator \
  --agent-llm "$AGENT_LLM" \
  --user-llm "$USER_LLM" \
  --max-concurrency "$MAX_CONCURRENCY" \
  --save-to "$SAVE_TO" \
  --log-level "$LOG_LEVEL" 2>&1 | tee "$SIM_DIR/run.log"
status="${PIPESTATUS[0]}"
set -e

echo "[tau2-smoke] results: $RESULTS" >&2
echo "[tau2-smoke] log    : $SIM_DIR/run.log" >&2
exit "$status"
