<template>
  <auth-shell
    page="login"
    :title="$t('auth.loginTitle')"
    :nav-link-text="$t('clientAuth.login.registerNow')"
    :nav-to="registerLink"
    hero-title="clientAuth.login.heroTitle"
    :hero-description="$t('clientAuth.login.heroDescription')"
  >
    <a-tabs
      v-if="!twoFactorChallenge"
      :active-key="loginMode"
      class="client-auth-tabs"
      @update:active-key="(value) => (loginMode = String(value) === 'code' ? 'code' : 'password')"
    >
      <a-tab-pane key="password" :title="$t('auth.byPassword')" />
      <a-tab-pane key="code" :title="$t('auth.byCode')" />
    </a-tabs>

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
    <a-form
      v-if="!twoFactorChallenge && loginMode === 'password'"
      ref="formRef"
      class="client-auth-form"
      :model="form"
      :rules="rules"
      layout="vertical"
      @submit="handleLogin"
    >
      <a-form-item hide-label validate-trigger="blur" field="account">
        <div class="client-auth-field">
          <label class="client-auth-label" for="login-account">{{ $t('auth.accountLabel') }}</label>
          <a-input
            v-model="form.account"
            :input-attrs="{ id: 'login-account', 'aria-required': 'true', autocomplete: 'username' }"
            size="large"
            allow-clear
            :placeholder="$t('auth.loginAccountPlaceholder')"
            @press-enter="submitForm"
          />
        </div>
      </a-form-item>

      <a-form-item hide-label validate-trigger="blur" field="password">
        <div class="client-auth-field">
          <label class="client-auth-label" for="login-password">{{ $t('auth.passwordLabel') }}</label>
          <a-input
            v-model="form.password"
            :input-attrs="{ id: 'login-password', 'aria-required': 'true', autocomplete: 'current-password' }"
            size="large"
            :type="showPassword ? 'text' : 'password'"
            allow-clear
            :placeholder="$t('auth.loginPasswordPlaceholder')"
            @press-enter="submitForm"
          >
            <template #suffix>
              <password-toggle v-model="showPassword" />
            </template>
          </a-input>
        </div>
      </a-form-item>

      <div class="client-auth-form__links">
        <router-link :to="{ path: '/client/forgot-password', query: authRedirectQuery(route.query.redirect) }">{{
          $t('auth.forgetPasswordLink')
        }}</router-link>
      </div>

      <!-- inline 形态（Turnstile）的验证组件落点：点击登录时就地加载，无感通过时不占位 -->
      <div v-show="renderMode === 'inline'" ref="captchaContainer" class="client-auth-captcha"></div>

      <a-button
        type="primary"
        class="client-auth-submit"
        long
        size="large"
        :loading="loading || captchaLoading"
        @click="submitForm"
        >{{ $t('auth.submitLogin') }}</a-button
      >
    </a-form>

    <!-- 验证码登录 -->
    <a-form
      v-if="!twoFactorChallenge && loginMode === 'code'"
      ref="codeFormRef"
      class="client-auth-form client-auth-form--code"
      :model="codeForm"
      :rules="codeRules"
      layout="vertical"
      @submit="handleCodeLogin"
    >
      <a-form-item hide-label validate-trigger="blur" field="account">
        <div class="client-auth-field">
          <label class="client-auth-label" for="login-code-account">{{ $t('auth.accountLabel') }}</label>
          <a-input
            v-model="codeForm.account"
            :input-attrs="{ id: 'login-code-account', 'aria-required': 'true', autocomplete: 'username' }"
            size="large"
            allow-clear
            :placeholder="$t('auth.registeredAccountPlaceholder')"
          />
        </div>
      </a-form-item>

      <a-form-item hide-label validate-trigger="blur" field="code">
        <div class="client-auth-field">
          <label class="client-auth-label" for="login-code">{{ $t('auth.codeLabel') }}</label>
          <div class="client-auth-code-row">
            <a-input
              v-model="codeForm.code"
              :input-attrs="{
                id: 'login-code',
                'aria-required': 'true',
                autocomplete: 'one-time-code',
                inputmode: 'numeric',
              }"
              size="large"
              :max-length="6"
              :placeholder="$t('auth.codePlaceholder')"
              @press-enter="submitCodeForm"
            />
            <a-button
              type="outline"
              :disabled="countdown > 0"
              :loading="sendingCode || captchaLoading"
              @click="handleSendCode"
            >
              {{ countdown > 0 ? `${countdown}s` : $t('clientAuth.register.sendCode') }}
            </a-button>
          </div>
        </div>
      </a-form-item>

      <!-- 同上：验证码登录表单的 inline 验证组件落点 -->
      <div v-show="renderMode === 'inline'" ref="captchaContainer" class="client-auth-captcha"></div>

      <a-button
        type="primary"
        class="client-auth-submit"
        long
        size="large"
        :loading="codeLoading"
        @click="submitCodeForm"
        >{{ $t('auth.submitLogin') }}</a-button
      >
    </a-form>

    <!--
      Passkey 无密码登录：放在账号密码/验证码之后、第三方登录之前。
      通行密钥是「另一条登录方式」，不是第三个标签页——不需要让用户先在
      tab 之间切换才发现它。
    -->
    <section v-if="!twoFactorChallenge && passkeySupported" class="client-auth-passkey">
      <div class="client-auth-passkey__divider">
        <span>{{ $t('clientAuth.passkeyOr') }}</span>
      </div>
      <a-button
        class="client-auth-passkey__button"
        type="outline"
        long
        size="large"
        :loading="passkeyLoading"
        @click="handlePasskeyLogin"
        >{{ $t('clientAuth.passkeyLogin') }}</a-button
      >
      <p class="client-auth-passkey__hint">{{ $t('clientAuth.passkeyHint') }}</p>
    </section>

    <!-- 第三方登录：仅在后端配置了渠道时渲染，未启用时整块不出现 -->
    <section
      v-if="!twoFactorChallenge && socialProviders.length"
      class="social-login"
      :aria-label="$t('clientAuth.social.title')"
    >
      <div class="social-login__divider">
        <span>{{ $t('clientAuth.social.divider') }}</span>
      </div>
      <div class="social-login__list">
        <a-tooltip v-for="item in socialProviders" :key="item.channel" :content="item.label" position="top">
          <button
            type="button"
            class="social-login__button"
            :aria-label="$t('clientAuth.social.loginWith', { provider: item.label })"
            :disabled="socialLoadingChannel !== ''"
            @click="handleSocialLogin(item)"
          >
            <a-spin v-if="socialLoadingChannel === item.channel" :size="16" />
            <social-channel-icon v-else :channel="item.channel" :size="22" />
          </button>
        </a-tooltip>
      </div>
    </section>

    <!--
      两步验证第二步：密码 / 验证码 / 第三方登录三条路径共用这一个步骤。
      服务端在这一步之前**没有**签发正式 token，所以这里才是真正的登录终点。
    -->
    <div v-if="twoFactorChallenge" class="client-auth-form client-auth-2fa">
      <p class="client-auth-2fa__hint">{{ $t('clientAuth.login.twoFactorHint') }}</p>

      <div class="client-auth-field">
        <label class="client-auth-label is-required" for="login-2fa-code">
          {{ twoFactorUseRecovery ? $t('twoFactor.recoveryLabel') : $t('twoFactor.codeLabel') }}
        </label>
        <a-input
          v-if="!twoFactorUseRecovery"
          v-model="twoFactorForm.code"
          :input-attrs="{
            id: 'login-2fa-code',
            'aria-required': 'true',
            autocomplete: 'one-time-code',
            inputmode: 'numeric',
          }"
          size="large"
          :max-length="6"
          :placeholder="$t('clientAuth.login.twoFactorCodePlaceholder')"
          @press-enter="submitTwoFactor"
        />
        <a-input
          v-else
          v-model="twoFactorForm.recoveryCode"
          :input-attrs="{ id: 'login-2fa-code', 'aria-required': 'true', autocomplete: 'one-time-code' }"
          size="large"
          :placeholder="$t('clientAuth.login.twoFactorRecoveryPlaceholder')"
          @press-enter="submitTwoFactor"
        />
      </div>

      <div class="client-auth-form__links">
        <button type="button" class="client-auth-2fa__link" @click="toggleTwoFactorRecovery">
          {{
            twoFactorUseRecovery ? $t('clientAuth.login.twoFactorUseCode') : $t('clientAuth.login.twoFactorUseRecovery')
          }}
        </button>
      </div>

      <!-- 自助恢复：验证器应用与恢复码全部丢失时，用绑定邮箱/手机收验证码
           重置两步验证。与上方「恢复码登录」是两条不同的路。 -->
      <a-divider v-if="recoveryMode === ''" align="center" class="client-auth-2fa__divider">
        {{ $t('twoFactor.recoveryLostTitle') }}
      </a-divider>

      <div v-if="recoveryMode === ''" class="client-auth-form__links">
        <button
          type="button"
          class="client-auth-2fa__link"
          :disabled="twoFactorLoading"
          @click="recoveryMode = hasBoundPhone ? 'phone' : 'email'"
        >
          {{ hasBoundPhone ? $t('twoFactor.recoveryUsePhone') : $t('twoFactor.recoveryUseEmail') }}
        </button>
        <button
          v-if="hasBoundPhone"
          type="button"
          class="client-auth-2fa__link"
          :disabled="twoFactorLoading"
          @click="recoveryMode = 'email'"
        >
          {{ $t('twoFactor.recoveryUseEmail') }}
        </button>
      </div>

      <template v-if="recoveryMode !== ''">
        <div class="client-auth-field">
          <label class="client-auth-label is-required" :for="`2fa-recover-${recoveryMode}`">
            {{ recoveryMode === 'phone' ? $t('twoFactor.recoveryPhoneLabel') : $t('twoFactor.recoveryEmailLabel') }}
          </label>
          <a-input
            v-model="recoveryForm.account"
            :input-attrs="{ id: `2fa-recover-${recoveryMode}`, 'aria-required': 'true', autocomplete: 'username' }"
            size="large"
            :placeholder="
              recoveryMode === 'phone'
                ? $t('twoFactor.recoveryPhonePlaceholder')
                : $t('twoFactor.recoveryEmailPlaceholder')
            "
          />
        </div>
        <div class="client-auth-field">
          <label class="client-auth-label is-required" for="2fa-recover-code">
            {{ $t('twoFactor.recoveryCodeSentLabel') }}
          </label>
          <div class="client-auth-code-row">
            <a-input
              v-model="recoveryForm.code"
              :input-attrs="{
                id: '2fa-recover-code',
                'aria-required': 'true',
                autocomplete: 'one-time-code',
                inputmode: 'numeric',
              }"
              size="large"
              :max-length="6"
              :placeholder="$t('twoFactor.recoveryCodeSentPlaceholder')"
              @press-enter="submitRecovery"
            />
            <a-button
              type="outline"
              :disabled="recoveryCountdown > 0 || recoverySending"
              :loading="recoverySending"
              @click="sendRecoveryCode"
            >
              {{ recoveryCountdown > 0 ? `${recoveryCountdown}s` : $t('twoFactor.recoverySendCode') }}
            </a-button>
          </div>
        </div>
        <a-button
          type="primary"
          class="client-auth-submit"
          long
          size="large"
          :loading="recoverySubmitting"
          @click="submitRecovery"
          >{{ $t('twoFactor.recoverySubmit') }}</a-button
        >
        <div class="client-auth-form__links">
          <button type="button" class="client-auth-2fa__link" @click="backToTwoFactorStep">
            {{ $t('twoFactor.recoveryBackToTwoFactor') }}
          </button>
        </div>
      </template>

      <a-button
        type="primary"
        class="client-auth-submit"
        long
        size="large"
        :loading="twoFactorLoading"
        @click="submitTwoFactor"
        >{{ $t('clientAuth.login.twoFactorSubmit') }}</a-button
      >

      <div class="client-auth-form__links">
        <button type="button" class="client-auth-2fa__link" @click="backToLoginForm">
          {{ $t('clientAuth.login.twoFactorBack') }}
        </button>
      </div>
    </div>
  </auth-shell>
