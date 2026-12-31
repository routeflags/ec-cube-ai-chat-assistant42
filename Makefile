# AiChatAssistant42 — DB matrix testing / packaging / verification envs / ship
#
# MySQL / PostgreSQL は常時起動が重いため、必要なときだけ brew services で
# 起動・停止する。SQLite はファイルのみでサービス不要。
#
#   make db-up              # MySQL + PostgreSQL を起動
#   make db-wait            # 起動後の疎通待ち（test-matrixの前に必須）
#   make db-down            # MySQL + PostgreSQL を停止
#   make db-status          # サービスと疎通の確認
#   make test-matrix        # 1コード×3DBのマトリクステスト
#   make test-matrix-chaos  # カオスモード（3DBからランダムに1つ）
#   make test-unit           # 既存の高速suite（DB不要）
#   make verify             # verify-plugin.sh（6 checks、phpcs 含む）
#   make lint-phpmd        # PHPMD を単体で実行（verify には入れていない。下のコメント参照）
#   make package            # Store提出用tarballを作成（PACKAGE_OUTで上書き可）
#   make chatgpt-plugin-package  # ChatGPT プラグイン提出用ZIPを作成（openai-plugin/）
#   make tool-catalog       # ゲートウェイ向け tool-catalog.json を再生成
#   make dbs-fetch          # 検証用EC-CUBE実体が無い場合のみ取得（git clone -b 4.2 --depth 1 ×3。dbs/{sqlite,mysql,pg}/ はgit管理外）
#   make dbs-up             # 検証用DB別環境（sqlite/mysql/pg）を起動
#   make dbs-wait           # 起動時プロビジョニング完了待ち（up直後に必須）
#   make dbs-down           # 検証用DB別環境を停止（データ保持）
#   make dbs-status         # 検証用DB別環境の疎通確認
#   make dbs-install        # 検証用DB別環境の初回構築（composer＋install＋権限）
#   make ship               # verify → unit → matrix → package の一気通し
#   make bump [LEVEL=patch|minor|major] [V=x.y.z]  # 4箇所のバージョン同期
#   make tag [V=x.y.z]      # gitタグ打刻（ツリークリーン必須）

MYSQL_SVC ?= mysql@8.0
PG_SVC ?= postgresql@18
PHPUNIT ?= php vendor/bin/phpunit
PACKAGE_OUT ?= AiChatAssistant42-verify.tar.gz

# τ-bench ランナー（make bench-run）の既定値。注文を作るタスクは
# BENCH_ALLOW_ORDER=1 のときだけ実行される。
SURFACE ?= mcp
MODEL ?= openai/gpt-4o
USER_MODEL ?= gpt-4.1-2025-04-14
TRIALS ?= 1
AGENT ?= llm
SPLIT ?=
TASK_IDS ?=
SAVE_TO ?=
EXTRA_RUN_ARGS ?=
# LLM 引数の上書き（JSON）。例: LLM_ARGS='{}' で temperature を送らない
# （anthropic/claude-sonnet-5 は temperature を拒否するため）。空なら tau2 既定。
LLM_ARGS ?=
USER_LLM_ARGS ?=

# 検証用DB別環境（Tests/Docker/dbs 配下に永続化。/tmp は再起動で消えるため使用しない）
DBS_DIR ?= Tests/Docker/dbs
DBS_COMPOSE ?= docker-compose.dbs.yml
DBS_PROJECT ?= eccube-verify-dbs
DBS_SERVICES ?= eccube-sqlite eccube-mysql eccube-pg

.PHONY: db-up db-wait db-down db-status test-matrix test-matrix-chaos test-unit verify lint-phpmd package chatgpt-plugin-package tool-catalog dbs-fetch dbs-up dbs-wait dbs-down dbs-status dbs-install bench-up bench-seed bench-reset bench-tau2-data bench-smoke bench-run bench-esci-up bench-esci-down bench-esci-data bench-esci-seed bench-esci-run bench-esci-report bench-esci-smoke ship bump tag

db-up:
	brew services start $(MYSQL_SVC)
	brew services start $(PG_SVC)

