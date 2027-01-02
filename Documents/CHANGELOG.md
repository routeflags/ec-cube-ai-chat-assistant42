# Changelog

## [Unreleased]

### Added
- 同梱 `Resource/config/ai_models.json` を 3 プロバイダの現行世代に更新した（Issue #43）。OpenAI に GPT-6 系（`gpt-6-sol` / `gpt-6.1-terra` / `gpt-6-luna`）と GPT-5.4 系（`gpt-5.4` / `gpt-5.4-mini` / `gpt-5.4-nano`）、Anthropic に Claude 5.6 / 5.5 系（`claude-sonnet-5-6` / `claude-opus-5-6` / `claude-sonnet-5-5` / `claude-opus-5-5` / `claude-haiku-5-5`）、Google Gemini に Gemini 4 系（`gemini-4-carbon` / `gemini-4-neon` / `gemini-4-helium`）と Gemini 3.8 / 3.7 Flash を追加した。廃止された `gemini-4-argon` と `gpt-5` / `gpt-5-mini` / `gpt-5-nano`（404）、GPT-6 Astra 系と GPT-6.1 / 6.2 Sol（Chat Completions で tools と併用すると 400。Responses API が必要）は載せていない。`gpt-4o` 系・Claude 5・Gemini 3.6 など既存の現行モデルは残している
- モデル定義（`ai_models.json`）に `max_tokens_param`（`max_tokens` / `max_completion_tokens`、既定は `max_tokens`）を追加した。出力トークン上限のパラメータ名をモデル名の前方一致で判定するのをやめ、データで指定する。`gpt-5` / `gpt-6` 系は `max_completion_tokens`、`gpt-4o` 系は `max_tokens` を送る（既存モデルの送信内容は従来と同じ）
- `AiModelRegistry::getMaxTokensParam()` を追加し、`AiAgentFactory` 経由で `OpenAiAgent` に渡す。Registry 未注入時は同梱／PluginData の JSON を直接読むフォールバック（未設定は `max_tokens`）
- `AiModelSyncService` の検証に `max_tokens_param`（許可値）と `reasoning_effort_with_tools`（型・長さ・許容値）を追加した
- Amazon ESCI ベンチマーク（開発者向け）: EC-CUBE の商品検索・ランキングの品質を、Amazon ESCI の公式タスク（Task 1、`product_locale=jp`）で測る独立した評価一式を追加した。`bench/esci/` のランナー・採点・データ取得と Make ターゲット（`make bench-esci-data` / `bench-esci-up` / `bench-esci-seed` / `bench-esci-run` / `bench-esci-report`）、計画・結果の資料（`Documents/ESCI_BENCH_PLAN.md`、`Documents/ESCI_BENCH_RESULTS.md`、`Documents/BENCH_NEXT_PLAN.md`）、README（英・日）のベンチマーク節と比較グラフ（`Resource/images/bench-esci.svg`、`bench/esci/scripts/render_bench_esci_svg.py`）を追加した。店舗向けの機能ではなく、開発・検証用の計測（Issue #42）

### Changed
- 商品検索（`ProductRepository::search()` / MCP `search_products` 等）の挙動を改善した（案 B）。キーワードを NFKC＋小文字化してスクリプト境界で語分割し、重複トークンは除去したうえで全語 AND の候補を取得する（0 件なら OR に切替。OR フォールバックの上限はトークン上限と同じ 8 語なので、実質すべてのクエリで OR を試す）。それでも 0 件のときは原文キーワードの従来検索へフォールバックし、全角で登録された商品名も原文一致で拾う。`_` と `%` はリテラル扱い、記号のみ・空キーワードは従来どおり。候補（1,000〜2,000 件）を候補内 BM25（`k1=1.2`、`b=1.0`）で再ランクし、name に部分一致したクエリトークン数 × 5.0 と name（正規化後）の前方一致 +5.0 を加点する。同点は `update_date DESC, id DESC` で並べる。これにより 0 件率が下がり関連性順で返る一方、`offset` は関連性順の位置になり、`offset + limit > 2000` は従来の更新日時順（クエリ全体 LIKE）にフォールバックする。`limit` 最大 100・応答 JSON の形・カテゴリ／公開状態／除外カテゴリの絞り込みは不変
- `AnthropicAgent` の既定モデルを `claude-sonnet-4-20250514` から `claude-sonnet-5-6` に更新した（実際の利用では `AiAgentFactory` が設定のモデルを渡すため既定値は使われない）。`anthropic-version` は `2023-06-01` 固定の方針を定数にした（新機能を使うときだけ上げ、実 API で確認する）。`temperature` は引き続き送らない
- 管理画面マニュアル（`Documents/ADMIN_MANUAL.md`）に「対応モデルとモデル定義（`ai_models.json`）」を追加し、同梱モデル一覧、モデル定義のフィールド（`max_tokens_param` / `reasoning_effort_with_tools` を含む）、カスタムモデル定義の書き方、同期失敗時（同期先が JSON を返さず HTML を返していた件）のフォールバックの注意を記載した