</template>
<script setup lang="ts">
import type { FieldRule, FormInstance, ValidatedError } from '@arco-design/web-vue';
import { Message } from '@arco-design/web-vue';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import type { SocialProvider } from '@/api/auth';
import { clientAuthApi, clientPasskeyApi } from '@/api/auth';
import AuthShell from '@/components/auth/AuthShell.vue';
import PasswordToggle from '@/components/auth/PasswordToggle.vue';
import SocialChannelIcon from '@/components/auth/SocialChannelIcon.vue';
import { useGeeTestCaptcha } from '@/composables/useGeeTestCaptcha';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import { buildAccountPayload, detectAccountType, normalizeAccountValue } from '@/utils/account';
import { authRedirectQuery, resolveRedirectPath } from '@/utils/authRedirect';
import { toUserMessage } from '@/utils/userMessage';
import {
  bufferToBase64Url,
  classifyWebAuthnFailure,
  isWebAuthnSupported,
  prepareRequestOptions,
} from '@/utils/webauthn';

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
const formRef = ref<FormInstance>();
const loading = ref(false);
const showPassword = ref(false);

// Passkey 无密码登录：能力探测失败（老浏览器 / 非 https）时整块入口不渲染，
// 免得用户点了才被告知「不支持」。
const passkeySupported = isWebAuthnSupported();
const passkeyLoading = ref(false);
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
  onPrompt: () => Message.warning(t('clientAuth.login.captchaRequired')),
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
    if (loginMode.value === 'code') {
      codeForm.account = form.account;
      showPassword.value = false;
    } else if (form.account !== codeForm.account) {
      form.account = codeForm.account;
      form.password = '';
    }
    void reinit();
    void prepareCaptcha();
  },
  { flush: 'post' },
);
const codeFormRef = ref<FormInstance>();
const codeForm = reactive<CodeLoginForm>({ account: '', code: '' });
watch(
  () => codeForm.account,
  () => {
    codeForm.code = '';
  },
);
const codeLoading = ref(false);
const sendingCode = ref(false);
const countdown = ref(0);
let countdownTimer: ReturnType<typeof setInterval> | null = null;