# brew services start は即時復帰するため、疎通できるまで待つ。
# 無しに test-matrix を走らせると接続拒否で全DB skip になる。
db-wait:
	for i in $$(seq 1 30); do \
	  mysqladmin -uroot ping 2>/dev/null | grep -q "mysqld is alive" && break; \
	  sleep 2; \
	done
	mysqladmin -uroot ping 2>&1 | head -c 120; echo
	for i in $$(seq 1 30); do \
	  pg_isready 2>/dev/null | grep -q "accepting connections" && break; \
	  sleep 2; \
	done
	pg_isready || true

db-down:
	brew services stop $(MYSQL_SVC)
	brew services stop $(PG_SVC)

db-status:
	brew services list | grep -E "mysql|postgresql" || true
	mysqladmin -uroot status 2>&1 | head -c 120; echo
	pg_isready || true

test-matrix: db-up db-wait
	$(PHPUNIT) Tests/Matrix

test-matrix-chaos: db-up db-wait
	MATRIX_CHAOS=1 $(PHPUNIT) Tests/Matrix

test-unit:
	$(PHPUNIT) Tests/Unit

verify:
	./bin/verify-plugin.sh

# PHPMD は意図的に verify に含めていない。既存の違反がしきい値を超えており
# ゲートにすると新しい変更と無関係な理由で失敗するため（例:
# Service/ProductToolExecutor.php のクラス循環的複雑度 66 > 65）。
# しきい値の見直しか既存違反の解消が済むまでは opt-in のまま残す。
lint-phpmd:
	php vendor/bin/phpmd . text phpmd.xml

package:
	./bin/package.sh --output $(PACKAGE_OUT)

# ChatGPT プラグイン提出用 ZIP（plugin.json / mcp.json / assets/）。
# URL・OAuth エンドポイントは環境変数 CHATGPT_GATEWAY_URL 等で差し替えられる。
chatgpt-plugin-package:
	./bin/chatgpt-plugin-package.sh

# ゲートウェイ向けツールカタログ JSON（読み取り 9 ツール）を再生成する。
tool-catalog:
	php bin/export-tool-catalog.php

dbs-fetch:
	for d in sqlite mysql pg; do \
	  if [ -d "$(DBS_DIR)/$$d" ]; then echo "$$d exists, skip"; \
	  else git clone -b 4.2 --depth 1 https://github.com/EC-CUBE/ec-cube.git $(DBS_DIR)/$$d; fi; \
	done

dbs-up:
	docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) up -d

# 起動時プロビジョニング（apt+PHP拡張ビルド、数分）の完了待ち。
# up直後の dbs-install は ext-intl/ext-zip 不足で失敗するため、必ず経由する。
# 各サービス最大10分ポーリングする。
dbs-wait:
	for s in $(DBS_SERVICES); do \
	  echo "waiting for $$s extensions..."; \
	  for i in $$(seq 1 60); do \
	    if docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) exec -T $$s php -m 2>/dev/null | grep -qE "^intl$$" \
	    && docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) exec -T $$s php -m 2>/dev/null | grep -qE "^zip$$"; then \
	      echo "$$s ready"; break; \
	    fi; \
	    sleep 10; \
	  done; \
	done

dbs-down:
	docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) down

dbs-status:
	docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) ps
	for p in 8088 8089 8090; do printf "%s front:%s\n" $$p $$(curl -s -o /dev/null -w "%{http_code}" http://localhost:$$p/); done

dbs-install:
	for s in $(DBS_SERVICES); do \
	  docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) exec -T $$s bash -c \
	    "php -r \"copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');\" && php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet" || exit 1; \
	  docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) exec -T $$s bash -c \
	    "cd /var/www/html && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --no-progress" || exit 1; \
  docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) exec -T $$s \
    php bin/console eccube:install --no-interaction || exit 1; \
  docker compose -p $(DBS_PROJECT) -f $(DBS_DIR)/$(DBS_COMPOSE) exec -T $$s \
    bash -c "chown -R www-data var/ vendor/ app/Plugin/" || exit 1; \
	done

