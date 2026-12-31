from __future__ import annotations

import shutil
import subprocess
from pathlib import Path

import pytest

REPO_ROOT = Path(__file__).resolve().parents[2]


@pytest.fixture(scope="module")
def make_bin() -> str:
    path = shutil.which("make")
    if not path:
        pytest.skip("make が見つからない")
    return path


def _make_n(make_bin: str, *overrides: str) -> str:
    proc = subprocess.run(
        [make_bin, "-n", "bench-esci-smoke", *overrides],
        cwd=REPO_ROOT,
        capture_output=True,
        text=True,
    )
    assert proc.returncode == 0, proc.stderr
    return proc.stdout


class TestSmokeMakeTarget:
    def test_default_arguments(self, make_bin: str):
        out = _make_n(make_bin)
        assert out.count("--no-seed-fixtures") == 3
        assert "--surface ec-cube-standard" in out
        assert "--surface mcp+llm" in out
        assert "--surface chat+llm" in out
        assert out.count("--queries 100") == 3
        assert out.count("--seed 300") == 3
        assert out.count("--trials 1") == 3
        assert out.count("--concurrency 4") == 3
        assert out.count("--budget-usd 0.2") == 2
        assert out.count("--append") == 2
        assert out.count("--run-dir bench/.esci-data/runs/s3-lite") == 4
        assert "--model openai/gpt-6-luna" in out
        assert "--max-tools" not in out
        assert "esci.runner report" in out
        # 既定の切り詰め（T7）は無制限なので明示指定しない
        assert "--max-tool-result-chars" not in out

    def test_variables_are_forwarded(self, make_bin: str):
        out = _make_n(
            make_bin,
            "ESCI_SMOKE_CONCURRENCY=8",
            "ESCI_SMOKE_BUDGET_USD=1",
            "ESCI_SMOKE_APPEND=1",
            "ESCI_SMOKE_RUN_DIR=bench/.esci-data/runs/other",
            "ESCI_SMOKE_MODEL=openai/gpt-4o",
            "ESCI_SMOKE_QUERIES=20",
            "ESCI_SMOKE_TRIALS=2",
            "ESCI_SMOKE_SEED=7",
            "ESCI_SMOKE_MAX_TOOL_RESULT_CHARS=4000",
        )
        assert out.count("--concurrency 8") == 3
        assert out.count("--budget-usd 1") == 2
        # ESCI_SMOKE_APPEND=1 は先頭面にも --append を付ける
        assert out.count("--append") == 3
        assert out.count("--run-dir bench/.esci-data/runs/other") == 4
        assert out.count("--queries 20") == 3
        assert out.count("--trials 2") == 3
        assert out.count("--seed 7") == 3
        assert "--model openai/gpt-4o" in out
        assert "--model openai/gpt-6-luna" not in out
        assert out.count("--max-tool-result-chars 4000") == 1