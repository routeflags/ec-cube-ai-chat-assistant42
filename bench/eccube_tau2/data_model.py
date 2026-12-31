"""EC-CUBE ドメインの tau2 用 DB モデル（S-05）。

採点は自前（`eccube_tau2/scoring.py`）で、tau2 の `evaluate_simulation` は
使わない（`set_state` が WRITE ツールを呼び直すため。計画 §7 / §11）。
そのため `DB` は「投影を持つだけ」の入れ物で、実 DB（EC-CUBE の SQLite）は
ツールが HTTP 越しに触り、採点は `eccube.state.load_projection()` で読む。

tau2 の `Environment` / `ToolKitBase` は型として `DB` サブクラスを要求する
（`ToolKitBase.get_db_hash` / `update_db`）ので、その形だけ満たす。
"""

from __future__ import annotations

from typing import Any

from pydantic import Field

from tau2.environment.db import DB


class EccubeDB(DB):
    """tau2 に渡す EC-CUBE ドメインの DB 表現。

    `projection` は最後に読んだ状態投影（`eccube.state.build_projection` の形）を
    置く任意のフィールド。採点はこれを信用せず、会話終了後に実 DB を改めて投影
    する（`scoring.score` 参照）。
    """

    projection: dict[str, Any] = Field(
        default_factory=dict,
        description=(
            "Optional snapshot of the EC-CUBE state projection "
            "(eccube.state.build_projection shape). Informational only; "
            "scoring reads the real database."
        ),
    )
