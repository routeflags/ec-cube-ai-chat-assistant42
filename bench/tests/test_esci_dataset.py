from __future__ import annotations

import hashlib
import json
from pathlib import Path

import pytest

from esci import dataset, download

from esci_helpers import real_data_available, write_synthetic_dataset


class TestProductCode:
    def test_roundtrip(self):
        code = dataset.product_code("B000TEST01")
        assert code == "ESCI-JP-B000TEST01"
        assert dataset.product_id_from_code(code) == "B000TEST01"

    def test_case_is_preserved(self):
        code = dataset.product_code("b000AbC")
        assert code == "ESCI-JP-b000AbC"
        assert dataset.product_id_from_code(code) == "b000AbC"

    @pytest.mark.parametrize("bad", ["", "has space", "tab\tid", None])
    def test_invalid_product_id_raises(self, bad):
        with pytest.raises(ValueError):
            dataset.product_code(bad)  # type: ignore[arg-type]

    def test_too_long_raises(self):
        with pytest.raises(ValueError):
            dataset.product_code("x" * 250)

    def test_non_esci_code_raises(self):
        with pytest.raises(ValueError):
            dataset.product_id_from_code("BENCH-IN-STOCK")


class TestSyntheticDataset:
    def test_filters_locale_version_split(self, tmp_path: Path):
        write_synthetic_dataset(tmp_path)
        queries, stats = dataset.build_dataset("test", root=tmp_path)
        assert sorted(queries) == ["q1", "q2"]
        assert sorted(queries["q1"].candidates) == ["p1", "p2", "p3", "p4"]
        assert stats.judgements == 6
        assert stats.missing_products == 0
        assert stats.duplicate_pairs == 0
        assert stats.label_counts == {"C": 1, "E": 2, "I": 2, "S": 1}

    def test_train_split_isolated(self, tmp_path: Path):
        write_synthetic_dataset(tmp_path)
        queries, stats = dataset.build_dataset("train", root=tmp_path)
        assert sorted(queries) == ["q3"]
        assert stats.judgements == 3

    def test_candidate_text_comes_from_products(self, tmp_path: Path):
        write_synthetic_dataset(tmp_path)
        queries, _ = dataset.build_dataset("test", root=tmp_path)
        p1 = queries["q1"].candidates["p1"]
        assert p1.title == "ワイヤレスイヤホン Bluetooth"
        assert p1.brand == "BrandA"
        assert p1.color == "ブラック"

    def test_duplicate_pairs_are_counted_and_deduped(self, tmp_path: Path):
        import pyarrow as pa
        import pyarrow.parquet as pq

        write_synthetic_dataset(tmp_path)
        raw = tmp_path / "raw" / "shopping_queries_dataset_examples.parquet"
        table = pq.read_table(raw)
        dup = table.slice(0, 1)
        pq.write_table(pa.concat_tables([table, dup]), raw)
        queries, stats = dataset.build_dataset("test", root=tmp_path)
        assert stats.duplicate_pairs == 1
        assert len(queries["q1"].candidates) == 4

    def test_missing_product_row_is_counted(self, tmp_path: Path):
        write_synthetic_dataset(tmp_path)
        raw = tmp_path / "raw" / "shopping_queries_dataset_products.parquet"
        import pyarrow.parquet as pq

        table = pq.read_table(raw)
        keep = [pid for pid in table["product_id"].to_pylist() if pid != "p1"]
        pq.write_table(table.filter([x in keep for x in table["product_id"].to_pylist()]), raw)
        # キャッシュの stamp は変わらないが、raw を差し替えたのでキャッシュを作り直す
        for path in (tmp_path / "cache").glob("*"):
            path.unlink()
        queries, stats = dataset.build_dataset("test", root=tmp_path)
        assert stats.missing_products == 1
        assert "p1" in queries["q1"].candidates
        assert queries["q1"].candidates["p1"].has_product_row is False

    def test_invalid_label_raises(self, tmp_path: Path):
        write_synthetic_dataset(tmp_path)
        raw = tmp_path / "raw" / "shopping_queries_dataset_examples.parquet"
        import pyarrow as pa
        import pyarrow.parquet as pq

        table = pq.read_table(raw)
        rows = table.to_pylist()
        rows[0]["esci_label"] = "X"
        pq.write_table(pa.Table.from_pylist(rows, schema=table.schema), raw)
        with pytest.raises(dataset.DatasetError):
            dataset.build_dataset("test", root=tmp_path)

    def test_missing_raw_files_raise(self, tmp_path: Path):
        with pytest.raises(dataset.DatasetError):
            dataset.build_dataset("test", root=tmp_path)


class TestSelection:
    def test_select_queries_is_deterministic_and_order_independent(self):
        ids = [f"q{i:04d}" for i in range(500)]
        first = dataset.select_queries(ids, 100, seed=300)
        second = dataset.select_queries(list(reversed(ids)), 100, seed=300)
        assert first == second
        assert len(first) == 100
        assert first == sorted(first)

    def test_different_seed_changes_selection(self):
        ids = [f"q{i:04d}" for i in range(500)]
        assert dataset.select_queries(ids, 100, seed=300) != dataset.select_queries(ids, 100, seed=301)

    def test_count_larger_than_population_returns_all(self):
        ids = ["a", "b"]
        assert dataset.select_queries(ids, 10, seed=300) == ["a", "b"]

    def test_select_smoke_5_train_queries_is_stable(self):
        ids = [f"{100000 + i}" for i in range(7284)]
        selected = dataset.select_queries(ids, 5, seed=300)
        assert selected == ["102597", "102761", "103162", "105660", "106834"]

    def test_candidate_order_is_label_independent_and_deterministic(self):
        ids = ["p1", "p2", "p3", "p4"]
        first = dataset.assign_candidate_order("q1", ids, seed=0)
        second = dataset.assign_candidate_order("q1", list(reversed(ids)), seed=0)
        assert first == second
        assert sorted(first) == ids
        # seed が違えば順も変わる
        assert first != dataset.assign_candidate_order("q1", ids, seed=1) or len(ids) < 3


