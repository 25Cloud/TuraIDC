import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

const BOUND_PHONE = '13800000000';
const BOUND_EMAIL = 'e2e@example.com';
const NEW_PHONE = '15900000000';
const NEW_EMAIL = 'new@example.com';
const COUNTDOWN = /^[1-9]\d*s$/;

// 未绑定手机号/邮箱的场景：securityItems 会把入口文案切成「前往绑定」，
// 此时后端 UpdatePhoneRequest 的 old_code 是 nullable，弹窗也不该再要原号码取证。
const UNBOUND_USER = {
  id: 1,
  name: 'e2e用户',
  nickname: 'e2e用户',
  email: '',
  phone: '',
  cash_balance: '0.00',
  is_verified: 0,
  created_at: '2026-08-20 10:00:00',
};

const BOUND_USER = {
  ...UNBOUND_USER,
  email: BOUND_EMAIL,
  phone: BOUND_PHONE,
};

type ApiAction = (body: Record<string, unknown>) => void | string | Promise<void | string>;

interface ApiStub {
  onSendPhoneCode?: ApiAction;
  onSendEmailCode?: ApiAction;
  onUpdatePhone?: (body: Record<string, unknown>) => void;
  onUpdateEmail?: ApiAction;
}

// 装配账户安全分区用到的接口桩。captcha-config 返回空对象，useGeeTestCaptcha
// 解析出 enabled=false，发码时不会真的唤起人机验证组件。
async function mockClientApi(page: Page, stub: ApiStub = {}, user = BOUND_USER) {
  const currentUser = { ...user };
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'profile-binding-test-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });
    const reject = (message: string) => route.fulfill({ status: 422, json: { code: 42200, message } });

    if (url.pathname.endsWith('/auth/info')) {
      return respond(currentUser);
    }
    if (url.pathname.endsWith('/auth/notification-preferences')) {
      return respond({});
    }
    if (url.pathname.endsWith('/auth/phone-code') && method === 'POST') {
      const error = await stub.onSendPhoneCode?.(route.request().postDataJSON() as Record<string, unknown>);
      return error ? reject(error) : respond({});
    }
    if (url.pathname.endsWith('/auth/email-code') && method === 'POST') {
      const error = await stub.onSendEmailCode?.(route.request().postDataJSON() as Record<string, unknown>);
      return error ? reject(error) : respond({});
    }
    if (url.pathname.endsWith('/auth/phone') && method === 'PUT') {
      stub.onUpdatePhone?.(route.request().postDataJSON() as Record<string, unknown>);
      return respond({ phone: NEW_PHONE });
    }
    if (url.pathname.endsWith('/auth/email') && method === 'PUT') {
      const body = route.request().postDataJSON() as Record<string, unknown>;
      const error = await stub.onUpdateEmail?.(body);
      if (error) return reject(error);
      currentUser.email = String(body.email);
      return respond({ email: currentUser.email });
    }

    return respond({});
  });
}

async function openSecurityTab(page: Page) {
  await page.goto('/client/profile', { waitUntil: 'domcontentloaded' });
  await page.locator('.arco-menu-item', { hasText: '账户安全' }).click();
  await expect(page.locator('.security-list')).toBeVisible();
}

/** 按实际输入的中文访问名称匹配表单项，避免“原号码”与“原号码验证码”串项。 */
function formItem(dialog: ReturnType<Page['locator']>, label: string) {
  return dialog.locator('.arco-form-item').filter({
    has: dialog.page().getByLabel(label, { exact: true }),
  });
}

function fieldInput(dialog: ReturnType<Page['locator']>, label: string) {
  return dialog.getByLabel(label, { exact: true });
}

function sendCodeButton(dialog: ReturnType<Page['locator']>, label: string) {
  return formItem(dialog, label).getByRole('button');
}

function securityItem(page: Page, name: string) {
  return page.locator('.security-list').locator('.security-item', { hasText: name });
}

async function openPhoneDialog(page: Page, actionLabel = '更换绑定') {
  await securityItem(page, '安全手机').getByRole('button', { name: actionLabel, exact: true }).click();
  const dialog = page.getByRole('dialog', { name: /绑定手机/ });
  await expect(dialog).toBeVisible();
  return dialog;
}

async function openEmailDialog(page: Page, actionLabel = '更换绑定') {
  await securityItem(page, '安全邮箱').getByRole('button', { name: actionLabel, exact: true }).click();
  const dialog = page.getByRole('dialog', { name: /绑定邮箱/ });
  await expect(dialog).toBeVisible();
  return dialog;
}

