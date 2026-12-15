import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 管理端两步验证登录。
 *
 * 关键断言不是「能登进去」，而是「后端说需要 2FA 时，前端绝不能拿着空 token 进后台」：
 * 这条路径一旦写错，2FA 就只是装饰——请求拦截器照样带上旧/空 token，路由守卫直接放行。
 */
const ACCOUNT = 'admin-2fa';
const PASSWORD = 'Temp@123456';
const TOKEN = 'two-factor-admin-token';
const CHALLENGE = 'challenge-token-for-test';

interface MockOptions {
  requireTwoFactor: boolean;
  calls?: string[];
}

async function mockAuthApi(page: Page, options: MockOptions) {
  const admin = { id: 1, username: ACCOUNT, nickname: ACCOUNT, permissions: ['*'], role: 'super_admin' };

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    options.calls?.push(url.pathname);

    const respond = (data: unknown, status = 200) =>
      route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify({ code: status === 200 ? 0 : 42200, data, message: 'ok' }),
      });

    // 顺序很重要：/login/2fa 也包含 /login 片段
    if (url.pathname.endsWith('/login/2fa')) {
      const body = route.request().postDataJSON() as { challenge_token?: string; code?: string } | null;
      if (body?.challenge_token !== CHALLENGE) {
        return respond({ message: '验证会话已过期' }, 410);
      }
      return respond({ token: TOKEN, admin, features: {} });
    }

    if (url.pathname.endsWith('/login')) {
      if (options.requireTwoFactor) {
        return respond({
          requires_2fa: true,
          token: '',
          challenge_token: CHALLENGE,
          methods: ['totp', 'recovery'],
          expires_at: new Date(Date.now() + 300_000).toISOString(),
          expires_in: 300,
        });
      }
      return respond({ token: TOKEN, admin, features: {} });
    }

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin, features: {} });
    }

    return respond({});
  });

  // 登录页提交前会拉人机验证配置；不 mock 会穿透到不存在的本地 API，拖慢首屏
  await page.route('**/api/v2/client/auth/captcha-config**', async (route: Route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { enabled: false } }),
    });
  });
}

async function submitCredentials(page: Page) {
  await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });

  const accountInput = page.getByPlaceholder('请输入管理员账号');
  const passwordInput = page.getByPlaceholder('请输入密码');
  await accountInput.fill(ACCOUNT);
  await passwordInput.fill(PASSWORD);
  // 多个 spec 并发时 dev server 编译忙，fill 之后 v-model 可能还没同步：
  // 先确认两个输入框真的带值再提交，否则表单校验会拦住请求、用例随机变红。
  await expect(accountInput).toHaveValue(ACCOUNT);
  await expect(passwordInput).toHaveValue(PASSWORD);
  await page.getByRole('button', { name: '登录', exact: true }).click();
}

/**
 * 会话 token 写在 Cookie 里（见 shared/runtime/session.ts 的 createSessionDriver），
 * 读 localStorage 永远为空——那样断言「没有写入 token」会永远成立，等于没测。
 */
const storedToken = (page: Page) =>
  page.evaluate(() => {
    const prefix = 'admin_token=';
    const hit = document.cookie
      .split('; ')
      .filter((segment) => segment.startsWith(prefix))
      .map((segment) => decodeURIComponent(segment.slice(prefix.length)));

    return hit[0] || null;
  });

test('需要两步验证时先进入验证码步骤，输码后才换到正式 token', async ({ page }) => {
  const calls: string[] = [];
  await mockAuthApi(page, { requireTwoFactor: true, calls });

  await submitCredentials(page);

  // 停在第二步：密码表单已被验证码表单替换
  await expect(page.getByPlaceholder('请输入 6 位验证码')).toBeVisible();
  await expect(page.getByRole('button', { name: '验证并登录' })).toBeVisible();
  await expect(page).toHaveURL(/\/admin\/login/);

  // 最关键的断言：挑战阶段绝不能写入任何 token
  expect(await storedToken(page)).toBeNull();

  await page.getByPlaceholder('请输入 6 位验证码').fill('123456');
  await page.getByRole('button', { name: '验证并登录' }).click();

  await expect(page).not.toHaveURL(/\/admin\/login/);
  expect(calls.some((path) => path.endsWith('/login/2fa'))).toBe(true);
  expect(await storedToken(page)).toBe(TOKEN);
});

