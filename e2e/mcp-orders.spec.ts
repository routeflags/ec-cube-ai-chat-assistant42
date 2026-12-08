import { test, expect, request, APIRequestContext } from '@playwright/test';
import { createHash, randomBytes } from 'node:crypto';

/**
 * 注文書き込み（orders.write）の HTTP e2e。
 *
 * 実際に注文を作るため、**明示フラグとフィクスチャがある時だけ**実行する。
 * 何も無ければ skip（`mcp.spec.ts` と同じ graceful skip の流儀）。
 *
 * 実行:
 *   E2E_MCP_ORDERS=1 \
 *   E2E_MCP_ORDERS_BASE_URL=http://localhost:8088 \
 *   E2E_MCP_ORDERS_EMAIL=buyer@example.com \
 *   E2E_MCP_ORDERS_PASSWORD=password \
 *   E2E_MCP_ORDERS_PRODUCT_CLASS_ID=1 \
 *   E2E_MCP_ORDERS_CLIENT_ID=<登録済みクライアント> \
 *   E2E_MCP_ORDERS_REDIRECT_URI=https://example.test/callback \
 *   npx playwright test e2e/mcp-orders.spec.ts --reporter=list
 *
 * 前提（フィクスチャ）:
 *   - 会員（メール・パスワード）と既定の届け先（都道府県 + 住所1）
 *   - 公開中・在庫あり・販売制限なしの規格
 *   - 管理画面で「注文ツールの支払方法」を設定済み（`mcp_order_payment_id`）
 *     未設定なら prepare_order は必ず失敗する（仕様）。
 *   - OAuth クライアント（`client_id` + 登録済み `redirect_uri`）
 *   redirect_uri は到達可能でなくてよい（Location ヘッダだけ読む）。
 *
 * フロー: 会員ログイン → 同意画面（PKCE）→ コード → /token → Bearer で /mcp →
 *   prepare_order → place_order → get_order_history に反映
 */

const baseURL =
  process.env.E2E_MCP_ORDERS_BASE_URL || process.env.E2E_BASE_URL || 'http://localhost:8080';
const email = process.env.E2E_MCP_ORDERS_EMAIL || '';
const password = process.env.E2E_MCP_ORDERS_PASSWORD || '';
const productClassId = Number(process.env.E2E_MCP_ORDERS_PRODUCT_CLASS_ID || 0);
const clientId = process.env.E2E_MCP_ORDERS_CLIENT_ID || '';
const redirectUri = process.env.E2E_MCP_ORDERS_REDIRECT_URI || '';
const quantity = Number(process.env.E2E_MCP_ORDERS_QUANTITY || 1);

const missingFixtures = [
  process.env.E2E_MCP_ORDERS !== '1' && 'E2E_MCP_ORDERS=1',
  !email && 'E2E_MCP_ORDERS_EMAIL',
  !password && 'E2E_MCP_ORDERS_PASSWORD',
  !productClassId && 'E2E_MCP_ORDERS_PRODUCT_CLASS_ID',
  !clientId && 'E2E_MCP_ORDERS_CLIENT_ID',
  !redirectUri && 'E2E_MCP_ORDERS_REDIRECT_URI',
].filter((value): value is string => typeof value === 'string');

// 実注文を作るので、明示フラグとフィクスチャが揃っているときだけ動かす。
test.skip(
  missingFixtures.length > 0,
  `orders e2e needs: ${missingFixtures.join(', ')} (実注文を作るため明示指定のみ)`,
);

test.beforeAll(async () => {
  try {
    const ctx = await request.newContext();
    const res = await ctx.get(`${baseURL}/`, { timeout: 2_000 });
    await ctx.dispose();
    if (!res.ok() && res.status() >= 500) {
      test.skip(true, `E2E target not reachable at ${baseURL} (GET / => ${res.status()})`);
    }
  } catch {
    test.skip(true, `E2E target not reachable at ${baseURL}`);
  }
});