// --- 两步验证第二步 ---
// challengeToken 只放内存：它是能直接换 token 的一次性凭证，落 localStorage 等于
// 把「密码已通过」的状态泄露给任何同源脚本。
const twoFactorChallenge = ref('');
const twoFactorUseRecovery = ref(false);
const twoFactorLoading = ref(false);
const twoFactorForm = reactive({ code: '', recoveryCode: '' });

/** 密码 / 验证码 / 第三方登录拿到挑战后统一进入这一步 */
function enterTwoFactorStep(challengeToken: string) {
  twoFactorChallenge.value = challengeToken;
  twoFactorUseRecovery.value = false;
  twoFactorForm.code = '';
  twoFactorForm.recoveryCode = '';
}

function backToLoginForm() {
  twoFactorChallenge.value = '';
  twoFactorUseRecovery.value = false;
  twoFactorForm.code = '';
  twoFactorForm.recoveryCode = '';
}

function toggleTwoFactorRecovery() {
  twoFactorUseRecovery.value = !twoFactorUseRecovery.value;
  twoFactorForm.code = '';
  twoFactorForm.recoveryCode = '';
}

async function submitTwoFactor() {
  if (twoFactorUseRecovery.value) {
    if (!twoFactorForm.recoveryCode.trim()) {
      Message.warning(t('clientAuth.login.twoFactorRecoveryRequired'));
      return;
    }
  } else if (!/^\d{6}$/.test(twoFactorForm.code.trim())) {
    Message.warning(t('clientAuth.login.twoFactorCodeRequired'));
    return;
  }

  twoFactorLoading.value = true;
  try {
    await userStore.verifyTwoFactorLogin({
      challenge_token: twoFactorChallenge.value,
      ...(twoFactorUseRecovery.value
        ? { recovery_code: twoFactorForm.recoveryCode.trim() }
        : { code: twoFactorForm.code.trim() }),
    });
    Message.success(t('pages.login.loginSuccess'));
    await router.push(redirectPath.value);
  } catch (error: unknown) {
    // 挑战过期 / 已被消费（41000）：退回第一步重新登录，别让用户对着失效的输入框反复试。
    // 提示文案由请求拦截器统一给出，这里不重复弹窗。
    const businessCode = Number(
      (error as { response?: { data?: { code?: unknown } } } | null)?.response?.data?.code ?? 0,
    );
    if (businessCode === 41000) {
      backToLoginForm();
      Message.warning(t('clientAuth.login.twoFactorExpired'));
    }
  } finally {
    twoFactorLoading.value = false;
  }
}

