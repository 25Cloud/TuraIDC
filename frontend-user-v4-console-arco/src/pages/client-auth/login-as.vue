<template>
  <auth-shell page="status" :title="$t('auth.loginAsInProgress')">
    <div role="status" class="login-as-result" :class="`login-as-result--${status}`">
      <div class="login-as-result__icon">
        <check-circle-icon v-if="status === 'success'" />
        <error-circle-icon v-else-if="status === 'error'" />
        <loading-icon v-else />
      </div>
      <h1 class="login-as-result__title">{{ resultTitle }}</h1>
      <p class="login-as-result__desc">{{ resultSubtitle }}</p>
      <a-space wrap align="center">
        <a-button v-if="status === 'error'" type="primary" :loading="loading" @click="retryExchange">
          {{ $t('auth.loginAsRetry') }}
        </a-button>
        <a-button v-if="status !== 'loading'" type="outline" @click="router.push('/client/login')">
          {{ $t('auth.backToLogin') }}
        </a-button>
      </a-space>
    </div>
  </auth-shell>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import {
  IconCheckCircle as CheckCircleIcon,
  IconExclamationCircle as ErrorCircleIcon,
  IconLoading as LoadingIcon,
} from '@arco-design/web-vue/es/icon';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import AuthShell from '@/components/auth/AuthShell.vue';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import { resolveRedirectPath } from '@/utils/authRedirect';
import { toUserMessage } from '@/utils/userMessage';

interface RuntimeHandledError {
  __handled?: boolean;
  message?: string;
}

const route = useRoute();
const router = useRouter();
const userStore = useUserStore();
const status = ref<'loading' | 'success' | 'error'>('loading');
const loading = ref(false);
const openerOrigin = resolveOpenerOrigin();
const LOGIN_AS_READY_EVENT = 'turaidc:login-as-ready';
const LOGIN_AS_CODE_EVENT = 'turaidc:login-as-code';
const LOGIN_AS_MESSAGE_TIMEOUT_MS = 10000;
let messageTimer: number | null = null;

const redirectPath = computed(() => resolveRedirectPath(route.query.redirect));

const resultTitle = computed(() => {
  if (status.value === 'success') return t('clientAuth.loginAs.success');
  if (status.value === 'error') return t('clientAuth.loginAs.failed');
  return t('clientAuth.loginAs.processing');
});

const resultSubtitle = computed(() => {
  if (status.value === 'success') return t('clientAuth.loginAs.descriptionSuccess');
  if (status.value === 'error') return t('clientAuth.loginAs.descriptionError');
  return t('clientAuth.loginAs.descriptionProcessing');
});

function resolveOpenerOrigin() {
  const referrer = typeof document !== 'undefined' ? String(document.referrer || '').trim() : '';
  if (!referrer) {
    return '';
  }

  try {
    return new URL(referrer).origin;
  } catch {
    return '';
  }
}

function clearMessageTimer() {
  if (messageTimer !== null) {
    window.clearTimeout(messageTimer);
    messageTimer = null;
  }
}

async function runExchange(code: string) {
  if (!code) {
    status.value = 'error';
    Message.error(t('clientAuth.loginAs.credentialMissing'));
    return;
  }

  status.value = 'loading';
  loading.value = true;
  try {
    await userStore.exchangeLoginAsCode(code);
    status.value = 'success';
    Message.success(t('clientAuth.loginAs.success'));
    await router.replace(redirectPath.value);
  } catch (error: unknown) {
    const runtimeError = error as RuntimeHandledError;
    status.value = 'error';
    if (!runtimeError.__handled) {
      Message.error(toUserMessage(runtimeError.message, t('clientAuth.loginAs.failed')));
    }
  } finally {
    loading.value = false;
  }
}

function handleMissingMessage(reason = t('clientAuth.loginAs.missingDefault')) {
  clearMessageTimer();
  status.value = 'error';
  Message.error(reason);
}

function handleLoginAsMessage(event: MessageEvent) {
  if (!window.opener || event.source !== window.opener) {
    return;
  }

  if (!openerOrigin || event.origin !== openerOrigin) {
    return;
  }

  if (event.data?.type !== LOGIN_AS_CODE_EVENT) {
    return;
  }

  const code = typeof event.data?.code === 'string' ? event.data.code.trim() : '';
  if (!code) {
    handleMissingMessage(t('clientAuth.loginAs.missingEmpty'));
    return;
  }

  clearMessageTimer();
  void runExchange(code);
}

function requestLoginAsCode() {
  if (!window.opener || !openerOrigin) {
    handleMissingMessage();
    return;
  }

  status.value = 'loading';
  loading.value = false;
  clearMessageTimer();
  messageTimer = window.setTimeout(() => {
    handleMissingMessage(t('clientAuth.loginAs.missingTimeout'));
  }, LOGIN_AS_MESSAGE_TIMEOUT_MS);
  window.opener.postMessage({ type: LOGIN_AS_READY_EVENT }, openerOrigin);
}

function retryExchange() {
  requestLoginAsCode();
}

onMounted(() => {
  window.addEventListener('message', handleLoginAsMessage);
  requestLoginAsCode();
});

onBeforeUnmount(() => {
  clearMessageTimer();
  window.removeEventListener('message', handleLoginAsMessage);
});
</script>
<style lang="less" scoped>
.login-as-result {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 16px;
  padding: 32px 0;
  text-align: center;
}

.login-as-result__icon {
  display: inline-flex;
  font-size: 3rem;
  line-height: 1;

  .login-as-result--success & {
    color: rgb(var(--green-6));
  }

  .login-as-result--error & {
    color: rgb(var(--red-6));
  }

  .login-as-result--loading & {
    color: rgb(var(--primary-6));
    animation: login-as-spin 1s linear infinite;
  }
}

.login-as-result__title {
  margin: 0;
  color: var(--auth-text);
  font-size: 24px;
  line-height: 32px;
}

.login-as-result__desc {
  max-width: 22rem;
  margin: 0;
  color: var(--auth-muted);
  font-size: 14px;
  line-height: 22px;
}

.login-as-result .arco-btn {
  height: 44px;
  border-radius: 0;
}

@keyframes login-as-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>