/** PKCE の verifier / challenge（S256）。 */
function pkcePair(): { verifier: string; challenge: string } {
  const verifier = base64url(randomBytes(32));
  const challenge = base64url(createHash('sha256').update(verifier).digest());
  return { verifier, challenge };
}

function base64url(buffer: Buffer): string {
  return buffer.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function randomState(): string {
  return base64url(randomBytes(16));
}

/**
 * HTML から input を拾う（form のブロック名に依存しない）。
 */
function findInput(html: string, namePattern: RegExp): { name: string; value: string } | null {
  const inputs = [...html.matchAll(/<input\b[^>]*>/g)].map((match) => match[0]);
  for (const input of inputs) {
    const name = /name="([^"]+)"/.exec(input)?.[1];
    if (name === undefined) continue;
    if (!namePattern.test(name)) continue;
    const value = /value="([^"]*)"/.exec(input)?.[1] ?? '';
    return { name, value };
  }
  return null;
}

function decodeEntities(value: string): string {
  return value
    .replace(/&amp;/g, '&')
    .replace(/&quot;/g, '"')
    .replace(/&#039;/g, "'")
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>');
}

/**
 * 会員ログイン（EC-CUBE のマイページログイン）。
 */
async function login(api: APIRequestContext): Promise<void> {
  const page = await api.get(`${baseURL}/mypage/login`);
  expect(page.status(), 'login page').toBe(200);
  const html = await page.text();

  const emailInput = findInput(html, /(\[login_email\]|^login_email)$/);
  const passInput = findInput(html, /(\[login_pass\]|^login_pass)$/);
  // EC-CUBE 4.2 のログインフォームは `_csrf_token`、4.3 系は
  // `customer_login[_token]`。どちらでも動くように両方を受ける。
  const csrfInput = findInput(html, /(_csrf_token|\[_token\])$/);
  expect(emailInput, 'login_email input').not.toBeNull();
  expect(passInput, 'login_pass input').not.toBeNull();
  expect(csrfInput, 'login CSRF token input').not.toBeNull();

  const res = await api.post(`${baseURL}/mypage/login`, {
    form: {
      [emailInput!.name]: email,
      [passInput!.name]: password,
      [csrfInput!.name]: csrfInput!.value,
    },
    maxRedirects: 0,
  });

  expect([302, 303], 'login redirect').toContain(res.status());
}

/**
 * 同意画面を開いて許可し、認可コードを取り出す。
 *
 * redirect_uri は外部（例: https://example.test/callback）なので、
 * リダイレクトは追わずに Location から `code` を読む。
 */
async function authorize(api: APIRequestContext, challenge: string, state: string): Promise<string> {
  const query = new URLSearchParams({
    response_type: 'code',
    client_id: clientId,
    redirect_uri: redirectUri,
    code_challenge: challenge,
    code_challenge_method: 'S256',
    // 履歴の確認まで 1 本で通すので、読み取りも同時に要求する。
    scope: 'orders.read orders.write',
    resource: `${baseURL}/mcp`,
    state,
  });

  const consentPage = await api.get(`${baseURL}/ai-chat-assistant/oauth/authorize?${query.toString()}`);
  expect(consentPage.status(), 'consent page').toBe(200);
  const html = await consentPage.text();

  const csrf = findInput(html, /^_token$/);
  expect(csrf, 'consent _token').not.toBeNull();

  const hidden: Record<string, string> = {};
  for (const input of html.matchAll(/<input\b[^>]*type="hidden"[^>]*>/g)) {
    const tag = input[0];
    const name = /name="([^"]+)"/.exec(tag)?.[1];
    const value = /value="([^"]*)"/.exec(tag)?.[1] ?? '';
    if (name !== undefined && name !== '_token') {
      hidden[name] = decodeEntities(value);
    }
  }
  expect(hidden.client_id, 'consent carries client_id').toBe(clientId);

  const approve = await api.post(`${baseURL}/ai-chat-assistant/oauth/authorize`, {
    form: { ...hidden, _token: csrf!.value, decision: 'approve' },
    maxRedirects: 0,
  });

  expect([302, 303], 'consent redirect').toContain(approve.status());
  const location = approve.headers()['location'] || '';
  const code = new URL(location).searchParams.get('code');
  expect(code, 'authorization code').toBeTruthy();
  expect(new URL(location).searchParams.get('state')).toBe(state);

  return code!;
}

