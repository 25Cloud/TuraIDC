import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 管理端 Passkey（WebAuthn）。
 *
 * 覆盖三件事：
 * 1. 个人中心 /user/index 的「账号安全」卡片是 2FA / Passkey 的冗余入口
 *    （不是只有右上角菜单），2FA 状态与 Passkey 列表都渲染。
 * 2. 添加 Passkey 的浏览器侧流程：注册挑战 → navigator.credentials.create →
 *    attestation 以 base64url 回传（stub 认证器，断言字段与编码）。
 * 3. 登录页的「用 Passkey 登录」入口与空账号提示。
 */

const ADMIN = {
  id: 1,
  username: 'passkey-admin',
  nickname: 'passkey-admin',
  email: 'admin@example.com',
  role: 'super_admin',
  permissions: ['*'],
};

interface PasskeyItem {
  id: number;
  label: string;
  transports: string[];
  created_at: string | null;
  last_used_at: string | null;
}

interface MockOptions {
  passkeys?: PasskeyItem[];
  twoFactorEnabled?: boolean;
  onDelete?: (id: number) => void;
  onRegister?: (body: Record<string, unknown>) => void;
}

const INITIAL_PASSKEYS: PasskeyItem[] = [
  {
    id: 7,
    label: 'MacBook 触控 ID',
    transports: ['internal'],
    created_at: '2026-12-15T10:00:00+08:00',
    last_used_at: null,
  },
];

async function mockAdmin(page: Page, options: MockOptions = {}) {
  const passkeys = [...(options.passkeys ?? INITIAL_PASSKEYS)];
  const calls: string[] = [];

  await page.route('**/api/v2/site/config**', async (route: Route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { site_name: '测试站点' } }),
    });
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    calls.push(`${method} ${url.pathname}`);

    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data, message: 'ok' }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: ADMIN, features: {} });
    }

    if (url.pathname.endsWith('/auth/2fa/status')) {
      return respond({
        enabled: options.twoFactorEnabled === true,
        pending_setup: false,
        enabled_at: null,
        last_used_at: null,
        recovery_codes_remaining: 0,
        locked_until: null,
      });
    }

    if (url.pathname.endsWith('/auth/passkey/register/options')) {
      return respond({
        publicKey: {
          challenge: 'Y2hhbGxlbmdlLWJ5dGVz',
          rp: { id: 'localhost', name: 'TuraIDC' },
          user: { id: 'MS41YWRtaW4=', name: ADMIN.username, displayName: ADMIN.nickname },
          pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
          timeout: 300000,
          excludeCredentials: [],
        },
        challenge_token: 'challenge-token-for-passkey',
      });
    }

    if (url.pathname.endsWith('/auth/passkey/register') && method === 'POST') {
      options.onRegister?.(route.request().postDataJSON() as Record<string, unknown>);
      passkeys.push({
        id: 8,
        label: '新建的设备',
        transports: ['internal'],
        created_at: '2026-12-15T11:00:00+08:00',
        last_used_at: null,
      });
      return respond({ credential: { id: 8, label: '新建的设备' } });
    }

    if (url.pathname.endsWith('/auth/passkey') && method === 'GET') {
      return respond({ items: passkeys });
    }

    if (url.pathname.includes('/auth/passkey/') && method === 'DELETE') {
      const id = Number(url.pathname.split('/').pop());
      options.onDelete?.(id);
      const index = passkeys.findIndex((item) => item.id === id);
      if (index >= 0) passkeys.splice(index, 1);
      return respond(null);
    }

    if (url.pathname.endsWith('/auth/passkey/login/options')) {
      return respond({
        publicKey: {
          challenge: 'bG9naW4tY2hhbGxlbmdl',
          rpId: 'localhost',
          allowCredentials: [{ type: 'public-key', id: 'Y3JlZGVudGlhbC1pZA' }],
          timeout: 300000,
          userVerification: 'required',
        },
        challenge_token: 'login-challenge-token',
        user_id: 1,
      });
    }

    return respond({});
  });

  // 登录态：与其余 e2e 一致，addInitScript 写 admin_token（会话驱动会读它）
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'passkey-e2e-token');
  });

  return calls;
}