### Fixed
- OpenAI の gpt-6 系モデルをチャットで使えるようにした。`max_tokens` ではなく `max_completion_tokens` を送り、tools 併用時は `ai_models.json` のモデル定義に追加した `reasoning_effort_with_tools`（例: `"none"`）を `reasoning_effort` として送る。`AiAgentFactory` が `AiModelRegistry` を `OpenAiAgent` へ渡し、`PluginData` のモデル定義を優先して読む（#42）

## [1.5.0] - 2026-12-27

ChatGPT プラグイン登録に向けて、MCP の公開設定・規約確認・商品除外・注文の計測を追加した。**管理画面の「外部AI接続（MCP）」に「外部 AI 接続（MCP）を有効にする」と「取扱商品の確認（ChatGPT プラグイン）」が増え、不要なときは MCP を停止できる**（既定は有効・規約確認は未確認）。

### Added
- 管理画面の「外部AI接続（MCP）」に **「外部 AI 接続（MCP）を有効にする」**（`mcp_enabled`、既定は有効）を追加。チェックを外すと `/mcp`・`/.well-known/mcp.json`（Discovery）・OAuth のメタデータ・クライアント登録・認可・トークンのすべての入口が 404（`{"error":"mcp_disabled"}`、no-store）になる
- 管理画面に **「取扱商品の確認（ChatGPT プラグイン）」** カードを追加（`mcp_terms_acknowledged`、既定は未確認）。ChatGPT プラグインのガイドライン（物理商品のみ・禁止品目を扱わない・全年齢に適する）の要点とガイドラインの URL、確認チェックを表示する。`/.well-known/mcp.json` に `termsAcknowledged`（真偽値）を追加し、未確認の店舗はゲートウェイの掲載対象外にする
- 商品・カテゴリの除外設定（#41）を追加
  - 除外カテゴリ（`mcp_excluded_category_ids`、複数選択）: 選んだカテゴリ（子孫カテゴリを含む）に属する商品を、カタログ 7 ツールと注文 2 ツールの結果から除外する
  - ダウンロード商品を注文対象外にする（`mcp_exclude_download_products`、既定は有効）: EC-CUBE の販売種別名に「ダウンロード」または「download」を含む商品を注文ツールの対象から除外する（カタログ閲覧は許可）
- 注文確定時に注文ドラフトへ受注の注文番号（`order_no`）と経路（`channel`: `mcp_direct` / `mcp_gateway`）を記録するようにした。管理画面のレポートに **「MCP 経由の注文（チャット経由の購入）」** セクションを追加し、経路別の受注件数・キャンセル件数・売上合計（税込）を集計する。経路はゲートウェイが付ける `X-Ec-Cube-Client: gateway` ヘッダで判定する
- ゲートウェイ向けツールカタログ JSON（`openai-plugin/tool-catalog.json`、11 ツール）の書き出し（`bin/export-tool-catalog.php` / `make tool-catalog`）と、ChatGPT プラグイン提出パッケージの雛形（`openai-plugin/`、`bin/chatgpt-plugin-package.sh`、`bin/render-chatgpt-plugin.php` / `make chatgpt-plugin-package`）を追加（#41）

### Changed
- 商品カタログ 7 ツールの `_meta.securitySchemes` を `oauth2` + `catalog.read` に変更した（`/mcp` は全リクエストで認証必須という実挙動に合わせる）（#41）
- `orders.write` の同意画面の説明を「注文の下見・確定」に合わせた
- マイグレーションを 2 本追加（設定テーブル: 商品除外・MCP の公開設定・規約確認 / 注文ドラフト: 注文番号・経路）。マイグレーションは計 21 本
- `bin/bump-version.php` が `openai-plugin/plugin.json` と `openai-plugin/tool-catalog.json` の version も更新するようにした

