<template>
  <auth-shell page="recovery" :title="$t('auth.forgotPassword')">
    <a-form
      ref="formRef"
      class="client-auth-form"
      :model="form"
      :rules="rules"
      layout="vertical"
      @submit="handleSubmit"
    >
      <a-form-item hide-label validate-trigger="blur" field="account">
        <div class="client-auth-field">
          <label class="client-auth-label" for="forgot-account">{{ $t('auth.accountLabel') }}</label>
          <a-input
            v-model="form.account"
            :input-attrs="{ autocomplete: 'username', id: 'forgot-account', 'aria-required': 'true' }"
            size="large"
            allow-clear
            :placeholder="$t('auth.accountPlaceholder')"
          />
        </div>
      </a-form-item>

      <a-form-item hide-label validate-trigger="blur" field="code">
        <div class="client-auth-field">
          <label class="client-auth-label" for="forgot-code">{{ $t('auth.codeLabel') }}</label>
          <div class="client-auth-code-row">
            <a-input
              v-model="form.code"
              :input-attrs="{
                id: 'forgot-code',
                'aria-required': 'true',
                autocomplete: 'one-time-code',
                inputmode: 'numeric',
              }"
              size="large"
              :max-length="6"
              :placeholder="$t('auth.codePlaceholder')"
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

      <a-form-item hide-label validate-trigger="blur" field="password">
        <div class="client-auth-field">
          <label class="client-auth-label" for="forgot-password">{{ $t('auth.newPassword') }}</label>
          <a-input
            v-model="form.password"
            :input-attrs="{ autocomplete: 'new-password', id: 'forgot-password', 'aria-required': 'true' }"
            size="large"
            :type="showPassword ? 'text' : 'password'"
            allow-clear
            :placeholder="$t('auth.newPasswordPlaceholder')"
          >
            <template #suffix><password-toggle v-model="showPassword" /></template>
          </a-input>
        </div>
      </a-form-item>

      <a-form-item hide-label validate-trigger="blur" field="password_confirmation">
        <div class="client-auth-field">
          <label class="client-auth-label" for="forgot-confirm-password">{{ $t('auth.confirmNewPassword') }}</label>
          <a-input
            v-model="form.password_confirmation"
            :input-attrs="{ autocomplete: 'new-password', id: 'forgot-confirm-password', 'aria-required': 'true' }"
            size="large"
            :type="showConfirmPassword ? 'text' : 'password'"
            allow-clear
            :placeholder="$t('auth.confirmNewPasswordPlaceholder')"
            @press-enter="submitForm"
          >
            <template #suffix><password-toggle v-model="showConfirmPassword" /></template>
          </a-input>
        </div>
      </a-form-item>

      <!-- inline 形态（Turnstile）的验证组件落点：点击时就地加载，无感通过时不占位 -->
      <div v-show="renderMode === 'inline'" ref="captchaContainer" class="client-auth-captcha"></div>

      <a-button
        type="primary"
        class="client-auth-submit"
        long
        size="large"
        :loading="loading || captchaLoading"
        @click="submitForm"
      >
        {{ $t('clientAuth.forgotPassword.submit') }}
      </a-button>
    </a-form>
    <router-link class="client-auth-return" :to="loginLink">{{ $t('auth.backToLoginShort') }}</router-link>
  </auth-shell>
</template>
<script setup lang="ts">
import type { FieldRule, FormInstance, ValidatedError } from '@arco-design/web-vue';
import { Message } from '@arco-design/web-vue';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import { clientAuthApi } from '@/api/auth';
import AuthShell from '@/components/auth/AuthShell.vue';
import PasswordToggle from '@/components/auth/PasswordToggle.vue';
import { useGeeTestCaptcha } from '@/composables/useGeeTestCaptcha';
import { t } from '@/locales';
import { buildAccountPayload, detectAccountType, normalizeAccountValue } from '@/utils/account';
import { authRedirectQuery } from '@/utils/authRedirect';

interface ResetPasswordForm {
  account: string;
  code: string;
  password: string;
  password_confirmation: string;
}

interface RuntimeHandledError {
  __handled?: boolean;
  message?: string;
}

const route = useRoute();
const router = useRouter();
const formRef = ref<FormInstance>();
const loading = ref(false);
const sendingCode = ref(false);
const countdown = ref(0);
const showPassword = ref(false);
const showConfirmPassword = ref(false);
// 验证 SDK 在点击发送验证码时才加载。渲染形态由后端下发：
// popup（极验）自行弹窗，inline（Turnstile）渲染进按钮上方容器。
// 重置密码本身不再要求人机验证（发码环节已验过），本页只需覆盖发码场景。
const captchaContainer = ref<HTMLElement>();
const {
  loading: captchaLoading,
  renderMode,
  runWithCaptcha,
  prepare: prepareCaptcha,
} = useGeeTestCaptcha({
  appendTo: captchaContainer,
  onPrompt: () => Message.warning(t('clientAuth.forgotPassword.captchaRequired')),
  scenes: ['email_code', 'phone_code'],
});
let countdownTimer: ReturnType<typeof setInterval> | null = null;

