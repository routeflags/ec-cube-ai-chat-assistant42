# ローカル検証手順（EC-CUBE 4.2/4.3 + Docker）

本プラグイン `AiChatAssistant42` をローカルの EC-CUBE 環境でインストール・有効化・動作確認する手順です。
`cosme_eccube4` は PHP 7.4 のため要件（PHP >=8.1）を満たしません。PHP 8.1 (4.2) / 8.2 (4.3) の EC-CUBE 環境を新規に立ち上げることを推奨します。

> **ワンコマンド**: `./bin/verify-docker-install.sh --version both` で 4.2 (8080) + 4.3 (8081) の両方を自動検証できます。審査 3607 の `dep-on-root` / `ContainerInterface` も事前にローカルゲートで検出します。詳細は `bin/verify-docker-install.sh --help` を参照。

---

## 0. 前提

- Docker 27.x / Docker Compose v2.31+
- 本リポジトリ `ec-cube-ai-chat-assistant42` がローカルにクローン済みであること（例: `../ec-cube-ai-chat-assistant42`）
- ポート 8080 (4.2) / 8081 (4.3) / 4430 が空いていること
- `PHP_IMAGE` / `ECCUBE_PORT` 環境変数で EC-CUBE 4.2/4.3 を切り替え可能 (`docker-compose.verify.yml` は `${PHP_IMAGE:-php:8.1-apache-bullseye}` / `${ECCUBE_PORT:-8080}`)

EC-CUBE 本体は検証用に `/tmp/eccube-verify` にクローンします（既存の `cosme_eccube4` は利用しません）。

---

## 1. 検証環境のセットアップ（初回のみ）

```bash
# EC-CUBE 4.2 をクローン（PHP 8.1 対応）
git clone -b 4.2 https://github.com/EC-CUBE/ec-cube.git /tmp/eccube-verify
cd /tmp/eccube-verify

# 検証用 docker-compose を本プラグインからコピー
# PLUGIN_DIR は任意のパスに置き換えてください
PLUGIN_DIR=/path/to/ec-cube-ai-chat-assistant42
cp $PLUGIN_DIR/Tests/Docker/docker-compose.verify.yml ./docker-compose.verify.yml
cp $PLUGIN_DIR/Tests/Docker/.env.verify ./.env
# またはプラグインが sibling の場合:
# cp ../ec-cube-ai-chat-assistant42/Tests/Docker/docker-compose.verify.yml ./docker-compose.verify.yml
# cp ../ec-cube-ai-chat-assistant42/Tests/Docker/.env.verify ./.env

# 起動（sqlite, php:8.1-apache）
docker compose -f docker-compose.verify.yml up -d --build
docker compose -f docker-compose.verify.yml ps

# 初回インストール（DB作成・マイグレーション）
docker compose -f docker-compose.verify.yml exec eccube php bin/console eccube:install --no-interaction
# もしくは手動セットアップ
docker compose -f docker-compose.verify.yml exec eccube php bin/console doctrine:database:create --if-not-exists
docker compose -f docker-compose.verify.yml exec eccube php bin/console doctrine:migrations:migrate --no-interaction
```

`docker-compose.verify.yml` は本プラグインを `app/Plugin/AiChatAssistant42` にマウントします。ホスト側で編集した内容が即座にコンテナへ反映されます。

---

## 2. プラグインのインストールと有効化

```bash
cd /tmp/eccube-verify

# プラグインがマウントされていることを確認
docker compose -f docker-compose.verify.yml exec eccube ls -la app/Plugin/AiChatAssistant42/eccube-plugin.yaml

# インストール
docker compose -f docker-compose.verify.yml exec eccube php bin/console eccube:plugin:install --code=AiChatAssistant42

# 有効化
docker compose -f docker-compose.verify.yml exec eccube php bin/console eccube:plugin:enable --code=AiChatAssistant42

# キャッシュクリア
docker compose -f docker-compose.verify.yml exec eccube php bin/console cache:clear --no-warmup
docker compose -f docker-compose.verify.yml exec eccube php bin/console cache:warmup
```

期待結果:
- `install` が `Plugin installed: AiChatAssistant42` で成功
- `enable` が `Plugin enabled` で成功
- `app/PluginData/` 配下に `design_settings.json` が生成される

失敗時の確認:
```bash
docker compose -f docker-compose.verify.yml exec eccube cat var/log/dev.log | tail -n 100
docker compose -f docker-compose.verify.yml exec eccube php bin/console eccube:plugin:list
```

