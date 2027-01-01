# AI チャットアシスタント — 管理者向けマニュアル

EC-CUBE 4.2 / 4.3 プラグイン「AiChatAssistant42」の管理画面操作マニュアルです。

---

## 目次

1. [概要](#1-概要)
2. [ダッシュボード](#2-ダッシュボード)
3. [プラグイン設定](#3-プラグイン設定)
4. [チャット履歴](#4-チャット履歴)
5. [統計・レポート](#5-統計レポート)
6. [ナレッジ管理](#6-ナレッジ管理)
7. [シナリオ管理](#7-シナリオ管理)
8. [アクセスルール](#8-アクセスルール)
9. [デザイン設定](#9-デザイン設定)
10. [通知ルール](#10-通知ルール)
11. [FAQ・トラブルシューティング](#11-faq)

---

## 1. 概要

AI チャットアシスタントは、EC サイトの訪問者に AI が商品情報や FAQ を自動回答するプラグインです。OpenAI / Anthropic / Google Gemini の 3 プロバイダに対応しています。

### 管理画面メニュー

```
設定
└── AI チャットアシスタント
    ├── ダッシュボード
    ├── プラグイン設定
    ├── チャット履歴
    ├── 統計・レポート
    ├── ナレッジ管理
    ├── シナリオ管理
    ├── アクセスルール
    ├── デザイン設定
    └── 通知ルール
```

### 必須設定（初回セットアップ）

1. **プラグイン設定** で API キーとプロバイダを選択
2. **チャットを有効にする** を ON
3. フロントのチャットウィジェットを確認

---

## 2. ダッシュボード

**URL**: `/<admin_route>/ai-chat-assistant/dashboard`

AI チャットの運用状況を一覧表示します。

### 表示内容

| セクション | 内容 | 更新頻度 |
|-----------|------|---------|
| KPI カード | 総会話数・解決率・エラー率・平均応答時間 | リアルタイム |
| プロバイダ別使用量 | OpenAI / Anthropic / Gemini の件数・構成比 | リアルタイム |
| 時間帯別リクエスト分布 | 0〜23時のバーチャート | リアルタイム |
| エラー内訳 | エラータイプ別・最新メッセージ | リアルタイム |
| 未対応メール返信 | メール返信依頼のうち未対応件数 | リアルタイム |

### KPI の定義

| KPI | 計算方法 | 説明 |
|-----|---------|------|
| 総会話数 | 過去30日のチャット総数 | `COUNT(log.id)` |
| 解決率 | `resolved / total × 100` | ユーザーが「解決した」と評価した割合 |
| エラー率 | `errors / total × 100` | AI 応答でエラーが発生した割合 |
| 平均応答時間 | `AVG(response_time_ms)` | AI 応答にかかった平均時間（ミリ秒） |

---

## 3. プラグイン設定

**URL**: `/<admin_route>/ai-chat-assistant/settings`

AI チャットの基本設定を行います。

### 設定項目

| 項目 | 説明 | デフォルト値 |
|------|------|------------|
| チャット有効/無効 | フロントのチャットウィジェットを表示するかどうか | 無効 |
| デフォルトプロバイダ | OpenAI / Anthropic / Google Gemini | OpenAI |
| デフォルトモデル | 使用する AI モデル | gpt-4o |
| 最大トークン数 | AI 応答の最大文字数 | 4096 |
| レート制限 | 1分間あたりのリクエスト上限 | 30 |
| システムプロンプト | AI の振る舞いを定義するテキスト | （空） |
| 外部 AI 接続（MCP）を有効にする | この店舗で MCP を公開するかどうか。**チェックを外すと、`/mcp`・Discovery（`/.well-known/mcp.json`）・OAuth のメタデータ・クライアント登録・認可・トークンのすべての入口が 404**（`{"error":"mcp_disabled"}`）になり、ChatGPT / Claude から接続できなくなります（接続中のアプリも使えません）。 | 有効 |
| 接続トークン（MCP） | `/mcp` に接続するクライアント用のトークン（32 文字以上）。**未設定でも `/mcp` は公開されません**（常に認証が必要）。接続トークンは curl・社内ツール用で、ChatGPT / Claude は OAuth で接続します。 | 未設定 |
| 動的クライアント登録を許可（MCP OAuth） | 新しいアプリが `POST /ai-chat-assistant/oauth/register`（DCR）で自分を登録してよいか。外すと新規登録は `invalid_client_metadata` で拒否されます。登録済みのアプリ・組み込みクライアント・CIMD（許可時）の接続はそのまま使えます | 有効 |
| CIMD 登録を許可（MCP OAuth） | `client_id` が https URL のクライアントメタデータ文書（CIMD）を取得してよいか。外すと組み込みクライアントと動的登録（DCR）だけを受け付けます | 有効 |
| 注文の支払方法（MCP） | AI（ChatGPT / Claude）経由で注文を確定したときの支払方法。**候補は現金系（`Cash` クラス）の支払方法だけ**。未設定のあいだは注文系ツールが使えません | 未設定（銀行振込が 1 件だけある店舗では候補名をヒント表示。保存するまで未設定のまま） |
| 除外カテゴリ（MCP・複数選択可） | 選んだカテゴリ（子カテゴリを含む）に属する商品を、MCP の商品カタログ 7 ツールと注文ツール（`prepare_order` / `place_order`）の結果から除外します。ChatGPT プラグインの禁止品目・デジタル商品の要件（5.1 / 5.2）に合わせて、取扱わないカテゴリを選びます | 未選択（除外なし） |
| ダウンロード商品を注文対象外にする（MCP） | EC-CUBE の販売種別（`mtb_sale_type`）名に「ダウンロード」または「download」を含む商品を、注文ツールの対象から除外します（商品カタログの閲覧は許可）。物理商品のみを販売する方針に合わせる場合は有効のままにします | 有効 |
| 取扱商品の確認（ChatGPT プラグイン） | 取扱商品が ChatGPT プラグインのガイドライン（物理商品のみ・禁止品目を扱わない・全年齢に適する）を満たすことを確認したという店舗の申告。**未確認（チェックなし）の店舗はゲートウェイの掲載対象外**で、Discovery の `termsAcknowledged` は `false` になります | 未確認（`false`） |

#### MCP の商品除外設定（ChatGPT プラグイン登録向け）

- **除外カテゴリ**: ここで選んだカテゴリに属する商品は、MCP 経由の商品検索・詳細・在庫・カテゴリ・タグ検索から消え、注文もできません。子カテゴリも自動で対象になります。
- **ダウンロード商品**: EC-CUBE 4 は「販売種別」（マスターデータ管理の `mtb_sale_type`）で通常商品とダウンロード商品を分けます。販売種別名に「ダウンロード」または「download」を含む商品は、`prepare_order` / `place_order` の対象から除外されます。カタログの閲覧はそのまま許可されます。
- どちらも ChatGPT からの注文・商品案内を対象にした安全側の設定です。店頭の通常のカート・注文には影響しません。

#### MCP の公開停止と取扱商品の確認

- 「外部 AI 接続（MCP）を有効にする」のチェックを外すと、`/mcp`・`/.well-known/mcp.json`（Discovery）・OAuth のメタデータ・登録・認可・トークンの**すべての入口が 404**（`{"error":"mcp_disabled"}`）を返します。停止中は接続中のアプリも使えません。チェックを入れて保存すれば元に戻ります（トークンや同意の記録は削除されません）。
- 「取扱商品の確認（ChatGPT プラグイン）」は、ChatGPT プラグインのディレクトリ（ゲートウェイ）に掲載するための条件（物理商品のみ・禁止品目を扱わない・全年齢に適する）を確認したという店舗の申告です。**チェックがない店舗は掲載対象外**で、`/.well-known/mcp.json` の `termsAcknowledged` が `false` になります。
- このチェックは自己申告で、プラグインが商品を自動判定するわけではありません。条件に合わない商品は、上の「除外カテゴリ」「ダウンロード商品を注文対象外にする」で MCP の対象から外してください。

#### MCP の注文機能を使うときの注意

> ChatGPT への接続手順と使い方の全体は、オーナー向けガイド
> [CHATGPT_OWNER_GUIDE.md](CHATGPT_OWNER_GUIDE.md) にまとめています。

- 支払方法は**この画面で選んだ 1 件だけ**が使われます。AI が支払方法を選ぶことはできません。
- **代金引換を選ぶと、入金前に商品を発送する運用になります。** AI からの注文は人間の確認を経ないため、代引を選ぶ場合は「発送前に必ず入金確認する」など店舗側の手順を決めてください。
- 1 回の注文は **5 万円以下**、かつ支払方法に設定された上限（`rule_max`）以下に限られます。どちらかを超えると注文は作成されません。
- 注文を確定すると、店頭と同じ注文完了メールが送信されます。

### API キー設定

| プロバイダ | 入力欄 | キー形式 |
|-----------|--------|---------|
| OpenAI | OpenAI API Key | `sk-...` |
| Anthropic | Anthropic API Key | `sk-ant-...` |
| Google Gemini | Google Gemini API Key | `AIza...` |

**注意事項**:
- API キーは `type="password"` で入力し、保存後に値は再表示されません（`sk-****...abcd` のマスク表示）
- キーを変更したい場合は新しいキーを入力してください。空欄にすると既存のキーが維持されます
- 保存時に `AES-256-GCM`（`APP_SECRET` 由来）で暗号化して DB に保存します。`APP_SECRET` 変更時は再登録が必要です
- 外部 AI 接続の接続トークン（MCP）も同じ `AES-256-GCM` で暗号化して保存します。`APP_SECRET` を変更すると復号できなくなり、接続トークンでの認証は失敗します（再登録してください）。画面のマスク表示は復号後の末尾 4 文字です
- システムプロンプトは空の場合、デフォルトのプロンプトが使用されます

### 外部送信に関する事前確認（セキュリティガイドライン §2-3 準拠）

> **重要:** 本プラグインは、チャット入力・商品情報・ナレッジ・会話履歴のうち必要なもののみを、設定した外部AIプロバイダ（`api.openai.com` / `api.anthropic.com` / `generativelanguage.googleapis.com`）へ送信します。
> 顧客の氏名・住所・電話番号等の個人情報は送信対象外です。送信に同意の上で APIキーを登録してください。
> 顧客向けプライバシーポリシーに「チャット内容を外部AIサービスへ送信すること」を追記することを推奨します。設定画面にも同内容の注意表示を行っています。

#### 通信先一覧

| 用途 | 通信先 | プロトコル | 備考 |
|------|--------|-----------|------|
| AI応答生成 | `api.openai.com` / `api.anthropic.com` / `generativelanguage.googleapis.com` | HTTPS (TLS 1.2+) | 選択したプロバイダのみ。ペイロードは `messages` + `tools` の最小限 |
| モデル定義同期 | `routeflags.com/dist/ec_chat/ai_models.json` | HTTPS | 1日1回、ETag/Last-Modified による条件付き取得。失敗時は同梱 `Resource/config/ai_models.json` にフォールバック（同期先が JSON を返さない場合は同梱一覧のままになる） |
| デザイン同期 | `routeflags.com/dist/ec_chat/design_settings.json` | HTTPS | 同上。`license_*` のみリモート正本、`widget_*` はローカル保持 |
| チャットログ同期（任意） | `AI_CHAT_SYNC_ENDPOINT` で指定した先 | **HTTPS のみ** | 未設定なら送信しません（`app:ai-chat-assistant:sync-logs`）。平文の http やリダイレクトは使いません（警告を残して無効化）。 |

#### ログ

- 外部通信は `monolog`（`var/log/*.log`）に `日時・リクエスト元・IP` を含めて記録します（ガイドライン §2-3 ログ徹底）
- 失敗時は `warning` / 成功時は `info` レベルで `[AiChatAssistant42]` プレフィクス付きで記録

### システムプロンプトの書き方例

```
あなたは当ショップの商品アドバイザーです。
商品の成分・効果・使い方について専門的な知識で回答してください。
回答は簡潔かつ丁寧に。在庫状況や価格については正確に伝えてください。
```

### プラグインが自動で追加する指示

設定の「システムプロンプト」に書いた内容に続けて、プラグインが毎回次の指示を追加します（管理画面では消せません）。

| 追加される内容 | 概要 |
|----------------|------|
| 重要なルール | 外部サイトへのリンク・引用を禁止し、商品情報とナレッジベースだけを根拠にすること。商品ページは絶対 URL の markdown リンクで示すこと |
| 商品検索の進め方 | 商品の質問には `search_products` で検索すること。0 件でも語を分割・短縮・言い換え（ブランド名・型番）で再検索し、必要なら `get_categories` でカテゴリを確認すること。見つかった商品は関連性の高い順に示し、詳細は `get_product_detail` で確認すること。在庫・価格・販売状態は取得した結果に基づいて答えること |
| ナレッジベース | 登録済みのナレッジ（「6. ナレッジ管理」） |
| 閲覧中ページ | 初回の送信時のみ、お客様が閲覧中のページ・商品情報 |

`search_products`（商品検索）は、空白で区切った複数の語を受け付けます。すべての語を含む商品を優先し、見つからないときは一部の語でも探します。大文字小文字・全角半角の違いは区別せず、結果は関連性の高い順に返ります（`limit` は既定 20 件・最大 100 件）。商品名に全角英数字が含まれる場合は、新検索で 0 件のときに従来の原文検索へフォールバックします。

### 対応モデルとモデル定義（`ai_models.json`）

管理画面の「デフォルトモデル」の選択肢は、同梱の
`Resource/config/ai_models.json` と、リモート同期で取得したモデル定義
（`app/PluginData/AiChatAssistant42/ai_models.json`）から作られます。
プラグインに同梱している現行モデルは次のとおりです（既定モデルは 1 プロバイダに
1 件）。

| プロバイダ | 同梱モデル | 既定 |
|-----------|-----------|------|
| OpenAI | `gpt-6-sol` / `gpt-6.1-terra` / `gpt-6-luna` / `gpt-5.4` / `gpt-5.4-mini` / `gpt-5.4-nano` / `gpt-4o` / `gpt-4o-mini` | `gpt-4o` |
| Anthropic | `claude-sonnet-5-6` / `claude-opus-5-6` / `claude-sonnet-5-5` / `claude-opus-5-5` / `claude-haiku-5-5` / `claude-sonnet-5` / `claude-haiku-4-5-20251001` | `claude-sonnet-5` |
| Google Gemini | `gemini-4-carbon` / `gemini-4-neon` / `gemini-4-helium` / `gemini-3.8-flash` / `gemini-3.7-flash` / `gemini-3.6-flash` / `gemini-3-flash-preview` / `gemini-3.5-flash-lite` | `gemini-3.6-flash` |

廃止・新規利用不可のモデル（例: `gemini-4-argon`、廃止された `gpt-5` / `gpt-5-mini` / `gpt-5-nano`）は載せていません。また GPT-6 Astra 系（`gpt-6-astra` / `gpt-6.2-astra` / `gpt-6.3-astra`）と GPT-6.1 / 6.2 Sol は Chat Completions で function tools と併用すると 400 になる（Responses API が必要）ため同梱一覧に載せていません。一覧に無いモデルを設定するとチャット API は 400（「指定されたモデルは…利用できません」）を返します。

#### モデル定義のフィールド

| フィールド | 必須 | 説明 |
|-----------|------|------|
| `id` | ○ | プロバイダのモデル ID（128 文字以内・プロバイダ内で重複不可） |
| `name` | | 管理画面に表示する名前 |
| `description` | | 管理画面に表示する説明 |
| `supports_tools` | | Function Calling / Tool Use の対応（真偽値） |
| `supports_reasoning_with_tools` | | tools 併用時に reasoning 指定を送ってよいか（真偽値、未設定は `true`）。`false` のモデルでは OpenAI の `reasoning_effort` を除去します |
| `reasoning_effort_with_tools` | | tools 併用時に送る `reasoning_effort`（`none` / `minimal` / `low` / `medium` / `high`）。未設定なら送りません。例: GPT-6 Sol / Luna は Chat Completions で tools を使うとき `"none"` が必須（未設定の GPT-5.4 系は tools 併用時に `reasoning_effort` を送らない） |
| `max_tokens_param` | | 出力トークン上限のパラメータ名。`max_tokens`（既定）または `max_completion_tokens`。GPT-5 / GPT-6 系は `max_completion_tokens`（`max_tokens` は 400） |
| `cost_tier` | | コストの目安（`low` / `medium` / `high`）。管理画面の表示用 |
| `is_default` | | そのプロバイダの既定モデルにするか（真偽値、各プロバイダ 1 件） |

`max_tokens_param` と `reasoning_effort_with_tools` は、プロバイダ・世代ごとの
API パラメータの違いをデータで表すためのフィールドです。新しいモデルを追加する
ときに、プラグインのコード（モデル名の前方一致リストなど）を書き換える必要はあ
りません。

#### カスタムモデル定義の書き方

新しいモデルを自店だけで使う場合は
`app/PluginData/AiChatAssistant42/ai_models.json`（無ければ
`Resource/config/ai_models.json`）に、既存モデルと同じ形のオブジェクトを追加
して保存します。

```json
{
  "id": "gpt-6.1-terra",
  "name": "GPT-6.1 Terra",
  "description": "性能とコストのバランスに優れたモデル",
  "supports_tools": true,
  "supports_reasoning_with_tools": false,
  "reasoning_effort_with_tools": "none",
  "max_tokens_param": "max_completion_tokens",
  "cost_tier": "medium",
  "is_default": false
}
```

- 保存すると即座に反映されます（キャッシュはありません）。
- リモート同期に成功すると `app/PluginData/AiChatAssistant42/ai_models.json`
  は取得した内容で丸ごと置き換わります。そのため自店の定義は
  `app/PluginData/AiChatAssistant42/ai_models.json` ではなく、上書きされない
  場所（自前の同期 URL など）で管理してください。
- 同期データは厳格に検証されます（プロバイダは `openai` / `anthropic` /
  `gemini`、モデルは 20 件以内、`cost_tier` や `max_tokens_param` は許可値の
  み、`reasoning_effort_with_tools` は `none` / `minimal` / `low` / `medium` /
  `high` のみ）。不正なデータは同期ごと失敗し、既存の定義が使われ続けます。

> **注意（モデル定義同期のフォールバック）**
> 同期先 URL `https://routeflags.com/dist/ec_chat/ai_models.json` は、2026-12-31
> 時点の確認では JSON ではなく HTML を返していたため、同期が失敗して同梱の
> `Resource/config/ai_models.json` にフォールバックします。同期失敗時は同梱一覧
> が使われるため、同期できていないと新しいモデルは選択肢に出ません。
> なお同期は Content-Type や JSON の検証に失敗すると既存のファイルを書き換えず
> に終了します（既存の定義がそのまま使われます）。
>
> **古い PluginData 定義に注意:** `app/PluginData/AiChatAssistant42/ai_models.json`
> に `max_tokens_param` を持たない古い定義（2.0.0 形式）が残っていると、
> `max_tokens_param` 未設定として `max_tokens` が送られ、GPT-5 / GPT-6 系で 400
> になります。同期先が古い形式の一覧を返す間は自動で直らないため、その場合は
> PluginData のモデル定義に `"max_tokens_param": "max_completion_tokens"` を
> 追記するか、PluginData ファイルを削除して同梱一覧にフォールバックさせてくだ
> さい。

#### プロバイダごとの API 仕様メモ

- **OpenAI**: GPT-5 / GPT-6 系は `max_tokens` を拒否するため
  `max_tokens_param: "max_completion_tokens"` を指定します（同梱一覧は設定済み）。
  tools 併用時は `reasoning_effort_with_tools`
  （GPT-6 系は `"none"`）を送ります。`temperature` は送りません。
- **Anthropic**: リクエストヘッダの `anthropic-version` は `2023-06-01`
  固定です（Claude 5.5/5.6 系で動作確認済み）。新しい API 機能を使うときだけ
  上げます。`temperature` は送りません（新しめのモデルは拒否します）。
- **Google Gemini**: `v1beta` の `:generateContent` に
  `generationConfig.maxOutputTokens` と `systemInstruction`、`tools.functionDeclarations`
  を送ります。`temperature` と `seed` は送りません。

---

## 4. チャット履歴

**URL**: `/<admin_route>/ai-chat-assistant/history`

過去のチャットログを検索・確認します。

### 一覧表示項目

| カラム | 説明 |
|--------|------|
| ID | チャットログの一意識別子 |
| セッション ID | ユーザーごとのチャットセッション |
| プロバイダ | 使用した AI プロバイダ |
| モデル | 使用したモデル名 |
| ユーザー入力 | ユーザーの質問内容（冒頭50文字） |
| AI 応答 | AI の回答内容（冒頭50文字） |
| 応答時間 | AI 応答にかかった時間（ms） |
| エラー | エラーメッセージ（ある場合） |
| 日時 | チャット実行日時 |

### 詳細表示

一覧からタイトルをクリックすると、会話の全容を確認できます。

| 項目 | 説明 |
|------|------|
| ユーザー入力 | ユーザーの質問全文 |
| AI 応答 | AI の回答全文（Markdown 変換済み） |
| ツール使用 | 使用したツール名（商品検索等） |
| トークン使用量 | 入力 / 出力トークン数 |
| メール返信依頼 | メールアドレス（依頼がある場合） |

---

## 5. 統計・レポート

**URL**: `/<admin_route>/ai-chat-assistant/report`

チャット運用の詳細な統計を表示し、CSV エクスポートできます。

### 表示セクション

| セクション | 内容 | 期間 |
|-----------|------|------|
| MCP 経由の注文（チャット経由の購入） | 経路別（MCP 直接接続 / ゲートウェイ経由）の受注件数・キャンセル件数・売上合計（税込） | 過去30日 |
| プロバイダ別使用量 | 件数・平均応答時間・エラー件数・構成比 | 過去30日 |
| モデル別パフォーマンス | 件数・平均応答時間・入力/出力トークン・エラー件数 | 過去30日 |
| 時間帯別リクエスト分布 | 0〜23時のバーチャート | 過去30日 |
| エラー内訳 | エラータイプ別・件数・最新メッセージ | 過去30日 |

### MCP 経由の注文の集計方法

- 注文確定（`place_order`）のとき、注文ドラフトに受注の注文番号（`order_no`）と経路（`channel`）を記録します（マイグレーション `Version20261227000001` で列を追加）。
- レポートは注文日が対象期間内の受注を `order_no` で結合し、経路ごとに件数・売上合計（確定時の提示額、税込）・キャンセル件数（受注ステータスが「注文取消し」）を集計します。
- 経路は、ChatGPT プラグインのゲートウェイ経由なら `mcp_gateway`、ChatGPT / Claude の直接接続なら `mcp_direct` です（プラグインはゲートウェイが付ける `X-Ec-Cube-Client: gateway` ヘッダで判定します）。
- 集計対象はこの機能のマイグレーション後に確定した注文です。それ以前の注文は件数に含まれません。

### CSV エクスポート

「CSV エクスポート」ボタンをクリックすると、プロバイダ別データを CSV ファイルでダウンロードできます。

| カラム | 説明 |
|--------|------|
| プロバイダ | OpenAI / Anthropic / Gemini |
| 件数 | チャット件数 |
| 平均応答時間(ms) | 平均応答時間 |
| エラー件数 | エラー発生件数 |
| 構成比(%) | 全体に対する割合 |

---

## 6. ナレッジ管理

**URL**: `/<admin_route>/ai-chat-assistant/knowledge`

FAQ や商品情報を AI が参照するナレッジベースを管理します。

### ナレッジとは

AI チャットへの回答に含める情報を事前に登録する機能です。登録されたナレッジは、AI のシステムプロンプトに自動的に組み込まれます。

### ナレッジ登録

| 項目 | 説明 | 必須 |
|------|------|:----:|
| タイトル | ナレッジの見出し | ○ |
| 本文 | 回答に含める詳細情報 | ○ |
| カテゴリ | 分類名（例: 「返品・交換」「配送」「商品情報」） | |
| ステータス | 有効 / 無効 | |
| 表示順 | 数値が小さいほど優先 | |

### ナレッジの効果

- 登録されたナレッジは AI のシステムプロンプト末尾に追加される
- タイトルと本文が「【カテゴリ】タイトル: 本文」形式で組み込まれる
- 最大50件まで有効なナレッジが参照される

### ナレッジの書き方のコツ

| 良い例 | 駄目な例 |
|--------|---------|
| 「返品は商品到着後7日以内、未開封品に限り可能」 | 「返品について」 |
| 「送料は全国一律500円（税込）。5,000円以上で送料無料」 | 「送料について」 |
| 「営業時間は10時〜18時です。土日祝日も営業」 | 「営業時間」 |

---

## 7. シナリオ管理

**URL**: `/<admin_route>/ai-chat-assistant/scenario`

特定のキーワードに対する定型応答を事前設定します。

### シナリオとは

ユーザーの入力がキーワードに一致した場合、AI を呼ばずに定型応答を即座に返す機能です。AI の応答よりも高速で、コストゼロで応答できます。

### シナリオ登録

| 項目 | 説明 | 必須 |
|------|------|:----:|
| トリガーキーワード | マッチング対象のキーワード | ○ |
| マッチタイプ | 完全一致 / 部分一致 / 正規表現 | ○ |
| 応答テキスト | 返す定型応答 | ○ |
| 応答タイプ | テキスト / 商品一覧 / URL | ○ |
| 優先度 | 数値が大きいほど優先（デフォルト: 0） | |
| ステータス | 有効 / 無効 | |

### マッチタイプの使い分け

| タイプ | 説明 | 使用例 |
|--------|------|--------|
| 完全一致 (exact) | 入力がキーワードと完全に一致する場合のみマッチ | 「返品」→「返品」のみ |
| 部分一致 (contains) | 入力にキーワードが含まれる場合にマッチ | 「返品」→「返品の方法を教えて」にも |
| 正規表現 (regex) | 正規表現パターンでマッチ | `/^(返品\|キャンセル)/` → 「返品したい」にも |

### 優先度の使い方

複数のシナリオがマッチした場合、**priority が高い（数値が大きい）もの**が採用されます。

例:
- priority=10 のシナリオ「返品」
- priority=5 のシナリオ「返品」
- → priority=10 の方が優先される

---

## 8. アクセスルール

**URL**: `/<admin_route>/ai-chat-assistant/access`

チャットへのアクセスを制限するルールを設定します。

### アクセスルール登録

| 項目 | 説明 | 必須 |
|------|------|:----:|
| ルール種別 | IP / 時間帯 / ブロックワード | ○ |
| ルール値 | 種別に応じた設定値 | ○ |
| アクション | 拒否（デフォルト） | ○ |
| ステータス | 有効 / 無効 | |

### ルール種別の使い方

| 種別 | 説明 | ルール値の例 |
|------|------|------------|
| IP (ip) | 特定の IP アドレスからのアクセスを拒否 | `192.168.1.*` / `10.0.0.1` |
| 時間帯 (time) | 指定時間帯のアクセスを拒否 | `22:00-06:00` |
| ブロックワード (block_keyword) | 入力に特定ワードが含まれる場合に拒否 | `禁止語1,禁止語2` |

### ブロックワードの使い方

- カンマ区切りで複数のワードを指定可能
- ユーザー入力にいずれかのワードが含まれている場合、チャットが拒否される

---

## 9. デザイン設定

**URL**: `/<admin_route>/ai-chat-assistant/design`

フロントのチャットウィジェットの外観を設定します。

### 設定項目

| 項目 | 説明 | デフォルト値 |
|------|------|------------|
| ウィジェット背景色 | チャットボタンの色 | `#2ec9bb`（ブランド色） |
| ウィジェットサイズ | small / medium / large | medium |
| 表示位置 | bottom-right / bottom-left | bottom-right |
| 挨拶メッセージ | チャットを開いた時に表示されるメッセージ | 「こんにちは！商品についてお気軽にご質問ください。」 |

### プレビュー

設定変更後、ページ内のプレビューで変更を確認できます。保存後にフロントページで反映されます。

---

## 10. 通知ルール

**URL**: `/<admin_route>/ai-chat-assistant/notification`

チャットイベントに応じた通知ルールを設定します。

### 通知ルール登録

| 項目 | 説明 | 必須 |
|------|------|:----:|
| 通知チャネル | メール / Webhook / LINE | ○ |
| トリガーイベント | 通知を発行するタイミング | ○ |
| 設定値 | チャネルに応じた設定 | ○ |
| ステータス | 有効 / 無効 | |

### 通知チャネル

| チャネル | 説明 | 設定項目 |
|---------|------|---------|
| メール (email) | 管理者にメールを送信 | 送信先メールアドレス |
| Webhook | URL に POST リクエストを送信 | Webhook URL |
| LINE | LINE にメッセージを送信 | LINE アクセストークン、チャネル ID |

### トリガーイベント

| イベント | 説明 | 通知内容 |
|---------|------|---------|
| email_reply_request | ユーザーがメール返信を依頼した場合 | メールアドレス、セッション ID、会話内容 |

---

## 11. FAQ・トラブルシューティング

### よくある質問

**Q: チャットウィジェットがフロントに表示されない**

A: 以下の点を確認してください。
1. プラグイン設定で「チャット有効/無効」が「有効」になっているか
2. API キーが正しく設定されているか
3. ブラウザのコンソールにエラーがないか

**Q: AI が回答しない / エラーになる**

A: 以下の点を確認してください。
1. API キーが有効期限内で、残量があるか
2. 選択中のプロバイダの API キーが設定されているか
3. レート制限に達していないか（デフォルト: 30回/分）

**Q: 複数ターンの会話で文脈が失われる**

A: セッション ID が同一であることを確認してください。ブラウザを閉じるとセッション ID が変更されます。

**Q: ナレッジが AI の回答に反映されない**

A: 以下の点を確認してください。
1. ナレッジのステータスが「有効」になっているか
2. ナレッジが50件以内に収まっているか（上限あり）

**Q: デザイン設定がフロントに反映されない**

A: ブラウザのキャッシュをクリアしてから、フロントページを再読み込みしてください。

**Q: 使いたい新しいモデルが「デフォルトモデル」の選択肢に出ない**

A: モデルの選択肢は同梱の `Resource/config/ai_models.json` とリモート同期した定義
から作ります。同期できていない環境では同梱一覧が使われるため、一覧に無いモデル
は表示されません。自店で使う場合は「対応モデルとモデル定義」の手順で
`ai_models.json` に追加してください。モデル ID の綴り・廃止（404 になるモデル）
にもご注意ください。

---

## 付録A: データベーステーブル一覧

| テーブル名 | 用途 | 個人情報 |
|-----------|------|----------|
| `plg_ai_chat_assistant_config` | プラグイン設定（プロバイダ、モデル、API キー等。APIキーはAES-256-GCMで暗号化） | なし |
| `plg_ai_chat_assistant_log` | チャットログ（メッセージ、応答、タイムスタンプ、session_id, client_ip, email_reply_address） | `email_reply_address` のみ |
| `plg_ai_chat_assistant_knowledge` | ナレッジベース（FAQ、商品情報） | なし |
| `plg_ai_chat_assistant_scenario` | 自動応答シナリオ | なし |
| `plg_ai_chat_assistant_access_rule` | アクセス制限ルール | なし |
| `plg_ai_chat_assistant_notification` | 通知設定（webhook URL, LINE token 等は暗号化） | なし |
| `plg_ai_chat_assistant_feedback` | ユーザーフィードバック（解決/未解決） | なし |

### 個人情報の保持ポリシー（I-30 対応）

- `plg_ai_chat_assistant_log.email_reply_address` にメールアドレスを保存します（メール返信依頼機能のため）。
- メール返信依頼で利用者へ送る確認メールには**会話内容を含めません**（セッション ID・受付日時・店舗 URL のみ）。会話履歴を含むのは管理者宛ての通知メールと管理画面のチャット履歴です。
- **保持期間:** 返信対応後 **30日** を目安に削除することを推奨します。
- **削除方法:** 管理画面 `チャット履歴` の削除、または `bin/console doctrine:query:dql "DELETE FROM Plugin\AiChatAssistant42\Entity\ChatLog l WHERE l.email_replied_at < :d" --set-d="2026-08-03"` 等で一括削除できます。
- ログ出力時はメールアドレスを平文で残しません（ハッシュ `email_hash` と session_id で追跡。例外メッセージ内のアドレスも伏せます）。
- 上記以外の個人情報（氏名・住所・電話番号等）は本プラグインのDBに保存しません（ガイドライン §2-3 個人情報の保持制限 準拠）。

## 付録B: 公開/管理者/その他の航路分類とアクセス規制（ガイドライン §2-1 準拠）

| 航路 | パス | 分類 | アクセス規制 |
|------|------|------|--------------|
| チャットAPI | `POST /api/ai-chat-assistant/chat` | 公開 | レート制限（`rate_limit_per_minute` の値 N で session N/分・IP 2N/分、超過は 429 で AI を呼ばない。原子的リミッタで処理前に予約）、アクセスルール（IP/time/keyword）、入力長 2000文字制限、JSON ボディ 32 KiB 上限（超過 413） |
| メール返信依頼 | `POST /api/ai-chat-assistant/email-reply-request` | 公開 | レート制限（session 10/時・IP 10/時）、`email_reply_address` 保存、JSON ボディ 32 KiB 上限（超過 413） |
| フィードバック | `POST /api/ai-chat-assistant/feedback` | 公開 | セッション検証、IP 単位 60/時のレート制限、JSON ボディ 32 KiB 上限（超過 413） |
| モデル一覧 | `GET /api/ai-chat-assistant/models` | 公開 | 認証不要（公開情報のみ） |
| MCP HTTP | `POST /mcp` | **常に認証必須**（接続トークンまたは OAuth） | 接続トークン（32 文字以上で保存可）が未設定でも公開しない（未認証は 401）。資格情報は静的トークン（`Authorization: Bearer` / `X-MCP-Token`）または OAuth アクセストークン（`Authorization: Bearer`。scope 適用）。IP 単位の試行制限（`mcp_request` 600/分）、認証失敗は別枠（`mcp_auth_fail` 30/15分、超過は 429）、ツール・会員単位の制限。認証失敗は監査ログと warning ログに記録（理由コードと IP ハッシュのみ。トークンの値は記録しない）。`OPTIONS`（CORS preflight）のみ認証不要 |
| MCP Discovery | `GET /.well-known/mcp.json` | 公開 | IP 固定のレート制限（120/分）。CORS の `Access-Control-Allow-Origin` は `mcp_allowed_origins` 設定時のみ（未設定ならヘッダなし） |
| ダッシュボード等 | `/%eccube_admin_route%/ai-chat-assistant/*` | 管理者 | `isTokenValid`（CSRF）+ `isCsrfTokenValid`（*_token 個別ID）、管理者認証必須 |
| モデル/デザイン同期 | `routeflags.com/dist/ec_chat/*` | その他（サーバ間） | HTTPS限定（`scheme==='https'` 検証）、`verify:true`、`allow_redirects` は https のみ/Webhookは禁止、`NO_PRIV_RANGE|NO_RES_RANGE` でSSRF防止 |

**CSRF の扱い**: CSRF トークン（`_token` / `isTokenValid`）を使うのは、管理画面の POST と OAuth 同意画面の POST（`/ai-chat-assistant/oauth/authorize`）です。公開チャット API（`/api/ai-chat-assistant/chat`・`email-reply-request`・`feedback`）は認証済みセッションを操作しないステートレスな API なので CSRF トークンを使わず、原子的なレート制限と入力上限（JSON ボディ 32 KiB・message 2000 文字）で守ります。ウィジェット JS も CSRF トークンを送りません。

## 付録C: 公開側に複製されるファイル一覧（ガイドライン §2-1 ファイル構成）

| 元パス（プラグイン） | 公開側パス（`assets:install` 後） | 用途 | 備考 |
|----------------------|-----------------------------------|------|------|
| `Resource/assets/js/chat-widget.js` | `html/template/default/assets/...` または `public/...` 配下 | フロントチャットウィジェット JS | 必要最小限の複製 |
| `Resource/assets/css/chat-widget.css` | 同上 `css/chat-widget.css` | ウィジェット用 CSS | 同上 |
| （その他） | — | — | `app/PluginData/AiChatAssistant42/*.json` は公開側に置かず非公開領域に保存 |

> 上記以外は `app/Plugin/AiChatAssistant42/` 配下に展開され、公開ディレクトリには複製されません（ガイドライン「むやみに公開側にファイルを設置せず」準拠）。

## 付録D: 環境変数

| 変数名 | 既定 | 説明 |
|--------|------|------|
| `AI_CHAT_BASE_URL` | 未設定 | この店舗の正規 URL（例: `https://shop.example.com`、サブディレクトリ設置なら `https://shop.example.com/eccube`）。OAuth の issuer / resource、`WWW-Authenticate` の `resource_metadata`、通知メールの管理画面リンク、商品詳細 URL はここから組み立てます。**設定を推奨**。`http` / `https` の URL 以外は無視されます |
| `AI_CHAT_SYNC_ENDPOINT` | 未設定 | チャットログの外部同期先（`app:ai-chat-assistant:sync-logs`）。**https のみ**許可。未設定・https 以外なら送信しません |

#### ベース URL の解決順位と、偽の Host ヘッダ対策の範囲

1. `AI_CHAT_BASE_URL`（明示設定の正規 URL）
2. Symfony の router context（`url_generator` の context）
3. 空文字（相対 URL になる）

本プラグインは**リクエストの Host ヘッダを直接読むことはしません**。ただしリクエスト時の router context は Symfony の `RouterListener` がリクエストの Host から埋めるため、`AI_CHAT_BASE_URL` も `framework.trusted_hosts` も未設定の場合は、偽の Host ヘッダが context 経由で URL に入り得ます。

**偽の Host 対策を確実にするには、`AI_CHAT_BASE_URL` の設定か、`framework.trusted_hosts` による許可 Host の固定が必要です（両方の併用を推奨）。**

- `AI_CHAT_BASE_URL` を設定すると、Host が何であっても URL はその値になる
- `framework.trusted_hosts` を設定すると、許可されない Host のリクエストは Symfony が拒否する（`RouterListener` が context を埋める前）
- TLS 終端プロキシ配下の `https` 判定は `framework.trusted_proxies` / `trusted_headers` に従う（router context 経由、同じく設定を推奨）
