import type { Locator, Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

const EMAIL = 'auth-e2e@example.invalid';
const PHONE = '19900000000';
const PASSWORD = 'Mock-Password!';
const CODE = '123456';
const REFERRAL = 'MOCK-INVITE';
const USER = { id: 101, name: '模拟用户', nickname: '模拟用户', email: EMAIL, phone: PHONE, cash_balance: '0.00' };
const SEND_ERRORS = {
  phone: '短信服务暂不可用，请稍后重试',
  email: '邮件服务暂不可用，请稍后重试',
};

test.use({ serviceWorkers: 'block' });

async function mockApi(page: Page, failFirstSend?: keyof typeof SEND_ERRORS) {
  const writes: Array<{ endpoint: string; body: unknown }> = [];
  const session = { token: 'mock-auth-e2e-token', user: USER };
  let sendFailed = false;

  // 同时拦截站点、认证和登录后页面的接口；未声明的写请求不放行。
  await page.route(
    (url) => url.pathname.startsWith('/api/'),
    async (route) => {
      const request = route.request();
      const { pathname } = new URL(request.url());
      const method = request.method();
      const endpoint = `${method} ${pathname.replace(/^\/api\/v2\/client(?=\/)/, '')}`;
      const headers = { 'access-control-allow-origin': '*' };
      const ok = (data: unknown = null) => route.fulfill({ headers, json: { code: 0, data } });

      if (method === 'OPTIONS') {
        return route.fulfill({
          status: 204,
          headers: {
            ...headers,
            'access-control-allow-methods': 'GET, POST, OPTIONS',
            'access-control-allow-headers': request.headers()['access-control-request-headers'] ?? '',
          },
        });
      }
      if (method !== 'GET' && method !== 'HEAD') {
        writes.push({ endpoint, body: request.postDataJSON() });
      }
      if (failFirstSend && !sendFailed && endpoint === `POST /auth/${failFirstSend}-code`) {
        sendFailed = true;
        return route.fulfill({
          status: 422,
          headers,
          json: { code: 42200, message: SEND_ERRORS[failFirstSend], data: null },
        });
      }

      switch (endpoint) {
        case 'GET /auth/captcha-config':
          return ok({ enabled: false, captcha_id: '' });
        case 'GET /auth/info':
          return ok(USER);
        case 'GET /api/v2/site/config':
          return ok({ site_name: '认证回归测试站' });
        case 'POST /login':
        case 'POST /auth/login-by-code':
        case 'POST /register':
          return ok(session);
        case 'POST /auth/phone-code':
        case 'POST /auth/email-code':
        case 'POST /auth/reset-password':
          return ok();
        default:
          return method === 'GET' || method === 'HEAD' ? ok({}) : route.abort();
      }
    },
  );

  return writes;
}

const authShell = (page: Page) => page.locator('.auth-shell');
const authForm = (page: Page) => authShell(page).locator('.client-auth-form');
const sendCode = (form: Locator) => form.locator('.client-auth-code-row').getByRole('button');

async function retrySendAndExpireCountdown(page: Page, button: Locator, error: string) {
  await expect(button).toHaveText('发送验证码');
  await button.click();
  await expect(page.getByText(error, { exact: true })).toBeVisible();
  await expect(button).toHaveText('发送验证码');
  await expect(button).toBeEnabled();

  await button.click();
  await expect(button).toHaveText(/^(?:60|59|58)s$/);
  await expect(button).toBeDisabled();
  await page.clock.runFor(60_000);
  await expect(button).toHaveText('发送验证码');
  await expect(button).toBeEnabled();
}

test('密码登录后进入 redirect 指定的个人资料页', async ({ page }) => {
  const writes = await mockApi(page);
  const redirect = '/client/profile?source=auth-e2e';
  await page.goto(`/client/login?redirect=${encodeURIComponent(redirect)}`);

  const form = authForm(page);
  await expect(authShell(page).getByText('密码登录', { exact: true })).toBeVisible();
  await form.locator('#login-account').fill(` ${EMAIL.toUpperCase()} `);
  await form.locator('#login-password').fill(PASSWORD);
  await form.getByRole('button', { name: '登录', exact: true }).click();

  await expect(page).toHaveURL((url) => `${url.pathname}${url.search}` === redirect);
  await expect(page.getByRole('heading', { name: '个人资料', level: 1 })).toBeVisible();
  expect(writes).toEqual([{ endpoint: 'POST /login', body: { account: EMAIL, password: PASSWORD } }]);
});

test('手机验证码登录：发码失败可重试，倒计时到期后恢复，校验通过后登录', async ({ page }) => {
  const writes = await mockApi(page, 'phone');
  await page.clock.install();
  await page.goto('/client/login');
  await authShell(page).getByText('验证码登录', { exact: true }).click();

  const form = authForm(page);
  await form.locator('#login-code-account').fill(PHONE);
  await retrySendAndExpireCountdown(page, sendCode(form), SEND_ERRORS.phone);
  const send: { endpoint: string; body: unknown } = {
    endpoint: 'POST /auth/phone-code',
    body: { phone: PHONE, purpose: 'login', captcha: null },
  };

  const submit = form.getByRole('button', { name: '登录', exact: true });
  await form.locator('#login-code').fill('12345');
  await submit.click();
  await expect(form.getByText('验证码为 6 位', { exact: true })).toBeVisible();
  expect(writes).toEqual([send, send]);

  await form.locator('#login-code').fill(CODE);
  await submit.click();
  await expect(page).toHaveURL(/\/client\/dashboard$/);
  expect(writes).toEqual([send, send, { endpoint: 'POST /auth/login-by-code', body: { account: PHONE, code: CODE } }]);
});

test('打开推荐链接时预填邀请码', async ({ page }) => {
  await mockApi(page);
  await page.goto(`/client/register?ref=${REFERRAL}`);

  await expect(authForm(page).locator('#register-referral')).toHaveValue(REFERRAL);
});

test('邮箱注册：发码失败可重试并进入倒计时，修正密码校验后注册成功', async ({ page }) => {
  const writes = await mockApi(page, 'email');
  await page.clock.install();
  await page.goto('/client/register');

  const form = authForm(page);
  await form.locator('#register-account').fill(EMAIL);
  await retrySendAndExpireCountdown(page, sendCode(form), SEND_ERRORS.email);
  const send: { endpoint: string; body: unknown } = {
    endpoint: 'POST /auth/email-code',
    body: { email: EMAIL, captcha: null },
  };

  await form.locator('#register-code').fill(CODE);
  await form.locator('#register-nickname').fill(USER.nickname);
  await form.locator('#register-referral').fill(REFERRAL);
  await form.locator('#register-password').fill('1234567');
  await form.locator('#register-confirm-password').fill(PASSWORD);
  const submit = form.getByRole('button', { name: '注册并进入控制台', exact: true });
  await submit.click();
  await expect(form.getByText('密码长度不能少于 8 位', { exact: true })).toBeVisible();
  await expect(form.getByText('两次输入的密码不一致', { exact: true })).toBeVisible();
  expect(writes).toEqual([send, send]);

  await form.locator('#register-password').fill(PASSWORD);
  await submit.click();
  await expect(page).toHaveURL(/\/client\/dashboard$/);
  expect(writes).toEqual([
    send,
    send,
    {
      endpoint: 'POST /register',
      body: {
        account: EMAIL,
        code: CODE,
        nickname: USER.nickname,
        referral_code: REFERRAL,
        password: PASSWORD,
        password_confirmation: PASSWORD,
      },
    },
  ]);
});

test('找回密码：发送重置验证码，修正确认密码后返回登录并预填账号', async ({ page }) => {
  const writes = await mockApi(page);
  const redirect = '/client/profile?source=recovery';
  await page.goto(`/client/login?redirect=${encodeURIComponent(redirect)}`);
  await authForm(page).getByRole('link', { name: '忘记密码？', exact: true }).click();
  await expect(page).toHaveURL(
    (url) => url.pathname === '/client/forgot-password' && url.searchParams.get('redirect') === redirect,
  );

  const form = authForm(page);
  await form.locator('#forgot-account').fill(PHONE);
  await sendCode(form).click();
  await expect(sendCode(form)).toBeDisabled();
  await expect(page.getByText('短信验证码已发送', { exact: true })).toBeVisible();
  const send: { endpoint: string; body: unknown } = {
    endpoint: 'POST /auth/phone-code',
    body: { phone: PHONE, purpose: 'reset_password', captcha: null },
  };

  await form.locator('#forgot-code').fill(CODE);
  await form.locator('#forgot-password').fill(PASSWORD);
  await form.locator('#forgot-confirm-password').fill('Mock-Mismatch!');
  const submit = form.getByRole('button', { name: '重置密码', exact: true });
  await submit.click();
  await expect(form.getByText('两次输入的密码不一致', { exact: true })).toBeVisible();
  expect(writes).toEqual([send]);

  await form.locator('#forgot-confirm-password').fill(PASSWORD);
  await submit.click();
  await expect(page.getByText('密码已重置，请重新登录', { exact: true })).toBeVisible();
  await expect(page).toHaveURL(
    (url) =>
      url.pathname === '/client/login' &&
      url.searchParams.get('account') === PHONE &&
      url.searchParams.get('redirect') === redirect,
  );
  await expect(authForm(page).locator('#login-account')).toHaveValue(PHONE);
  expect(writes).toEqual([
    send,
    {
      endpoint: 'POST /auth/reset-password',
      body: { account: PHONE, code: CODE, password: PASSWORD, password_confirmation: PASSWORD },
    },
  ]);
});