const loginLink = computed(() => ({
  path: '/client/login',
  query: authRedirectQuery(route.query.redirect),
}));

const form = reactive<ResetPasswordForm>({
  account: '',
  code: '',
  password: '',
  password_confirmation: '',
});

const rules = computed<Record<keyof ResetPasswordForm, FieldRule<string>[]>>(() => ({
  account: [
    {
      validator: (value, callback) =>
        callback(detectAccountType(String(value ?? '')) ? undefined : t('clientAuth.forgotPassword.accountInvalid')),
    },
  ],
  code: [
    { required: true, message: t('clientAuth.forgotPassword.codeRequired') },
    { length: 6, message: t('clientAuth.forgotPassword.codeLength') },
  ],
  password: [
    { required: true, message: t('clientAuth.forgotPassword.newPasswordRequired') },
    // 与后端 ResetPasswordRequest 的 min:8 对齐。
    { minLength: 8, message: t('clientAuth.forgotPassword.passwordMinLength') },
  ],
  password_confirmation: [
    { required: true, message: t('clientAuth.forgotPassword.confirmPasswordRequired') },
    {
      validator: (value, callback) =>
        callback(value === form.password ? undefined : t('clientAuth.forgotPassword.passwordMismatch')),
    },
  ],
}));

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
      countdown.value = 0;
    }
  }, 1000);
}

async function handleSendCode() {
  if (sendingCode.value || countdown.value > 0 || captchaLoading.value) return;
  const accountPayload = buildAccountPayload(form.account);
  if (!accountPayload) {
    Message.warning(t('clientAuth.forgotPassword.accountFirst'));
    return;
  }

  sendingCode.value = true;
  try {
    // 发码按账号类型取单一场景，避免邮箱与手机两个开关互相牵连
    await runWithCaptcha(
      async (captcha: unknown) => {
        if (accountPayload.accountType === 'phone') {
          await clientAuthApi.sendPhoneCode({ phone: accountPayload.phone, purpose: 'reset_password', captcha });
        } else {
          await clientAuthApi.sendEmailCode({ email: accountPayload.email, captcha });
        }
      },
      { scene: accountPayload.accountType === 'phone' ? 'phone_code' : 'email_code' },
    );

    Message.success(
      accountPayload.accountType === 'phone' ? t('clientAuth.codeSentSms') : t('clientAuth.codeSentEmail'),
    );
    startCountdown();
  } catch (error: unknown) {
    const runtimeError = error as RuntimeHandledError;
    if (!runtimeError.__handled) {
      Message.error(runtimeError.message || t('clientAuth.codeSendFailed'));
    }
  } finally {
    sendingCode.value = false;
  }
}

async function submitForm() {
  if (!validateForm()) {
    return;
  }
  await runResetPassword();
}

async function handleSubmit(ctx: { errors?: Record<string, ValidatedError> }) {
  if (Boolean(ctx.errors) || !validateForm()) return;
  await runResetPassword();
}

function setFormErrors(errors: Partial<Record<keyof ResetPasswordForm, string>>) {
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
  const errors: Partial<Record<keyof ResetPasswordForm, string>> = {};
  if (!detectAccountType(form.account)) {
    errors.account = t('clientAuth.forgotPassword.accountInvalid');
  }
  if (!form.code) {
    errors.code = t('clientAuth.forgotPassword.codeRequired');
  } else if (form.code.length !== 6) {
    errors.code = t('clientAuth.forgotPassword.codeLength');
  }
  if (!form.password) {
    errors.password = t('clientAuth.forgotPassword.newPasswordRequired');
  } else if (form.password.length < 8) {
    errors.password = t('clientAuth.forgotPassword.passwordMinLength');
  }
  if (!form.password_confirmation) {
    errors.password_confirmation = t('clientAuth.forgotPassword.confirmPasswordRequired');
  } else if (form.password_confirmation !== form.password) {
    errors.password_confirmation = t('clientAuth.forgotPassword.passwordMismatch');
  }

  if (Object.keys(errors).length > 0) {
    setFormErrors(errors);
    return false;
  }

  formRef.value?.clearValidate();
  return true;
}

async function runResetPassword() {
  if (loading.value) return;
  loading.value = true;
  try {
    await clientAuthApi.resetPassword({
      account: normalizeAccountValue(form.account),
      code: form.code,
      password: form.password,
      password_confirmation: form.password_confirmation,
    });
    Message.success(t('clientAuth.forgotPassword.passwordResetSuccess'));
    await router.push({
      path: '/client/login',
      query: { ...loginLink.value.query, account: normalizeAccountValue(form.account) },
    });
  } catch (error: unknown) {
    const runtimeError = error as RuntimeHandledError;
    if (!runtimeError.__handled) {
      Message.error(runtimeError.message || t('clientAuth.forgotPassword.failed'));
    }
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  // inline 形态：页面加载即渲染验证组件，用户可提前完成挑战并保留已验证状态
  if (renderMode.value === 'inline') {
    void prepareCaptcha();
  }
});

onBeforeUnmount(() => {
  clearTimer();
});
</script>
<style scoped lang="less">
@import './shared-auth.less';
</style>