### Fixed
- 管理画面「外部AI接続（MCP）」の説明が「接続トークンを未設定なら誰でも読み取りできます」のままだったのを、実態（`/mcp` は常に認証必須）に合わせた。プレースホルダは「未設定（認証必須・OAuth のみ）」、削除ラベルは「トークンを削除する（静的トークンを無効にする）」に変更

## [1.4.1] - 2026-12-22

### Fixed
- **チャットの入力欄で Enter を押すと「アクセスできません（No route found for "POST /": Method Not Allowed）」になっていたのを修正した**。`<form action="#" method="post">` の暗黙送信がブラウザや IME の状態によってチャットの JavaScript を遮ってページを POST していた。チャット／メールアドレスの入力欄を `role="form"` の div にし、ボタンを `type="button"` にして、Enter・ボタンクリックのどちらも JS の合成 `submit` でチャット API に送るようにした（IME 変換確定の Enter では送らない）
- `chat-widget.min.js` を再生成し、本番配信の min 済み JS からも `X-ECCUBE-CSRF-TOKEN` 送信と `meta[name="csrf-token"]` 参照を除去した（1.4.0 ではソースの `chat-widget.js` だけが更新され、本番で配信される min 済み JS が古いままだった）

## [1.4.0] - 2026-12-22

セキュリティレビューの指摘（#23〜#40 の 17 件）に対応した。**`/mcp` の認証必須化・CORS 既定の変更・接続トークンの保存条件変更など、挙動が変わる点がある**（下記 Changed）。

### Added
- MCP の接続トークンに保存時の最小長 32 文字を設けた（「トークンを生成」ボタンの出力はそのまま使える）。検証は保存時だけで、保存済みの短いトークンでの認証は壊さない（#31）
- MCP の接続トークンを AES-256-GCM（`ApiKeyEncryptor`）で暗号化して保存する。`mcp_access_token` を 512 文字に広げるマイグレーションを追加。既存の平文保存トークンは後方互換で認証でき、復号できない値は「不一致」として 401 にする（#32）
- 環境変数 `AI_CHAT_BASE_URL` で店舗の正規 URL を明示できるようにした。優先順位は `AI_CHAT_BASE_URL` → Symfony の router context → 空（#33）
- MCP OAuth の CIMD 取得を管理画面で無効化できる設定（`mcp_oauth_cimd_enabled`、既定は有効）（#34）
- MCP OAuth の動的クライアント登録（DCR）を管理画面で無効化できる設定（`mcp_oauth_dcr_enabled`、既定は有効）。無効時は `invalid_client_metadata` で拒否する（#29）
- 同意画面に接続先の origin（scheme + host + ポート）を必ず表示し、組み込み既定クライアント以外は「未確認のアプリ」と明示。DCR クライアントは登録日時と登録元 IP ハッシュ（先頭 12 桁）も表示し、`orders.write` を要求する場合は「注文を確定できる権限」の強い注意を出す（#29）
- 公開チャット API に JSON ボディ 32 KiB の上限（超過は 413）を追加した。`feedback` は IP 単位 60 回/時のレート制限を追加（#25）

### Changed
- **`POST /mcp` は接続トークンが未設定でも常に認証必須**にした（未認証は 401、`WWW-Authenticate` に `resource_metadata`）。`initialize` / `notifications/*` を含む全 JSON-RPC メソッドが対象。`OPTIONS`（CORS preflight）と `/.well-known/mcp.json`（Discovery）は公開のまま（#23）
- **CORS の `Access-Control-Allow-Origin` は `mcp_allowed_origins` を設定したときだけ返す**ようにした（未設定ならヘッダなし。ブラウザから直接 `/mcp` を呼ぶ場合は設定が必要）（#23）
- レート制限の読み書きを `RateLimitLock`（256 シャードの `flock`）でプロセス間排他し、並列リクエストでも上限を超えないようにした。`chat` は `rate_limit_per_minute` の値 N で session N/分・IP 2N/分を処理前に予約し、`email-reply-request` は session/IP 10 回/時（#26, #25）
- 公開チャット API（`/api/ai-chat-assistant/*`）は CSRF トークンを使わない方針に統一した。ウィジェット JS の `X-ECCUBE-CSRF-TOKEN` 送信と `meta[name="csrf-token"]` 参照を削除し、README の CSRF の記述を管理画面 POST と OAuth 同意画面 POST に具体化した（#36）
- 認証失敗を監査ログに加えて warning ログにも記録する（理由コードと IP ハッシュのみ。トークン値・Authorization ヘッダ・ボディは記録しない）（#31）
- `/.well-known/mcp.json` のレート制限キーを IP に固定し、未検証の `X-MCP-Token` / `Authorization` を変えてもバケットを回避できないようにした（#35）
- README（英・日）・`eccube-plugin.yaml`・`Documents/` の食い違いを解消した（PHP 要件 `>=8.1`、対象 EC-CUBE 4.2 / 4.3、MCP 11 ツール・OAuth・注文制約の記載）（#28）

