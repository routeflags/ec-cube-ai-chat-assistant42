"""ESCI 商品を EC-CUBE の独立した検証環境へ投入する（S1）。

- 環境: `bench/esci/compose.yml`（プロジェクト `eccube-bench-esci`、ポート 8093、
  ボリューム `esci_*`、EC-CUBE 実体 `bench/.ec-cube-esci`）
- スナップショット: コンテナ内 `/var/www/html/var/esci-baseline.db`
  （τ-bench の `bench-baseline.db` とは別ファイル）
- 投入は自然キー `dtb_product_class.product_code`（`ESCI-JP-<product_id>`）で upsert。
  2 回流しても同じ投影（ハッシュ）になる。fixture に無い `ESCI-` 商品は削除する。
- 価格・在庫は ESCI に無いので**固定の架空値**（`SYNTHETIC_PRICE` / `SYNTHETIC_STOCK`）。
  `manifest.json` と fixture JSON の `synthetic` で区別する。
- 正解ラベル・query_id・採点用語は商品のどの列にも入れない。
"""

from __future__ import annotations

import hashlib
import json
import os
import subprocess
from pathlib import Path
from typing import Any, Iterable, Mapping, Sequence

from . import dataset
from . import download as esci_download

REPO_ROOT = Path(__file__).resolve().parents[2]
BENCH_DIR = REPO_ROOT / "bench"
ESCI_DIR = Path(__file__).resolve().parent
TEMPLATE_FILE = ESCI_DIR / "fixtures" / "seed_esci.php.tmpl"
COMPOSE_FILE = ESCI_DIR / "compose.yml"
TAU_FIXTURES_FILE = BENCH_DIR / "eccube" / "fixtures" / "fixtures.json"

DEFAULT_PROJECT = "eccube-bench-esci"
DEFAULT_PORT = "8093"
SERVICE = "eccube"
DB_PATH = "/var/www/html/var/eccube.db"
BASELINE_PATH = "/var/www/html/var/esci-baseline.db"
CONTAINER_REPO = "/var/www/html/app/Plugin/AiChatAssistant42"

# ESCI に無い属性。採点・推薦条件から除外する（文書と manifest に明記）。
SYNTHETIC_PRICE = 1000
SYNTHETIC_STOCK = 100


def container_path(path: Path) -> str:
    """ホストのパスをコンテナ内のパスに変換する（リポジトリが bind されている）。"""
    path = Path(path).resolve()
    try:
        relative = path.relative_to(REPO_ROOT)
    except ValueError as exc:
        raise ValueError(f"path is outside the repository: {path}") from exc
    return f"{CONTAINER_REPO}/{relative.as_posix()}"


def _tau_fixture_declarations() -> dict[str, Any]:
    """会員・OAuth クライアント・設定の宣言は τ-bench 側の fixtures.json を再利用する。"""
    data = json.loads(TAU_FIXTURES_FILE.read_text(encoding="utf-8"))
    return {
        "customer": data.get("customer"),
        "oauth_client": data.get("oauth_client"),
        "config": data.get("config"),
    }


def build_fixture(
    queries: Mapping[str, dataset.QueryRecord],
    query_ids: Iterable[str],
    *,
    locale: str = dataset.LOCALE,
) -> tuple[dict[str, Any], dict[str, str]]:
    """候補商品の和集合から EC-CUBE に投入する fixture JSON を作る。

    戻り値は (fixture, product_id -> product_code)。
    """
    products: dict[str, dataset.Candidate] = {}
    for query_id in query_ids:
        record = queries[query_id]
        for product_id, candidate in record.candidates.items():
            products.setdefault(product_id, candidate)

    specs: list[dict[str, Any]] = []
    product_map: dict[str, str] = {}
    for product_id in sorted(products):
        candidate = products[product_id]
        code = dataset.product_code(product_id, locale)
        product_map[product_id] = code
        title = candidate.title or product_id
        detail_parts: list[str] = []
        if candidate.description:
            detail_parts.append(candidate.description)
        if candidate.bullet_point:
            detail_parts.append(candidate.bullet_point)
        if candidate.brand:
            detail_parts.append(f"ブランド: {candidate.brand}")
        if candidate.color:
            detail_parts.append(f"色: {candidate.color}")
        description_detail = "\n\n".join(detail_parts)[:4000]
        specs.append(
            {
                "product_code": code,
                "external_product_id": product_id,
                "name": title,
                "description_list": (candidate.description or "")[:120],
                "description_detail": description_detail,
                "search_word": "",
                "price": SYNTHETIC_PRICE,
                "stock": SYNTHETIC_STOCK,
                "stock_unlimited": True,
                "product_status_id": 1,
                "sale_type_id": 1,
                "visible": True,
            }
        )

    declarations = _tau_fixture_declarations()
    fixture: dict[str, Any] = {
        "schema_version": 1,
        "locale": locale,
        "code_prefix": dataset.code_prefix(locale),
        "upstream_commit": esci_download.PINNED_COMMIT,
        "synthetic": {
            "price": SYNTHETIC_PRICE,
            "stock": SYNTHETIC_STOCK,
            "stock_unlimited": True,
            "note": "ESCI には価格・在庫がないため固定の架空値。採点・推薦条件から除外する",
        },
        "count": len(specs),
        "products": specs,
        "customer": declarations["customer"],
        "oauth_client": declarations["oauth_client"],
        "config": declarations["config"],
        "bench_env_path": f"{CONTAINER_REPO}/bench/.env",
    }
    return fixture, product_map


