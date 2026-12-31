import { expect, test } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  await page.route('**/api/v2/**', (route) => {
    const request = route.request();
    if (request.method() !== 'GET') return route.abort();
    const data = request.url().includes('/site/config')
      ? { site_name: '风尚云', terms_url: 'https://example.invalid/terms' }
      : { enabled: false };
    return route.fulfill({ json: { code: 0, data } });
  });
});

for (const entry of ['login', 'register', 'forgot-password']) {
  test(`认证页布局、主题及手机表单 · ${entry}`, async ({ page }, testInfo) => {
    const recovery = entry === 'forgot-password';
    await page.goto(`/client/${entry}`);
    const card = page.locator('.auth-card');
    await expect(page.locator('.auth-brand')).toContainText('风尚云');
    await expect(page.getByRole('link', { name: '服务协议' })).toHaveAttribute('href', 'https://example.invalid/terms');
    await expect(card).toHaveCSS('width', recovery ? '480px' : '432px');
    if (entry === 'register') await expect(card).toHaveCSS('height', '565px');
    await expect(card).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    await expect(card.locator('.arco-form-item-label-col')).toHaveCount(0);
    const button = card.locator('.client-auth-submit');
    await expect(button).toHaveCSS('width', recovery ? '480px' : '336px');
    await expect(button).toHaveCSS('height', recovery ? '44px' : '48px');
    await expect(button).toHaveCSS('background-color', 'rgb(0, 82, 217)');
    await expect(card.locator('.arco-input-wrapper').first()).toHaveCSS('height', recovery ? '40px' : '36px');
    if (!recovery) {
      await expect(page.locator('.auth-guide h2')).toContainText('风尚云');
      await expect(page.locator('.auth-shell')).toHaveCSS('background-image', /auth-.*\.jpg/);
    }
    await page.screenshot({ path: testInfo.outputPath(`${entry}.png`), fullPage: true });
    // scoped 样式必须能从根元素的主题标记匹配到登录外壳。
    await page.evaluate(() => document.documentElement.setAttribute('theme-mode', 'dark'));
    await expect(card).toHaveCSS('background-color', 'rgb(27, 37, 53)');
    await page.setViewportSize({ width: 320, height: 690 });
    await expect(page.locator('.auth-guide')).toBeHidden();
    await expect(card.locator('input').first()).toHaveCSS('font-size', '16px');
    await expect(card.locator('.arco-input-wrapper').first()).toHaveCSS('height', '46px');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(320);
    await expect(page.locator('.auth-language')).toHaveCSS('color', 'rgb(241, 245, 255)');
    await page.screenshot({ path: testInfo.outputPath(`${entry}-mobile.png`), fullPage: true });
    await page.evaluate(() => document.documentElement.removeAttribute('theme-mode'));
    await expect(card).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  });
}

test('密码显隐可用键盘操作，切换登录方式保留账号并清理其他账号的输入', async ({ page }) => {
  await page.goto('/client/login');
  const password = page.locator('#login-password');
  const toggle = page.locator('.password-toggle');
  await page.locator('#login-account').fill('demo@example.invalid');
  await password.fill('example');
  await toggle.press('Enter');
  await expect(password).toHaveAttribute('type', 'text');
  await expect(toggle).toHaveAttribute('aria-pressed', 'true');
  await toggle.press('Space');
  await expect(password).toHaveAttribute('type', 'password');
  await page.getByText('验证码登录', { exact: true }).click();
  await expect(page.locator('#login-code-account')).toHaveValue('demo@example.invalid');
  await page.locator('#login-code').fill('123456');
  await page.locator('#login-code-account').fill('other@example.invalid');
  await expect(page.locator('#login-code')).toHaveValue('');
  await page.getByText('密码登录', { exact: true }).click();
  await expect(page.locator('#login-account')).toHaveValue('other@example.invalid');
  await expect(password).toHaveValue('');
});

test('注册与登录互跳保留站内地址，语言切换立即生效', async ({ page }) => {
  const redirect = '/client/profile?from=a%26b';
  await page.goto(`/client/login?redirect=${encodeURIComponent(redirect)}`);
  await page.locator('.auth-card__switch').click();
  await expect(page).toHaveURL(
    (url) => url.pathname === '/client/register' && url.searchParams.get('redirect') === redirect,
  );
  await page.locator('.auth-language').click();
  await page.getByText('English', { exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Create an account' })).toBeVisible();
  await page.locator('.auth-card__switch').click();
  await expect(page).toHaveURL(
    (url) => url.pathname === '/client/login' && url.searchParams.get('redirect') === redirect,
  );
  await expect(page.locator('.client-auth-submit')).toHaveText('Sign in');
  await page.reload();
  await expect(page.locator('.client-auth-submit')).toHaveText('Sign in');
});

test('认证页不透传外站跳转地址或超长推荐码', async ({ page }) => {
  await page.goto('/client/login?redirect=%2F%2Fexample.invalid');
  await expect(page.locator('.auth-card__switch')).toHaveAttribute('href', '/client/register');
  await expect(page.locator('.client-auth-form__links a')).toHaveAttribute('href', '/client/forgot-password');
  await page.goto(`/client/register?redirect=%2F%5Cexample.invalid&ref=${'x'.repeat(25)}`);
  await expect(page.locator('.auth-card__switch')).toHaveAttribute('href', '/client/login');
  await expect(page.locator('#register-referral')).toHaveValue('');
});

test('缺少代登录凭证时提示错误，可重试或返回登录', async ({ page }) => {
  await page.goto('/client/login-as');
  const result = page.locator('.login-as-result');
  await expect(result.getByRole('heading')).toHaveText('代登录失败');
  await result.getByRole('button', { name: '重试代登录' }).click();
  await expect(result.getByRole('heading')).toHaveText('代登录失败');
  await result.getByRole('button', { name: '返回登录页' }).click();
  await expect(page.locator('#login-account')).toBeVisible();
});

test('两种登录方式切换后内嵌人机验证只挂载一次', async ({ page }) => {
  await page.route('**/api/v2/client/auth/captcha-config', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: { enabled: true, provider: 'cap', captcha_id: 'mock', api_endpoint: '/api/mock/', render_mode: 'inline' },
      },
    }),
  );
  await page.goto('/client/login');
  const challenge = page.locator('.client-auth-form .client-auth-captcha .cap-card-holder');
  await expect(challenge).toBeVisible();
  for (const mode of ['验证码登录', '密码登录']) {
    await page.getByText(mode, { exact: true }).click();
    await expect(challenge).toBeVisible();
    await expect(page.locator('.cap-card-holder')).toHaveCount(1);
  }
});