// ── 两步验证自助恢复（邮箱/手机验证码找回）────────────────────────────
// 与上方「恢复码登录」不同：恢复码是启用 2FA 时下发的一次性备用码，
// 这里是验证码器丢失后的找回通道。恢复成功会重置 2FA 并吊销全部会话，
// 用户重新用密码登录。
const recoveryMode = ref<'' | 'email' | 'phone'>('');
const recoverySending = ref(false);
const recoverySubmitting = ref(false);
const recoveryCountdown = ref(0);
const recoveryForm = reactive({ account: '', code: '' });
const hasBoundPhone = ref(true);

let recoveryTimer: ReturnType<typeof setInterval> | null = null;

function startRecoveryCountdown() {
  recoveryCountdown.value = 60;
  recoveryTimer && clearInterval(recoveryTimer);
  recoveryTimer = setInterval(() => {
    recoveryCountdown.value -= 1;
    if (recoveryCountdown.value <= 0 && recoveryTimer) {
      clearInterval(recoveryTimer);
      recoveryTimer = null;
    }
  }, 1000);
}

function backToTwoFactorStep() {
  recoveryMode.value = '';
  recoveryForm.account = '';
  recoveryForm.code = '';
}

async function sendRecoveryCode() {
  const account = recoveryForm.account.trim();
  if (!account) {
    Message.warning(
      recoveryMode.value === 'phone' ? t('twoFactor.recoveryPhoneRequired') : t('twoFactor.recoveryEmailRequired'),
    );
    return;
  }

  recoverySending.value = true;
  try {
    if (recoveryMode.value === 'phone') {
      await clientAuthApi.twoFactorSendPhoneRecovery(twoFactorChallenge.value, account);
    } else {
      await clientAuthApi.twoFactorSendEmailRecovery(twoFactorChallenge.value, account);
    }
    Message.success(t('twoFactor.recoveryCodeSent'));
    startRecoveryCountdown();
  } catch (error: unknown) {
    Message.error(toUserMessage(error, t('twoFactor.recoverySendFailed')));
  } finally {
    recoverySending.value = false;
  }
}

