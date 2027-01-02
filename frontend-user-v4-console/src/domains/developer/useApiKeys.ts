import { MessagePlugin } from 'tdesign-vue-next';
import { onMounted, reactive, ref } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type { ApiKeyRecord, ApiKeyStorePayload, ApiKeyUsageLogRecord } from '@/types/client';

const SCOPE_GROUPS_META = [
  { key: 'base', labelKey: 'scopeGroupBase' },
  { key: 'automationRead', labelKey: 'scopeGroupAutomationRead' },
  { key: 'automationWrite', labelKey: 'scopeGroupAutomationWrite' },
] as const;

type ScopeGroupKey = (typeof SCOPE_GROUPS_META)[number]['key'];

interface ScopeCatalogEntry {
  key: string;
  labelKey: string;
  group: ScopeGroupKey;
  readOnly?: boolean;
  writeOnly?: boolean;
}

/**
 * 开放接口密钥权限域目录，唯一真源是后端 ApiKeyService::SCOPE_DOMAINS
 * （旧 5 域 + AUTOMATION_READ_SCOPES + AUTOMATION_WRITE_SCOPES）。
 *
 * - 基础业务域：read / write 均可用，write 蕴含 read；
 * - 自动化只读域：仅 read，write 不被后端接受；
 * - 自动化写域：仅 write，read 不被后端接受，也不会被旧域写权限自动扩权。
 *
 * 前端不得自行增删 key：多出的 key 会被后端 422 拦下，缺失的 key 会在编辑保存时被静默丢弃。
 */
const SCOPE_CATALOG: readonly ScopeCatalogEntry[] = [
  { key: 'products', labelKey: 'scopeProducts', group: 'base' },
  { key: 'orders', labelKey: 'scopeOrders', group: 'base' },
  { key: 'services', labelKey: 'scopeServices', group: 'base' },
  { key: 'finance', labelKey: 'scopeFinance', group: 'base' },
  { key: 'tickets', labelKey: 'scopeTickets', group: 'base' },
  { key: 'batch_status', labelKey: 'scopeBatchStatus', group: 'automationRead', readOnly: true },
  { key: 'batches', labelKey: 'scopeBatches', group: 'automationRead', readOnly: true },
  { key: 'webhooks', labelKey: 'scopeWebhooks', group: 'automationRead', readOnly: true },
  { key: 'deliveries', labelKey: 'scopeDeliveries', group: 'automationRead', readOnly: true },
  { key: 'notifications', labelKey: 'scopeNotifications', group: 'automationRead', readOnly: true },
  { key: 'security_groups', labelKey: 'scopeSecurityGroups', group: 'automationRead', readOnly: true },
  { key: 'snapshot_policies', labelKey: 'scopeSnapshotPolicies', group: 'automationRead', readOnly: true },
  { key: 'batch_power', labelKey: 'scopeBatchPower', group: 'automationWrite', writeOnly: true },
  { key: 'batch_auto_renew', labelKey: 'scopeBatchAutoRenew', group: 'automationWrite', writeOnly: true },
  { key: 'batch_renew_order', labelKey: 'scopeBatchRenewOrder', group: 'automationWrite', writeOnly: true },
  { key: 'batch_cancel', labelKey: 'scopeBatchCancel', group: 'automationWrite', writeOnly: true },
  { key: 'webhook_manage', labelKey: 'scopeWebhookManage', group: 'automationWrite', writeOnly: true },
  { key: 'webhook_retry', labelKey: 'scopeWebhookRetry', group: 'automationWrite', writeOnly: true },
  { key: 'security_group_manage', labelKey: 'scopeSecurityGroupManage', group: 'automationWrite', writeOnly: true },
  { key: 'snapshot_policy_manage', labelKey: 'scopeSnapshotPolicyManage', group: 'automationWrite', writeOnly: true },
];

export interface ScopeDomain {
  key: string;
  labelKey: string;
  group: ScopeGroupKey;
  readOnly: boolean;
  writeOnly: boolean;
  readonly label: string;
}

// label 用 getter 动态取当前语言，避免模块加载时把文案固化在首次语言里
export const SCOPE_DOMAINS: readonly ScopeDomain[] = SCOPE_CATALOG.map((domain) => ({
  ...domain,
  readOnly: domain.readOnly === true,
  writeOnly: domain.writeOnly === true,
  get label() {
    return t(`apiKeys.${domain.labelKey}`);
  },
}));

