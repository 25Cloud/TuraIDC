import { MessagePlugin } from 'tdesign-vue-next';
import { onMounted, reactive, ref } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type {
  ApiKeyUsageLogRecord,
  UpstreamApiCredential,
  UpstreamApiPolicyPayload,
  UpstreamApiStatus,
} from '@/types/client';

function getErrorMessage(error: unknown, fallback: string) {
  if (error instanceof Error && error.message) return error.message;
  if (typeof error === 'object' && error !== null && 'message' in error && typeof error.message === 'string') {
    return error.message;
  }
  return fallback;
}

/**
 * 校验并解析后端返回的上游登录地址，返回应填进魔方财务「上游地址」的接入地址。
 *
 * login_url 是页面唯一能拿到接入地址的来源（后端 UpstreamApiCredentialService::status()）：
 * 缺失、不是 http(s) 绝对地址或不是约定的 /zjmf_api_login 登录路径时一律返回 null，
 * 调用方据此进入错误态，避免把空地址或错误地址显示成可复制状态。
 */
export function resolveUpstreamEndpoint(loginUrl: unknown): string | null {
  if (typeof loginUrl !== 'string') return null;
  const raw = loginUrl.trim();
  if (!raw) return null;
  try {
    const url = new URL(raw);
    if (url.protocol !== 'http:' && url.protocol !== 'https:') return null;
    const match = url.pathname.match(/^(.*)\/zjmf_api_login\/?$/);
    if (!match) return null;
    return `${url.origin}${match[1]}`;
  } catch {
    return null;
  }
}

/**
 * 魔方财务上游 API 凭据（本系统作为上游被魔方财务对接）。
 *
 * 与开放接口密钥（useApiKeys）是两条独立鉴权链路：这里的凭据落在账号上，
 * 供魔方财务在「上游」配置里填 username/password 换 JWT。
 * 但治理能力与开放接口对齐：同样有 IP 白名单、有效期与调用审计。
 */