async function submitRecovery() {
  if (!recoveryForm.account.trim()) {
    Message.warning(
      recoveryMode.value === 'phone' ? t('twoFactor.recoveryPhoneRequired') : t('twoFactor.recoveryEmailRequired'),
    );
    return;
  }
  if (!/^\d{6}$/.test(recoveryForm.code.trim())) {
    Message.warning(t('twoFactor.recoveryCodeRequired'));
    return;
  }

  recoverySubmitting.value = true;
  try {
    if (recoveryMode.value === 'phone') {
      await clientAuthApi.twoFactorVerifyPhoneRecovery(
        twoFactorChallenge.value,
        recoveryForm.account.trim(),
        recoveryForm.code.trim(),
      );
    } else {
      await clientAuthApi.twoFactorVerifyEmailRecovery(
        twoFactorChallenge.value,
        recoveryForm.account.trim(),
        recoveryForm.code.trim(),
      );
    }
    // 重置成功：挑战已作废、会话全部吊销，回到登录第一步重新登录
    Message.success(t('twoFactor.recoverySuccess'));
    backToLoginForm();
    recoveryMode.value = '';
  } catch (error: unknown) {
    Message.error(toUserMessage(error, t('twoFactor.recoveryFailed')));
  } finally {
    recoverySubmitting.value = false;
  }
}

const codeRules = computed<Record<keyof CodeLoginForm, FieldRule<string>[]>>(() => ({
  account: [
    {
      validator: (value, callback) =>
        callback(detectAccountType(String(value ?? '')) ? undefined : t('clientAuth.login.accountRequired')),
    },
  ],
  code: [
    { required: true, message: t('auth.codePlaceholder') },
    { length: 6, message: t('clientAuth.login.codeLength') },
  ],
}));

const redirectPath = computed(() => resolveRedirectPath(route.query.redirect));

const registerLink = computed(() => ({
  path: '/client/register',
  query: authRedirectQuery(route.query.redirect),
}));

const rules = computed<Record<keyof LoginForm, FieldRule<string>[]>>(() => ({
  account: [
    {
      validator: (value, callback) =>
        callback(detectAccountType(String(value ?? '')) ? undefined : t('clientAuth.login.accountRequired')),
    },
  ],
  password: [{ required: true, message: t('clientAuth.login.passwordRequired') }],
}));

const isCaptchaRequiredError = (error: unknown) =>
  Boolean(asRuntimeLoginError(error).response?.data?.data?.captcha_required);

async function performLogin(captcha: unknown = null) {
  const response = await userStore.clientLogin({
    account: normalizeAccountValue(form.account),
    password: form.password,
    ...(captcha ? { captcha } : {}),
  });
  const payload = response.data as { requires_2fa?: boolean; challenge_token?: string } | undefined;
  if (payload?.requires_2fa) {
    enterTwoFactorStep(String(payload.challenge_token || ''));
    return true;
  }

  return false;
}

async function submitForm() {
  if (!validateForm()) {
    return;
  }
  await runLogin();
}

/**
 * Passkey 无密码登录。
 *
 * 账号取当前标签页已填的值（密码页的 account / 验证码页的 account）：后端要按账号
 * 下发 allowCredentials，这是 WebAuthn 无密码登录的固有约束——不知道是谁就给不出候选。
 */
async function handlePasskeyLogin() {
  const account =
    loginMode.value === 'code' ? normalizeAccountValue(codeForm.account) : normalizeAccountValue(form.account);

  if (!account) {
    Message.warning(t('clientAuth.passkeyNeedAccount'));
    return;
  }

  passkeyLoading.value = true;
  try {
    const options = await clientPasskeyApi.loginOptions(account);
    const payload = options.data;
    if (!payload?.publicKey || !payload?.challenge_token) {
      Message.error(t('clientAuth.passkeyError.unknown'));
      return;
    }

    const assertion = (await navigator.credentials.get({
      publicKey: prepareRequestOptions(payload.publicKey),
    })) as PublicKeyCredential | null;
    if (!assertion) return;

    const response = assertion.response as AuthenticatorAssertionResponse;
    await userStore.clientLoginWithPasskey({
      challenge_token: payload.challenge_token,
      user_id: payload.user_id,
      credential_id: bufferToBase64Url(assertion.rawId),
      client_data_json: bufferToBase64Url(response.clientDataJSON),
      authenticator_data: bufferToBase64Url(response.authenticatorData),
      signature: bufferToBase64Url(response.signature),
    });

    Message.success(t('pages.login.loginSuccess'));
    await router.push(redirectPath.value);
  } catch (error: unknown) {
    // 浏览器把「没有匹配的通行密钥 / 取消 / 超时」都塞进 NotAllowedError，
    // 直接抛英文原文等于没提示；这里按原因给可执行的中文说明。
    const failure = classifyWebAuthnFailure(error);
    // unknown 一类多半是后端返回的业务错误（如「该账号未绑定 Passkey」），
    // 那种要原样透出后端口径，不再套浏览器侧文案。
    const message =
      failure === 'unknown'
        ? toUserMessage(error, t('clientAuth.passkeyError.unknown'))
        : t(`clientAuth.passkeyError.${failure}`);
    Message.error(message);
  } finally {
    passkeyLoading.value = false;
  }
}

