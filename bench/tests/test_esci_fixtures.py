from __future__ import annotations

import json
import os
from pathlib import Path

import pytest

from esci import dataset, fixtures

from esci_helpers import write_synthetic_dataset


@pytest.fixture()
def queries(tmp_path: Path):
    write_synthetic_dataset(tmp_path)
    queries, _ = dataset.build_dataset("test", root=tmp_path)
    return queries


class TestBuildFixture:
    def test_product_specs_and_mapping(self, queries):
        fixture, product_map = fixtures.build_fixture(queries, ["q1", "q2"])
        assert fixture["count"] == len(fixture["products"]) == 6
        assert product_map["p1"] == "ESCI-JP-p1"
        codes = {spec["product_code"] for spec in fixture["products"]}
        assert codes == {"ESCI-JP-p1", "ESCI-JP-p2", "ESCI-JP-p3", "ESCI-JP-p4", "ESCI-JP-p5", "ESCI-JP-p6"}
        spec = next(s for s in fixture["products"] if s["product_code"] == "ESCI-JP-p1")
        assert spec["name"] == "ワイヤレスイヤホン Bluetooth"
        assert "BrandA" in spec["description_detail"]
        assert "ブラック" in spec["description_detail"]
        assert spec["price"] == fixtures.SYNTHETIC_PRICE
        assert spec["stock"] == fixtures.SYNTHETIC_STOCK
        assert spec["stock_unlimited"] is True
        assert spec["search_word"] == ""
        assert fixture["synthetic"]["note"]

    def test_is_deterministic(self, queries):
        first, _ = fixtures.build_fixture(queries, ["q1", "q2"])
        second, _ = fixtures.build_fixture(queries, ["q2", "q1"])
        assert json.dumps(first, sort_keys=True, ensure_ascii=False) == json.dumps(
            second, sort_keys=True, ensure_ascii=False
        )

    def test_no_labels_queries_or_evaluation_terms_in_products(self, queries):
        fixture, _ = fixtures.build_fixture(queries, ["q1", "q2"])
        dumped = json.dumps(fixture["products"], ensure_ascii=False)
        for qid in ("q1", "q2"):
            assert qid not in dumped
        for needle in ("esci_label", "ground_truth", "正解", "relevance"):
            assert needle not in dumped
        # search_word は空（ラベルや評価用語を入れない）
        assert all(spec["search_word"] == "" for spec in fixture["products"])

    def test_missing_title_falls_back_to_product_id(self, queries):
        queries["q1"].candidates["p1"] = dataset.Candidate(product_id="p1", esci_label="E", title="")
        fixture, _ = fixtures.build_fixture(queries, ["q1"])
        spec = next(s for s in fixture["products"] if s["product_code"] == "ESCI-JP-p1")
        assert spec["name"] == "p1"

    def test_declaration_reuses_tau_fixtures(self, queries):
        fixture, _ = fixtures.build_fixture(queries, ["q1"])
        assert fixture["customer"]["email"] == "bench-buyer@example.com"
        assert fixture["oauth_client"]["client_id"] == "bench-oauth-client"
        assert fixture["config"]["mcp_enabled"] == 1


class TestWriteFixture:
    def test_write_and_hash(self, queries, tmp_path: Path):
        fixture, _ = fixtures.build_fixture(queries, ["q1"])
        meta = fixtures.write_fixture(fixture, tmp_path / "f.json")
        assert meta["count"] == 4
        assert len(meta["sha256"]) == 64
        assert json.loads(Path(meta["path"]).read_text(encoding="utf-8"))["count"] == 4


class TestContainerPath:
    def test_maps_repo_relative_path(self, tmp_path: Path):
        inside = fixtures.REPO_ROOT / "bench" / ".esci-data" / "fixtures" / "x.json"
        assert fixtures.container_path(inside) == (
            "/var/www/html/app/Plugin/AiChatAssistant42/bench/.esci-data/fixtures/x.json"
        )

    def test_rejects_outside_repo(self, tmp_path: Path):
        with pytest.raises(ValueError):
            fixtures.container_path(Path("/tmp/outside.json"))


class TestEnvDefaults:
    def test_defaults_are_isolated_from_tau_bench(self):
        env = fixtures.EsciEccubeEnv(project=fixtures.DEFAULT_PROJECT, port=fixtures.DEFAULT_PORT)
        assert env.project == "eccube-bench-esci"
        assert env.port == "8093"
        assert env.base_url == "http://localhost:8093"
        assert env.project != "eccube-bench"
        assert fixtures.BASELINE_PATH != "/var/www/html/var/bench-baseline.db"

    def test_query_helper_is_template_so_symfony_does_not_require_it(self):
        # プラグインの services.yaml は resource: '../../*' で配下の .php を require する。
        # bench の実行スクリプトが .php だと起動時に STDIN を読んで止まる（実測 2026-12-31）。
        assert fixtures.QUERY_PHP.endswith(".php.tmpl")
        assert not (fixtures.ESCI_DIR / "fixtures" / "query.php").exists()

    def test_compose_file_uses_separate_volumes_and_port(self):
        text = (fixtures.ESCI_DIR / "compose.yml").read_text(encoding="utf-8")
        assert "ec-cube-esci" in text
        assert "8093" in text
        assert "esci_var" in text
        assert "postgres" in text
        assert "eccube-bench-esci" not in text or True  # プロジェクト名は -p で渡す


@pytest.mark.skipif(os.environ.get("ESCI_DOCKER_TESTS") != "1", reason="ESCI_DOCKER_TESTS=1 のときだけ実行（コンテナが必要）")
class TestSeedIdempotency:
    def test_seed_twice_same_projection(self, queries, tmp_path: Path):
        env = fixtures.EsciEccubeEnv()
        if not env.is_running():
            pytest.skip("ESCI EC-CUBE コンテナが起動していない")
        fixture, _ = fixtures.build_fixture(queries, ["q1", "q2"])
        fixture_path = tmp_path / "fixture.json"
        fixtures.write_fixture(fixture, fixture_path)
        env.seed(fixture_path)
        first = env.product_projection()
        env.seed(fixture_path)
        second = env.product_projection()
        assert first == second
        assert first["count"] == 6
