"""上流 ESCI データの取得・検証（固定 commit / Apache-2.0）。

取得元は `amazon-science/esci-data` の固定 commit
`7916cdf6ab75a462e77f20ab40428a10923998d5`。
リポジトリ内の Parquet は Git LFS のポインタなので、実体は
`media.githubusercontent.com/media/...` から取得する。sources.csv は通常の blob。

```bash
uv run --project bench python -m esci.download          # 取得 + 検証 + manifest
uv run --project bench python -m esci.download --verify-only
uv run --project bench python -m esci.download --force  # 取り直す
```

- 保存先: `bench/.esci-data/raw/`（gitignore。Git に入れない）
- 検証: サイズと SHA-256。違えば非ゼロ終了し、壊れたファイルを残さない
- 再実行: 既に正しいファイルがあれば取得しない（冪等）
- manifest: `bench/.esci-data/download-manifest.json`
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import sys
import tempfile
import urllib.error
import urllib.request
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Callable, Mapping

REPO_ROOT = Path(__file__).resolve().parents[2]
DEFAULT_DATA_DIR = REPO_ROOT / "bench" / ".esci-data"

UPSTREAM_REPO = "amazon-science/esci-data"
PINNED_COMMIT = "7916cdf6ab75a462e77f20ab40428a10923998d5"
_LFS_BASE = (
    "https://media.githubusercontent.com/media/"
    f"{UPSTREAM_REPO}/{PINNED_COMMIT}/shopping_queries_dataset/"
)
_RAW_BASE = (
    f"https://raw.githubusercontent.com/{UPSTREAM_REPO}/{PINNED_COMMIT}"
    "/shopping_queries_dataset/"
)


@dataclass(frozen=True)
class FileSpec:
    """上流ファイル 1 つ分の固定情報。"""

    key: str
    name: str
    url: str
    sha256: str
    size: int
    kind: str


FILES: dict[str, FileSpec] = {
    "examples": FileSpec(
        key="examples",
        name="shopping_queries_dataset_examples.parquet",
        url=_LFS_BASE + "shopping_queries_dataset_examples.parquet",
        sha256="4a735b693b4a424a6fc67f5be6e4c811495c488bbf66d02a602d308b2744263a",
        size=51286808,
        kind="parquet",
    ),
    "products": FileSpec(
        key="products",
        name="shopping_queries_dataset_products.parquet",
        url=_LFS_BASE + "shopping_queries_dataset_products.parquet",
        sha256="25124442d064d64b26f74082d6fa09438d679efc0c183cf28d19064a2b65a265",
        size=1108857465,
        kind="parquet",
    ),
    "sources": FileSpec(
        key="sources",
        name="shopping_queries_dataset_sources.csv",
        url=_RAW_BASE + "shopping_queries_dataset_sources.csv",
        sha256="a5fed8ecc016443de40bf3c63098f0e3f23bbe4daa4236f1c38b8c3184778c50",
        size=1682802,
        kind="csv",
    ),
}


class DownloadError(RuntimeError):
    """取得・検証の失敗。"""


def data_dir() -> Path:
    """データのルート。`ESCI_DATA_DIR` で上書きできる。"""
    override = os.environ.get("ESCI_DATA_DIR", "").strip()
    return Path(override).expanduser() if override else DEFAULT_DATA_DIR


def raw_dir(root: Path | None = None) -> Path:
    return (root or data_dir()) / "raw"


def cache_dir(root: Path | None = None) -> Path:
    return (root or data_dir()) / "cache"


def manifest_path(root: Path | None = None) -> Path:
    return (root or data_dir()) / "download-manifest.json"


def sha256_file(path: Path, *, chunk_size: int = 1 << 20) -> str:
    digest = hashlib.sha256()
    with Path(path).open("rb") as handle:
        while True:
            chunk = handle.read(chunk_size)
            if not chunk:
                break
            digest.update(chunk)
    return digest.hexdigest()


def verify_file(path: Path, spec: FileSpec) -> tuple[bool, str]:
    """サイズと SHA-256 を確認する。戻り値は `(ok, 理由)`。"""
    path = Path(path)
    if not path.is_file():
        return False, f"missing: {path}"
    actual_size = path.stat().st_size
    if actual_size != spec.size:
        return False, f"size mismatch: {actual_size} != {spec.size}"
    actual_sha = sha256_file(path)
    if actual_sha != spec.sha256:
        return False, f"sha256 mismatch: {actual_sha} != {spec.sha256}"
    return True, "ok"


def _download_to(url: str, dest: Path, *, retries: int, timeout: float) -> None:
    """一時ファイルに落としてから置き換える（途中で壊れたものを残さない）。"""
    dest.parent.mkdir(parents=True, exist_ok=True)
    last_error: Exception | None = None
    for attempt in range(1, retries + 1):
        tmp_fd, tmp_name = tempfile.mkstemp(dir=dest.parent, prefix=dest.name + ".")
        tmp_path = Path(tmp_name)
        try:
            with os.fdopen(tmp_fd, "wb") as out:
                request = urllib.request.Request(url, headers={"User-Agent": "esci-bench"})
                with urllib.request.urlopen(request, timeout=timeout) as response:
                    while True:
                        chunk = response.read(1 << 20)
                        if not chunk:
                            break
                        out.write(chunk)
            tmp_path.replace(dest)
            return
        except (OSError, urllib.error.URLError) as exc:  # pragma: no cover - 通信依存
            last_error = exc
            tmp_path.unlink(missing_ok=True)
            if attempt == retries:
                raise DownloadError(
                    f"failed to download {url} after {retries} attempts: {exc}"
                ) from exc
    raise DownloadError(f"failed to download {url}: {last_error}")  # pragma: no cover


def ensure_files(
    root: Path | None = None,
    *,
    force: bool = False,
    keys: list[str] | None = None,
    retries: int = 3,
    timeout: float = 120.0,
    log: Callable[[str], None] | None = print,
    fetcher: Callable[[str, Path], None] | None = None,
) -> dict[str, Any]:
    """固定 commit のファイルを用意し、検証結果と manifest を返す。

    `fetcher` はテストで差し替えるためのフック（url, dest）-> None。
    """
    root = root or data_dir()
    directory = raw_dir(root)
    directory.mkdir(parents=True, exist_ok=True)

    selected = keys or list(FILES)
    fetch = fetcher or (lambda url, dest: _download_to(url, dest, retries=retries, timeout=timeout))

    entries: dict[str, Any] = {}
    for key in selected:
        spec = FILES[key]
        dest = directory / spec.name
        ok, reason = verify_file(dest, spec)
        if force or not ok:
            if log:
                log(f"[esci-download] fetch {spec.name} ({spec.size} bytes)")
            fetch(spec.url, dest)
            ok, reason = verify_file(dest, spec)
        if not ok:
            raise DownloadError(f"{spec.name}: {reason}")
        if log:
            log(f"[esci-download] ok {spec.name} sha256={spec.sha256}")
        entries[key] = {
            "key": key,
            "name": spec.name,
            "source": spec.url,
            "sha256": spec.sha256,
            "size": spec.size,
            "kind": spec.kind,
        }

    manifest = {
        "schema_version": 1,
        "upstream_repo": f"https://github.com/{UPSTREAM_REPO}",
        "upstream_commit": PINNED_COMMIT,
        "license": "Apache-2.0",
        "files": entries,
    }
    path = manifest_path(root)
    existing: dict[str, Any] = {}
    if path.is_file():
        try:
            existing = json.loads(path.read_text(encoding="utf-8"))
        except ValueError:
            existing = {}
    merged_files = dict(existing.get("files", {})) if isinstance(existing.get("files"), dict) else {}
    merged_files.update(entries)
    manifest["files"] = {k: merged_files[k] for k in sorted(merged_files)}
    path.write_text(json.dumps(manifest, ensure_ascii=False, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    return manifest


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="ESCI 上流データの取得と検証")
    parser.add_argument("--force", action="store_true", help="既存ファイルも取り直す")
    parser.add_argument("--verify-only", action="store_true", help="取得せず検証だけ行う")
    parser.add_argument("--quiet", action="store_true")
    args = parser.parse_args(argv)

    log = None if args.quiet else (lambda message: print(message, flush=True))
    try:
        if args.verify_only:
            root = data_dir()
            bad = []
            for key, spec in FILES.items():
                ok, reason = verify_file(raw_dir(root) / spec.name, spec)
                if not ok:
                    bad.append(f"{spec.name}: {reason}")
            if bad:
                for line in bad:
                    print(line, file=sys.stderr)
                return 1
            if log:
                log("all files verified")
            return 0
        manifest = ensure_files(force=args.force, log=log)
    except DownloadError as exc:
        print(str(exc), file=sys.stderr)
        return 1
    if log:
        log(f"manifest: {manifest_path()}")
        for key, entry in manifest["files"].items():
            log(f"  {key}: {entry['name']} sha256={entry['sha256']} size={entry['size']}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