async function handleLogin(ctx: { errors?: Record<string, ValidatedError> }) {
  if (Boolean(ctx.errors) || !validateForm()) return;
  await runLogin();
}

function setFormErrors(errors: Partial<Record<keyof LoginForm, string>>) {
  formRef.value?.setFields(
    Object.fromEntries(
      Object.keys(form).map((key) => {
        const message = errors[key as keyof typeof form];
        return [key, { status: message ? ('error' as const) : undefined, message: message || '' }];
      }),
    ),
  );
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
  if (loading.value) return;
  loading.value = true;
  try {
    // 密码登录只看 client_login 场景。此前用页面级 enabled.value 判定，
    // 而它是「本页任一场景开启」，导致只开发码场景时密码登录也被要求验证。
    // 场景关闭或插件未启用时 verify() 返回 null，performLogin 照常不带 captcha 执行。
    let pendingTwoFactor = false;
    await runWithCaptcha(
      async (captcha: unknown) => {
        pendingTwoFactor = await performLogin(captcha);
      },
      { scene: 'client_login' },
    );

    // 已启用两步验证：停在验证码步骤，绝不跳转（此时还没有正式 token）
    if (pendingTwoFactor) return;

    Message.success(t('pages.login.loginSuccess'));
    await router.push(redirectPath.value);
  } catch (error: unknown) {
    const runtimeError = asRuntimeLoginError(error);
    // 后端口径优先：只要它以 captcha_required 索要验证，就带验证码重试一次，
    // 不再附加 !enabled.value 条件（场景开关与后端判定不一致时也要能自愈）
    if (isCaptchaRequiredError(runtimeError)) {
      try {
        let retryPending = false;
        await runWithCaptcha(
          async (captcha: unknown) => {
            retryPending = await performLogin(captcha);
          },
          { required: true },
        );
        if (retryPending) return;
        Message.success(t('pages.login.loginSuccess'));
        await router.push(redirectPath.value);
        return;
      } catch (captchaError: unknown) {
        const runtimeCaptchaError = asRuntimeLoginError(captchaError);
        if (!runtimeCaptchaError.__handled) {
          Message.error(toUserMessage(runtimeCaptchaError.message, t('clientAuth.login.failed')));
        }
        return;
      }
    }

    if (!runtimeError.__handled) {
      Message.error(toUserMessage(runtimeError.message, t('clientAuth.login.failed')));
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
  if (sendingCode.value || countdown.value > 0 || captchaLoading.value) return;
  const accountPayload = buildAccountPayload(codeForm.account);
  if (!accountPayload) {
    Message.warning(t('clientAuth.login.accountRequiredFirst'));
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

    Message.success(
      accountPayload.accountType === 'phone' ? t('clientAuth.codeSentSms') : t('clientAuth.codeSentEmail'),
    );
    startCountdown();
  } catch (error: unknown) {
    const runtimeError = error as RuntimeCodeSendError;
    if (!runtimeError.__handled) {
      Message.error(toUserMessage(runtimeError.message, t('clientAuth.codeSendFailed')));
    }
  } finally {
    sendingCode.value = false;
  }
}

async function handleCodeLogin(ctx: { errors?: Record<string, ValidatedError> }) {
  if (Boolean(ctx.errors) || !validateCodeForm()) return;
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
    codeFormRef.value?.setFields({
      account: { status: errors.account ? 'error' : undefined, message: errors.account || '' },
      code: { status: errors.code ? 'error' : undefined, message: errors.code || '' },
    });
    return false;
  }

  codeFormRef.value?.clearValidate();
  return true;
}

async function runCodeLogin() {
  if (codeLoading.value) return;
  codeLoading.value = true;
  try {
    const response = await userStore.clientLoginByCode({
      account: normalizeAccountValue(codeForm.account),
      code: codeForm.code,
    });
    const payload = response.data as { requires_2fa?: boolean; challenge_token?: string } | undefined;
    // 验证码登录同样要过第二因素：验证码只证明持有联系方式，不等于本人
    if (payload?.requires_2fa) {
      enterTwoFactorStep(String(payload.challenge_token || ''));
      return;
    }

    Message.success(t('pages.login.loginSuccess'));
    await router.push(redirectPath.value);
  } catch (error: unknown) {
    const runtimeError = error as RuntimeLoginError;
    if (!runtimeError.__handled) {
      Message.error(toUserMessage(runtimeError.message, t('clientAuth.login.failed')));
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
  const items: SocialProvider[] = [];

  try {
    const response = await clientAuthApi.socialProviders();
    items.push(...(response.data?.providers ?? []));
  } catch {
    // 插件接口失败不阻断：配置驱动的入口仍然照常出现
  }

  try {
    const oauthResponse = await clientAuthApi.oauthProviders();
    for (const item of oauthResponse.data?.list ?? []) {
      // channel 加 oauth: 前缀，点击时据此分流到配置驱动的引擎
      items.push({
        provider: `oauth:${item.code}`,
        channel: `oauth:${item.code}`,
        label: item.name,
      });
    }
  } catch {
    // 同上：静默降级
  }

  socialProviders.value = items;
}

/**
 * 发起第三方登录：先向后端要跳转地址，再整页跳走。
 *
 * 回调地址用当前登录页的绝对地址（去掉已有 query），后端会把 state 拼进去，
 * 第三方授权完成后浏览器回到本页，由 onMounted 处理回调结果。
 */
async function handleSocialLogin(item: SocialProvider) {
  if (socialLoadingChannel.value) return;

  // oauth: 前缀 = oauth_providers 表驱动的通用引擎（GitHub / OIDC / 自定义）
  if (item.channel.startsWith('oauth:')) {
    await startOAuthLogin(item.channel.slice('oauth:'.length));
    return;
  }

  socialLoadingChannel.value = item.channel;

  try {
    const redirectUri = `${window.location.origin}${window.location.pathname}`;
    const response = await clientAuthApi.socialRedirect(item.channel, redirectUri);
    const url = response.data?.redirect_url ?? '';

    if (!url) {
      Message.error(t('clientAuth.social.startFailed'));
      socialLoadingChannel.value = '';
      return;
    }

    window.location.href = url;
  } catch (error) {
    Message.error(toUserMessage(error, t('clientAuth.social.startFailed')));
    socialLoadingChannel.value = '';
  }
}

/**
 * 发起配置驱动的第三方登录。
 *
 * 与插件式共用同一套按钮 UI，只是取跳转地址的接口不同；回调回来的
 * social_exchange 参数由 handleSocialExchange 消费。
 */
async function startOAuthLogin(provider: string) {
  socialLoadingChannel.value = `oauth:${provider}`;

  try {
    const response = await clientAuthApi.oauthStart(provider, 'login');
    const url = response.data?.url ?? '';

    if (!url) {
      Message.error(t('clientAuth.social.startFailed'));
      socialLoadingChannel.value = '';
      return;
    }

    window.location.href = url;
  } catch (error) {
    Message.error(toUserMessage(error, t('clientAuth.social.startFailed')));
    socialLoadingChannel.value = '';
  }
}

/**
 * 消费 OAuth 回调带来的一次性 exchange code。
 *
 * 与插件式回调的三种结局对齐：直接登录（写会话跳控制台）、
 * 启用两步验证（留在本页完成第二因素）、待补资料注册（带凭据跳注册页）。
 */
async function handleOAuthExchange(exchangeCode: string) {
  socialLoadingChannel.value = 'oauth';

  try {
    const response = await clientAuthApi.oauthExchange(exchangeCode);
    const payload = response.data;

    if (payload?.action === 'requires_2fa') {
      enterTwoFactorStep(String(payload.challenge_token || ''));
      return;
    }

    if (payload?.action === 'login' && payload.token) {
      userStore.applySessionPayload(payload as unknown as Parameters<typeof userStore.applySessionPayload>[0]);
      await router.replace('/client');
      return;
    }

    if (payload?.action === 'register' && payload.profile) {
      // 注册页凭 social_* 预填资料；没有邮箱时只能改用密码注册
      await router.replace({
        path: '/client/register',
        query: {
          social_channel: payload.provider ?? '',
          social_uid: payload.profile.uid,
          social_nickname: payload.profile.nickname,
          social_email: payload.profile.email,
        },
      });
      return;
    }

    if (payload?.action === 'bound') {
      Message.success(t('clientAuth.social.bindSuccess'));
      return;
    }

    Message.warning(t('clientAuth.social.notBound'));
  } catch (error) {
    Message.error(toUserMessage(error, t('clientAuth.social.callbackFailed')));
  } finally {
    socialLoadingChannel.value = '';
    // 一次性 code 消费即失效，清地址栏防止刷新重放
    const query = { ...route.query };
    delete query.social_exchange;
    void router.replace({ path: route.path, query });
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

    // 已启用两步验证：第三方身份已核对通过（bound=true），但没有签发 token，
    // 必须留在本页完成第二因素；这一步不能当成「未绑定」处理。
    if (payload?.requires_2fa) {
      enterTwoFactorStep(String(payload.challenge_token || ''));
      return;
    }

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

    Message.warning(t('clientAuth.social.notBound'));
  } catch (error) {
    Message.error(toUserMessage(error, t('clientAuth.social.callbackFailed')));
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

  // OAuth 引擎回调：地址栏只带一次性 social_exchange，正式结果用 XHR 换
  const oauthExchangeCode = typeof route.query.social_exchange === 'string' ? route.query.social_exchange : '';
  if (oauthExchangeCode) {
    void handleOAuthExchange(oauthExchangeCode);
  }
});

onBeforeUnmount(() => {
  clearTimer();
});
</script>
<style scoped lang="less">
@import './shared-auth.less';

.client-auth-tabs {
  margin-bottom: 36px;

  :deep(.arco-tabs-nav::before),
  :deep(.arco-tabs-content),
  :deep(.arco-tabs-content-wrapper) {
    display: none;
  }

  :deep(.arco-tabs-tab) {
    height: 40px;
    padding: 0;
    margin: 0 32px 0 0;
    font-size: 18px;
    color: var(--auth-muted);
  }

  :deep(.arco-tabs-tab:last-of-type) {
    margin-right: 0;
  }

  :deep(.arco-tabs-tab-active),
  :deep(.arco-tabs-tab:hover) {
    color: var(--auth-link);
  }

  :deep(.arco-tabs-tab-title) {
    padding: 0;
    background: none;
  }

  :deep(.arco-tabs-nav-ink) {
    background: var(--auth-link);
  }
}

.client-auth-form__links {
  display: flex;
  justify-content: flex-end;
  margin: -4px 0 24px;
  line-height: 24px;
  font-size: 14px;

  a {
    color: var(--auth-link);
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }
}

@media (max-width: 400px) {
  .client-auth-tabs :deep(.arco-tabs-tab) {
    margin-right: 16px;
    font-size: 16px;
  }
}

/* 两步验证步骤：与登录表单同样的节奏，只多一行说明与两个纯文本切换入口 */
.client-auth-2fa {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.client-auth-2fa__hint {
  margin: 0;
  font-size: 0.875rem;
  line-height: 1.7;
  color: var(--auth-muted);
}

.client-auth-2fa__divider {
  margin: 4px 0;
  color: var(--auth-muted);
  font-size: 0.8125rem;
}

.client-auth-2fa__link {
  padding: 0;
  border: none;
  background: none;
  color: var(--auth-link);
  font-family: inherit;
  font-size: 0.875rem;
  cursor: pointer;

  &:disabled {
    cursor: not-allowed;
    opacity: 0.55;
  }

  &:focus-visible {
    outline: 2px solid var(--auth-link);
    outline-offset: 2px;
  }
}

/* ===== 第三方登录 ===== */
.social-login {
  margin-top: 1.25rem;
}

/* ===== Passkey 无密码登录 ===== */
.client-auth-passkey {
  margin-top: 1.25rem;
}

.client-auth-passkey__divider {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  color: var(--auth-placeholder);
  font-size: 0.8125rem;

  &::before,
  &::after {
    height: 1px;
    background: var(--auth-line);
    content: '';
    flex: 1 1 auto;
  }
}

.client-auth-passkey__button {
  height: 48px;
  border-color: var(--auth-line);
  border-radius: 0;
  background: transparent;
  color: var(--auth-text);
  font-family: inherit;

  &:hover,
  &:focus-visible {
    border-color: var(--auth-link);
    background: var(--auth-tint);
    color: var(--auth-link);
  }
}

.client-auth-passkey__hint {
  margin: 0.625rem 0 0;
  font-size: 0.75rem;
  line-height: 1.6;
  color: var(--auth-placeholder);
  text-align: center;
}

.social-login__divider {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  color: var(--auth-placeholder);
  font-size: 0.8125rem;

  &::before,
  &::after {
    height: 1px;
    background: var(--auth-line);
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
  border: 1px solid var(--auth-line);
  border-radius: 4px;
  background: var(--color-bg-2);
  cursor: pointer;
  transition:
    border-color 0.2s ease,
    background 0.2s ease,
    transform 0.2s ease;

  &:hover:not(:disabled) {
    border-color: var(--auth-link);
    background: var(--color-fill-2);
    transform: translateY(-1px);
  }

  &:focus-visible {
    outline: 2px solid var(--auth-link);
    outline-offset: 2px;
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.55;
  }
}
</style>
