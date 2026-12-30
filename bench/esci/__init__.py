"""Amazon ESCI ベンチマーク（Task 1 / 日本語）の評価プログラム。

τ-bench（注文・会話・ポリシー）とは別の評価軸。ESCI は「与えられた候補商品の
並べ替え」を評価する。

- データ: `amazon-science/esci-data` の固定 commit（`download.py` / `dataset.py`）
- 採点: `esci_repo_ndcg`（上流コード準拠）と `esci_challenge_ndcg`（KDD Cup 方式）
  を別々に実装（`scoring.py`）
- 参照ベースライン: `baselines.py`
- EC-CUBE 検証環境への投入: `fixtures.py`
- 実行と集計: `runner.py`

上流は Apache-2.0。上流コードはコピーせず、仕様から独立実装している
（`bench/esci/NOTICE` 参照）。
"""

__all__ = [
    "baselines",
    "dataset",
    "download",
    "fixtures",
    "runner",
    "scoring",
]
