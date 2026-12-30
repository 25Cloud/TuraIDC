<template>
  <auth-shell
    :title="$t('auth.forgotPassword')"
    :nav-text="$t('clientAuth.forgotPassword.navText')"
    :nav-link-text="$t('auth.backToLoginShort')"
    :nav-to="loginLink"
    :cta-text="$t('auth.backToProducts')"
    cta-to="/products"
    :hero-title="$t('clientAuth.forgotPassword.heroTitle')"
    :hero-description="$t('clientAuth.forgotPassword.heroDescription')"
  >
    <t-form ref="formRef" class="client-auth-form" :data="form" :rules="rules" label-width="0" @submit="handleSubmit">
      <t-form-item name="account">
        <div class="client-auth-field">
          <label class="client-auth-label is-required">{{ $t('auth.accountLabel') }}</label>
          <t-input
            v-model="form.account"
            size="large"
            clearable
            autocomplete="username"
            :placeholder="$t('auth.accountPlaceholder')"
          />
        </div>
      </t-form-item>

      <t-form-item name="code">
        <div class="client-auth-field">
          <label class="client-auth-label is-required">{{ $t('auth.codeLabel') }}</label>
          <div class="client-auth-code-row">
            <t-input v-model="form.code" size="large" maxlength="6" :placeholder="$t('auth.codePlaceholder')" />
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

      <t-form-item name="password">
        <div class="client-auth-field">
          <label class="client-auth-label is-required">{{ $t('auth.newPassword') }}</label>
          <t-input
            v-model="form.password"
            size="large"
            :type="showPassword ? 'text' : 'password'"
            clearable
            autocomplete="new-password"
            :placeholder="$t('auth.newPasswordPlaceholder')"
          >
            <template #prefix-icon><lock-on-icon /></template>
            <template #suffix-icon>
              <browse-icon v-if="showPassword" class="client-auth-password-icon" @click="showPassword = false" />
              <browse-off-icon v-else class="client-auth-password-icon" @click="showPassword = true" />
            </template>
          </t-input>
        </div>
      </t-form-item>

      <t-form-item name="password_confirmation">
        <div class="client-auth-field">
          <label class="client-auth-label is-required">{{ $t('auth.confirmNewPassword') }}</label>
          <t-input
            v-model="form.password_confirmation"
            size="large"
            :type="showConfirmPassword ? 'text' : 'password'"
            clearable
            autocomplete="new-password"
            :placeholder="$t('auth.confirmNewPasswordPlaceholder')"
            @enter="submitForm"
          >
            <template #prefix-icon><lock-on-icon /></template>
            <template #suffix-icon>
              <browse-icon
                v-if="showConfirmPassword"
                class="client-auth-password-icon"
                @click="showConfirmPassword = false"
              />
              <browse-off-icon v-else class="client-auth-password-icon" @click="showConfirmPassword = true" />
            </template>
          </t-input>
        </div>
      </t-form-item>

      <!-- inline 形态（Turnstile）的验证组件落点：点击时就地加载，无感通过时不占位 -->
      <div v-show="renderMode === 'inline'" ref="captchaContainer" class="client-auth-captcha"></div>

      <t-button
        class="client-auth-submit"
        block
        size="large"
        theme="primary"
        :loading="loading || captchaLoading"
        @click="submitForm"
      >
        {{ $t('clientAuth.forgotPassword.submit') }}
      </t-button>
    </t-form>
  </auth-shell>
</template>
<script setup lang="ts">
import { BrowseIcon, BrowseOffIcon, LockOnIcon } from 'tdesign-icons-vue-next';
import type { FormInstanceFunctions, FormRule, FormValidateMessage, SubmitContext } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import { clientAuthApi } from '@/api/auth';
import AuthShell from '@/components/auth/AuthShell.vue';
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
const formRef = ref<FormInstanceFunctions<ResetPasswordForm>>();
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
  onPrompt: () => MessagePlugin.warning(t('clientAuth.forgotPassword.captchaRequired')),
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

const rules: Record<keyof ResetPasswordForm, FormRule[]> = {
  account: [
    {
      validator: (value: string) => ({
        result: Boolean(detectAccountType(value)),
        message: t('clientAuth.forgotPassword.accountInvalid'),
        type: 'error',
      }),
      trigger: 'blur',
    },
  ],
  code: [
    { required: true, message: t('clientAuth.forgotPassword.codeRequired'), type: 'error', trigger: 'blur' },
    { len: 6, message: t('clientAuth.forgotPassword.codeLength'), type: 'error', trigger: 'blur' },
  ],
  password: [
    { required: true, message: t('clientAuth.forgotPassword.newPasswordRequired'), type: 'error', trigger: 'blur' },
    // 与后端 ResetPasswordRequest 的 min:8 对齐。
    { min: 8, message: t('clientAuth.forgotPassword.passwordMinLength'), type: 'error', trigger: 'blur' },
  ],
  password_confirmation: [
    { required: true, message: t('clientAuth.forgotPassword.confirmPasswordRequired'), type: 'error', trigger: 'blur' },
    {
      validator: (value: string) => ({
        result: value === form.password,
        message: t('clientAuth.forgotPassword.passwordMismatch'),
        type: 'error',
      }),
      trigger: 'blur',
    },
  ],
};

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
  const accountPayload = buildAccountPayload(form.account);
  if (!accountPayload) {
    MessagePlugin.warning(t('clientAuth.forgotPassword.accountFirst'));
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

    MessagePlugin.success(
      accountPayload.accountType === 'phone' ? t('clientAuth.codeSentSms') : t('clientAuth.codeSentEmail'),
    );
    startCountdown();
  } catch (error: unknown) {
    const runtimeError = error as RuntimeHandledError;
    if (!runtimeError.__handled) {
      MessagePlugin.error(runtimeError.message || t('clientAuth.codeSendFailed'));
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

async function handleSubmit(ctx: SubmitContext) {
  if (ctx.validateResult !== true || !validateForm()) return;
  await runResetPassword();
}

function setFormErrors(errors: Partial<Record<keyof ResetPasswordForm, string>>) {
  const validateMessage: FormValidateMessage<ResetPasswordForm> = {
    account: errors.account ? [{ type: 'error', message: errors.account }] : [],
    code: errors.code ? [{ type: 'error', message: errors.code }] : [],
    password: errors.password ? [{ type: 'error', message: errors.password }] : [],
    password_confirmation: errors.password_confirmation
      ? [{ type: 'error', message: errors.password_confirmation }]
      : [],
  };
  formRef.value?.setValidateMessage(validateMessage);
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
  loading.value = true;
  try {
    await clientAuthApi.resetPassword({
      account: normalizeAccountValue(form.account),
      code: form.code,
      password: form.password,
      password_confirmation: form.password_confirmation,
    });
    MessagePlugin.success(t('clientAuth.forgotPassword.passwordResetSuccess'));
    await router.push({
      path: '/client/login',
      query: { ...loginLink.value.query, account: normalizeAccountValue(form.account) },
    });
  } catch (error: unknown) {
    const runtimeError = error as RuntimeHandledError;
    if (!runtimeError.__handled) {
      MessagePlugin.error(runtimeError.message || t('clientAuth.forgotPassword.failed'));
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