test.describe('管理端 Passkey', () => {
  test('个人中心 /user/index 内嵌账号安全卡片：2FA 状态与 Passkey 列表', async ({ page }) => {
    await mockAdmin(page, { twoFactorEnabled: true });
    await page.goto('/user/index', { waitUntil: 'domcontentloaded' });

    // 冗余入口：个人中心页面里就能看到并管理 2FA / Passkey
    const card = page.locator('.account-security-card');
    await expect(card).toBeVisible();
    await expect(card.getByText('Passkey（通行密钥）')).toBeVisible();

    // 2FA 区块：状态 + 管理入口
    await expect(card.getByText('已开启', { exact: true })).toBeVisible();
    await expect(card.getByRole('button', { name: '管理两步验证' })).toBeVisible();

    // Passkey 列表：已有设备可删除，也可添加新设备
    await expect(card.getByText('MacBook 触控 ID')).toBeVisible();
    await expect(card.getByRole('button', { name: '添加 Passkey' })).toBeVisible();
    await expect(card.getByRole('button', { name: '删除' })).toBeVisible();
  });

  test('未开启 2FA 时卡片显示未开启与设置入口', async ({ page }) => {
    await mockAdmin(page, { twoFactorEnabled: false, passkeys: [] });
    await page.goto('/user/index', { waitUntil: 'domcontentloaded' });

    const card = page.locator('.account-security-card');
    // 内嵌的两步验证弹窗也会渲染同文案的 tag，取第一个（卡片状态行）
    await expect(card.getByText('未开启', { exact: true }).first()).toBeVisible();
    await expect(card.getByText('还没有绑定 Passkey。')).toBeVisible();
    await expect(card.getByRole('button', { name: '添加 Passkey' })).toBeVisible();
  });

  test('删除 Passkey 调 DELETE 接口并刷新列表', async ({ page }) => {
    const deleted: number[] = [];
    await mockAdmin(page, { onDelete: (id) => deleted.push(id) });
    await page.goto('/user/index', { waitUntil: 'domcontentloaded' });

    const card = page.locator('.account-security-card');
    await expect(card.getByText('MacBook 触控 ID')).toBeVisible();
    await card.getByRole('button', { name: '删除' }).click();

    // popconfirm 的确认按钮（TDesign 弹层渲染在 body，文案「确定」）
    await page.getByRole('button', { name: '确定', exact: true }).last().click();

    await expect(card.getByText('还没有绑定 Passkey。')).toBeVisible();
    expect(deleted).toEqual([7]);
  });

  test('添加 Passkey：注册挑战 → credentials.create → 回传 base64url attestation', async ({ page }) => {
    const registered: Record<string, unknown>[] = [];
    await mockAdmin(page, { passkeys: [], onRegister: (body) => registered.push(body) });

    // stub 一个认证器：navigator.credentials.create 返回固定的大端序字节，
    // 验证前端把 ArrayBuffer 正确编码成 base64url 再提交。
    await page.addInitScript(() => {
      const publicKeyCredential = class {};
      Object.assign(publicKeyCredential, {
        isUserVerifyingPlatformAuthenticatorAvailable: async (): Promise<boolean> => true,
      });
      Object.defineProperty(window, 'PublicKeyCredential', { configurable: true, value: publicKeyCredential });

      const fakeCredential = {
        rawId: new Uint8Array([1, 2, 3, 4]).buffer,
        response: {
          clientDataJSON: new TextEncoder().encode('{"type":"webauthn.create"}').buffer,
          attestationObject: new Uint8Array([5, 6, 7, 8, 250, 251]).buffer,
          getTransports: () => ['internal'],
        },
      };

      Object.defineProperty(navigator, 'credentials', {
        configurable: true,
        value: {
          create: async (): Promise<typeof fakeCredential> => fakeCredential,
          get: async (): Promise<null> => null,
        },
      });
    });

    await page.goto('/user/index', { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: '添加 Passkey' }).click();

    await expect.poll(() => registered.length).toBe(1);
    const body = registered[0];
    expect(body.challenge_token).toBe('challenge-token-for-passkey');
    expect(typeof body.client_data_json).toBe('string');
    expect(typeof body.attestation_object).toBe('string');
    // base64url 里不能出现 + / =
    expect(String(body.client_data_json)).not.toMatch(/[+/=]/);
    expect(String(body.attestation_object)).not.toMatch(/[+/=]/);
    expect(body.transports).toEqual(['internal']);

    // 新设备出现在列表中
    await expect(page.getByText('新建的设备')).toBeVisible();
  });

  test('登录页有「用 Passkey 登录」入口，未填账号时提示先填账号', async ({ page }) => {
    await mockAdmin(page);
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });

    const passkeyButton = page.getByRole('button', { name: '用 Passkey 登录' });
    await expect(passkeyButton).toBeVisible();

    await passkeyButton.click();
    await expect(page.getByText('请先填写账号，再用 Passkey 登录')).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/login/);
  });

  /**
   * 布局回归：TDesign 的 .t-form__controls-content 是横向 flex，两个 block 按钮
   * 会被摊成各占一半并排——Passkey 看起来就成了与「登录」并列的第二种提交，
   * 而不是「另一种登录方式」。这里断言它是纵向堆叠（同一 x、在下方）。
   */
  test('登录页 Passkey 按钮在登录按钮下方而不是并排各占一半', async ({ page }) => {
    await mockAdmin(page);
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });

    const submit = page.getByRole('button', { name: '登录', exact: true });
    const passkey = page.getByRole('button', { name: '用 Passkey 登录' });
    await expect(submit).toBeVisible();
    await expect(passkey).toBeVisible();

    const submitBox = await submit.boundingBox();
    const passkeyBox = await passkey.boundingBox();
    expect(submitBox).not.toBeNull();
    expect(passkeyBox).not.toBeNull();

    // 同一列（左边缘对齐）、Passkey 在下方、且不被挤成半宽
    expect(Math.abs((submitBox?.x ?? 0) - (passkeyBox?.x ?? 0))).toBeLessThan(2);
    expect(passkeyBox?.y ?? 0).toBeGreaterThan((submitBox?.y ?? 0) + (submitBox?.height ?? 0) - 1);
    expect(passkeyBox?.width ?? 0).toBeGreaterThan((submitBox?.width ?? 0) * 0.9);
  });

  /**
   * 历史/手输的 /login 不是真实路由：登录成功后会被守卫弹回 ?redirect=/login，
   * 表现成「登录成功却看到页面不存在」。断言它会先归位到规范登录页。
   */
  test('/login 归位到规范登录地址', async ({ page }) => {
    await mockAdmin(page);
    await page.goto('/login', { waitUntil: 'domcontentloaded' });

    await expect(page).toHaveURL(/\/admin\/login$/);
    await expect(page.getByRole('button', { name: '用 Passkey 登录' })).toBeVisible();
  });

  /**
   * 个人资料页布局：宽屏两列（主栏 + 账号卡），窄屏收成一列；
   * 账号卡里要有账号 ID 与最近登录，而不是只有一个表单。
   */
  test('个人资料页两列布局与账号卡信息', async ({ page }) => {
    await mockAdmin(page);
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/user/index', { waitUntil: 'domcontentloaded' });

    const accountCard = page.locator('.account-card');
    await expect(accountCard).toBeVisible();
    await expect(accountCard.getByText('账号 ID')).toBeVisible();
    await expect(accountCard.getByText('最近登录')).toBeVisible();
    await expect(page.locator('.account-security-card')).toBeVisible();

    // 主栏在左、账号卡在右（同一行）
    const mainBox = await page.locator('.user-center__main').boundingBox();
    const sideBox = await accountCard.boundingBox();
    expect(sideBox?.x ?? 0).toBeGreaterThan((mainBox?.x ?? 0) + (mainBox?.width ?? 0) - 1);

    // 窄屏收成一列：账号卡落到主栏下方
    await page.setViewportSize({ width: 900, height: 900 });
    await page.waitForTimeout(200);
    const mainNarrow = await page.locator('.user-center__main').boundingBox();
    const sideNarrow = await accountCard.boundingBox();
    expect(sideNarrow?.y ?? 0).toBeGreaterThan((mainNarrow?.y ?? 0) + (mainNarrow?.height ?? 0) - 1);
  });
});
