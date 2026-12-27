# OpenAI ChatGPT プラグイン提出パッケージ（雛形）

ChatGPT のプラグインディレクトリに提出する ZIP のソースです（#41・G4）。

- `plugin.json`: リスティング（interface）・審査資料（review）・公開設定（publication）の下書き
- `mcp.json`: 固定 URL のゲートウェイ向け MCP / OAuth 設定
- `assets/icon.png`: `Resource/images/icon.png`（189×189 正方形）を流用
- `tool-catalog.json`: ゲートウェイが同梱する 11 ツール（商品カタログ 7 + 注文読み取り 2 + 注文書き込み 2）のカタログ（`bin/export-tool-catalog.php` で生成。ZIP には入れない）。形は `{version, instructions, tools: [{name, title, description, inputSchema, annotations, securitySchemes}]}`

## ZIP の生成

```bash
make chatgpt-plugin-package
# or: ./bin/chatgpt-plugin-package.sh --output /tmp/chatgpt-plugin.zip
```

展開して `plugin.json` / `mcp.json` / `assets/icon.png` が揃うことを確認できます。
バージョンは `composer.json` / `eccube-plugin.yaml` / `Service/McpHttpService.php` の
`SERVER_VERSION` と照合し、不一致なら失敗します（`bin/render-chatgpt-plugin.php`）。

## 提出前に差し替える値

`openai-plugin/plugin.json` と `openai-plugin/mcp.json` はプレースホルダを含みます。
ビルド時に環境変数で差し替えられます（ソースは書き換えない）。

| 環境変数 | 対応先 | 既定値（プレースホルダ） |
| --- | --- | --- |
| `CHATGPT_GATEWAY_URL` | `mcp.json` の `url` と OAuth エンドポイント | `https://mcp.example.com` |
| `CHATGPT_AUTHORIZATION_URL` | `mcp.json` `auth.authorizationUrl` | `${CHATGPT_GATEWAY_URL}/oauth/authorize` |
| `CHATGPT_TOKEN_URL` | `mcp.json` `auth.tokenUrl` | `${CHATGPT_GATEWAY_URL}/oauth/token` |
| `CHATGPT_REGISTRATION_URL` | `mcp.json` `auth.registrationUrl` | `${CHATGPT_GATEWAY_URL}/oauth/register` |
| `CHATGPT_WEBSITE_URL` | `interface.websiteUrl` | `https://example.com/ec-cube-ai-chat-assistant` |
| `CHATGPT_SUPPORT_URL` | `interface.supportUrl` | 同上 `/support` |
| `CHATGPT_PRIVACY_URL` | `interface.privacyPolicyUrl` | 同上 `/privacy` |
| `CHATGPT_TERMS_URL` | `interface.termsOfServiceUrl` | 同上 `/terms` |
| `CHATGPT_DEMO_VIDEO_URL` | `review.video_url` | `https://example.com/.../demo-video` |

4 つの公開 URL は同じ発行者で HTTPS 常設し、プライバシーポリシーには
`Documents/CHATGPT_PLUGIN_PLAN.md` §5.2 S5 の項目（OpenAI へ送るデータ・MCP が
返すユーザー関連データ・監査ログと保持期間・越境移転・問い合わせ窓口）を記載してください。

## 審査資料の下書き

`plugin.json` の `extensions.com.openai.review` / `publication` に、
`Documents/CHATGPT_PLUGIN_PLAN.md` 付録 A / B をベースにした下書きを入れています。

- 正例 5 / 負例 3 のテストケース: `review.test_cases`
- デモ動画 URL: `review.video_url`（提出前に実 URL へ）
- 注釈の根拠: `review.annotation_justifications`
- リリースノート: `publication.release_notes`
- コマース申告: `review.commerce` / `review.commerce_description`

審査用アカウント・ログイン手順・実機確認結果はダッシュボードの Review details に
入力し、ZIP には書きません（S10）。
