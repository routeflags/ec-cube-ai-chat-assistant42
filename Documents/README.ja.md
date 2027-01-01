# AIチャットアシスタント for EC-CUBE 4.2 / 4.3

![AIチャットアシスタント for EC-CUBE 4.2/4.3](../Resource/images/readme-hero.png)

![EC-CUBE](https://img.shields.io/badge/EC--CUBE-4.2%20%7C%204.3-orange)
![Symfony](https://img.shields.io/badge/Symfony-5.4%20%7C%206.4-black)
![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-777BB4)
![License](https://img.shields.io/badge/license-GPL--2.0--only-green)
![MCP](https://img.shields.io/badge/MCP-Streamable%20HTTP-2ec9bb)
![WebMCP](https://img.shields.io/badge/WebMCP-Supported-2ec9bb)
![E2E](https://img.shields.io/badge/E2E-Playwright-brightgreen)

**EC-CUBEの商品情報とショップ独自のナレッジを利用して、購入者からの質問にAIが回答するオープンソースのAIコマースアシスタントです。**

OpenAI、Anthropic Claude、Google Geminiに対応し、商品検索・商品比較・在庫確認・複数ターンの会話など、ECサイトの商品選びをAIで支援します。

さらに **MCP（Model Context Protocol）とWebMCPの両方に対応**。

従来のチャットUIだけでなく、外部のMCPクライアントやAIエージェント、ブラウザ上のAIからEC-CUBEの機能を利用するための基盤としても利用できます。

[English README](../README.md)

---

## 概要

ECサイトでは、購入前のユーザーから次のような質問が繰り返し発生します。

> 「この商品はいつ入荷しますか？」

> 「初心者向けの商品はありますか？」

> 「この2つの商品は何が違いますか？」

> 「予算内でおすすめの商品を教えてください」

AIチャットアシスタントは、EC-CUBEの商品情報やショップが登録したナレッジを利用して、こうした質問へ自然言語で回答します。

同じセッション内では会話履歴を維持するため、

```text
「初心者向けの商品を教えて」
            ↓
「その中で一番安いものは？」
            ↓
「それの在庫は？」
```

といった連続した質問にも対応できます。

AIだけでは解決できない問い合わせについては、人によるサポートへ引き継ぐこともできます。

**商品案内の自動化だけではなく、問い合わせ履歴の分析、FAQ改善、有人対応へのエスカレーションまでEC-CUBEの管理画面から運用できます。**

---

# フィロソフィー

私たちは、ソフトウェアだけでなく、長期間にわたり見直されず社会に積み重なった仕組みにも「技術的負債」と似た構造が存在すると考えています。

OSSの開発、公開、改善、議論を通じて、技術を社会へ還元していくことを大切にしています。

この考え方については以下のコラムで紹介しています。

[社会にも、技術的負債がある。｜リキッド通販ショップ](https://www.thch-vape.shop/guide/column/git-log--oneline--all--society)

---

# 主な特徴

* AIによる商品検索・商品案内
* 商品比較・在庫確認
* 複数ターンの会話
* OpenAI対応
* Anthropic Claude対応
* Google Gemini対応
* ショップ独自ナレッジ
* AI + 定型回答のハイブリッド
* チャット履歴
* 利用統計・レポート
* メール回答依頼
* 通知
* アクセス制御
* MCP Server
* MCP Streamable HTTP
* WebMCP
* MCP Discovery
* レート制限
* セキュリティ対策
* PC / スマートフォン対応

---

# AIによる商品案内

EC-CUBEの商品データを利用して、購入者の商品選びを支援します。

主に以下の情報を扱えます。

* 商品名
* 価格
* 在庫
* カテゴリ
* 商品検索
* 商品比較
* 複数ターンの会話

一般的なAIチャットとは異なり、EC-CUBEに登録されているショップの商品情報を利用して回答できます。

---

# 3つのAIプロバイダに対応

以下のAIプロバイダを利用できます。

### OpenAI

OpenAIの対応モデル（GPT-6 系 `gpt-6-sol` / `gpt-6.1-terra` / `gpt-6-luna`、GPT-5.4 系、GPT-4o 系）を利用できます。

### Anthropic

Anthropic Claude の対応モデル（Claude 5.6 / 5.5 系の Sonnet・Opus・Haiku、`claude-sonnet-5`、`claude-haiku-4-5-20251001`）を利用できます。

### Google Gemini

Google Gemini の対応モデル（Gemini 4 系 `gemini-4-carbon` / `gemini-4-neon` / `gemini-4-helium`、Gemini 3.8 / 3.7 Flash など）を利用できます。

利用するプロバイダ・モデルはEC-CUBE管理画面から変更できます。

モデル定義は `Resource/config/ai_models.json` にあり、外部JSONからも更新できるため、新しいAIモデルが登場した場合でも、プラグイン本体を更新せずモデル定義を追加できます。`max_tokens_param`・`reasoning_effort_with_tools` のようなプロバイダ・世代ごとのAPI差分も同じJSONのフィールドで表すため、モデル追加でコードを書き換える必要はありません。廃止されて404になるモデル（`gemini-4-argon` 等）は同梱一覧に載せていません。

---

# MCP / WebMCP

AIチャットアシスタントは、通常のチャットUIに加えて **MCPとWebMCP** に対応しています。

```text
                    ┌─────────────────┐
                    │     EC-CUBE     │
                    │ Commerce Data   │
                    └────────┬────────┘
                             │
               ┌─────────────┼─────────────┐
               │             │             │
               ▼             ▼             ▼
         Chat Widget     MCP Server      WebMCP
               │             │             │
               ▼             ▼             ▼
           購入者        MCP Client    Browser / AI
                             │
                             ▼
                         AI Agent
```

これにより、EC-CUBEの商品データやEC機能を複数のAIインターフェースから利用できます。

---

## MCP Server

外部のMCP互換クライアントやAIエージェントからEC-CUBEへ接続するためのMCP Serverを提供します。

### Transport

```text
Streamable HTTP
```

### Endpoints

```text
POST /mcp
GET /.well-known/mcp.json
```

### MCP操作

以下のMCP操作に対応します。

```text
initialize
tools/list
tools/call
```

クライアントはまずMCP Serverへ接続し、利用可能なツールを取得したうえでEC-CUBEの機能を呼び出せます。

```text
AI Agent
    │
    ▼
initialize
    │
    ▼
tools/list
    │
    ▼
利用可能なToolを取得
    │
    ▼
tools/call
    │
    ▼
EC-CUBE
```

---

## MCPツール

MCP Server は 11 個のツールを公開します。

### 商品カタログ（`catalog.read`）

| ツール | 説明 |
| --- | --- |
| `search_products` | キーワードとカテゴリで商品を検索 |
| `get_product_detail` | 商品詳細（規格・在庫・カテゴリ・画像・タグ） |
| `get_stock` | 規格ごとの在庫 |
| `get_categories` | カテゴリ階層 |
| `get_category_products` | カテゴリに属する商品一覧 |
| `get_tags` | タグ一覧 |
| `search_by_tag` | タグに紐づく商品の検索 |

### 注文履歴（`orders.read`、OAuth）

| ツール | 説明 |
| --- | --- |
| `get_order_history` | ログイン中の会員の注文履歴 |
| `get_order_detail` | 会員の注文 1 件の詳細 |

### 注文受付（`orders.write`、OAuth）

| ツール | 説明 |
| --- | --- |
| `prepare_order` | 商品・金額を検証して注文の下見を返す |
| `place_order` | 下見から注文を確定する |

---

## 認証と OAuth

* `GET /.well-known/mcp.json`（Discovery）は公開です。`OPTIONS /mcp`（CORS preflight）も認証不要です。
* `POST /mcp` は **接続トークンが未設定でも常に認証が必要** です。資格情報は管理画面で設定した接続トークン（`Authorization: Bearer <token>` または `X-MCP-Token: <token>`）または OAuth のアクセストークン（`Authorization: Bearer <token>`）です。未認証のリクエストは `401`（`WWW-Authenticate` に `resource_metadata`）になります。認証失敗は監査ログと warning ログに理由コードと IP ハッシュだけを記録します。
* ChatGPT / Claude は OAuth 2.1 で接続します。会員が店舗にログインして同意画面で許可すると、その会員に紐づいたトークンが発行されます（PKCE `S256`、認可コード + リフレッシュトークン）。
* スコープ: `catalog.read`（商品カタログ）、`orders.read`（注文履歴）、`orders.write`（注文受付）。
* エンドポイント: `/ai-chat-assistant/oauth/authorize`、`/token`、`/revoke`、`/register`（動的クライアント登録）、および `/.well-known/oauth-protected-resource`・`/.well-known/oauth-authorization-server` のメタデータ。
* CORS: `Access-Control-Allow-Origin` は既定では返しません。ブラウザから直接 `/mcp` を呼ぶ場合だけ、管理画面の設定（`mcp_allowed_origins`）に許可する Origin を追加してください。ChatGPT / Claude のようなサーバー間通信には影響しません。

### 注文ツールの制約

注文系ツールは意図的に保守的にしています。OAuth で認証された会員にだけ使え、共有の接続トークンでは注文履歴の参照も注文確定もできません。

* 注文の合計は **5 万円以下**（送料・手数料を含む）。
* お支払方法は、**店舗の管理者が設定画面で選んだ 1 件**だけです。AI が支払方法を選ぶことはできません。未設定のあいだは注文系ツールを使えません。
* 届け先は、その会員の**既定の届け先**だけです。
* `place_order` は `prepare_order` が作った下見（draft）だけを受け付けます。

---

## MCP Discovery

MCP ServerのDiscovery情報を公開します。

```text
GET /.well-known/mcp.json
```

MCPクライアントやAIエージェントが、MCP ServerのエンドポイントやTransport情報を発見するために利用できます。

---

## WebMCP

WebMCPにも対応しています。

MCP Serverがサーバー側からEC-CUBEの機能をAIエージェントへ提供するのに対して、WebMCPは**EC-CUBEのストアフロントとブラウザ上のAIを接続するためのインターフェース**として利用できます。

```text
EC-CUBE Storefront
        │
        ▼
      WebMCP
        │
        ▼
Browser / AI Agent
```

これにより、従来の

```text
人間
 ↓
Chat Widget
 ↓
AI
 ↓
EC-CUBE
```

だけではなく、

```text
Browser AI / AI Agent
        ↓
      WebMCP
        ↓
     EC-CUBE
```

という経路からECサイトの機能をAIへ公開できます。

---

## MCPとWebMCPの違い

|             | MCP Server         | WebMCP          |
| ----------- | ------------------ | --------------- |
| 主な実行場所      | サーバー               | ブラウザ / Webページ   |
| 対象          | MCPクライアント・AIエージェント | ブラウザ上のAI        |
| EC-CUBEとの接続 | HTTP MCP endpoint  | Storefront      |
| 用途          | 外部AIからEC機能を利用      | WebページからAIへ機能公開 |
| 本プラグイン      | 対応                 | 対応              |

両方を利用することで、EC-CUBEを単なる「AIチャット付きECサイト」ではなく、**AIエージェントから利用可能なコマース基盤**として拡張できます。

---

# ベンチマーク

独立した 2 つの計測を行い、別々に公表しています（1 つの点数に合成しません）。

- **Amazon ESCI** — 商品検索・ランキングの品質。
- **τ²-bench** — 顧客との会話で注文を正しく完了できるか（DB の状態・回答・ツールを使ったか）。

## Amazon ESCI — 商品検索・ランキングの品質

[Amazon ESCI](https://github.com/amazon-science/esci-data) は、KDD Cup 2022 ESCI チャレンジの土台になった公開の商品検索データセットです。公式 Task 1（日本語クエリ、`product_locale=jp`、`small_version=1`）を EC-CUBE に対して 2 つのトラックで実測しています。

- **Track B — 実際のカタログを検索。** EC-CUBE のカタログ（79,957 商品）から、EC-CUBE 標準検索、LLM + MCP ツール、Web チャット API の 3 方式で回答します。
- **Track A — ESCI の候補を並べ替え。** ESCI が渡す候補リストを公式 Task 1 の形式で LLM に並べ替えさせ、同じ候補で自前計測したベースラインと比べます。

**Track A と Track B は別のタスクです**（与えられた候補の順位付け vs. カタログ全体からの検索）。別々に読み、トラックをまたいで数字を比べないでください。数字は Track A（再ランキング）が 0.89 前後、Track B（カタログ検索）が 0.35〜0.44 です。

![Amazon ESCI の nDCG: Track B カタログ検索と Track A 候補の再ランキング](../Resource/images/bench-esci.svg)

### Track B — EC-CUBE のカタログ検索（1 試行、検索・チャットの改善後）

| 面 | `esci_repo_ndcg` | `esci_challenge_ndcg` |
| --- | ---: | ---: |
| `ec-cube-standard` — EC-CUBE 標準検索（LLM なし） | 0.3466 | 0.3363 |
| `chat+llm` — Web チャット API | 0.3523 | 0.3398 |
| `mcp+llm` — LLM + MCP ツール | **0.4362** | **0.4227** |

検索とチャットの改善前は同じ 3 方式で 0.0963 / 0.3208 / 0.2066 でした（旧 S4・3 試行、[ESCI_BENCH_RESULTS.md](ESCI_BENCH_RESULTS.md) §4.1）。

### Track A — ESCI 候補の再ランキング（公式 Task 1 の形式、3 試行）

| 順位付け | `esci_repo_ndcg` | `esci_challenge_ndcg` |
| --- | ---: | ---: |
| `random` — 決定的なシャッフル | 0.7468 | 0.7707 |
| `bm25-full` — タイトル + 説明 + 属性 | 0.8420 | 0.8549 |
| `bm25-title` — タイトルのみ | 0.8441 | 0.8574 |
| `llm-candidates` — タイトル + 商品テキスト全体 | 0.8884 | 0.8986 |
| `llm-candidates` — タイトルのみ | **0.8949** | **0.9053** |

### この計測で分かること

- **MCP ツールが 3 方式の中では最も高い。** `mcp+llm` は 0.4362 で、Web チャット API（0.3523）、EC-CUBE 標準検索（0.3466）を上回ります。標準検索は以前クエリ全体を `LIKE` で照合して大半が 0 件でしたが、いまは語分割（`OR`）と候補内 BM25 再ランクで検索します。
- **LLM の再ランキングは公式タスクで古典的なベースラインを上回る。** タイトルのみの `llm-candidates` は 0.8949 で、タイトルの BM25 0.8441、ランダム 0.7468 を上回り、入力トークンはタイトル + 本文（0.8884）の約 4 分の 1 です。
- **外部と比べられる。** ESCI はタスク・正解ラベル・ベースラインの考え方（random / BM25）が公開されています。同じ候補・同じ条件で random と BM25 を自前で実装・計測しているので、研究コミュニティと同じタスクの上で数字を読めます。

### 条件と注意

- モデル `openai/gpt-6-luna`、test 3,123 クエリ / 88,789 判定。**Track B は各面 1 試行（1 面 3,123 エピソード）で、検索・チャットの改善（T6b・T6c）とハーネス修正（T7）の後に計測しました。Track A は旧 S4 の 3 試行（1 面 9,369 エピソード）のままです。** `llm-candidates` と `mcp+llm` は `seed=300`・`reasoning_effort=none`・`max_completion_tokens=1600`、`chat+llm` は製品経由で `Config::max_tokens`（既定 4096）を使い、`seed` も `temperature` も送りません。失敗（回答なし・API エラー）は 0 点として全クエリ分母に含めます。
- **Track B は再計測で、Track A とは別の実行です。** T7 でツール結果の切り詰めが無制限になり、`max_tool_calls` 到達後の最終回答ターンが入ったため、結果資料 §4.1 の旧 Track B とは同じ条件ではありません。改善前後の比較と、100 クエリの同じ条件での A/B は [ESCI_BENCH_RESULTS.md](ESCI_BENCH_RESULTS.md) §4.4 にあります。
- 温度は 0.0 を要求しましたが gpt-6-luna が 0.0 を拒否するため送っていません（モデル既定）。
- 上流の重みが一致していないため nDCG は 2 方式を並記します: `esci_repo_ndcg`（E=1, S=0.01, C=0.1, I=0）と `esci_challenge_ndcg`（E=1, S=0.1, C=0.01, I=0）。外部の数字と比べるときは必ずどちらかを明示してください。
- 公開 README の nDCG 0.83 は別条件・別重みの全体ベースラインで、この数値とは直接比較できません。
- 結果: [ESCI_BENCH_RESULTS.md](ESCI_BENCH_RESULTS.md)（S3 パイロット §3、S4 全体実行 §4.1、改善後の S4 再計測 §4.4、注意 §6）。手法・採点・制約: [`bench/esci/README.md`](../bench/esci/README.md)。Issue: #42。

## τ²-bench — 注文・会話・ポリシー遵守

[τ²-bench](https://github.com/sierra-research/tau2-bench) の方式でも実測しています。
顧客役は全モデル共通で `gpt-4.1-2025-04-14`。1 試行ごとに EC-CUBE の DB をベースラインへ戻してから会話し、
終了後の **DB の状態**、**回答**、**ストアのツールを実際に呼んだか** の 3 つで 1 点にするか判定します。
手順・タスク・採点コードは [`bench/`](../bench/README.md)、結果の詳細は [TAU_BENCH_RESULTS.md](TAU_BENCH_RESULTS.md) にあります。

| 面 | `openai/gpt-4o` | `anthropic/claude-sonnet-5` | `gemini/gemini-3.6-flash` |
| --- | ---: | ---: | ---: |
| MCP サーバー — pass^1（19 タスク × 3 試行） | 0.719 | **0.877** | **0.877** |
| MCP サーバー — pass^3 | 0.632 | 0.842 | 0.842 |
| Web チャット — pass^1（7 タスク × 3 試行） | 0.857 | 0.857 | 0.857 |
| Web チャット — pass^3 | 0.857 | 0.857 | 0.857 |

*pass^1 = 1 点になったエピソードの割合、pass^3 = 3 回中 3 回とも成功したタスクの割合。
2026-12-30〜31 に、プラグインを有効にした使い捨ての EC-CUBE 4.2 ストアで計測。
モデル別のグラフは [TAU_BENCH_RESULTS.md](TAU_BENCH_RESULTS.md) にあります。*

### この計測で分かること

- **回答が「モデルの記憶」ではなくストアのデータに基づく。** 在庫 1 個・販売上限 2 個・他会員の注文・販売停止商品など
  「断るのが正解」のタスクは、先にストアのツールを呼んで確かめたときだけ 1 点になります。もっともらしい一般論は 0 点です。
  今回の失敗 39 件のうち 35 件がまさにこの形（ツールを 1 回も呼ばずに回答）でした。
- **注文が勝手に増えない。** 全 171 件の MCP エピソードのうち、想定と違う状態になったのは 3 件だけでした。
  残り 168 件は、注文するタスクでは期待どおりの注文が 1 件、しないタスクでは注文・下見とも 0 件のまま終わっています。
- **モデルを根拠をもって選べる。** MCP 面では Claude Sonnet 5 と Gemini 3.6 Flash が同じ pass^1（0.877）で、
  1 エピソードあたりの費用は Gemini が約 3 分の 1（$0.020 対 $0.066）。GPT-4o は同じタスクで 0.16 低く $0.029 です。
- **再現できる。** タスク・期待値・採点コード・Docker 一式が [`bench/`](../bench/README.md) に入っており、
  `make bench-run` で上記の数値を自分の環境で取り直せます。

弱点: 断るのが正解の場面でツールを呼ばずに答えてしまうことが多く（上記の「一般論」の失敗）、
読み取り専用の Web チャット 7 タスクでは 3 モデルとも 0.857 で差が出ません（タスク数が少なく天井が近い面です）。

---

# AI + 定型回答のハイブリッド

すべての問い合わせをAIへ送信する必要はありません。

「返品」「送料」「営業時間」など、回答が決まっている質問にはシナリオ機能を利用できます。

```text
購入者
   │
   ▼
問い合わせ
   │
   ▼
シナリオに一致？
   │
   ├── YES ──→ 定型回答
   │
   └── NO
        │
        ▼
       AI
        │
        ├── 商品情報
        └── ナレッジ
             │
             ▼
            回答
```

定型質問ではAI APIを呼び出さないため、

* AI APIコスト削減
* レスポンス高速化
* 回答内容の統一

にも利用できます。

---

# 最短セットアップ

基本的なAIチャットを開始するために、すべての機能を設定する必要はありません。

## 1. プラグインをインストール

GitHub Releaseなどからプラグインパッケージを取得してEC-CUBEへインストールします。

CLIの場合：

```bash
php bin/console eccube:plugin:install --code=AiChatAssistant42
php bin/console eccube:plugin:enable --code=AiChatAssistant42
```

EC-CUBE管理画面から有効化することもできます。

---

## 2. APIキーを設定

EC-CUBE管理画面からプラグイン設定を開きます。

```text
設定
└── AIチャットアシスタント
      └── プラグイン設定
```

以下のいずれかのAPIキーを設定します。

* OpenAI
* Anthropic
* Google Gemini

---

## 3. チャットを有効化

「チャットを有効にする」をONにします。

フロントエンドへAIチャットウィジェットが表示されます。

**基本的なセットアップはこれだけです。**

ナレッジ、シナリオ、通知、アクセス制御などは必要に応じて設定できます。

---

# 購入者側の機能

## レスポンシブチャット

PC / スマートフォンに対応したチャットウィジェットを表示します。

ショップデザインに合わせて以下を変更できます。

* ウィジェットカラー
* サイズ
* 表示位置
* AIアシスタント表示名
* 初回メッセージ

---

## 複数ターンの会話

同じセッション内では過去の会話を参照し、文脈を維持できます。

```text
「初心者向けの商品を教えて」
          ↓
「その中で一番安いものは？」
          ↓
「それの在庫は？」
```

このような質問を一連の会話として処理できます。

---

## メール回答依頼

AIチャットだけでは解決できなかった場合、購入者はショップへ回答を依頼できます。

```text
AIチャット
    │
    ▼
解決できない
    │
    ▼
メール回答を依頼
    │
    ▼
店舗スタッフ
    │
    ▼
有人対応
```

AIですべての問い合わせを完結させるのではなく、人によるサポートへ引き継げる設計です。

---

# 管理画面

AIチャットの設定から運用状況の分析まで、EC-CUBE管理画面から行えます。

| ページ     | 主な機能                        |
| ------- | --------------------------- |
| ダッシュボード | 総会話数・解決率・エラー率・平均応答時間        |
| プラグイン設定 | AIプロバイダ・モデル・APIキー・システムプロンプト |
| チャット履歴  | 購入者とAIの会話履歴                 |
| 統計・レポート | プロバイダ別・モデル別・時間帯別分析          |
| ナレッジ管理  | FAQ・ショップ独自情報                |
| シナリオ管理  | キーワードによる定型回答                |
| アクセスルール | IP・時間帯・ブロックワード              |
| デザイン設定  | 色・サイズ・位置・表示名                |
| 通知ルール   | メール・Webhook・LINE通知          |

---

# ダッシュボード

AIチャットの運用状況を確認できます。

主なKPI：

* 総会話数
* 解決率
* エラー率
* 平均応答時間
* プロバイダ別利用状況
* モデル別利用状況
* 時間帯別リクエスト
* 未対応メール返信

単にAIチャットを設置するだけではなく、

```text
利用
 ↓
計測
 ↓
分析
 ↓
頻出質問を発見
 ↓
ナレッジ / シナリオ改善
 ↓
回答品質向上
```

という改善サイクルを回せます。

---

# ナレッジ管理

EC-CUBEの商品情報だけでは回答できないショップ独自情報を登録できます。

例えば、

```text
タイトル:
返品・交換について

カテゴリ:
返品・交換

本文:
商品到着後7日以内、
未開封の商品に限り返品できます。
```

と登録すると、AIが回答時のナレッジとして利用します。

利用例：

* 返品・交換
* 配送
* 送料
* 支払方法
* 商品の使い方
* 店舗情報
* ショップ独自FAQ

---

# シナリオ管理

特定の質問に対して、AIを利用せず定型回答できます。

```text
キーワード:
返品

マッチ:
部分一致

回答:
返品は商品到着後7日以内、
未開封の商品に限り受け付けています。
```

対応するマッチ方式：

| タイプ  | 動作            |
| ---- | ------------- |
| 完全一致 | 入力内容が完全に一致    |
| 部分一致 | 入力内容にキーワードを含む |
| 正規表現 | 正規表現による判定     |

複数のシナリオが一致した場合は優先度によって回答を決定します。

---

# チャット履歴・分析

購入者とAIの会話を管理画面から確認できます。

記録される主な情報：

* ユーザー入力
* AI回答
* セッション
* AIプロバイダ
* AIモデル
* 応答時間
* トークン使用量
* エラー
* 使用したツール
* メール回答依頼

チャット履歴から頻出質問を発見し、ナレッジやシナリオへ追加できます。

```text
購入者の質問
      │
      ▼
チャット履歴
      │
      ▼
頻出質問を発見
      │
      ▼
ナレッジ / シナリオへ追加
      │
      ▼
回答品質を改善
```

---

# 統計・レポート

チャット利用状況を分析できます。

主な分析対象：

* AIプロバイダ別
* AIモデル別
* 時間帯別
* エラー状況
* 応答時間
* 利用状況

CSV出力にも対応しています。

---

# アクセス制御

AI APIの不正利用や不要なリクエストを抑えるため、アクセスルールを設定できます。

対応ルール：

* IPアドレス
* 時間帯
* ブロックワード

通常のチャットに加えて、MCP HTTPエンドポイントにもレート制限を実装しています。

店頭の公開 API（`/api/ai-chat-assistant/*`）は API キーを埋め込めないため認証を付けず、
次の仕組みで守っています。

* 並列リクエストでも効く原子的なレート制限（プロセス間ロック）:
  * `chat`: 設定 `rate_limit_per_minute` の値 N で session N/分・IP 2N/分
  * `email-reply-request`: session 10/時・IP 10/時
  * `feedback`: IP 60/時
* JSON ボディ 32 KiB の上限（超過は 413）。既存の `message` 2000 文字上限も維持

---

# 通知

問い合わせ状況に応じて通知できます。

対応：

* メール
* Webhook
* LINE

AIだけで処理せず、人による対応が必要な問い合わせを店舗運営へつなげる用途に利用できます。

---

# セキュリティ

ECサイトでAIや外部エージェントを利用することを前提として、複数のセキュリティ対策を実装しています。

主な対策：

* CSRF保護は状態を変える認証済みの入口に限定: 管理画面の設定保存などの POST（EC-CUBE の `isTokenValid` + `_token`）と OAuth 同意画面の POST（`_token`）。公開チャット API（`/api/ai-chat-assistant/*`）はステートレスなので CSRF トークンを使わず、原子的なレート制限と入力上限で守る
* APIキーのマスク表示
* ログ匿名化
* シナリオ入力検証
* 正規表現インジェクション対策
* 並列リクエストでも効く原子的レート制限（session / IP / MCP ツール単位）
* MCP レート制限（会員・トークン・IP単位）
* MCPツール単位レート制限
* 公開チャット API の入力上限（JSON ボディ 32 KiB、message 2000 文字）
* JSON-RPC 2.0検証
* Content-Type検証
* SQLワイルドカードのエスケープ
* 内部エラー情報のサニタイズ

MCPレスポンスでは、SQLSTATE、Doctrine、内部DBテーブル名、PHPファイル名などの内部情報が外部へ漏洩しないようエラーメッセージをサニタイズします。

---

# テスト・品質管理

MCP HTTPインターフェースについてPlaywrightによるE2Eテストを用意しています。

テスト対象には以下を含みます。

* MCP Discovery
* initialize
* tools/list
* tools/call
* HTTPリクエスト検証
* エラー処理
* レート制限
* セキュリティ関連レスポンス

PHPコードでは以下の品質管理ツールを利用しています。

* PHPUnit
* PHP_CodeSniffer
* PHPStan
* PHPMD
* PHPMetrics

コード品質チェック：

```bash
composer quality
```

メトリクスレポートを含める場合（CIパイプラインでの利用を想定）：

```bash
composer quality:ci
```

---

# 対応環境

## EC-CUBE

* EC-CUBE 4.2（Symfony 5.4）
* EC-CUBE 4.3（Symfony 6.4）

## PHP

```text
PHP >= 8.1
```

## データベース

* MySQL
* PostgreSQL
* SQLite（主に開発・テスト用途）

MySQL / PostgreSQL間のLIKE検索や真偽値処理など、DBMS間の差異についても互換性を考慮しています。

---

# アーキテクチャ

AIチャットアシスタントは、大きく3つのAIアクセス経路を提供します。

```text
                       EC-CUBE
                          │
               ┌──────────┴──────────┐
               │                     │
        Product Catalog         Store Knowledge
               │                     │
               └──────────┬──────────┘
                          │
                          ▼
                 AI Chat Assistant
                          │
        ┌─────────────────┼─────────────────┐
        │                 │                 │
        ▼                 ▼                 ▼
     OpenAI           Anthropic          Gemini


        ┌─────────────────────────────────┐
        │        AI Access Layer          │
        └─────────────────────────────────┘

              │             │
      ┌───────┴───────┐     └──────────────┐
      ▼               ▼                    ▼

 Chat Widget      MCP Server             WebMCP
      │               │                    │
      ▼               ▼                    ▼
   購入者       External AI Agent     Browser AI
```

つまり、

```text
Human → Chat → AI → EC-CUBE

AI Agent → MCP → EC-CUBE

Browser AI → WebMCP → EC-CUBE
```

という複数のアクセスモデルを1つのEC-CUBEプラグインで扱います。

---

# 開発

リポジトリを取得します。

```bash
git clone https://github.com/routeflags/ec-cube-ai-chat-assistant42.git
cd ec-cube-ai-chat-assistant42
```

依存関係をインストールします。

```bash
composer install
```

品質チェック：

```bash
composer quality
```

メトリクスレポートを含める場合（CIパイプラインでの利用を想定）：

```bash
composer quality:ci
```

---

# プロジェクト構成

```text
AiChatAssistant42/
├── Controller/
├── Entity/
├── EventListener/
├── EventSubscriber/
├── Repository/
├── Resource/
├── Service/
├── Command/
├── DoctrineMigrations/
├── Twig/
├── Tests/
├── Documents/
├── e2e/
├── bin/
├── composer.json
└── README.md
```

---

# 変更履歴

リリースごとの追加機能、修正、セキュリティ変更については、

[CHANGELOG](CHANGELOG.md)

を参照してください。

---

# バグ報告・機能提案

バグ報告や機能提案はGitHub Issuesで受け付けています。

https://github.com/routeflags/ec-cube-ai-chat-assistant42/issues

報告時には可能であれば以下を記載してください。

* EC-CUBEバージョン
* PHPバージョン
* データベース
* プラグインバージョン
* 再現手順
* 期待する動作
* 実際の動作
* エラーログ（機密情報を除く）

---

# コントリビューション

Issue、バグ報告、ドキュメント改善、Pull Requestを歓迎します。

大きな変更を行う場合は、実装前にIssueで提案してください。

Pull Requestでは可能な範囲で、

* 既存コードスタイルとの整合
* テストの追加
* 静的解析
* 既存機能への影響確認

をお願いします。


# ライセンス

このプロジェクトは **GPL-2.0-only** ライセンスで公開されています。

詳細についてはリポジトリのライセンスファイルを参照してください。

---

# 開発元

**ROUTE FLAGS Co., Ltd.**

GitHub:

https://github.com/routeflags

Web:

https://blog.routeflags.com/

---

# AI × Commerce × MCP × WebMCP

AIチャットアシスタントは、ECサイトへチャットボットを追加するだけのプラグインではありません。

EC-CUBEの商品データ、ショップ独自ナレッジ、AIモデル、MCP、WebMCPを接続することで、

```text
EC-CUBE
   +
Commerce Data
   +
AI
   +
MCP
   +
WebMCP
```

を一つのオープンソースプラグインとして提供します。

目指しているのは、**人間がAIへ質問するECサイトだけではなく、AIエージェント自身が商品を発見し、ECサイトの機能を利用できるコマース基盤**です。

EC-CUBEを、AIエージェント時代のオープンなコマースプラットフォームへ。