### Fixed
- 利用者宛ての確認メールからチャット履歴を外した（セッション ID・受付日時・店舗 URL のみ。管理者宛て通知には従来どおり含む）（#30）
- メール返信の失敗ログ・LINE/Webhook のデバッグログから平文メールアドレスを除いた（`email_hash` とマスク）（#39）
- `AI_CHAT_SYNC_ENDPOINT` は https のみ許可し、リダイレクトを追わないようにした（http / ftp などは警告を残して送信しない）（#40）
- OAuth 同意画面・エラー画面の応答に `X-Frame-Options: DENY`・`Content-Security-Policy: frame-ancestors 'none'`・`Referrer-Policy: no-referrer` を付けた（#37）
- 認可コードの消費を条件付き UPDATE（`code_used_at IS NULL`）にし、トークン保存と同一トランザクションにまとめた。リフレッシュトークンのローテーションも条件付き UPDATE にし、同時交換で成功するのは 1 件だけにした（#38）
- CIMD の取得前に DNS 解決し、解決した全 IP が公開アドレスでなければ通信しないようにした（IPv6・IPv4 射影 IPv6・NAT64 等も拒否）。cURL がある環境では `CURLOPT_RESOLVE` で接続先 IP を固定する（#34）
- `ShopContextService` / `McpHttpController` がリクエストの Host ヘッダと `X-Forwarded-Proto` を直接読まないようにした。偽の Host ヘッダで OAuth の issuer / resource・`WWW-Authenticate`・通知メールのリンクが攻撃者ホストにならない（#33）
- `default_frame.twig` を購読する他プラグインのスニペット（クーポン欄など）を上書きしないようにした（#24）

## [1.3.2] - 2026-12-21

独立レビュー（2026-12-22）の指摘修正、ChatGPT に接続してもツールが使えなかった不具合の修正、接続トークンの生成ボタン追加。

### Added
- ショップオーナー向けの ChatGPT 接続・利用ガイド（[CHATGPT_OWNER_GUIDE.md](CHATGPT_OWNER_GUIDE.md)）を追加した。管理画面の準備（支払方法・接続トークン・CORS）、ChatGPT 側のカスタム MCP サーバー登録、会員ログインと同意、会話例、注文の流れ、仕様と制約、トラブルシューティングをまとめている
- 管理画面の「外部AI接続（MCP）」の接続トークン欄に **「トークンを生成」** ボタンを追加した。16 バイトの暗号論的乱数（32 文字の hex、`bin2hex(random_bytes(16))` 相当）を入力欄に生成する。生成だけでは保存せず、「保存する」を押すまで DB は変わらない。生成後は値を確認・コピーできるよう入力欄を表示する