/**
 * 認可コードをアクセストークンに交換する（PKCE）。
 */
async function exchangeToken(
  api: APIRequestContext,
  code: string,
  verifier: string,
): Promise<{ access_token: string; scope: string }> {
  const res = await api.post(`${baseURL}/ai-chat-assistant/oauth/token`, {
    form: {
      grant_type: 'authorization_code',
      code,
      code_verifier: verifier,
      client_id: clientId,
      redirect_uri: redirectUri,
      resource: `${baseURL}/mcp`,
    },
  });

  expect(res.status(), 'token status').toBe(200);
  const body = await res.json();
  expect(body.access_token, 'access_token').toBeTruthy();
  expect(body.scope).toContain('orders.write');

  return body;
}

/**
 * /mcp の tools/call を Bearer 付きで呼ぶ。
 */
async function callTool(
  api: APIRequestContext,
  token: string,
  name: string,
  args: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  const res = await api.post(`${baseURL}/mcp`, {
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json, text/event-stream',
      Authorization: `Bearer ${token}`,
    },
    data: {
      jsonrpc: '2.0',
      id: 1,
      method: 'tools/call',
      params: { name, arguments: args },
    },
  });

  expect(res.status(), `${name} status`).toBe(200);
  const body = await res.json();
  const text = body.result?.content?.[0]?.text;
  expect(typeof text, `${name} text`).toBe('string');

  // 失敗はツール応答の error キーで返る（McpHttpService は isError も付ける）。
  return JSON.parse(text) as Record<string, unknown>;
}

// ---------------------------------------------------------------------------
//  OAuth（orders.write）→ prepare_order → place_order → get_order_history
// ---------------------------------------------------------------------------
test.describe('T-12 orders.write: OAuth 経由の注文確定', () => {
  test('prepare → place → history に反映される', async () => {
    test.setTimeout(60_000);
    const api = await request.newContext();

    await login(api);
    const { verifier, challenge } = pkcePair();
    const state = randomState();
    const code = await authorize(api, challenge, state);
    const tokens = await exchangeToken(api, code, verifier);

    // 1. 下見。まだ注文は作られない。
    const prepared = await callTool(api, tokens.access_token, 'prepare_order', {
      items: [{ product_class_id: productClassId, quantity }],
    });

    expect(prepared.error, `prepare_order error: ${String(prepared.error)}`).toBeUndefined();
    expect(prepared.prepared).toBe(true);
    const token = prepared.token;
    expect(typeof token).toBe('string');
    expect(prepared.expires_at).toBeTruthy();
    expect(prepared.amounts).toBeTruthy();
    expect(JSON.stringify(prepared)).not.toContain('customer_id');

    // 2. 確定。order_no が採番され、応答に token は含まれない。
    const placed = await callTool(api, tokens.access_token, 'place_order', { token: token as string });

    expect(placed.error, `place_order error: ${String(placed.error)}`).toBeUndefined();
    expect(placed.placed).toBe(true);
    expect(String(placed.order_no)).not.toBe('');
    expect(placed.order_date).toBeTruthy();
    expect(JSON.stringify(placed)).not.toContain(token as string);

    // 3. 履歴に反映される（購入処理中の受注は混ざらない）。
    const history = await callTool(api, tokens.access_token, 'get_order_history', { limit: 20 });
    const orderNos = (Array.isArray(history) ? history : []).map(
      (order: { order_no?: string }) => order.order_no,
    );
    expect(orderNos).toContain(placed.order_no);

    // 4. 同じ token の 2 回目は失敗する（1 回だけ）。
    const again = await callTool(api, tokens.access_token, 'place_order', { token: token as string });
    expect(String(again.error || '')).toContain('Draft not found');

    await api.dispose();
  });
});