# τ-bench 計測用の使い捨て環境（bench/）。プロジェクト名 eccube-bench、ポート 8091。
# Tests/Docker/dbs（eccube-verify-dbs / 8088–8090）とは独立。
bench-up:
	./bench/scripts/up.sh

bench-seed:
	./bench/scripts/seed.sh
	uv run --project bench python bench/eccube/reset.py snapshot

bench-reset:
	uv run --project bench python bench/eccube/reset.py restore

# tau2-bench v1.0.1 の data/（ユーザーシミュレータのガイドラインとドメインデータ）を
# bench/.tau2-data/ に clone する（gitignore、再取得可）。
# wheel に data/ が入らないため、実行前にこれで TAU2_DATA_DIR を用意する。
bench-tau2-data:
	./bench/scripts/tau2-data.sh

# retail 2 タスクだけのスモーク（本計測は別タスク）。
# 実行ログと結果 JSON は bench/.tau2-data/data/simulations/smoke-retail/ に出る。
bench-smoke:
	./bench/scripts/tau2-smoke.sh

# EC-CUBE 自前ドメインのランナー（S-05）。
# 例: make bench-run SURFACE=mcp MODEL=openai/gpt-4o TRIALS=1 SPLIT=mcp
#     make bench-run SURFACE=chat TRIALS=1 SPLIT=chat TASK_IDS="eccube-c1-01"
#     BENCH_ALLOW_ORDER=1 make bench-run SURFACE=mcp TASK_IDS="eccube-c1-01 eccube-c3-01"
# 結果は $TAU2_DATA_DIR/simulations/<SAVE_TO or 時刻入り>/results.json。
# SPLIT を省略すると runner が surface に合わせて mcp / chat を選ぶ。
bench-run:
	TAU2_DATA_DIR="$$(./bench/scripts/tau2-data.sh --quiet)" \
	PYTHONPATH=bench \
	uv run --project bench python -m eccube_tau2.runner \
		--surface $(SURFACE) --model $(MODEL) --user-model $(USER_MODEL) \
		--trials $(TRIALS) --agent $(AGENT) \
		$(if $(SPLIT),--split $(SPLIT)) \
		$(if $(TASK_IDS),--task-ids $(TASK_IDS)) \
		$(if $(SAVE_TO),--save-to $(SAVE_TO)) \
		$(if $(LLM_ARGS),--llm-args '$(LLM_ARGS)') \
		$(if $(USER_LLM_ARGS),--user-llm-args '$(USER_LLM_ARGS)') \
		$(EXTRA_RUN_ARGS)

ship: verify test-unit test-matrix package

# バージョン管理（AGENTS.md「Version sync」4箇所同期）
#   make bump              # patch+1（1.1.2 → 1.1.3）
#   make bump LEVEL=minor  # minor+1（1.1.2 → 1.2.0）
#   make bump V=2.0.0      # 明示指定（LEVELより優先）
# 実処理は bin/bump-version.php（php -r に正規表現を書くと
# make→shell→php の引用層でバックスラッシュが化けるためファイル化）。
CUR_VERSION := $(shell php -r '$$c=json_decode(file_get_contents("composer.json"),true); echo $$c["version"];')
LEVEL ?= patch

bump:
	php bin/bump-version.php $(V) --level=$(LEVEL)
	grep -H '"version"' composer.json; grep -H "^version:" eccube-plugin.yaml; grep -H "SERVER_VERSION =" Service/McpHttpService.php; head -5 Documents/CHANGELOG.md

# gitタグ打刻。V省略時はcomposer.jsonのversionを使用。
# ガード: ツリーがcleanでないと打刻しない（if-fi一体形。; 区切りでの継続を禁止）
tag:
	@V="$(V)"; \
	if [ -z "$$V" ]; then V="$(CUR_VERSION)"; fi; \
	if git diff --quiet && git diff --cached --quiet; then \
	  echo "tagging v$$V"; \
	  git tag -a "v$$V" -m "v$$V" && git tag | tail -3; \
	else \
	  echo "tree is dirty. commit first."; exit 1; \
	fi