export function useUpstreamApi() {
  const loading = ref(false);
  const status = ref<UpstreamApiStatus | null>(null);
  const loadError = ref('');
  const submitting = ref(false);

  const credentialVisible = ref(false);
  const credential = ref<UpstreamApiCredential | null>(null);
  const credentialTitle = ref('');

  const logVisible = ref(false);
  const logLoading = ref(false);
  const logs = ref<ApiKeyUsageLogRecord[]>([]);

  /** 安全策略表单：多个 IP 用英文逗号分隔，与开放接口密钥的编辑体验一致 */
  const policyForm = reactive({
    ip_allowlist: '',
    expires_at: '',
  });

  function syncPolicyForm(source: UpstreamApiStatus | null) {
    const allowlist = Array.isArray(source?.ip_allowlist) ? source?.ip_allowlist : [];
    policyForm.ip_allowlist = allowlist.join(',');
    policyForm.expires_at = source?.expires_at ? String(source.expires_at).slice(0, 16) : '';
  }

  // 并发守卫：启停/改密/改策略后都会重拉同一状态槽位，丢弃晚返回的旧结果
  let statusRequestSeq = 0;

  async function loadStatus(): Promise<boolean> {
    const seq = ++statusRequestSeq;
    loading.value = true;
    loadError.value = '';
    try {
      const response = await clientApi.upstreamApiStatus();
      if (seq !== statusRequestSeq) return false;
      const payload = (response?.data ?? null) as UpstreamApiStatus | null;
      if (!payload || typeof payload !== 'object') {
        throw new Error(t('apiKeys.upstream.loadFailed'));
      }
      if (!resolveUpstreamEndpoint(payload.login_url)) {
        throw new Error(t('apiKeys.upstream.invalidLoginUrl'));
      }
      status.value = payload;
      syncPolicyForm(status.value);
      return true;
    } catch (error) {
      if (seq !== statusRequestSeq) return false;
      loadError.value = getErrorMessage(error, t('apiKeys.upstream.loadFailed'));
      status.value = null;
      return false;
    } finally {
      if (seq === statusRequestSeq) {
        loading.value = false;
      }
    }
  }

  function collectPolicyPayload(): UpstreamApiPolicyPayload {
    const payload: UpstreamApiPolicyPayload = {
      ip_allowlist: policyForm.ip_allowlist
        .split(',')
        .map((item) => item.trim())
        .filter(Boolean),
      expires_at: policyForm.expires_at || null,
    };

    return payload;
  }

  async function enable() {
    submitting.value = true;
    try {
      const response = await clientApi.enableUpstreamApi(collectPolicyPayload());
      const payload = (response?.data ?? null) as UpstreamApiCredential | null;
      if (payload?.password) {
        credential.value = payload;
        credentialTitle.value = t('apiKeys.upstream.credentialTitle');
        credentialVisible.value = true;
      }
      const refreshed = await loadStatus();
      if (refreshed) MessagePlugin.success(t('apiKeys.upstream.enabled'));
    } catch (error) {
      MessagePlugin.error(getErrorMessage(error, t('apiKeys.upstream.enableFailed')));
    } finally {
      submitting.value = false;
    }
  }

  async function disable() {
    submitting.value = true;
    try {
      await clientApi.disableUpstreamApi();
      const refreshed = await loadStatus();
      if (refreshed) MessagePlugin.success(t('apiKeys.upstream.disabled'));
    } catch (error) {
      MessagePlugin.error(getErrorMessage(error, t('apiKeys.upstream.disableFailed')));
    } finally {
      submitting.value = false;
    }
  }

  async function resetPassword() {
    submitting.value = true;
    try {
      const response = await clientApi.resetUpstreamApiPassword();
      const payload = (response?.data ?? null) as UpstreamApiCredential | null;
      if (payload?.password) {
        credential.value = payload;
        credentialTitle.value = t('apiKeys.upstream.newPasswordTitle');
        credentialVisible.value = true;
      }
      const refreshed = await loadStatus();
      if (refreshed) MessagePlugin.success(t('apiKeys.upstream.passwordReset'));
    } catch (error) {
      MessagePlugin.error(getErrorMessage(error, t('apiKeys.upstream.resetFailed')));
    } finally {
      submitting.value = false;
    }
  }

  async function savePolicy() {
    submitting.value = true;
    try {
      await clientApi.updateUpstreamApiPolicy(collectPolicyPayload());
      const refreshed = await loadStatus();
      if (refreshed) MessagePlugin.success(t('apiKeys.upstream.policySaved'));
    } catch (error) {
      MessagePlugin.error(getErrorMessage(error, t('apiKeys.upstream.policyFailed')));
    } finally {
      submitting.value = false;
    }
  }

  async function openUsageLogs() {
    logVisible.value = true;
    logLoading.value = true;
    logs.value = [];
    try {
      const response = await clientApi.upstreamApiUsageLogs();
      logs.value = Array.isArray(response.data?.list) ? response.data.list : [];
    } catch (error) {
      MessagePlugin.error(getErrorMessage(error, t('apiKeys.logsLoadFailed')));
    } finally {
      logLoading.value = false;
    }
  }

  async function copyText(value: string) {
    try {
      await navigator.clipboard.writeText(value);
      MessagePlugin.success(t('common.copied'));
    } catch {
      MessagePlugin.warning(t('common.copyFailedManual'));
    }
  }

  function closeCredential() {
    credentialVisible.value = false;
    credential.value = null;
  }

  onMounted(loadStatus);

  return {
    loading,
    status,
    loadError,
    submitting,
    credentialVisible,
    credential,
    credentialTitle,
    logVisible,
    logLoading,
    logs,
    policyForm,
    loadStatus,
    enable,
    disable,
    resetPassword,
    savePolicy,
    openUsageLogs,
    copyText,
    closeCredential,
  };
}
