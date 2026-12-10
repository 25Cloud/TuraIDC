<template>
  <auth-shell
    :title="$t('auth.loginTitle')"
    :nav-text="$t('clientAuth.login.navText')"
    :nav-link-text="$t('clientAuth.login.registerNow')"
    :nav-to="registerLink"
    :hero-title="heroTitle"
    :hero-description="$t('clientAuth.login.heroDescription')"
  >
    <t-tabs v-model="loginMode" class="client-auth-tabs">
      <t-tab-panel value="password" :label="$t('auth.byPassword')" />
      <t-tab-panel value="code" :label="$t('auth.byCode')" />
    </t-tabs>

    <!-- 演示站：账号密码直接写出来，省得访客猜；演示环境任意账号密码也能进 -->
    <div
      v-if="DEMO_MODE"
      class="client-auth-demo"
      style="
        margin: 0 0 16px;
        padding: 10px 14px;
        border-radius: 8px;
        background: rgba(0, 82, 217, 0.08);
        border: 1px solid rgba(0, 82, 217, 0.24);
        font-size: 13px;
        line-height: 1.6;
      "
    >
      演示环境：账号 <b>{{ DEMO_ACCOUNT.username }}</b> / 密码 <b>{{ DEMO_ACCOUNT.password }}</b
      >（已自动填好，直接点登录）
    </div>

    <!-- 密码登录 -->
    <t-form
      v-if="loginMode === 'password'"
      ref="formRef"
      class="client-auth-form"
      :data="form"
      :rules="rules"
      label-width="0"
      @submit="handleLogin"
    >
      <t-form-item name="account">
        <div class="client-auth-field">
          <label class="client-auth-label is-required" for="login-account">{{ $t('auth.accountLabel') }}</label>
          <t-input
            id="login-account"
            v-model="form.account"
            size="large"
            clearable
            autocomplete="username"
            :placeholder="$t('auth.loginAccountPlaceholder')"
            @enter="submitForm"
          >
            <template #prefix-icon><user-icon /></template>
          </t-input>
        </div>
      </t-form-item>

      <t-form-item name="password">
        <div class="client-auth-field">
          <label class="client-auth-label is-required" for="login-password">{{ $t('auth.passwordLabel') }}</label>
          <t-input
            id="login-password"
            v-model="form.password"
            size="large"
            :type="showPassword ? 'text' : 'password'"
            clearable
            autocomplete="current-password"
            :placeholder="$t('auth.loginPasswordPlaceholder')"
            @enter="submitForm"
          >
            <template #prefix-icon><lock-on-icon /></template>
            <template #suffix-icon>
              <password-toggle v-model="showPassword" />
            </template>
          </t-input>
        </div>
      </t-form-item>

      <div class="client-auth-form__links">
        <router-link to="/client/forgot-password">{{ $t('auth.forgetPasswordLink') }}</router-link>
      </div>

      <!-- inline 形态（Turnstile）的验证组件落点：点击登录时就地加载，无感通过时不占位 -->
      <div v-show="renderMode === 'inline'" ref="captchaContainer" class="client-auth-captcha"></div>

      <t-button block size="large" theme="primary" :loading="loading || captchaLoading" @click="submitForm">{{
        $t('auth.submitLogin')
      }}</t-button>
    </t-form>

    <!-- 验证码登录 -->
    <t-form
      v-if="loginMode === 'code'"
      ref="codeFormRef"
      class="client-auth-form"
      :data="codeForm"
      :rules="codeRules"
      label-width="0"
      @submit="handleCodeLogin"
    >
      <t-form-item name="account">
        <div class="client-auth-field">
          <label class="client-auth-label is-required" for="login-code-account">{{ $t('auth.accountLabel') }}</label>
          <t-input
            id="login-code-account"
            v-model="codeForm.account"
            size="large"
            clearable
            autocomplete="username"
            :placeholder="$t('auth.registeredAccountPlaceholder')"
          >
            <template #prefix-icon><user-icon /></template>
          </t-input>
        </div>
      </t-form-item>

      <t-form-item name="code">
        <div class="client-auth-field">
          <label class="client-auth-label is-required" for="login-code">{{ $t('auth.codeLabel') }}</label>
          <div class="client-auth-code-row">
            <t-input
              v-model="codeForm.code"
              size="large"
              maxlength="6"
              :placeholder="$t('auth.codePlaceholder')"
              @enter="submitCodeForm"
            />
            <t-button
              variant="outline"
              :disabled="countdown > 0"
              :loading="sendingCode || captchaLoading"
              @click="handleSendCode"
            >
              {{ countdown > 0 ? `${countdown}s` : $t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </div>
      </t-form-item>

      <!-- 同上：验证码登录表单的 inline 验证组件落点 -->
      <div v-show="renderMode === 'inline'" ref="captchaContainer" class="client-auth-captcha"></div>

      <t-button
        class="client-auth-submit"
        block
        size="large"
        theme="primary"
        :loading="codeLoading"
        @click="submitCodeForm"
        >{{ $t('auth.submitLogin') }}</t-button
      >
    </t-form>

    <!-- 第三方登录：仅在后端配置了渠道时渲染，未启用时整块不出现 -->
    <section v-if="socialProviders.length" class="social-login" :aria-label="$t('clientAuth.social.title')">
      <div class="social-login__divider">
        <span>{{ $t('clientAuth.social.divider') }}</span>
      </div>
      <div class="social-login__list">
        <t-tooltip v-for="item in socialProviders" :key="item.channel" :content="item.label" placement="top">
          <button
            type="button"
            class="social-login__button"
            :aria-label="$t('clientAuth.social.loginWith', { provider: item.label })"
            :disabled="socialLoadingChannel !== ''"
            @click="handleSocialLogin(item)"
          >
            <t-loading v-if="socialLoadingChannel === item.channel" size="16px" />
            <social-channel-icon v-else :channel="item.channel" :size="22" />
          </button>
        </t-tooltip>
      </div>
    </section>
  </auth-shell>
</template>
<script setup lang="ts">
import { LockOnIcon, UserIcon } from 'tdesign-icons-vue-next';
import type { FormInstanceFunctions, FormRule, FormValidateMessage, SubmitContext } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import type { SocialProvider } from '@/api/auth';
import { clientAuthApi } from '@/api/auth';
import AuthShell from '@/components/auth/AuthShell.vue';
import PasswordToggle from '@/components/auth/PasswordToggle.vue';
import SocialChannelIcon from '@/components/auth/SocialChannelIcon.vue';
import { useGeeTestCaptcha } from '@/composables/useGeeTestCaptcha';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import { buildAccountPayload, detectAccountType, normalizeAccountValue } from '@/utils/account';
import { toUserMessage } from '@/utils/userMessage';

interface LoginForm {
  account: string;
  password: string;
}

interface RuntimeLoginError {
  __handled?: boolean;
  message?: string;
  response?: {
    data?: {
      data?: {
        captcha_required?: boolean;
      };
    };
  };
}

function asRuntimeLoginError(error: unknown): RuntimeLoginError {
  return typeof error === 'object' && error !== null ? (error as RuntimeLoginError) : {};
}

interface CodeLoginForm {
  account: string;
  code: string;
}

interface RuntimeCodeSendError {
  __handled?: boolean;
  message?: string;
}

const route = useRoute();
const router = useRouter();
const userStore = useUserStore();

/** 演示站：把演示凭据直接写进表单，访客点一下「登录」就能进控制台 */
const DEMO_MODE = import.meta.env.VITE_DEMO_MODE === 'true';
const DEMO_ACCOUNT = { username: 'demo@example.com', password: 'demo123456' };
const formRef = ref<FormInstanceFunctions<LoginForm>>();
const loading = ref(false);
const showPassword = ref(false);
// 验证 SDK 在点击提交时才加载。渲染形态由后端下发：
// popup（极验）由插件自行弹窗，inline（Turnstile）则渲染进下方容器。
const captchaContainer = ref<HTMLElement>();
// 不再取 enabled：容器显隐改由 renderMode 判定（popup 形态不该渲染容器），
// 是否要验证则交给 verify() 按具体场景判断——页面级 enabled 是「本页任一场景开启」，
// 用它做判定会让只开发码场景时密码登录也被要求验证。
const {
  loading: captchaLoading,
  renderMode,
  reinit,
  runWithCaptcha,
  prepare: prepareCaptcha,
} = useGeeTestCaptcha({
  appendTo: captchaContainer,
  onPrompt: () => MessagePlugin.warning(t('clientAuth.login.captchaRequired')),
  // 本页涉及密码登录与验证码登录的发码动作，任一场景开启即需要验证
  scenes: ['client_login', 'email_code', 'phone_code'],
});

const form = reactive<LoginForm>({
  account: DEMO_MODE ? DEMO_ACCOUNT.username : '',
  password: DEMO_MODE ? DEMO_ACCOUNT.password : '',
});

const loginMode = ref<'password' | 'code'>('password');

// 切换登录方式时表单 v-if 会重建 DOM，inline 形态的容器随之失效；
// 丢弃已初始化的实例，下次提交时重新绑定到新容器，并重新渲染 inline 组件。
watch(
  loginMode,
  () => {
    reinit();
    void prepareCaptcha();
  },
  { flush: 'post' },
);
const codeFormRef = ref<FormInstanceFunctions<CodeLoginForm>>();
const codeForm = reactive<CodeLoginForm>({ account: '', code: '' });
const codeLoading = ref(false);
const sendingCode = ref(false);
const countdown = ref(0);
let countdownTimer: ReturnType<typeof setInterval> | null = null;

const codeRules: Record<keyof CodeLoginForm, FormRule[]> = {
  account: [
    {
      validator: (value: string) => ({
        result: Boolean(detectAccountType(value)),
        message: t('clientAuth.login.accountRequired'),
        type: 'error',
      }),
      trigger: 'blur',
    },
  ],
  code: [
    { required: true, message: t('auth.codePlaceholder'), type: 'error', trigger: 'blur' },
    { len: 6, message: t('clientAuth.login.codeLength'), type: 'error', trigger: 'blur' },
  ],
};

const redirectPath = computed(() => {
  const redirect = route.query.redirect;
  return typeof redirect === 'string' && redirect.startsWith('/') ? redirect : '/client/dashboard';
});

const registerLink = computed(() => ({
  path: '/client/register',
  query: route.query.redirect ? { redirect: route.query.redirect } : {},
}));

const heroTitle = t('clientAuth.login.heroTitle');

const rules: Record<keyof LoginForm, FormRule[]> = {
  account: [
    {
      validator: (value: string) => ({
        result: Boolean(detectAccountType(value)),
        message: t('clientAuth.login.accountRequired'),
        type: 'error',
      }),
      trigger: 'blur',
    },
  ],
  password: [{ required: true, message: t('clientAuth.login.passwordRequired'), type: 'error', trigger: 'blur' }],
};

const isCaptchaRequiredError = (error: unknown) =>
  Boolean(asRuntimeLoginError(error).response?.data?.data?.captcha_required);

async function performLogin(captcha: unknown = null) {
  await userStore.clientLogin({
    account: normalizeAccountValue(form.account),
    password: form.password,
    ...(captcha ? { captcha } : {}),
  });
}

async function submitForm() {
  if (!validateForm()) {
    return;
  }
  await runLogin();
}

async function handleLogin(ctx: SubmitContext) {
  if (ctx.validateResult !== true || !validateForm()) return;
  await runLogin();
}

function setFormErrors(errors: Partial<Record<keyof LoginForm, string>>) {
  const validateMessage: FormValidateMessage<LoginForm> = {
    account: errors.account ? [{ type: 'error', message: errors.account }] : [],
    password: errors.password ? [{ type: 'error', message: errors.password }] : [],
  };
  formRef.value?.setValidateMessage(validateMessage);
}

function validateForm() {
  const errors: Partial<Record<keyof LoginForm, string>> = {};
  if (!detectAccountType(form.account)) {
    errors.account = t('clientAuth.login.accountRequired');
  }
  if (!form.password) {
    errors.password = t('clientAuth.login.passwordRequired');
  }

  if (Object.keys(errors).length > 0) {
    setFormErrors(errors);
    return false;
  }

  formRef.value?.clearValidate();
  return true;
}

async function runLogin() {
  loading.value = true;
  try {
    // 密码登录只看 client_login 场景。此前用页面级 enabled.value 判定，
    // 而它是「本页任一场景开启」，导致只开发码场景时密码登录也被要求验证。
    // 场景关闭或插件未启用时 verify() 返回 null，performLogin 照常不带 captcha 执行。
    await runWithCaptcha(
      async (captcha: unknown) => {
        await performLogin(captcha);
      },
      { scene: 'client_login' },
    );
    MessagePlugin.success(t('pages.login.loginSuccess'));
    await router.push(redirectPath.value);
  } catch (error: unknown) {
    const runtimeError = asRuntimeLoginError(error);
    // 后端口径优先：只要它以 captcha_required 索要验证，就带验证码重试一次，
    // 不再附加 !enabled.value 条件（场景开关与后端判定不一致时也要能自愈）
    if (isCaptchaRequiredError(runtimeError)) {
      try {
        await runWithCaptcha(
          async (captcha: unknown) => {
            await performLogin(captcha);
          },
          { required: true },
        );
        MessagePlugin.success(t('pages.login.loginSuccess'));
        await router.push(redirectPath.value);
        return;
      } catch (captchaError: unknown) {
        const runtimeCaptchaError = asRuntimeLoginError(captchaError);
        if (!runtimeCaptchaError.__handled) {
          MessagePlugin.error(toUserMessage(runtimeCaptchaError.message, t('clientAuth.login.failed')));
        }
        return;
      }
    }

    if (!runtimeError.__handled) {
      MessagePlugin.error(toUserMessage(runtimeError.message, t('clientAuth.login.failed')));
    }
  } finally {
    loading.value = false;
  }
}

function clearTimer() {
  if (countdownTimer) {
    clearInterval(countdownTimer);
    countdownTimer = null;
  }
}

function startCountdown() {
  clearTimer();
  countdown.value = 60;
  countdownTimer = setInterval(() => {
    countdown.value -= 1;
    if (countdown.value <= 0) {
      clearTimer();
    }
  }, 1000);
}

async function handleSendCode() {
  const accountPayload = buildAccountPayload(codeForm.account);
  if (!accountPayload) {
    MessagePlugin.warning(t('clientAuth.login.accountRequiredFirst'));
    return;
  }

  sendingCode.value = true;
  try {
    // 按本次动作对应的单一场景判定：发码只看 email_code / phone_code，
    // 不受本页 client_login 开关的牵连（反之亦然）
    await runWithCaptcha(
      async (captcha: unknown) => {
        if (accountPayload.accountType === 'phone') {
          await clientAuthApi.sendPhoneCode({ phone: accountPayload.phone, purpose: 'login', captcha });
        } else {
          await clientAuthApi.sendEmailCode({ email: accountPayload.email, purpose: 'login', captcha });
        }
      },
      { scene: accountPayload.accountType === 'phone' ? 'phone_code' : 'email_code' },
    );

    MessagePlugin.success(
      accountPayload.accountType === 'phone' ? t('clientAuth.codeSentSms') : t('clientAuth.codeSentEmail'),
    );
    startCountdown();
  } catch (error: unknown) {
    const runtimeError = error as RuntimeCodeSendError;
    if (!runtimeError.__handled) {
      MessagePlugin.error(toUserMessage(runtimeError.message, t('clientAuth.codeSendFailed')));
    }
  } finally {
    sendingCode.value = false;
  }
}

async function handleCodeLogin(ctx: SubmitContext) {
  if (ctx.validateResult !== true || !validateCodeForm()) return;
  await runCodeLogin();
}

function validateCodeForm() {
  const errors: Partial<Record<keyof CodeLoginForm, string>> = {};
  if (!detectAccountType(codeForm.account)) {
    errors.account = t('clientAuth.login.accountRequired');
  }
  if (!codeForm.code || codeForm.code.length !== 6) {
    errors.code = codeForm.code ? t('clientAuth.login.codeLength') : t('clientAuth.login.codeRequired');
  }

  if (Object.keys(errors).length > 0) {
    const validateMessage: FormValidateMessage<CodeLoginForm> = {
      account: errors.account ? [{ type: 'error', message: errors.account }] : [],
      code: errors.code ? [{ type: 'error', message: errors.code }] : [],
    };
    codeFormRef.value?.setValidateMessage(validateMessage);
    return false;
  }

  codeFormRef.value?.clearValidate();
  return true;
}

async function runCodeLogin() {
  codeLoading.value = true;
  try {
    await userStore.clientLoginByCode({
      account: normalizeAccountValue(codeForm.account),
      code: codeForm.code,
    });
    MessagePlugin.success(t('pages.login.loginSuccess'));
    await router.push(redirectPath.value);
  } catch (error: unknown) {
    const runtimeError = error as RuntimeLoginError;
    if (!runtimeError.__handled) {
      MessagePlugin.error(toUserMessage(runtimeError.message, t('clientAuth.login.failed')));
    }
  } finally {
    codeLoading.value = false;
  }
}

async function submitCodeForm() {
  if (!validateCodeForm()) return;
  await runCodeLogin();
}

// --- 第三方登录 ---

const socialProviders = ref<SocialProvider[]>([]);
const socialLoadingChannel = ref('');

/**
 * 取渠道列表。接口失败时静默降级为「不展示」：
 * 第三方登录是附加入口，拿不到就不出现，不能因为它把密码登录也弄坏。
 */
async function loadSocialProviders() {
  try {
    const response = await clientAuthApi.socialProviders();
    socialProviders.value = response.data?.providers ?? [];
  } catch {
    socialProviders.value = [];
  }
}

/**
 * 发起第三方登录：先向后端要跳转地址，再整页跳走。
 *
 * 回调地址用当前登录页的绝对地址（去掉已有 query），后端会把 state 拼进去，
 * 第三方授权完成后浏览器回到本页，由 onMounted 处理回调结果。
 */
async function handleSocialLogin(item: SocialProvider) {
  if (socialLoadingChannel.value) return;

  socialLoadingChannel.value = item.channel;

  try {
    const redirectUri = `${window.location.origin}${window.location.pathname}`;
    const response = await clientAuthApi.socialRedirect(item.channel, redirectUri);
    const url = response.data?.redirect_url ?? '';

    if (!url) {
      MessagePlugin.error(t('clientAuth.social.startFailed'));
      socialLoadingChannel.value = '';
      return;
    }

    window.location.href = url;
  } catch (error) {
    MessagePlugin.error(toUserMessage(error, t('clientAuth.social.startFailed')));
    socialLoadingChannel.value = '';
  }
}

/**
 * 处理第三方授权回来的结果。
 *
 * 三种结局：
 *  - 已绑定：后端直接签发 token，本页写入会话并跳转控制台；
 *  - 未绑定 + 允许自动注册：跳注册页并带上 social 凭据，让用户补邮箱/手机号；
 *  - 未绑定 + 不允许自动注册：提示先登录再绑定。
 */
async function handleSocialCallback(channel: string, code: string, state: string) {
  socialLoadingChannel.value = channel;

  try {
    const response = await clientAuthApi.socialCallback(channel, { code, state });
    const payload = response.data;

    if (payload?.bound && payload.login_token) {
      userStore.applySocialSession(payload.login_token, payload.user);
      await router.replace('/client');
      return;
    }

    // 未绑定：把凭据带到注册页，避免用户再授权一次
    if (payload?.auto_register) {
      await router.replace({
        path: '/client/register',
        query: {
          social_channel: channel,
          social_code: code,
          social_state: state,
        },
      });
      return;
    }

    MessagePlugin.warning(t('clientAuth.social.notBound'));
  } catch (error) {
    MessagePlugin.error(toUserMessage(error, t('clientAuth.social.callbackFailed')));
  } finally {
    socialLoadingChannel.value = '';
    // 回调用过一次就作废，清掉地址栏参数，刷新不会重放
    const query = { ...route.query };
    delete query.code;
    delete query.state;
    delete query.type;
    void router.replace({ path: route.path, query });
  }
}

onMounted(() => {
  // 演示站：挂载后再写一次，确保表单真的是填好的（任何初始化逻辑都不会把它清空）
  if (DEMO_MODE) {
    form.account = DEMO_ACCOUNT.username;
    form.password = DEMO_ACCOUNT.password;
  }

  if (typeof route.query.account === 'string') {
    form.account = route.query.account;
  }

  // inline 形态：页面加载即渲染验证组件，用户可提前完成挑战并保留已验证状态
  if (renderMode.value === 'inline') {
    void prepareCaptcha();
  }

  void loadSocialProviders();

  // 第三方授权回跳：地址栏带 code + state
  const callbackCode = typeof route.query.code === 'string' ? route.query.code : '';
  const callbackState = typeof route.query.state === 'string' ? route.query.state : '';
  const callbackType = typeof route.query.type === 'string' ? route.query.type : '';

  if (callbackCode && callbackState && callbackType) {
    void handleSocialCallback(callbackType, callbackCode, callbackState);
  }
});

onBeforeUnmount(() => {
  clearTimer();
});
</script>
<style scoped lang="less">
@import './shared-auth.less';

.client-auth-code-row {
  display: flex;
  align-items: stretch;
  gap: 0.75rem;

  :deep(.t-input) {
    flex: 1;
  }

  :deep(.t-button) {
    height: auto;
    min-height: unset;
  }
}

.client-auth-tabs {
  margin-bottom: 1rem;

  :deep(.t-tabs__nav-item) {
    font-size: 0.9375rem;
  }
}

.client-auth-submit {
  margin-top: 0.5rem;
}

/* ===== 第三方登录 ===== */
.social-login {
  margin-top: 1.25rem;
}

.social-login__divider {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  color: var(--td-text-color-placeholder);
  font-size: 0.8125rem;

  &::before,
  &::after {
    height: 1px;
    background: var(--td-component-stroke);
    content: '';
    flex: 1 1 auto;
  }
}

.social-login__list {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 0.75rem;
  margin-top: 1rem;
}

.social-login__button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.75rem;
  height: 2.75rem;
  border: 1px solid var(--td-component-stroke);
  border-radius: var(--td-radius-default, 4px);
  background: var(--td-bg-color-container);
  cursor: pointer;
  transition:
    border-color 0.2s ease,
    background 0.2s ease,
    transform 0.2s ease;

  &:hover:not(:disabled) {
    border-color: var(--td-brand-color);
    background: var(--td-bg-color-container-hover);
    transform: translateY(-1px);
  }

  &:focus-visible {
    outline: 2px solid var(--td-brand-color);
    outline-offset: 2px;
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.55;
  }
}
</style>