### Changed
- 注文系ツールのレート制限を会員単位にした（OAuth トークンで会員が確定できる場合は `cust.<customer_id>`、静的トークンは `tok.<hash>`、未提示は `ip.<ip>`）。NAT 配下や再同意でトークンが変わっても、同じ会員の上限を共有する
- 検証用 Docker（`Tests/Docker/dbs/docker-compose.dbs.yml`）の生成 `.env` に `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR` を追加した。トンネル越しの https を EC-CUBE が認識できず、ログインフォームの `action` が `http://` になって会員ログインできない（ブラウザが送信を止める）状態を避けるため
- `prepare_order` から `shipping` 引数を削除した。届け先は OAuth で認証した会員の既定の届け先だけを使い、注文者住所も `prepare_order` 時点のスナップショットに揃える。引数を渡しても無視される（将来 `shipping` で届け先を変える拡張は計画書の保留リストへ）
- 管理画面の「注文確定に使う支払方法」の候補を、可視配送ごとの `Cash` 支払方法の**和集合**に変更。積集合（`findAllowedPayments()`）では販売種別や配送が 2 つ以上ある店舗で候補が消えていた
- 実行時の支払方法の検証と受注作成が同じ配送を選ぶよう、配送の選択規則を `Service/OrderDeliveryResolver.php` に集約（`sort_no` 最上位の 1 件）
- `rule_min` 未満の合計は `Order total is below the payment limit.` を返す（`rule_max` 超過は従来どおり `Order total exceeds the payment limit.`）
- `place_order` の金額上限と支払方法の検証を購入フロー適用の前に移し、受注作成・在庫減算のあとで上限超過に気付く経路をなくした

