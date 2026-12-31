#!/usr/bin/env python3
"""ベースラインスナップショットの取得と復元（コンテナ経由）。

実測した事実:
- SQLite DB はコンテナの named volume 内 `/var/www/html/var/eccube.db`。
  sqlite3 の `.backup` / `.restore` で安全にコピーできる（3.40.1 で確認）。
- レート制限は `cache.app`（FilesystemAdapter）の
  `/var/www/html/var/cache/<env>/pools/app/...` に保存される。DB だけ戻しても
  回数カウンタは残るので、復元時に `pools/app` の中身とセッションを消す。
  ロックファイル（/tmp/ai_chat_assistant_ratelimit_*.lock）は flock 用で
  カウントを持たないため消さなくてもよい。
"""

from __future__ import annotations

import os
import subprocess
import sys
from pathlib import Path
from typing import Sequence

REPO_ROOT = Path(__file__).resolve().parents[2]
BENCH_DIR = REPO_ROOT / "bench"
PROJECT = os.environ.get("BENCH_PROJECT", "eccube-bench")
SERVICE = os.environ.get("BENCH_SERVICE", "eccube")
COMPOSE_FILE = Path(os.environ.get("BENCH_COMPOSE_FILE", str(BENCH_DIR / "compose.yml")))

DB_PATH = "/var/www/html/var/eccube.db"
BASELINE_PATH = "/var/www/html/var/bench-baseline.db"


def _compose_exec(args: Sequence[str]) -> list[str]:
    return [
        "docker",
        "compose",
        "-p",
        PROJECT,
        "-f",
        str(COMPOSE_FILE),
        "exec",
        "-T",
        SERVICE,
        *args,
    ]


def _run(args: Sequence[str], *, check: bool = True) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        _compose_exec(args),
        cwd=REPO_ROOT,
        capture_output=True,
        text=True,
        check=check,
    )


def snapshot() -> str:
    """現在の DB をベースラインとして保存する。"""
    _run(["rm", "-f", BASELINE_PATH])
    _run(["sqlite3", DB_PATH, f".backup '{BASELINE_PATH}'"])
    verify = _run(["sqlite3", BASELINE_PATH, "PRAGMA integrity_check;"])
    if "ok" not in verify.stdout:
        raise RuntimeError(f"baseline integrity_check failed: {verify.stdout}")
    return BASELINE_PATH


def clear_runtime_state() -> None:
    """DB 以外の揮発状態（レート制限キャッシュ・セッション）を消す。"""
    _run(
        [
            "bash",
            "-c",
            # cache.app は var/cache/<env>/pools/app に置かれる（実測）。
            "rm -rf /var/www/html/var/cache/*/pools/app/* "
            "/var/www/html/var/sessions/*/sess_*",
        ]
    )


def restore(baseline_path: str = BASELINE_PATH) -> None:
    """ベースラインへ DB を戻し、キャッシュ・セッションもクリアする。"""
    exists = _run(["test", "-f", baseline_path], check=False)
    if exists.returncode != 0:
        raise FileNotFoundError(
            f"baseline not found: {baseline_path} (run `uv run --project bench python bench/eccube/reset.py snapshot` or `make bench-seed` first)"
        )
    _run(["sqlite3", DB_PATH, f".restore '{baseline_path}'"])
    clear_runtime_state()


def main(argv: list[str]) -> int:
    command = argv[1] if len(argv) > 1 else "restore"
    if command == "snapshot":
        path = snapshot()
        print(f"baseline snapshot saved: {path}")
        return 0
    if command == "restore":
        restore()
        print(f"restored from baseline: {BASELINE_PATH} (cache/sessions cleared)")
        return 0
    print("usage: reset.py [snapshot|restore]", file=sys.stderr)
    return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv))