def write_fixture(fixture: Mapping[str, Any], path: Path) -> dict[str, str]:
    """fixture JSON を書いて sha256 を返す。"""
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    payload = json.dumps(fixture, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
    path.write_text(payload, encoding="utf-8")
    digest = hashlib.sha256(payload.encode("utf-8")).hexdigest()
    return {"path": str(path), "sha256": digest, "count": int(fixture.get("count", 0))}


class EsciEccubeEnv:
    """ESCI 専用 EC-CUBE 環境（docker compose）の操作。"""

    def __init__(
        self,
        *,
        project: str | None = None,
        port: str | None = None,
        compose_file: Path | None = None,
    ) -> None:
        self.project = project or os.environ.get("ESCI_BENCH_PROJECT") or DEFAULT_PROJECT
        self.port = port or os.environ.get("ESCI_BENCH_PORT") or DEFAULT_PORT
        self.compose_file = Path(
            compose_file
            or os.environ.get("ESCI_BENCH_COMPOSE_FILE")
            or COMPOSE_FILE
        )

    @property
    def base_url(self) -> str:
        return f"http://localhost:{self.port}"

    def compose(self, args: Sequence[str], *, check: bool = True, input_text: str | None = None) -> subprocess.CompletedProcess[str]:
        env = dict(os.environ)
        env["ESCI_PORT"] = self.port
        return subprocess.run(
            ["docker", "compose", "-p", self.project, "-f", str(self.compose_file), *args],
            cwd=REPO_ROOT,
            capture_output=True,
            text=True,
            input=input_text,
            check=check,
            env=env,
        )

    def exec_shell(self, command: str, *, check: bool = True, input_text: str | None = None) -> subprocess.CompletedProcess[str]:
        return self.compose(["exec", "-T", SERVICE, "bash", "-c", command], check=check, input_text=input_text)

    def is_running(self) -> bool:
        proc = self.compose(["ps", "--status", "running", "--services"], check=False)
        return proc.returncode == 0 and SERVICE in proc.stdout.split()

    def seed(self, fixture_path: Path, *, template: Path = TEMPLATE_FILE) -> str:
        """fixture JSON をコンテナへ流し込んでシードする。出力を返す。

        リポジトリ外のファイルは、コンテナから見える `bench/.esci-data/fixtures/`
        にコピーしてから渡す。
        """
        script = template.read_text(encoding="utf-8")
        fixture_path = Path(fixture_path)
        try:
            in_container_fixture = container_path(fixture_path)
        except ValueError:
            copy_to = default_fixture_dir() / f"_seed_{fixture_path.name}"
            copy_to.parent.mkdir(parents=True, exist_ok=True)
            copy_to.write_bytes(fixture_path.read_bytes())
            in_container_fixture = container_path(copy_to)
        command = (
            "cat > /tmp/esci-seed.php && "
            f"php -d memory_limit=512M /tmp/esci-seed.php {in_container_fixture}"
        )
        proc = self.exec_shell(command, input_text=script)
        return (proc.stdout or "").strip()

    def run_sql(self, sql: str) -> str:
        proc = self.exec_shell(f"sqlite3 {DB_PATH} {json.dumps(sql)}")
        return (proc.stdout or "").strip()

    def sql_json(self, sql: str) -> list[dict[str, Any]]:
        proc = self.exec_shell(f"sqlite3 -json {DB_PATH} {json.dumps(sql)}")
        out = (proc.stdout or "").strip()
        if not out:
            return []
        data = json.loads(out)
        if not isinstance(data, list):
            raise ValueError(f"sqlite3 -json produced non-list JSON: {type(data)!r}")
        return data

    def product_projection(self) -> dict[str, Any]:
        """ESCI 商品の投影（コード・名前・価格・在庫・説明）とハッシュ。"""
        rows = self.sql_json(
            "SELECT pc.product_code AS product_code, p.name AS name, "
            "pc.price02 AS price02, pc.stock AS stock, "
            "pc.stock_unlimited AS stock_unlimited, "
            "p.description_detail AS description_detail, p.search_word AS search_word "
            "FROM dtb_product p JOIN dtb_product_class pc ON pc.product_id = p.id "
            "WHERE pc.product_code LIKE 'ESCI-%' ORDER BY pc.product_code"
        )
        normalized = [
            {
                "product_code": str(row.get("product_code")),
                "name": str(row.get("name")),
                "price02": str(row.get("price02")),
                "stock": None if row.get("stock") is None else str(row.get("stock")),
                "stock_unlimited": str(row.get("stock_unlimited")),
                "description_detail": str(row.get("description_detail") or ""),
                "search_word": str(row.get("search_word") or ""),
            }
            for row in rows
        ]
        payload = json.dumps(normalized, ensure_ascii=False, sort_keys=True, separators=(",", ":"))
        digest = hashlib.sha256(payload.encode("utf-8")).hexdigest()
        return {"count": len(normalized), "sha256": digest}

    def product_id_map(self) -> dict[str, int]:
        """EC-CUBE の商品 ID ↔ product_code。"""
        rows = self.sql_json(
            "SELECT p.id AS id, pc.product_code AS product_code "
            "FROM dtb_product p JOIN dtb_product_class pc ON pc.product_id = p.id "
            "WHERE pc.product_code LIKE 'ESCI-%'"
        )
        return {str(row["product_code"]): int(row["id"]) for row in rows}

    def snapshot(self, baseline_path: str = BASELINE_PATH) -> str:
        self.exec_shell(f"rm -f {baseline_path}")
        self.exec_shell(f"sqlite3 {DB_PATH} \".backup '{baseline_path}'\"")
        verify = self.exec_shell(f"sqlite3 {baseline_path} 'PRAGMA integrity_check;'")
        if "ok" not in (verify.stdout or ""):
            raise RuntimeError(f"baseline integrity_check failed: {verify.stdout}")
        return baseline_path

    def restore(self, baseline_path: str = BASELINE_PATH) -> None:
        exists = self.exec_shell(f"test -f {baseline_path}", check=False)
        if exists.returncode != 0:
            raise FileNotFoundError(f"baseline not found: {baseline_path}")
        self.exec_shell(f"sqlite3 {DB_PATH} \".restore '{baseline_path}'\"")
        self.exec_shell(
            "rm -rf /var/www/html/var/cache/*/pools/app/* /var/www/html/var/sessions/*/sess_*"
        )


def default_fixture_dir() -> Path:
    return esci_download.data_dir() / "fixtures"


def seed_queries(
    *,
    split: str = "train",
    queries: int = 5,
    seed: int = dataset.DEFAULT_SEED,
    query_ids: Sequence[str] | None = None,
    root: Path | None = None,
    import_to_env: bool = True,
    snapshot: bool = True,
    log: Any = print,
) -> dict[str, Any]:
    """指定クエリの候補集合を EC-CUBE の ESCI 環境にシードする。

    fixture JSON は `bench/.esci-data/fixtures/` に保存する（gitignore）。
    """
    root = root or esci_download.data_dir()
    all_queries, stats = dataset.build_dataset(split, root=root)
    if query_ids:
        selected = [qid for qid in query_ids if qid in all_queries]
        missing = [qid for qid in query_ids if qid not in all_queries]
        if missing:
            raise ValueError(f"unknown query_ids: {missing[:5]}")
    else:
        selected = dataset.select_queries(all_queries, queries, seed=seed)
    fixture, product_map = build_fixture(all_queries, selected)
    name = f"{split}-seed{seed}-n{len(selected)}"
    path = default_fixture_dir() / f"{name}.json"
    meta = write_fixture(fixture, path)
    result: dict[str, Any] = {
        "fixture": meta,
        "query_ids": selected,
        "product_map_size": len(product_map),
        "dataset": stats.to_dict(),
    }
    if import_to_env:
        env = EsciEccubeEnv()
        output = env.seed(path)
        result["seed_output"] = output
        projection = env.product_projection()
        result["projection"] = projection
        if snapshot:
            result["baseline"] = env.snapshot()
    if log:
        log(f"[esci-fixtures] {name}: products={meta['count']} query_ids={len(selected)}")
        if "seed_output" in result:
            log(f"[esci-fixtures] seed: {result['seed_output']}")
        if "projection" in result:
            log(f"[esci-fixtures] projection: {result['projection']}")
    return result


def main(argv: Sequence[str] | None = None) -> int:
    import argparse

    parser = argparse.ArgumentParser(description="ESCI fixture の生成と EC-CUBE へのシード")
    parser.add_argument("--split", default="train", choices=list(dataset.SPLITS))
    parser.add_argument("--queries", type=int, default=5)
    parser.add_argument("--seed", type=int, default=dataset.DEFAULT_SEED)
    parser.add_argument("--query-ids", nargs="*", default=None)
    parser.add_argument("--no-import", action="store_true", help="JSON を作るだけでコンテナへ入れない")
    parser.add_argument("--no-snapshot", action="store_true")
    args = parser.parse_args(argv)
    result = seed_queries(
        split=args.split,
        queries=args.queries,
        seed=args.seed,
        query_ids=args.query_ids,
        import_to_env=not args.no_import,
        snapshot=not args.no_snapshot,
    )
    print(json.dumps({"query_ids": result["query_ids"], "fixture": result["fixture"]}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