// 后端 UpdatePhoneRequest 在已绑定手机号时把 old_code 定为 required，控制器
// 也会 verifyPhoneCode(旧号码, old_code)。此前弹窗模板只画了新号码与新验证码，
// 用户被卡在「必须填 old_code 却无框可填」的死角，且没有任何入口向原号码发码。
test('更换绑定手机：已绑定时给出原手机号与原号码发码入口', async ({ page }) => {
  const sent: Record<string, unknown>[] = [];
  await mockClientApi(page, {
    onSendPhoneCode: (body) => {
      sent.push(body);
    },
  });
  await openSecurityTab(page);
  const dialog = await openPhoneDialog(page);

  await expect(fieldInput(dialog, '原手机号')).toHaveValue(BOUND_PHONE);
  await expect(fieldInput(dialog, '原手机号验证码')).toBeEditable();

  await sendCodeButton(dialog, '原手机号验证码').click();
  await expect(page.locator('.arco-message').filter({ hasText: '验证码已发送至原手机号' })).toBeVisible();
  expect(sent).toHaveLength(1);
  // purpose 必须走 verify_bound_phone：后端据此校验目标就是当前绑定号码，
  // 换成 change_phone 会被 SendPhoneCodeRequest 之外的分支放行到任意号码。
  expect(sent[0]).toMatchObject({ phone: BOUND_PHONE, purpose: 'verify_bound_phone' });
  // 发码后进入倒计时，防止连点
  await expect(sendCodeButton(dialog, '原手机号验证码')).toHaveText(/^\d+s$/);
});

test('更换绑定手机：缺原号码验证码时被本地拦下且不发请求', async ({ page }) => {
  let putCalls = 0;
  await mockClientApi(page, { onUpdatePhone: () => (putCalls += 1) });
  await openSecurityTab(page);
  const dialog = await openPhoneDialog(page);

  await fieldInput(dialog, '新手机号').fill('15900000000');
  await fieldInput(dialog, '验证码').fill('123456');
  await dialog.getByRole('button', { name: '确定' }).click();

  await expect(page.locator('.arco-message').filter({ hasText: '请输入原手机号验证码' })).toBeVisible();
  await expect(dialog).toBeVisible();
  expect(putCalls).toBe(0);
});

test('更换绑定手机：新旧验证码齐备后携带 old_code 提交', async ({ page }) => {
  const payloads: Record<string, unknown>[] = [];
  await mockClientApi(page, { onUpdatePhone: (body) => payloads.push(body) });
  await openSecurityTab(page);
  const dialog = await openPhoneDialog(page);

  await fieldInput(dialog, '原手机号验证码').fill('654321');
  await fieldInput(dialog, '新手机号').fill('15900000000');
  await fieldInput(dialog, '验证码').fill('123456');
  await dialog.getByRole('button', { name: '确定' }).click();

  await expect(page.locator('.arco-message').filter({ hasText: '手机号修改成功' })).toBeVisible();
  expect(payloads).toHaveLength(1);
  expect(payloads[0]).toMatchObject({
    phone: '15900000000',
    code: '123456',
    old_code: '654321',
  });
});

// 邮箱换绑是同一处模板缺陷的复制：emailForm.oldCode 同样从未被渲染，
// 而 submitEmailChange 与后端 UpdateEmailRequest 都要求它。
test('更换绑定邮箱：已绑定时给出原邮箱与原邮箱发码入口', async ({ page }) => {
  const sent: Record<string, unknown>[] = [];
  await mockClientApi(page, {
    onSendEmailCode: (body) => {
      sent.push(body);
    },
  });
  await openSecurityTab(page);
  const dialog = await openEmailDialog(page);

  await expect(fieldInput(dialog, '原邮箱')).toHaveValue(BOUND_EMAIL);
  await expect(fieldInput(dialog, '原邮箱验证码')).toBeEditable();

  await sendCodeButton(dialog, '原邮箱验证码').click();
  await expect(page.locator('.arco-message').filter({ hasText: '验证码已发送至原邮箱' })).toBeVisible();
  expect(sent).toHaveLength(1);
  expect(sent[0]).toMatchObject({ email: BOUND_EMAIL, purpose: 'verify_bound_email' });
});

test('更换绑定邮箱：缺原邮箱验证码时被本地拦下且不发请求', async ({ page }) => {
  let putCalls = 0;
  await mockClientApi(page, {
    onUpdateEmail: () => {
      putCalls += 1;
    },
  });
  await openSecurityTab(page);
  const dialog = await openEmailDialog(page);

  await fieldInput(dialog, '新邮箱').fill('new@example.com');
  await fieldInput(dialog, '验证码').fill('123456');
  await dialog.getByRole('button', { name: '确定' }).click();

  await expect(page.locator('.arco-message').filter({ hasText: '请输入原邮箱验证码' })).toBeVisible();
  await expect(dialog).toBeVisible();
  expect(putCalls).toBe(0);
});