class TestManifest:
    def test_manifest_contains_reproducibility_fields(self, tmp_path: Path):
        write_synthetic_dataset(tmp_path)
        queries, stats = dataset.build_dataset("test", root=tmp_path)
        manifest = dataset.build_manifest(
            "test",
            query_ids=["q1", "q2"],
            seed=300,
            queries=queries,
            stats=stats,
            schemes=__import__("esci.scoring", fromlist=["SCHEMES"]).SCHEMES,
            download_manifest={"upstream_commit": download.PINNED_COMMIT},
        )
        assert manifest["upstream_commit"] == download.PINNED_COMMIT
        assert manifest["query_ids"] == ["q1", "q2"]
        assert sorted(manifest["candidate_sets"]["q1"]) == ["p1", "p2", "p3", "p4"]
        assert set(manifest["schemes"]) == {"esci_repo_ndcg", "esci_challenge_ndcg"}
        assert manifest["schemes"]["esci_repo_ndcg"]["gains"]["C"] == 0.1
        assert dataset.manifest_sha256(manifest) == dataset.manifest_sha256(manifest)

    def test_candidate_order_differs_from_sorted_ids(self):
        order = dataset.assign_candidate_order("q1", [f"p{i}" for i in range(40)], seed=300)
        assert order != sorted(order)


class TestDownload:
    def test_verify_file_detects_mismatch(self, tmp_path: Path):
        path = tmp_path / "x.bin"
        path.write_bytes(b"abc")
        spec = download.FileSpec(
            key="x",
            name="x.bin",
            url="https://example.invalid/x",
            sha256=hashlib.sha256(b"abc").hexdigest(),
            size=3,
            kind="bin",
        )
        assert download.verify_file(path, spec) == (True, "ok")
        wrong = download.FileSpec(**{**spec.__dict__, "sha256": "0" * 64})
        ok, reason = download.verify_file(path, wrong)
        assert ok is False and "sha256" in reason

    def test_ensure_files_is_idempotent_and_verifies(self, tmp_path: Path):
        payload = b"hello esci"
        digest = hashlib.sha256(payload).hexdigest()
        spec = download.FileSpec(
            key="min",
            name="min.parquet",
            url="https://example.invalid/min.parquet",
            sha256=digest,
            size=len(payload),
            kind="parquet",
        )
        calls: list[str] = []

        def fetcher(url, dest):
            calls.append(url)
            Path(dest).write_bytes(payload)

        original = dict(download.FILES)
        download.FILES.clear()
        download.FILES["min"] = spec
        try:
            first = download.ensure_files(tmp_path, fetcher=fetcher, log=None)
            second = download.ensure_files(tmp_path, fetcher=fetcher, log=None)
        finally:
            download.FILES.clear()
            download.FILES.update(original)
        assert calls == [spec.url]  # 2 回目は取得しない
        assert first["files"]["min"]["sha256"] == digest
        assert second["files"]["min"]["sha256"] == digest
        manifest = json.loads(download.manifest_path(tmp_path).read_text(encoding="utf-8"))
        assert manifest["upstream_commit"] == download.PINNED_COMMIT

    def test_ensure_files_raises_on_hash_mismatch(self, tmp_path: Path):
        spec = download.FileSpec(
            key="bad",
            name="bad.bin",
            url="https://example.invalid/bad",
            sha256="0" * 64,
            size=3,
            kind="bin",
        )
        original = dict(download.FILES)
        download.FILES.clear()
        download.FILES["bad"] = spec
        try:
            with pytest.raises(download.DownloadError):
                download.ensure_files(tmp_path, fetcher=lambda url, dest: Path(dest).write_bytes(b"abc"), log=None)
        finally:
            download.FILES.clear()
            download.FILES.update(original)


@pytest.mark.skipif(not real_data_available(), reason="ESCI raw data not downloaded (`make bench-esci-data`)")
class TestRealData:
    def test_jp_test_and_train_counts_match_upstream(self):
        for split, expected in dataset.EXPECTED_COUNTS.items():
            queries, stats = dataset.build_dataset(split)
            assert stats.queries == expected["queries"]
            assert stats.judgements == expected["judgements"]
            assert stats.missing_products == 0
            assert stats.duplicate_pairs == 0
            assert stats.invalid_labels == 0

    def test_s3_selection_is_fixed(self):
        queries, _ = dataset.build_dataset("test")
        selected = dataset.select_queries(queries, 100, seed=300)
        assert len(selected) == 100
        assert selected[:3] == ["10191", "114533", "116117"]
        assert selected[-3:] == ["85443", "8639", "93600"]
        assert selected == dataset.select_queries(list(reversed(list(queries))), 100, seed=300)
        digest = hashlib.sha256(",".join(selected).encode()).hexdigest()
        assert digest == "cf32592a6e43536a60909e4acbe339fdbf605ee49e800e96ac5c9c224e1edac5"
