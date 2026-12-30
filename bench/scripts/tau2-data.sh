#!/usr/bin/env bash
# tau2-bench v1.0.1 の `data/` を取得し、TAU2_DATA_DIR として使える形で置く。
#
# tau2-bench を git 依存で入れると `data/` は site-packages に入らない
# （実測: bench/.venv/lib/python3.12/data は存在しない）。tau2 は
# $TAU2_DATA_DIR の下にユーザーシミュレータのガイドライン
# （tau2/user_simulator/*.md）とドメインデータ（tau2/domains/retail/...）を
# 期待するので、ここで上流の data/ を clone して用意する。
#
# 取得先: bench/.tau2-data/（gitignore、再取得可）
# 出力:   標準出力に TAU2_DATA_DIR の絶対パス 1 行（`--quiet` ならパスだけ）
#
# 上流の data/ は約 800MB あり、うち 576MB は上流の公開結果（data/tau2/results）
# と音声用の data/voice。シム実行では読まれないので sparse-checkout で
# ドメインデータとユーザーシミュレータのガイドラインだけに絞る（約 145MB）。
# 別のものが要るときは SPARSE_PATHS を広げる。
#
# 冪等性: 既に同じ commit の clone があれば再取得しない。
# --force で作り直す（clone ごと消すので、data/simulations 配下の実行結果も
# 一緒に消える）。
set -euo pipefail

BENCH_DIR="$(cd "$(dirname "$0")/.." && pwd)"
DATA_ROOT="${TAU2_DATA_ROOT:-$BENCH_DIR/.tau2-data}"

# 上流のタグ v1.0.1 が指す commit。タグは動かないが、commit で固定して
# 「取得したものが同じものか」を検証できるようにする。
TAU2_REPO="${TAU2_REPO:-https://github.com/sierra-research/tau2-bench.git}"
TAU2_COMMIT="fc0055dc4e0a316c3f83133267fbd6faaa770992"
TAU2_TAG="v1.0.1"
# 取得するディレクトリ（リポジトリルート相対）。tau2 は $TAU2_DATA_DIR/tau2/... を読む。
SPARSE_PATHS="data/tau2/domains data/tau2/user_simulator"

FORCE=0
QUIET=0
for arg in "$@"; do
  case "$arg" in
    --force) FORCE=1 ;;
    --quiet) QUIET=1 ;;
    *) echo "tau2-data.sh: unknown argument: $arg" >&2; exit 2 ;;
  esac
done

log() { [ "$QUIET" -eq 1 ] || echo "[tau2-data] $*" >&2; }

if [ "$FORCE" -eq 1 ]; then
  log "--force: removing $DATA_ROOT"
  rm -rf "$DATA_ROOT"
fi

current=""
if [ -d "$DATA_ROOT/.git" ]; then
  current="$(git -C "$DATA_ROOT" rev-parse HEAD 2>/dev/null || true)"
fi

if [ "$current" = "$TAU2_COMMIT" ]; then
  log "reusing $DATA_ROOT @ $TAU2_COMMIT"
else
  # checkout 先が別 commit / 中途半端な状態なら作り直す。tar 取得も試せるが、
  # sparse-checkout で data/ だけに絞った shallow clone が最小かつ再現可能。
  rm -rf "$DATA_ROOT"
  mkdir -p "$DATA_ROOT"
  log "cloning $TAU2_TAG ($TAU2_COMMIT) -> $DATA_ROOT"
  # タグは annotated tag なので detached HEAD になる。その案内は出さない。
  git -c advice.detachedHead=false clone --quiet --depth 1 \
    --branch "$TAU2_TAG" --filter=blob:none --sparse "$TAU2_REPO" "$DATA_ROOT"
  git -C "$DATA_ROOT" sparse-checkout set $SPARSE_PATHS
  got="$(git -C "$DATA_ROOT" rev-parse HEAD)"
  if [ "$got" != "$TAU2_COMMIT" ]; then
    echo "tau2-data.sh: $TAU2_TAG is $got, expected $TAU2_COMMIT" >&2
    exit 1
  fi
  log "checked out $got (data/ only)"
fi

for required in data/tau2/user_simulator/simulation_guidelines.md \
                data/tau2/domains/retail/tasks.json \
                data/tau2/domains/retail/split_tasks.json \
                data/tau2/domains/retail/db.json; do
  if [ ! -f "$DATA_ROOT/$required" ]; then
    echo "tau2-data.sh: missing $DATA_ROOT/$required" >&2
    exit 1
  fi
done

log "TAU2_DATA_DIR=$DATA_ROOT/data"
printf '%s\n' "$DATA_ROOT/data"