// 未绑定时后端 old_code 是 nullable，多要一个输入框反而是错的。
test('未绑定手机号：不索取原号码验证码即可直接绑定', async ({ page }) => {
  const payloads: Record<string, unknown>[] = [];
  await mockClientApi(page, { onUpdatePhone: (body) => payloads.push(body) }, UNBOUND_USER);
  await openSecurityTab(page);
  const dialog = await openPhoneDialog(page, '前往绑定');

  await expect(fieldInput(dialog, '原手机号')).toHaveCount(0);
  await expect(fieldInput(dialog, '原手机号验证码')).toHaveCount(0);
  await expect(dialog.locator('.arco-modal-title')).toHaveText('绑定手机号');

  await fieldInput(dialog, '新手机号').fill('15900000000');
  await fieldInput(dialog, '验证码').fill('123456');
  await dialog.getByRole('button', { name: '确定' }).click();

  await expect(page.locator('.arco-message').filter({ hasText: '手机号修改成功' })).toBeVisible();
  expect(payloads).toHaveLength(1);
  expect(payloads[0]).toMatchObject({ phone: '15900000000', code: '123456' });
  expect(payloads[0].old_code).toBeUndefined();
});

test('首次绑定邮箱：仅验证新邮箱并在安全列表中回显', async ({ page }) => {
  const sent: Record<string, unknown>[] = [];
  const updates: Record<string, unknown>[] = [];
  await mockClientApi(
    page,
    {
      onSendEmailCode: (body) => {
        sent.push(body);
      },
      onUpdateEmail: (body) => {
        updates.push(body);
      },
    },
    UNBOUND_USER,
  );
  await openSecurityTab(page);
  const emailItem = securityItem(page, '安全邮箱');
  await expect(emailItem.getByText('未绑定', { exact: true })).toBeVisible();

  const dialog = await openEmailDialog(page, '前往绑定');
  await expect(dialog).toHaveAccessibleName('绑定邮箱');
  await expect(fieldInput(dialog, '原邮箱')).toHaveCount(0);
  await expect(fieldInput(dialog, '原邮箱验证码')).toHaveCount(0);
  await fieldInput(dialog, '新邮箱').fill(NEW_EMAIL);
  const sendCode = sendCodeButton(dialog, '验证码');
  await expect(sendCode).toHaveAccessibleName('发送验证码');
  await sendCode.click();
  await expect(sendCode).toHaveText(COUNTDOWN);
  expect(sent).toMatchObject([{ email: NEW_EMAIL }]);

  await fieldInput(dialog, '验证码').fill('123456');
  await dialog.getByRole('button', { name: '确定', exact: true }).click();
  await expect(dialog).toBeHidden();
  await expect(emailItem.getByText(NEW_EMAIL, { exact: true })).toBeVisible();
  await expect(emailItem.getByRole('button', { name: '更换绑定', exact: true })).toBeVisible();
  expect(updates).toEqual([{ email: NEW_EMAIL, code: '123456' }]);
});

test('更换绑定邮箱：验证码错误时保留表单，修正后提交新旧验证码', async ({ page }) => {
  const updates: Record<string, unknown>[] = [];
  const errorMessage = '邮箱验证码错误或已过期';
  await mockClientApi(page, {
    onUpdateEmail: (body) => {
      updates.push(body);
      if (updates.length === 1) return errorMessage;
    },
  });
  await openSecurityTab(page);
  const dialog = await openEmailDialog(page);
  const oldCode = fieldInput(dialog, '原邮箱验证码');
  const newEmail = fieldInput(dialog, '新邮箱');
  const newCode = fieldInput(dialog, '验证码');
  const confirm = dialog.getByRole('button', { name: '确定', exact: true });

  await oldCode.fill('654321');
  await newEmail.fill(NEW_EMAIL);
  await newCode.fill('111111');
  await confirm.click();
  await expect(page.locator('.arco-message').getByText(errorMessage, { exact: true }).first()).toBeVisible();
  await expect(dialog).toBeVisible();
  await expect(oldCode).toHaveValue('654321');
  await expect(newEmail).toHaveValue(NEW_EMAIL);
  await expect(newCode).toHaveValue('111111');
  await expect(securityItem(page, '安全邮箱').getByText(BOUND_EMAIL, { exact: true })).toBeVisible();

  await newCode.fill('123456');
  await confirm.click();
  await expect(dialog).toBeHidden();
  await expect(securityItem(page, '安全邮箱').getByText(NEW_EMAIL, { exact: true })).toBeVisible();
  expect(updates).toEqual([
    { email: NEW_EMAIL, code: '111111', old_code: '654321' },
    { email: NEW_EMAIL, code: '123456', old_code: '654321' },
  ]);
});