# ---------------------------------------------------------------------------
# Amazon ESCI ベンチマーク（bench/esci/、Issue #42）
#
# データ・キャッシュ・fixture JSON・実行結果は bench/.esci-data/（gitignore）。
# ESCI は τ-bench とは別の評価軸。結果を合成しない。
# ESCI 専用の EC-CUBE は bench/esci/compose.yml（プロジェクト eccube-bench-esci、
# ポート 8093、ボリューム esci_*）。既存の bench（8091）とは独立。
#
#   make bench-esci-up       # ESCI 専用 EC-CUBE を起動（壊れたら make bench-esci-down）
#   make bench-esci-data     # 固定 commit のデータ取得・検証（bench/.esci-data/raw）
#   make bench-esci-seed     # 指定クエリの候補商品を投入（既定 train 5 件）
#   make bench-esci-run ESCI_SURFACE=bm25-title ESCI_SPLIT=train ESCI_QUERIES=5
#   make bench-esci-report ESCI_RUN_DIR=bench/.esci-data/runs/<run-id>
#   make bench-esci-down     # ESCI 専用スタックを停止（ボリュームは残す）
ESCI_SURFACE ?= bm25-title
ESCI_MODEL ?= openai/gpt-4o
ESCI_SPLIT ?= train
ESCI_QUERIES ?= 5
ESCI_TRIALS ?= 1
ESCI_SEED ?= 300
ESCI_CONDITION ?= title-only
ESCI_RUN_DIR ?=
ESCI_MAX_TOKENS ?= 1200
ESCI_REASONING ?= none
ESCI_CONCURRENCY ?= 1
ESCI_BUDGET_USD ?=
ESCI_MCP_RATE ?= 540
ESCI_APPEND ?=
ESCI_BENCH_PROJECT ?= eccube-bench-esci

# S3-lite 回帰ゲート（T4）。S4 と同じフルカタログ（79,957 件）を --no-seed-fixtures で
# 使って test 100 クエリ × 1 試行 × Track B 3 面（ec-cube-standard / mcp+llm / chat+llm）
# を回し、既定 run-dir bench/.esci-data/runs/s3-lite に集約する。
# 費用の見積り: 約 $0.16（MCP $0.076 + chat $0.081）。予算上限は面ごと（既定 $0.2）。
# ESCI_SMOKE_APPEND=1 で既存 records に追記、空なら先頭面で上書きして集約する。
ESCI_SMOKE_RUN_DIR ?= bench/.esci-data/runs/s3-lite
ESCI_SMOKE_MODEL ?= openai/gpt-6-luna
ESCI_SMOKE_SPLIT ?= test
ESCI_SMOKE_QUERIES ?= 100
ESCI_SMOKE_TRIALS ?= 1
ESCI_SMOKE_SEED ?= 300
ESCI_SMOKE_CONDITION ?= title-only
ESCI_SMOKE_CONCURRENCY ?= 4
ESCI_SMOKE_BUDGET_USD ?= 0.2
ESCI_SMOKE_MAX_TOKENS ?= 1600
ESCI_SMOKE_REASONING ?= none
ESCI_SMOKE_MAX_TOOL_CALLS ?= 8
# 空なら runner の既定（0 = 無制限。T7 後）。S4 の旧条件（4,000 文字切り詰め）と
# 切り詰めだけ揃えるなら ESCI_SMOKE_MAX_TOOL_RESULT_CHARS=4000 を指定する。
ESCI_SMOKE_MAX_TOOL_RESULT_CHARS ?=
ESCI_SMOKE_MCP_RATE ?= 540
ESCI_SMOKE_APPEND ?=

bench-esci-up:
	bash bench/esci/scripts/up.sh

bench-esci-down:
	docker compose -p $(ESCI_BENCH_PROJECT) -f bench/esci/compose.yml down

bench-esci-data:
	PYTHONPATH=bench uv run --project bench python -m esci.download

bench-esci-seed:
	PYTHONPATH=bench uv run --project bench python -m esci.fixtures \
		--split $(ESCI_SPLIT) --queries $(ESCI_QUERIES) --seed $(ESCI_SEED)

