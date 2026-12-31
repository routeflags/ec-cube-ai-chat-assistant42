"""ESCI 商品を EC-CUBE の独立した検証環境へ投入する（S1）。

- 環境: `bench/esci/compose.yml`（プロジェクト `eccube-bench-esci`、ポート 8093、
  ボリューム `esci_*`、EC-CUBE 実体 `bench/.ec-cube-esci`）
- スナップショット: `bench/.esci-data/snapshots/esci-baseline.sql`（pg_dump の SQL。
  τ-bench の `bench-baseline.db` とは別）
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
import shlex
import subprocess
from pathlib import Path
from typing import Any, Iterable, Mapping, Sequence

from . import dataset
from . import download as esci_download

REPO_ROOT = Path(__file__).resolve().parents[2]
BENCH_DIR = REPO_ROOT / "bench"
ESCI_DIR = Path(__file__).resolve().parent
TEMPLATE_FILE = ESCI_DIR / "fixtures" / "seed_esci.php.tmpl"
AI_MODELS_TEMPLATE = ESCI_DIR / "fixtures" / "ai_models.esci.json"
COMPOSE_FILE = ESCI_DIR / "compose.yml"
TAU_FIXTURES_FILE = BENCH_DIR / "eccube" / "fixtures" / "fixtures.json"

# ESCI の大量クエリ（S4: 3,123 × 3 試行）をチャット面で回すため、bench 専用の
# fixture ではレート制限を実質無効にする（製品コードは変えない。Config の値だけ）。
ESCI_RATE_LIMIT_PER_MINUTE = 100000

# MCP の製品側レート制限は「会員またはトークン単位」でツール既定 120/分。
# 並列実行で 1 会員のままだと 120/分で頭打ちになるため、ベンチ専用の会員を
# 複数用意して OAuth ログインを分ける（IP 単位の mcp_request=600/分 が上限）。
ESCI_MCP_CUSTOMERS = 12

DEFAULT_PROJECT = "eccube-bench-esci"
DEFAULT_PORT = "8093"
SERVICE = "eccube"
# SQL の実行はコンテナ内の PHP（DB は PostgreSQL、接続情報は .env の DATABASE_URL）。
QUERY_PHP = "/var/www/html/app/Plugin/AiChatAssistant42/bench/esci/fixtures/query.php.tmpl"
CONTAINER_REPO = "/var/www/html/app/Plugin/AiChatAssistant42"
# 基準スナップショット（ホスト側に pg_dump の SQL を置く）。
BASELINE_PATH = str(esci_download.data_dir() / "snapshots" / "esci-baseline.sql")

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


def _build_customers(base: Mapping[str, Any]) -> list[dict[str, Any]]:
    """並列実行用に複数会員を作る（0 番目は τ-bench と同じ既存会員）。"""
    if not base:
        return []
    customers: list[dict[str, Any]] = [dict(base)]
    for index in range(1, ESCI_MCP_CUSTOMERS):
        customers.append(
            {
                **base,
                "email": f"bench-buyer{index}@example.com",
                "salt": f"{index:010d}",
                "secret_key": f"esci-bench-cust-{index:017d}",
            }
        )
    return customers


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
                # dtb_product.name は varchar(255)。上流の日本語タイトルに 255 文字超がある
                # （PostgreSQL は SQLite と違い長さを検査する）。
                "name": title[:255],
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
    config = dict(declarations.get("config") or {})
    config["rate_limit_per_minute"] = ESCI_RATE_LIMIT_PER_MINUTE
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
        "customers": _build_customers(declarations.get("customer") or {}),
        "oauth_client": declarations["oauth_client"],
        "config": config,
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

    @property
    def eccube_dir(self) -> Path:
        """EC-CUBE 本体の bind 元（compose の `../.ec-cube-esci`）。"""
        override = os.environ.get("BENCH_ECCUBE_DIR")
        return Path(override) if override else BENCH_DIR / ".ec-cube-esci"

    def write_ai_models_override(self) -> Path:
        """bench 用の `ai_models.json` を PluginData に置く。

        製品の `Resource/config/ai_models.json` は変えない。レジストリは
        `app/PluginData/AiChatAssistant42/ai_models.json` を最優先で読む。
        """
        dest = self.eccube_dir / "app" / "PluginData" / "AiChatAssistant42" / "ai_models.json"
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_text(AI_MODELS_TEMPLATE.read_text(encoding="utf-8"), encoding="utf-8")
        return dest

    def read_chat_config(self) -> dict[str, str]:
        """`plg_ai_chat_assistant_config` の最初の 1 行（製品が読む行）。"""
        rows = self.sql_json(
            "SELECT provider, model FROM plg_ai_chat_assistant_config ORDER BY id ASC LIMIT 1"
        )
        if not rows:
            return {"provider": "", "model": ""}
        return {
            "provider": str(rows[0].get("provider") or ""),
            "model": str(rows[0].get("model") or ""),
        }

    def set_chat_model(self, provider: str, model_id: str, *, verify: bool = True) -> dict[str, str]:
        """チャット面の provider/model を書き換え、読み戻して確認する。"""
        provider_sql = provider.replace("'", "''")
        model_sql = model_id.replace("'", "''")
        self.run_sql(
            "UPDATE plg_ai_chat_assistant_config "
            f"SET provider = '{provider_sql}', model = '{model_sql}' "
            "WHERE id = (SELECT id FROM plg_ai_chat_assistant_config ORDER BY id ASC LIMIT 1)"
        )
        actual = self.read_chat_config()
        if verify and actual != {"provider": provider, "model": model_id}:
            raise RuntimeError(
                f"failed to apply chat model config: expected {provider}/{model_id}, got {actual}"
            )
        return actual

    def chat_log_for_session(self, session_id: str) -> dict[str, Any]:
        """セッションのチャットログを集計（トークンと使用ツール）。"""
        sid = session_id.replace("'", "''")
        rows = self.sql_json(
            "SELECT provider, model, COALESCE(SUM(token_input), 0) AS token_input, "
            "COALESCE(SUM(token_output), 0) AS token_output, COUNT(*) AS calls, "
            # tools_used は JSON 列（PostgreSQL の MAX(json) は無い）のでテキストにキャスト
            "MAX(CAST(tools_used AS TEXT)) AS tools_used, MAX(error_message) AS error_message "
            f"FROM plg_ai_chat_assistant_log WHERE session_id = '{sid}' GROUP BY provider, model"
        )
        if not rows:
            return {"calls": 0, "token_input": 0, "token_output": 0, "provider_models": []}
        return {
            "calls": sum(int(r.get("calls") or 0) for r in rows),
            "token_input": sum(int(r.get("token_input") or 0) for r in rows),
            "token_output": sum(int(r.get("token_output") or 0) for r in rows),
            "provider_models": [(str(r.get("provider")), str(r.get("model"))) for r in rows],
            "tools_used": rows[0].get("tools_used"),
            "error_message": rows[0].get("error_message"),
        }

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
        # 製品の選択モデル一覧は変えず、PluginData に bench 用の上書きを置く。
        self.write_ai_models_override()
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
            f"php -d memory_limit=2048M /tmp/esci-seed.php {shlex.quote(in_container_fixture)}"
        )
        proc = self.exec_shell(command, input_text=script)
        return (proc.stdout or "").strip()

    def db_query(self, sql: str, *, check: bool = True) -> str:
        """コンテナ内 PHP で SQL を実行し、JSON 行（または rowCount）を文字列で返す。"""
        proc = self.exec_shell(f"php {QUERY_PHP}", check=check, input_text=sql)
        return (proc.stdout or "").strip()

    def run_sql(self, sql: str) -> str:
        return self.db_query(sql)

    def sql_json(self, sql: str) -> list[dict[str, Any]]:
        out = self.db_query(sql)
        if not out:
            return []
        data = json.loads(out)
        if isinstance(data, dict):
            return [data]
        if not isinstance(data, list):
            raise ValueError(f"query.php produced non-list JSON: {type(data)!r}")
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

    def snapshot(self, baseline_path: str | None = None) -> str:
        """PostgreSQL の基準ダンプをホスト側ファイルに保存する。"""
        dest = Path(baseline_path) if baseline_path else Path(BASELINE_PATH)
        dest.parent.mkdir(parents=True, exist_ok=True)
        proc = self.compose(
            ["exec", "-T", "postgres", "pg_dump", "-U", "eccube", "-d", "eccube", "--no-owner"],
            check=True,
        )
        dest.write_text(proc.stdout or "", encoding="utf-8")
        if "CREATE TABLE" not in dest.read_text(encoding="utf-8"):
            raise RuntimeError(f"baseline dump looks empty: {dest}")
        return str(dest)

    def restore(self, baseline_path: str | None = None) -> None:
        src = Path(baseline_path) if baseline_path else Path(BASELINE_PATH)
        if not src.is_file():
            raise FileNotFoundError(f"baseline not found: {src}")
        self.compose(
            [
                "exec", "-T", "postgres", "psql", "-U", "eccube", "-d", "eccube",
                "-v", "ON_ERROR_STOP=1", "-q",
                "-c", "DROP SCHEMA public CASCADE; CREATE SCHEMA public;",
            ],
            check=True,
        )
        self.compose(
            ["exec", "-T", "postgres", "psql", "-U", "eccube", "-d", "eccube",
             "-v", "ON_ERROR_STOP=1", "-q"],
            check=True,
            input_text=src.read_text(encoding="utf-8"),
        )


def default_fixture_dir() -> Path:
    return esci_download.data_dir() / "fixtures"


def load_ai_models(path: Path | None = None) -> dict[str, Any]:
    """bench 用 ai_models.json（PluginData に置く上書き版）を読む。"""
    source = Path(path) if path is not None else AI_MODELS_TEMPLATE
    return json.loads(source.read_text(encoding="utf-8"))


def parse_chat_model(model: str, *, path: Path | None = None) -> tuple[str, str]:
    """`provider/model-id` をチャット面の (provider, model) にする。

    bench 用 ai_models.json（`bench/esci/fixtures/ai_models.esci.json`）に
    無いモデルは拒否する（製品の `AiModelRegistry::isValidModel` と同じ条件）。
    """
    if not isinstance(model, str) or "/" not in model:
        raise ValueError(f"chat surface requires provider/model-id form, got {model!r}")
    provider, model_id = (part.strip() for part in model.split("/", 1))
    data = load_ai_models(path)
    providers = data.get("providers") or {}
    models = [
        str(entry.get("id"))
        for entry in ((providers.get(provider) or {}).get("models") or [])
        if isinstance(entry, dict)
    ]
    if model_id not in models:
        raise ValueError(
            f"model {model_id!r} is not defined for provider {provider!r} in "
            f"{AI_MODELS_TEMPLATE.name}; available: {models}"
        )
    return provider, model_id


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
