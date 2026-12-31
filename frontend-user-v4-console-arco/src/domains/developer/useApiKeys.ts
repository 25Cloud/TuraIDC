import { Message, Modal } from '@arco-design/web-vue';
import { onMounted, reactive, ref } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type { ApiKeyRecord, ApiKeyStorePayload } from '@/types/client';

const SCOPE_CATALOG = [
  { key: 'products', labelKey: 'scopeProducts' },
  { key: 'orders', labelKey: 'scopeOrders' },
  { key: 'services', labelKey: 'scopeServices' },
  { key: 'finance', labelKey: 'scopeFinance' },
  { key: 'tickets', labelKey: 'scopeTickets' },
] as const;

export const SCOPE_DOMAINS = SCOPE_CATALOG.map((domain) => ({
  ...domain,
  writeOnly: false,
  readOnly: false,
  get label() {
    return t(`apiKeys.${domain.labelKey}`);
  },
}));

export type ScopeLevel = 'read' | 'write';

export function resolveScopeLevelLabel(level: unknown) {
  if (level === 'write') return t('apiKeys.scopeWrite');
  if (level === 'read') return t('apiKeys.scopeRead');
  return t('apiKeys.scopeNone');
}

export function resolveScopeTheme(level: unknown) {
  if (level === 'write') return 'arcoblue';
  if (level === 'read') return 'green';
  return 'gray';
}

export function scopesDisplay(scopes: ApiKeyRecord['scopes']) {
  if (!scopes || typeof scopes !== 'object') return [];
  return SCOPE_DOMAINS.filter((domain) => (scopes as Record<string, unknown>)[domain.key]).map((domain) => ({
    ...domain,
    level: (scopes as Record<string, string>)[domain.key],
  }));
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
      Message.error(listError.value);
    } finally {
      if (seq === listRequestSeq) {
        loading.value = false;
      }
    }
  }

  function resetForm() {
    form.name = '';
    form.scopes = Object.fromEntries(SCOPE_DOMAINS.map(({ key }) => [key, 'none']));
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
    form.scopes = { ...form.scopes, ...(key.scopes || {}) };
    form.expires_at = key.expires_at ? String(key.expires_at).slice(0, 16) : '';
    form.ip_allowlist = Array.isArray(key.ip_allowlist) ? key.ip_allowlist.join(',') : '';
    dialogVisible.value = true;
  }

  function collectPayload() {
    const payload: Record<string, unknown> = {
      name: form.name.trim(),
    };
    const current = editingKey.value;
    if ((current?.expires_at || '').slice(0, 16) !== (form.expires_at || ''))
      payload.expires_at = form.expires_at || null;
    const allowlist = form.ip_allowlist
      .split(',')
      .map((item) => item.trim())
      .filter(Boolean);
    if (allowlist.join(',') !== (current?.ip_allowlist || []).join(',')) payload.ip_allowlist = allowlist;

    const scopes: Record<string, ScopeLevel> = {};
    for (const domain of SCOPE_DOMAINS) {
      const level = form.scopes[domain.key];
      if ((!domain.writeOnly && level === 'read') || (!domain.readOnly && level === 'write'))
        scopes[domain.key] = level;
    }
    const before = current?.scopes || {};
    if (!current || SCOPE_DOMAINS.some(({ key }) => before[key] !== scopes[key])) payload.scopes = scopes;

    return payload;
  }

  async function submit() {
    if (!form.name.trim()) {
      Message.warning(t('apiKeys.nameRequired'));
      return;
    }
    if (submitting.value) return;
    if (!editingKey.value && !SCOPE_DOMAINS.some(({ key }) => form.scopes[key] !== 'none')) {
      Message.warning(t('tools.selectScope'));
      return;
    }
    const payload = collectPayload();
    const clearing = [
      payload.expires_at === null && t('tools.expiry'),
      Array.isArray(payload.ip_allowlist) && !payload.ip_allowlist.length && t('tools.ip'),
      editingKey.value &&
        typeof payload.scopes === 'object' &&
        payload.scopes &&
        !Object.keys(payload.scopes).length &&
        t('apiKeys.scopesLabel'),
    ].filter(Boolean);
    if (clearing.length) {
      Modal.confirm({
        title: t('tools.clearTitle'),
        content: t('tools.clearWarning', { names: clearing.join(' / ') }),
        okText: t('tools.confirmClear'),
        cancelText: t('common.cancel'),
        okButtonProps: { status: 'danger' },
        onOk: () => persist(payload),
      });
      return;
    }
    await persist(payload);
  }
  async function persist(payload: Record<string, unknown>) {
    if (submitting.value || !dialogVisible.value) return;
    submitting.value = true;
    try {
      if (dialogMode.value === 'create') {
        const response = await clientApi.createApiKey(payload);
        const created = response.data as ApiKeyStorePayload;
        createdKey.value = created.key || null;
        createdSecret.value = created.secret || '';
        secretWarning.value = created.secret_warning || '';
        dialogVisible.value = false;
        secretVisible.value = true;
        await loadList();
      } else {
        const id = editingKey.value?.id;
        if (!id) return;
        await clientApi.updateApiKey(id, payload);
        Message.success(t('apiKeys.updated'));
        dialogVisible.value = false;
        await loadList();
      }
    } catch (error: unknown) {
      Message.error(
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
      Message.success(next === 'enabled' ? t('apiKeys.enableSuccess') : t('apiKeys.disableSuccess'));
      await loadList();
      return true;
    } catch (error: unknown) {
      Message.error(getErrorMessage(error, t('apiKeys.actionFailed')));
      return false;
    }
  }

  async function removeKey(key: ApiKeyRecord) {
    try {
      await clientApi.deleteApiKey(key.id);
      Message.success(t('apiKeys.deleted'));
      await loadList();
      return true;
    } catch (error: unknown) {
      Message.error(getErrorMessage(error, t('apiKeys.deleteFailed')));
      return false;
    }
  }

  function copySecret() {
    const text = createdSecret.value;
    if (!text) return;
    if (navigator.clipboard?.writeText) {
      navigator.clipboard.writeText(text).then(
        () => Message.success(t('common.copiedToClipboard')),
        () => Message.error(t('common.copyFailedManual')),
      );
    } else {
      Message.info(text);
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
    loadList,
    openCreateDialog,
    openEditDialog,
    submit,
    toggleStatus,
    removeKey,
    copySecret,
    closeSecret,
  };
}