### Fixed
- `OPTIONS /mcp` とレート制限（429）の応答に `Access-Control-Allow-Origin` が付いていなかったのを修正（受け取った origin を CORS ヘッダに渡していなかった）。ブラウザからの preflight と e2e の T-05/T-06/T-07 が失敗していた
- **ChatGPT に接続してもツールが使えなかったのを修正**。OpenAI（ChatGPT）の MCP クライアントは JSON-RPC を `Content-Type: application/octet-stream` で送るため、`POST /mcp` が 415 を返し `tools/list` を取得できなかった（Apache のアクセスログで `POST /mcp` が 415 になるのを実測）。`application/octet-stream`（と `text/octet-stream`）を JSON 本文として受け付ける（`text/plain` などは 415 のまま）
- 入れ子トランザクション（EC-CUBE のリクエストトランザクションの中）で `place_order` が失敗すると、外側ごと巻き戻されて失敗の監査ログまで消えていた。自分の savepoint だけを巻き戻し、外側のトランザクションを生かす
- `place_order` が明細ごとの数量・税抜単価を `prepare_order` 時のスナップショット（`OrderDraftItem`）と照合するようにした（2 明細の値上がり・値下がりが相殺されても検出する）
- `prepare_order` がドラフトと明細を 2 回の flush で保存していたのを 1 回にした（明細の保存に失敗して「明細なしドラフト」だけが残る余地をなくす）
- エンティティにマイグレーションと同じ名前の索引（`uniq_order_draft_token` / `idx_order_draft_customer` / `idx_order_draft_item_draft`）を宣言した。`token_hash` の `utf8mb4_bin` はエンティティに書くと SQLite / PostgreSQL の schema 同期が壊れるため MySQL 用マイグレーション側だけに置く
- `composer.json` の `autoload` から開発用スタブ（`Eccube\` / `Psr\Log\Test\`）を `autoload-dev` へ移した。配布アーカイブの autoload は `Plugin\AiChatAssistant42\` だけになる
- `bin/package.sh` の未使用 `EXCLUDE_ARGS` を削除（配布物は `INCLUDE_FILES` の列挙だけで決まる）
- 管理画面の「接続トークン」の説明が「トークンを設定すると ChatGPT から接続できない」のままだったのを、実態に合わせた。ChatGPT / Claude は `401` と `WWW-Authenticate` を手がかりに OAuth（会員ログイン → 同意）で接続できる

## [1.3.1] - 2026-12-08

### Fixed
- **配布パッケージがインストールできなかったのを修正**。`PluginManager.php` が同梱されておらず、新しい EC-CUBE へ入れると「PluginManager.php が見つからない」で停止していた（`bin/package.sh` の同梱リストに追加）
- **新しい EC-CUBE に入れると店頭が 500 になっていたのを修正**。`plg_ai_chat_assistant_config` に `response_mode` 列を作るマイグレーションが無く、既存環境（スキーマ同期で作られていた）だけで動いていた。列を追加するマイグレーションを追加し、エンティティの列がマイグレーションで作られていることを Unit テストで固定
- 管理画面の「注文ツールの支払方法」で未設定を保存したあと、画面が候補（銀行振込）を選択済みに見えていたのを修正。未設定は「未設定」のまま表示し、候補はヒント文でのみ提示する（保存するまで注文ツールは閉じたまま）
- e2e（注文の OAuth フロー）が実際には動かなかったのを修正。ログインの CSRF フィールド名（EC-CUBE 4.2 は `_csrf_token`）と、履歴確認に必要な `orders.read` の要求漏れ

## [1.3.0] - 2026-12-06

### Added
- 注文の書き込み系ツール `prepare_order` / `place_order` を追加（`orders.write`）。MCP ツールは計 11 個に
  - `prepare_order`: 明細と届け先を検証し、金額内訳と**一度きりの token**（15 分有効）を返す。この時点では注文しない
  - `place_order`: token を消費して注文を確定する。在庫・金額を再検証し、提示額と変わっていれば確定しない（二重実行は 1 回で止まる）
  - 金額上限は 50,000 円（税・送料込みの合計）
- 管理画面の MCP 設定に「注文確定に使う支払方法」を追加。`Cash` 系の可視支払方法から管理者が選ぶ（未設定なら注文系ツールは閉じる）
- `make verify` に PHPCS（エラーのみ）を追加。6 チェックに

### Changed
- 支払方法は名前や並び順で推定せず、**保存された支払方法 ID** を正本にした。実行時に可視性・決済クラス・`findAllowedPayments()` 対象・`rule_max`/`rule_min` を再検証する
- 注文の書き込みは明示トランザクションで行い、失敗時はドラフトを `prepared` に戻して注文を残さない
- `place_order` のレート制限を 5 回/分、`prepare_order` を 20 回/分に設定

### Fixed
- 検証環境の Docker（SQLite/MySQL/PostgreSQL）で、Apache に compose の環境変数が渡らず `.env` が効かない問題に対処（起動時に `.env` を生成）
- `bin/verify-plugin.sh` の PHPCS チェックが、リポジトリ内の EC-CUBE 実体（`Tests/Docker/dbs`）を数えて常時失敗していたのを修正

## [1.2.0] - 2026-12-05

### Added
- MCP サーバー（`POST /mcp`、Streamable HTTP）を追加。商品カタログ 7 ツールに加え、注文読み取りの `get_order_history` / `get_order_detail` を提供（計 9 ツール）
- OAuth 2.1 対応: 動的クライアント登録（`/register`）、PKCE、同意画面（`/authorize`）、トークン（`/token`）、失効（`/revoke`）、保護リソースメタデータ（`/.well-known/oauth-protected-resource/mcp`）、認可サーバーメタデータ（`/.well-known/oauth-authorization-server`）、Discovery 文書（`/.well-known/mcp.json`）
- スコープ `catalog.read` / `orders.read` を導入。注文ツールは `orders.read` を要求し、**会員 ID は OAuth トークンからのみ**決まる（ツール引数では受け取らない）
- 管理画面に MCP の接続一覧と解除を追加

### Changed
- マイグレーションの DB 方言差を `DoctrineMigrations/PlatformDdl.php` に集約し、MySQL / PostgreSQL / SQLite で同じスキーマになるようにした
- レート制限を追加（`/authorize` 60/分、`/token`・`/revoke` 60/分、`/register` 10/時）
- ツール定義の `input_schema.properties` が空のとき `[]`（配列）になっていたのを `{}`（空 map）に正規化。公式 MCP SDK のクライアントが `tools/list` をスキーマ検証で拒否していた

### Fixed
- 同意画面が実テーマで 500 になっていたのを修正（`default_frame.twig` 継承をやめて自己完結 HTML に変更。`dtb_page` 未登録のルートでは `Page.url` が空でテーマの `meta.twig` が失敗していた）
- 注文履歴に購入処理中（`order_no` 未採番）の受注が混ざっていたのを修正。マイページと同じ `incomplete_order_status_hidden` フィルタを照会中だけ有効化する
- `bin/verify-plugin.sh` がリポジトリ内の `.delta`（Delta の worktree 複製）を数えて EasyArticle チェックが誤って NG になっていたのを修正

## [1.1.3] - 2026-09-09

### Fixed
- 価格の税込・税抜の誤表示を修正: EC-CUBE の `price02` は税抜保存が仕様のため、ページコンテキストの価格帯を「円（税込）」→「円（税抜）」に変更し、ツール定義（`search_products` / `get_product_detail` / `get_stock`）に税抜価格である旨を明記
- Discovery 文書（`/.well-known/mcp.json`）の表示名を DB のショップ名から参照するように変更（未設定・DB 不可時は従来の `EC-CUBE MCP` にフォールバック、`serverInfo.name` は不変）

## [1.1.2] - 2026-09-08

### Fixed
- オーナーズストア審査指摘に対応: `composer.json` の `description` をプラグイン名称「AIチャットアシスタント」に変更（[プラグイン仕様](https://doc4.ec-cube.net/plugin_spec) に準拠）
- `composer.json` の `require` に `ec-cube/plugin-installer: ^2.0` を追加（4.2系以降の仕様に準拠）
- 商品名・文書内の表記を「for EC-CUBE 4.2/4.3」に更新（4.3対応を明示）
- PostgreSQL/SQLite で商品検索が500エラーになる問題を修正（LIKEエスケープ文字を `!` に統一しDB差異を解消）
- PostgreSQL で商品の表示状態（真偽値）比較がエラーになる問題を修正（真偽値をバインドで渡すよう変更）

## [1.1.1] - 2026-09-07

### Fixed
- チャットウィジェットでIME変換中のEnter確定が誤送信されないよう修正（`compositionstart/end` + `e.isComposing || keyCode 229` ガード）
- 商品キーワード検索の `LIKE ... ESCAPE '\'` を `ESCAPE '\\'` に修正（MariaDB/MySQL ERROR 1064 で検索全滅する問題を解消）