export const SCOPE_GROUPS = SCOPE_GROUPS_META.map((group) => ({
  key: group.key,
  labelKey: group.labelKey,
  get label() {
    return t(`apiKeys.${group.labelKey}`);
  },
  domains: SCOPE_DOMAINS.filter((domain) => domain.group === group.key),
}));

export type ScopeLevel = 'read' | 'write';

/**
 * 自动化写域只支持 write 且不包含只读，因此写级别显示为「允许操作」而不是「读写」。
 */
export function resolveScopeLevelLabel(level: unknown, writeOnly = false) {
  if (level === 'write') return writeOnly ? t('apiKeys.scopeAllow') : t('apiKeys.scopeWrite');
  if (level === 'read') return t('apiKeys.scopeRead');
  return t('apiKeys.scopeNone');
}

export function resolveScopeTheme(level: unknown) {
  if (level === 'write') return 'primary';
  if (level === 'read') return 'success';
  return 'default';
}

export function scopesDisplay(scopes: ApiKeyRecord['scopes']) {
  if (!scopes || typeof scopes !== 'object') return [];
  const granted = scopes as Record<string, unknown>;
  return SCOPE_DOMAINS.flatMap((domain) => {
    const level = granted[domain.key];
    if (level !== 'read' && level !== 'write') return [];
    if (domain.readOnly && level !== 'read') return [];
    if (domain.writeOnly && level !== 'write') return [];
    return [{ ...domain, level }];
  });
}

function getErrorMessage(error: unknown, fallback: string) {
  if (error instanceof Error && error.message) return error.message;
  if (typeof error === 'object' && error !== null && 'message' in error && typeof error.message === 'string') {
    return error.message;
  }
  return fallback;
}