test('未开启两步验证时保持原有一步登录', async ({ page }) => {
  const calls: string[] = [];
  await mockAuthApi(page, { requireTwoFactor: false, calls });

  await submitCredentials(page);

  await expect(page).not.toHaveURL(/\/admin\/login/);
  // 一步登录不应触碰 2FA 端点
  expect(calls.some((path) => path.endsWith('/login/2fa'))).toBe(false);
  expect(await storedToken(page)).toBe(TOKEN);
});

test('第二步可以切换到恢复码输入，也能退回密码登录', async ({ page }) => {
  await mockAuthApi(page, { requireTwoFactor: true });

  await submitCredentials(page);
  await expect(page.getByPlaceholder('请输入 6 位验证码')).toBeVisible();

  // 「用恢复码登录」是 t-link（渲染成 <a>），不是 button
  await page.getByText('用恢复码登录', { exact: true }).click();
  await expect(page.getByPlaceholder('请输入一个未使用的恢复码')).toBeVisible();

  // 退回第一步：密码表单回来，且仍未写入 token
  await page.getByText('返回重新登录', { exact: true }).click();
  await expect(page.getByPlaceholder('请输入密码')).toBeVisible();
  expect(await storedToken(page)).toBeNull();
});

test('顶栏下拉的两步验证入口能打开设置弹窗并展示绑定二维码', async ({ page }) => {
  await mockAuthApi(page, { requireTwoFactor: false });

  // 设置弹窗自己的接口：状态 → 未开启；开始绑定 → 返回密钥与恢复码
  await page.route('**/api/v2/admin/auth/2fa/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data, message: 'ok' }) });

    if (url.pathname.endsWith('/2fa/status')) {
      return respond({
        enabled: false,
        pending_setup: false,
        enabled_at: null,
        last_used_at: null,
        recovery_codes_remaining: 0,
        locked_until: null,
      });
    }

    if (url.pathname.endsWith('/2fa/setup')) {
      return respond({
        secret: 'JBSWY3DPEHPK3PXP',
        otpauth_uri: 'otpauth://totp/TuraIDC:admin-2fa?secret=JBSWY3DPEHPK3PXP&issuer=TuraIDC&digits=6&period=30',
        recovery_codes: ['ABCDE12345', 'FGHJK67890'],
        setup_token: 'setup-token-for-test',
        expires_in: 600,
      });
    }

    return respond({});
  });

  await submitCredentials(page);
  await expect(page).not.toHaveURL(/\/admin\/login/);

  await page.locator('.header-user-btn').click();
  // 下拉项由 t-dropdown teleport 到 body，且同类文本可能出现多份（含隐藏的测量节点），
  // 直接 getByText 会撞 strict mode 违规，这里按容器类名 + 文本定位第一项。
  await page.locator('.t-dropdown__item').filter({ hasText: '两步验证' }).first().click();

  await expect(page.getByText('当前状态', { exact: true })).toBeVisible();
  await expect(page.getByText('未开启', { exact: true })).toBeVisible();

  await page.getByRole('button', { name: '开始绑定验证器' }).click();

  // 绑定面板：密钥、恢复码、确认勾选都在
  await expect(page.getByText('JBSWY3DPEHPK3PXP', { exact: true })).toBeVisible();
  await expect(page.getByText('ABCDE12345', { exact: true })).toBeVisible();
  await expect(page.getByText('我已妥善保存恢复码', { exact: true })).toBeVisible();
});