### 2.1 フロントがインストーラーへ飛ぶ / 500 になる（環境変数の落とし穴）

Apache は compose の `environment:` を PHP へ渡さない（`$_SERVER` に入らない）。
実際に効くのは**コンテナ内の `/var/www/html/.env`** なので、ここが期待と違うと
プラグインではなく環境の問題で詰まる。

| 症状 | 原因 | 対処 |
| --- | --- | --- |
| `/` が `/install/step1` へ 302 | `.env` が無く、`index.php` が `.env.install` を読んで `APP_ENV=install` になる | `.env.dist` から `.env` を作る |
| 500（`cache` 関連 / prod の DI 不整合） | `.env` が `APP_ENV=prod` なのに prod キャッシュが無い | `php bin/console cache:warmup --env=prod`、または開発中は `APP_ENV=dev` |
| MySQL/PG コンテナなのに sqlite を見ている（`var/eccube.db` ができる） | `.env` の `DATABASE_URL` が `sqlite:///...` のまま | `.env` の `DATABASE_URL` を各 DB の DSN に合わせる |

プラグインのコードを差し替えたら `cache:clear --no-warmup` までを 1 組で行う
（prod で動かしている場合は `cache:warmup --env=prod` も）。

> `Tests/Docker/dbs/docker-compose.dbs.yml` は 2026-12-05 以降、起動時に
> `/var/www/html/.env` を `.env.dist` と各サービスの `environment:` から自動生成する
> （既存の `.env` は壊さない）。なお compose の `environment:` が PHP に渡らない
> ことは変わらず、実効値は生成された `.env` 側である。

---

## 3. 管理画面の確認

1. ブラウザで `http://localhost:8080/admin` を開く（初期ID `admin` / `password`）
2. 左メニュー `設定 > AIチャットアシスタント` に以下が表示されること
   - ダッシュボード
   - プラグイン設定
   - チャット履歴
   - 統計・レポート
   - ナレッジ管理
   - シナリオ管理
   - アクセスルール
   - デザイン設定
   - 通知ルール
3. `プラグイン設定` でプロバイダを `OpenAI`、ダミーのAPIキー `sk-test-dummy` を入力し保存。`is_enabled` を ON にする。

ルートの確認:
```bash
docker compose -f docker-compose.verify.yml exec eccube php bin/console debug:router | grep ai_chat
# 28ルートが表示されること（admin 24 + api 4）
```

---

## 4. フロントとAPIの動作確認

### 4.1 チャットウィジェット

- `http://localhost:8080/` を開き、右下にチャットボタンが表示されること
- ボタンをクリックして `こんにちは！商品についてお気軽にご質問ください。` が表示されること
- ブラウザコンソールでエラーがないこと

### 4.2 API 直接呼び出し（レート制限・バリデーション）

```bash
# 正常系: message 必須
curl -s http://localhost:8080/api/ai-chat-assistant/chat \
  -H "Content-Type: application/json" \
  -d '{"message":"在庫はありますか？","session_id":"verify-test-001"}' | jq .

# 異常系: message欠落 → 400
curl -s http://localhost:8080/api/ai-chat-assistant/chat \
  -H "Content-Type: application/json" \
  -d '{}' | jq .

# 異常系: プラグイン無効時 → 403（設定で無効にしてから再実行）
# レート制限: 同一sessionで連続10回 → 11回目で 429 (session) が返ること
for i in $(seq 1 11); do
  curl -s http://localhost:8080/api/ai-chat-assistant/chat \
    -H "Content-Type: application/json" \
    -d "{\"message\":\"test $i\",\"session_id\":\"rate-test\"}" | jq .error
done

# IP制限: 同一IPで別sessionを大量投下 → 429 (ip) が返ること（閾値 x2）
```

### 4.3 フィードバックとメール返信

```bash
# feedback: positive
curl -s http://localhost:8080/api/ai-chat-assistant/feedback \
  -H "Content-Type: application/json" \
  -d '{"session_id":"verify-test-001","feedback":"positive"}' | jq .

# feedback 重複 → 409
curl -s http://localhost:8080/api/ai-chat-assistant/feedback \
  -H "Content-Type: application/json" \
  -d '{"session_id":"verify-test-001","feedback":"positive"}' | jq .

# email-reply-request: 事前にチャットログが必要
curl -s http://localhost:8080/api/ai-chat-assistant/email-reply-request \
  -H "Content-Type: application/json" \
  -d '{"session_id":"verify-test-001","email":"user@example.com"}' | jq .
```