export function useApiKeys() {
  const loading = ref(false);
  const list = ref<ApiKeyRecord[]>([]);
  const listError = ref('');

  const dialogVisible = ref(false);
  const dialogMode = ref<'create' | 'edit'>('create');
  const editingKey = ref<ApiKeyRecord | null>(null);
  const submitting = ref(false);

  const form = reactive({
    name: '',
    scopes: {} as Record<string, string>,
    expires_at: '',
    ip_allowlist: '',
  });

  const secretVisible = ref(false);
  const createdSecret = ref('');
  const secretWarning = ref('');
  const createdKey = ref<ApiKeyRecord | null>(null);

  const logVisible = ref(false);
  const logLoading = ref(false);
  const logKey = ref<ApiKeyRecord | null>(null);
  const logs = ref<ApiKeyUsageLogRecord[]>([]);

  // 并发守卫：创建/启停/删除后都会重拉同一列表槽位，丢弃晚返回的旧结果
  let listRequestSeq = 0;

  async function loadList() {
    const seq = ++listRequestSeq;
    loading.value = true;
    listError.value = '';
    try {
      const response = await clientApi.apiKeys();
      if (seq !== listRequestSeq) return;
      list.value = Array.isArray(response.data?.list) ? response.data.list : [];
    } catch (error: unknown) {
      if (seq !== listRequestSeq) return;
      listError.value = getErrorMessage(error, t('apiKeys.listLoadFailed'));
      MessagePlugin.error(listError.value);
    } finally {
      if (seq === listRequestSeq) {
        loading.value = false;
      }
    }
  }

  function resetForm() {
    form.name = '';
    form.scopes = {};
    form.expires_at = '';
    form.ip_allowlist = '';
  }

  function openCreateDialog() {
    dialogMode.value = 'create';
    editingKey.value = null;
    resetForm();
    dialogVisible.value = true;
  }

  function openEditDialog(key: ApiKeyRecord) {
    dialogMode.value = 'edit';
    editingKey.value = key;
    resetForm();
    form.name = key.name || '';
    form.scopes = { ...(key.scopes || {}) };
    form.expires_at = key.expires_at ? String(key.expires_at).slice(0, 16) : '';
    form.ip_allowlist = Array.isArray(key.ip_allowlist) ? key.ip_allowlist.join(',') : '';
    dialogVisible.value = true;
  }

  function collectPayload() {
    const payload: Record<string, unknown> = {
      name: form.name.trim(),
    };
    if (form.expires_at) payload.expires_at = form.expires_at;
    const allowlist = form.ip_allowlist
      .split(',')
      .map((item) => item.trim())
      .filter(Boolean);
    if (allowlist.length) payload.ip_allowlist = allowlist;

    const scopes: Record<string, ScopeLevel> = {};
    for (const domain of SCOPE_DOMAINS) {
      const level = form.scopes[domain.key];
      if (level === 'read' && !domain.writeOnly) scopes[domain.key] = level;
      if (level === 'write' && !domain.readOnly) scopes[domain.key] = level;
    }
    payload.scopes = scopes;

    return payload;
  }

  async function submit() {
    if (!form.name.trim()) {
      MessagePlugin.warning(t('apiKeys.nameRequired'));
      return;
    }
    submitting.value = true;
    try {
      if (dialogMode.value === 'create') {
        const response = await clientApi.createApiKey(collectPayload());
        const payload = response.data as ApiKeyStorePayload;
        createdKey.value = payload.key || null;
        createdSecret.value = payload.secret || '';
        secretWarning.value = payload.secret_warning || '';
        dialogVisible.value = false;
        secretVisible.value = true;
        await loadList();
      } else {
        const id = editingKey.value?.id;
        if (!id) return;
        await clientApi.updateApiKey(id, collectPayload());
        MessagePlugin.success(t('apiKeys.updated'));
        dialogVisible.value = false;
        await loadList();
      }
    } catch (error: unknown) {
      MessagePlugin.error(
        getErrorMessage(error, dialogMode.value === 'create' ? t('apiKeys.createFailed') : t('apiKeys.updateFailed')),
      );
    } finally {
      submitting.value = false;
    }
  }

  async function toggleStatus(key: ApiKeyRecord) {
    const next = key.status === 'enabled' ? 'disabled' : 'enabled';
    try {
      await clientApi.setApiKeyStatus(key.id, next);
      MessagePlugin.success(next === 'enabled' ? t('apiKeys.enableSuccess') : t('apiKeys.disableSuccess'));
      await loadList();
    } catch (error: unknown) {
      MessagePlugin.error(getErrorMessage(error, t('apiKeys.actionFailed')));
    }
  }

  async function removeKey(key: ApiKeyRecord) {
    try {
      await clientApi.deleteApiKey(key.id);
      MessagePlugin.success(t('apiKeys.deleted'));
      await loadList();
    } catch (error: unknown) {
      MessagePlugin.error(getErrorMessage(error, t('apiKeys.deleteFailed')));
    }
  }

  function copySecret() {
    const text = createdSecret.value;
    if (!text) return;
    if (navigator.clipboard?.writeText) {
      navigator.clipboard.writeText(text).then(
        () => MessagePlugin.success(t('common.copiedToClipboard')),
        () => MessagePlugin.error(t('common.copyFailedManual')),
      );
    } else {
      MessagePlugin.info(text);
    }
  }

  async function openUsageLogs(key: ApiKeyRecord) {
    logKey.value = key;
    logVisible.value = true;
    logLoading.value = true;
    logs.value = [];
    try {
      const response = await clientApi.apiKeyUsageLogs(key.id);
      logs.value = Array.isArray(response.data?.list) ? response.data.list : [];
    } catch (error: unknown) {
      MessagePlugin.error(getErrorMessage(error, t('apiKeys.logsLoadFailed')));
    } finally {
      logLoading.value = false;
    }
  }

  function closeSecret() {
    secretVisible.value = false;
    createdSecret.value = '';
    createdKey.value = null;
  }

  onMounted(() => {
    void loadList();
  });

  return {
    loading,
    list,
    listError,
    dialogVisible,
    dialogMode,
    editingKey,
    submitting,
    form,
    secretVisible,
    createdSecret,
    secretWarning,
    createdKey,
    logVisible,
    logLoading,
    logKey,
    logs,
    loadList,
    openCreateDialog,
    openEditDialog,
    submit,
    toggleStatus,
    removeKey,
    copySecret,
    openUsageLogs,
    closeSecret,
  };
}