for (const [channel, label, oldLabel, boundTarget, newTarget, openDialog] of [
  ['phone', '手机号', '原手机号验证码', BOUND_PHONE, NEW_PHONE, openPhoneDialog],
  ['email', '邮箱', '原邮箱验证码', BOUND_EMAIL, NEW_EMAIL, openEmailDialog],
] as const) {
  test(`更换绑定${label}：发码防重复，失败可重试，取消重开保留独立倒计时`, async ({ page }) => {
    const sent: Record<string, unknown>[] = [];
    let putCalls = 0;
    const errorMessage = '验证码发送失败，请稍后重试';
    let releaseOld!: () => void;
    let releaseNew!: () => void;
    const oldResponse = new Promise<void>((resolve) => {
      releaseOld = resolve;
    });
    const newResponse = new Promise<void>((resolve) => {
      releaseNew = resolve;
    });
    let newAttempts = 0;
    const onSend: ApiAction = async (body) => {
      sent.push(body);
      if (body[channel] === boundTarget) {
        await oldResponse;
      } else if (++newAttempts === 1) {
        await newResponse;
        return errorMessage;
      }
    };
    const onUpdate = () => {
      putCalls += 1;
    };
    await page.clock.install();
    await mockClientApi(
      page,
      channel === 'phone'
        ? { onSendPhoneCode: onSend, onUpdatePhone: onUpdate }
        : { onSendEmailCode: onSend, onUpdateEmail: onUpdate },
    );
    await openSecurityTab(page);
    const dialog = await openDialog(page);
    const oldSend = sendCodeButton(dialog, oldLabel);
    const newSend = sendCodeButton(dialog, '验证码');
    await expect(oldSend).toHaveAccessibleName('发送验证码');
    await expect(newSend).toHaveAccessibleName('发送验证码');
    await fieldInput(dialog, `新${label}`).fill(newTarget);

    try {
      await newSend.dblclick();
      await expect.poll(() => sent.length).toBe(1);
      await expect(newSend).toBeDisabled();
      await expect(oldSend).toBeEnabled();
      releaseNew();
      await expect(page.locator('.arco-message').getByText(errorMessage, { exact: true }).first()).toBeVisible();
      await expect(newSend).toBeEnabled();
      await expect(newSend).toHaveAccessibleName('发送验证码');

      await oldSend.dblclick();
      await expect.poll(() => sent.length).toBe(2);
      await expect(oldSend).toBeDisabled();
      await expect(newSend).toBeEnabled();
      releaseOld();
      await expect(oldSend).toHaveText(COUNTDOWN);

      // 错开成功回包的时间，之后可以分别验证两个按钮到期。
      await page.clock.runFor(20_000);
      await expect(oldSend).toBeDisabled();
      await expect(newSend).toBeEnabled();
      await newSend.click();
      await expect(newSend).toHaveText(COUNTDOWN);
      await expect(newSend).toBeDisabled();
    } finally {
      releaseOld();
      releaseNew();
    }

    const oldSeconds = Number.parseInt(await oldSend.textContent(), 10);
    const newSeconds = Number.parseInt(await newSend.textContent(), 10);
    await fieldInput(dialog, oldLabel).fill('654321');
    await fieldInput(dialog, '验证码').fill('123456');
    await dialog.getByRole('button', { name: '取消', exact: true }).click();
    await expect(dialog).toBeHidden();
    expect(putCalls).toBe(0);

    await page.clock.runFor(5_000);
    await openDialog(page);
    await expect(oldSend).toHaveText(COUNTDOWN);
    await expect(newSend).toHaveText(COUNTDOWN);
    await expect(oldSend).toBeDisabled();
    await expect(newSend).toBeDisabled();
    const oldRemaining = Number.parseInt(await oldSend.textContent(), 10);
    expect(oldRemaining).toBeLessThan(oldSeconds);
    expect(Number.parseInt(await newSend.textContent(), 10)).toBeLessThan(newSeconds);

    await page.clock.runFor(oldRemaining * 1000);
    await expect(oldSend).toBeEnabled();
    await expect(oldSend).toHaveAccessibleName('发送验证码');
    await expect(newSend).toBeDisabled();
    await page.clock.runFor(60_000);
    await expect(newSend).toBeEnabled();
    await expect(newSend).toHaveAccessibleName('发送验证码');
    const newPayload = channel === 'phone' ? { phone: newTarget, purpose: 'change_phone' } : { email: newTarget };
    expect(sent).toMatchObject([
      newPayload,
      { [channel]: boundTarget, purpose: `verify_bound_${channel}` },
      newPayload,
    ]);
    expect(putCalls).toBe(0);
  });
}