---

## 5. DBとマイグレーションの確認

```bash
# マイグレーション一覧
docker compose -f docker-compose.verify.yml exec eccube php bin/console doctrine:migrations:status

# client_ip カラムが追加されていること
docker compose -f docker-compose.verify.yml exec eccube php bin/console doctrine:schema:validate
docker compose -f docker-compose.verify.yml exec eccube sqlite3 var/eccube.db "PRAGMA table_info(plg_ai_chat_assistant_log);" | grep client_ip
```

### 5.1 プラグインのマイグレーションだけを流す

プラグインのマイグレーションは**アプリ本体とは別の履歴テーブル**
（`migration_aichatassistant42`）を使う（`Eccube\Plugin\AbstractPluginManager::migration()` が正本）。
`doctrine:migrations:migrate` を素で叩くとアプリ本体の分だけが対象になるので、
プラグインの分は `--configuration` でパスと履歴テーブルを指定する。

```yaml
# /tmp/mig-plugin.yaml（コンテナ内に置く）
migrations_paths:
  'Plugin\AiChatAssistant42\DoctrineMigrations': '/var/www/html/app/Plugin/AiChatAssistant42/DoctrineMigrations'
table_storage:
  table_name: migration_aichatassistant42
all_or_nothing: false
check_database_platform: false
```

```bash
# 適用 / 1 つ戻す / 再適用
docker exec <container> php bin/console doctrine:migrations:migrate --configuration=/tmp/mig-plugin.yaml -n
docker exec <container> php bin/console doctrine:migrations:migrate prev --configuration=/tmp/mig-plugin.yaml -n
```

2026-12-05 に SQLite / MySQL / PostgreSQL の 3 DB で `up` → `down` → `up` が通ることを
確認済み（DDL は `PlatformDdl` 経由なので方言差はない）。
1.3.1 で `Version20261206000000`（`response_mode`）を追加して 14 件になった
（`MigrationDialectTest` が 14 本と Config 全列のマイグレーション被覆を固定。
当該バージョンでの 3 DB の down/up 再実行は未実施）。なお SQLite は履歴が空だと 14 件
まとめて適用されるが、`IF NOT EXISTS` と `hasColumn` ガードにより冪等であることも
同時に確認した。

---

## 6. クリーンアップ

```bash
cd /tmp/eccube-verify
docker compose -f docker-compose.verify.yml down -v
# 必要ならクローンを削除
rm -rf /tmp/eccube-verify
```

---

## 7. トラブルシューティング

| 症状 | 確認コマンド |
|------|-------------|
| `eccube:plugin:install` が `code not found` | `ls app/Plugin/AiChatAssistant42/eccube-plugin.yaml` がコンテナ内にあるか |
| 管理画面にメニューが出ない | `php bin/console cache:clear` → ブラウザ再読み込み |
| APIが 500 | `var/log/dev.log` と `docker compose logs eccube` を確認 |
| チャットが表示されない | `Resource/config/services.yaml` の `ChatWidgetListener` が `kernel.event_subscriber` として登録されているか |
| マイグレーション失敗 | `doctrine:migrations:migrate --dry-run` でSQLを確認 |
| MCP が 429 誤爆 / 全員 127.0.0.1 扱い | EC-CUBE 4.2 は `.env` の `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR` を `index.php` が読んで `Request::setTrustedProxies()` する（Symfony 5.4 以降の `framework.trusted_proxies` でも可）。未設定だと `getClientIp()` が proxy IP を返し全ユーザが同一バケットを共有する |
| MCP が http を返す / mixed content | 同上 `TRUSTED_PROXIES` 未設定だと `getSchemeAndHttpHost()` が http を返し、`/.well-known/mcp.json` の `transport.url` が http になる。検証環境のトンネル越しではログインフォームの `action` も `http://` になり、ブラウザが「安全でないフォーム」として会員ログインの送信を止める（`Documents/CHATGPT_CONNECT.md` §7 参照） |

---

## 8. 本番同等の検証（オプション）

- 本番では `thch-vape.shop` 固定が残っていないことを確認:
  ```bash
  grep -r "thch-vape.shop" app/Plugin/AiChatAssistant42 --include="*.php" | wc -l
  # 0 であること
  ```
- `EasyArticle` 未導入でもチャットが 200 を返すこと:
  ```bash
  sqlite3 var/eccube.db "SELECT name FROM sqlite_master WHERE type='table' AND name='plg_ea_article';"
  # 空であること + APIが200
  ```