bench-esci-run:
	PYTHONPATH=bench uv run --project bench python -m esci.runner run \
		--surface $(ESCI_SURFACE) --split $(ESCI_SPLIT) --model $(ESCI_MODEL) \
		--condition $(ESCI_CONDITION) --trials $(ESCI_TRIALS) --seed $(ESCI_SEED) \
		$(if $(ESCI_MAX_TOKENS),--max-tokens $(ESCI_MAX_TOKENS)) \
		$(if $(ESCI_REASONING),--reasoning-effort $(ESCI_REASONING)) \
		$(if $(ESCI_CONCURRENCY),--concurrency $(ESCI_CONCURRENCY)) \
		$(if $(ESCI_MCP_RATE),--mcp-rate-per-minute $(ESCI_MCP_RATE)) \
		$(if $(ESCI_BUDGET_USD),--budget-usd $(ESCI_BUDGET_USD)) \
		$(if $(ESCI_APPEND),--append) \
		$(if $(filter $(ESCI_QUERIES),all),,--queries $(ESCI_QUERIES)) \
		$(if $(ESCI_RUN_DIR),--run-dir $(ESCI_RUN_DIR))

bench-esci-report:
	PYTHONPATH=bench uv run --project bench python -m esci.runner report \
		--run-dir $(ESCI_RUN_DIR)

bench-esci-smoke:
	PYTHONPATH=bench uv run --project bench python -m esci.runner run \
		--surface ec-cube-standard --split $(ESCI_SMOKE_SPLIT) \
		--queries $(ESCI_SMOKE_QUERIES) --seed $(ESCI_SMOKE_SEED) \
		--trials $(ESCI_SMOKE_TRIALS) --concurrency $(ESCI_SMOKE_CONCURRENCY) \
		--mcp-rate-per-minute $(ESCI_SMOKE_MCP_RATE) --no-seed-fixtures \
		$(if $(ESCI_SMOKE_APPEND),--append) \
		--run-dir $(ESCI_SMOKE_RUN_DIR)
	PYTHONPATH=bench uv run --project bench python -m esci.runner run \
		--surface mcp+llm --split $(ESCI_SMOKE_SPLIT) --model $(ESCI_SMOKE_MODEL) \
		--condition $(ESCI_SMOKE_CONDITION) \
		--queries $(ESCI_SMOKE_QUERIES) --seed $(ESCI_SMOKE_SEED) \
		--trials $(ESCI_SMOKE_TRIALS) --concurrency $(ESCI_SMOKE_CONCURRENCY) \
		--max-tokens $(ESCI_SMOKE_MAX_TOKENS) --reasoning-effort $(ESCI_SMOKE_REASONING) \
		--max-tool-calls $(ESCI_SMOKE_MAX_TOOL_CALLS) \
		$(if $(ESCI_SMOKE_MAX_TOOL_RESULT_CHARS),--max-tool-result-chars $(ESCI_SMOKE_MAX_TOOL_RESULT_CHARS)) \
		--mcp-rate-per-minute $(ESCI_SMOKE_MCP_RATE) \
		--budget-usd $(ESCI_SMOKE_BUDGET_USD) --no-seed-fixtures --append \
		--run-dir $(ESCI_SMOKE_RUN_DIR)
	PYTHONPATH=bench uv run --project bench python -m esci.runner run \
		--surface chat+llm --split $(ESCI_SMOKE_SPLIT) --model $(ESCI_SMOKE_MODEL) \
		--condition $(ESCI_SMOKE_CONDITION) \
		--queries $(ESCI_SMOKE_QUERIES) --seed $(ESCI_SMOKE_SEED) \
		--trials $(ESCI_SMOKE_TRIALS) --concurrency $(ESCI_SMOKE_CONCURRENCY) \
		--max-tokens $(ESCI_SMOKE_MAX_TOKENS) --reasoning-effort $(ESCI_SMOKE_REASONING) \
		--budget-usd $(ESCI_SMOKE_BUDGET_USD) --no-seed-fixtures --append \
		--run-dir $(ESCI_SMOKE_RUN_DIR)
	PYTHONPATH=bench uv run --project bench python -m esci.runner report \
		--run-dir $(ESCI_SMOKE_RUN_DIR)