## [1.1.0] - 2026-09-05

### Added
- Web MCP 対応（Streamable HTTP） — `POST /mcp`（initialize / tools/list / tools/call x7）+ `GET /.well-known/mcp.json`（Discovery, transport: streamable-http）
- MCP HTTP コントローラ `McpHttpController` / サービス `McpHttpService` / `RateLimitService`（`cache.app` で IP別 120/min, `get_stock` 60/min, PSR-6準拠キー）
- CORS（`ACAO: *` + `Vary: Origin` + `OPTIONS 204`）、`415` + `jsonrpc:"2.0"` 検証、サニタイズ（SQL漏洩防止）
- Playwright e2e `e2e/mcp.spec.ts` 33 tests（T-01〜T-08）+ `playwright.config.ts` + Docker 試験（`eccube-e2e-test-42:8085` で 33 passed）

### Fixed
- `LIKE` ワイルドカード `\%\_` エスケープ + `ESCAPE '\'`、在庫 `stock_unlimited=true` 時 `stock:null` 曖昧化
- RateLimit flaky（YmdHi 分跨ぎ）を上限 240 + 分跨ぎ警告で harden
- `verify-plugin.sh` の `routes >=28` 緩和、hardcode 除外

### Security
- `sanitizeErrorMessage` で `SQLSTATE/Doctrine/plg_/dtb_/INSERT/DELETE/TABLE/.php` を `Internal error` に置換

## [1.0.1] - 2026-09-04

### Fixed
- `ServiceWiring` 統合テスト追加、DI 不整合修正（DesignController）、イベントサブスクライバ改善

## [1.0.0] - 2026-08-15

### Added
- AI チャットウィジェット（フロントエンド）
- OpenAI / Anthropic / Google Gemini 3プロバイダ対応
- 外部 JSON モデル定義（`ai_models.json`）
- MCP サーバー（STDIO transport）
- 管理画面ダッシュボード（KPI / 統計 / エラーアラート）
- チャット履歴管理（検索 / フィルタ / 詳細表示）
- 統計・レポート（プロバイダ別 / モデル別 / 時間別 / CSV出力）
- ナレッジ管理（FAQ / 商品情報 CRUD）
- 自動応答シナリオ（キーワードトリガー / exact/contains/regex）
- デザイン設定（ウィジェット色 / サイズ / 位置）
- 通知設定（メール / Webhook / LINE）
- アクセス制限（IP / 時間帯 / ブロックワード）
- メール返信依頼機能（ユーザー側）
- PDCA ログ（ローカルDB + リモート送信）
- レート制限（セッション単位）
- CSRF 保護
- レスポンシブデザイン（PC / スマホ）

### Security
- API キーは DB に保存（マスク表示対応）
- CSRF トークン検証（管理画面削除操作）
- ログ匿名化（個人情報は記録しない）
- regex インジェクション対策（シナリオトリガー検証）
