<template>
  <section class="record-page client-api-keys">
    <header class="client-page-heading">
      <h1>{{ activeTab === 'upstream' ? $t('apiKeys.upstream.pageTitle') : $t('apiKeys.title') }}</h1>
    </header>

    <a-card class="record-card api-key-hero" :bordered="false">
      <div class="api-key-hero__body">
        <div>
          <p class="api-key-hero__desc">
            {{ activeTab === 'upstream' ? $t('apiKeys.upstream.pageOverview') : $t('apiKeys.overview') }}
          </p>
          <p class="api-key-hero__linkage">{{ $t('apiKeys.linkageNote') }}</p>
        </div>
        <a-space wrap>
          <a-button v-if="activeTab === 'keys'" type="outline" @click="activeTab = 'upstream'">
            {{ $t('apiKeys.upstream.openUpstream') }}
          </a-button>
          <a-button v-if="activeTab === 'upstream'" type="outline" @click="activeTab = 'keys'">
            {{ $t('apiKeys.upstream.backToKeys') }}
          </a-button>
          <a-button v-if="activeTab === 'keys'" type="primary" @click="openCreateDialog">
            {{ $t('apiKeys.create') }}
          </a-button>
        </a-space>
      </div>
    </a-card>

    <a-card class="record-card" :bordered="false">
      <a-tabs v-model:active-key="activeTab">
        <a-tab-pane key="keys" :title="$t('apiKeys.openApiLabel')">
          <div class="api-key-panel">
            <section class="record-list-card">
              <data-state
                :loading-text="$t('shared.state.loading')"
                :empty-text="$t('shared.state.empty')"
                :loading="loading"
                :empty="!list.length"
                :description="listError || $t('apiKeys.empty')"
              >
                <a-table
                  class="record-table"
                  row-key="id"
                  :data="list"
                  :columns="columns"
                  :pagination="false"
                  hoverable
                >
                  <template #key_name="{ record: row }">
                    <div class="stack-cell">
                      <strong>{{ row.name || $t('apiKeys.unnamed') }}</strong>
                      <span>{{ row.key_prefix }}••••{{ row.secret_last4 }}</span>
                    </div>
                  </template>
                  <template #scopes="{ record: row }">
                    <div class="scope-tags">
                      <a-tag
                        v-for="item in scopesDisplay(row.scopes)"
                        :key="item.key"
                        size="small"
                        :color="resolveScopeTheme(item.level)"
                      >
                        {{ item.label }} ·
                        {{ item.writeOnly ? $t('apiKeys.scopeAllow') : resolveScopeLevelLabel(item.level) }}
                      </a-tag>
                    </div>
                  </template>
                  <template #status="{ record: row }">
                    <a-tag :color="row.status === 'enabled' ? 'green' : 'gray'">
                      {{ row.status === 'enabled' ? $t('apiKeys.enabledTag') : $t('apiKeys.disabledTag') }}
                    </a-tag>
                  </template>
                  <template #expires_at="{ record: row }">{{ row.expires_at || $t('apiKeys.neverExpires') }}</template>
                  <template #last_used_at="{ record: row }">{{ row.last_used_at || $t('apiKeys.neverUsed') }}</template>
                  <template #operation="{ record: row }">
                    <a-space :size="0" wrap>
                      <a-button size="small" type="text" @click="openTools(row, 'debug')">{{
                        $t('developer.debug')
                      }}</a-button>
                      <a-button size="small" type="text" @click="openEditDialog(row)">{{
                        t('client.apiKeys.edit')
                      }}</a-button>
                      <a-button size="small" type="text" @click="openTools(row, 'logs')">{{
                        t('client.apiKeys.logs')
                      }}</a-button>
                      <a-button
                        size="small"
                        type="text"
                        :status="row.status === 'enabled' ? 'warning' : 'success'"
                        @click="confirmToggleStatus(row)"
                      >
                        {{ row.status === 'enabled' ? $t('apiKeys.disable') : $t('apiKeys.enable') }}
                      </a-button>
                      <a-button size="small" status="danger" type="text" @click="confirmRemove(row)">{{
                        t('components.delete')
                      }}</a-button>
                    </a-space>
                  </template>
                </a-table>

                <div class="record-mobile-list">
                  <article v-for="row in list" :key="row.id" class="record-mobile-card">
                    <div class="record-mobile-card__head">
                      <div class="stack-cell">
                        <strong>{{ row.name || $t('apiKeys.unnamed') }}</strong>
                        <span>{{ row.key_prefix }}••••{{ row.secret_last4 }}</span>
                      </div>
                      <a-tag :color="row.status === 'enabled' ? 'green' : 'gray'" size="small">
                        {{ row.status === 'enabled' ? $t('apiKeys.enabledTag') : $t('apiKeys.disabledTag') }}
                      </a-tag>
                    </div>
                    <div class="scope-tags">
                      <a-tag
                        v-for="item in scopesDisplay(row.scopes)"
                        :key="item.key"
                        size="small"
                        :color="resolveScopeTheme(item.level)"
                      >
                        {{ item.label }} ·
                        {{ item.writeOnly ? $t('apiKeys.scopeAllow') : resolveScopeLevelLabel(item.level) }}
                      </a-tag>
                    </div>
                    <div class="record-mobile-card__meta">
                      <span>{{ $t('apiKeys.expiresPrefix') }}{{ row.expires_at || $t('apiKeys.neverExpires') }}</span>
                      <span>{{ $t('apiKeys.lastUsedPrefix') }}{{ row.last_used_at || $t('apiKeys.neverUsed') }}</span>
                    </div>
                    <div class="record-mobile-card__actions">
                      <a-button size="small" type="text" @click="openTools(row, 'debug')">{{
                        $t('developer.debug')
                      }}</a-button>
                      <a-button size="small" type="text" @click="openEditDialog(row)">{{
                        t('client.apiKeys.edit')
                      }}</a-button>
                      <a-button size="small" type="text" @click="openTools(row, 'logs')">{{
                        t('client.apiKeys.logs')
                      }}</a-button>
                      <a-button
                        size="small"
                        type="text"
                        :status="row.status === 'enabled' ? 'warning' : 'success'"
                        @click="confirmToggleStatus(row)"
                      >
                        {{ row.status === 'enabled' ? $t('apiKeys.disable') : $t('apiKeys.enable') }}
                      </a-button>
                      <a-button size="small" status="danger" type="text" @click="confirmRemove(row)">{{
                        t('components.delete')
                      }}</a-button>
                    </div>
                  </article>
                </div>
              </data-state>
            </section>
          </div>
        </a-tab-pane>

        <a-tab-pane key="monitor" :title="$t('apiMonitor.title')">
          <api-monitor
            v-if="activeTab === 'monitor'"
            :t="t"
            :fetch-report="clientApi.apiMonitor"
            :keys="list"
            @logs="openMonitoredKey"
          />
        </a-tab-pane>
        <a-tab-pane key="debug" :title="$t('developer.explorer')">
          <api-explorer
            v-if="activeTab === 'debug'"
            v-model:key-id="keyId"
            :keys="list"
            @sdk="openSdk"
            @logs="activeTab = 'logs'"
            @manage="activeTab = 'keys'"
            @grant="editMissing"
          />
        </a-tab-pane>
        <a-tab-pane key="sdk" :title="$t('developer.sdk')">
          <sdk-center v-if="activeTab === 'sdk'" v-model:language="sdkLanguage" />
        </a-tab-pane>
        <a-tab-pane key="logs" :title="$t('developer.logs')">
          <usage-panel v-if="activeTab === 'logs'" v-model:key-id="keyId" :keys="list" @grant="editMissing" />
        </a-tab-pane>
        <a-tab-pane key="webhooks" title="Webhook">
          <automation-panel v-if="activeTab === 'webhooks'" v-model:key-id="keyId" :keys="list" mode="webhooks" />
        </a-tab-pane>
        <a-tab-pane key="batches" :title="$t('developer.batches')">
          <automation-panel v-if="activeTab === 'batches'" v-model:key-id="keyId" :keys="list" mode="batches" />
        </a-tab-pane>
        <a-tab-pane key="upstream" :title="$t('apiKeys.upstreamTabLabel')">
          <upstream-api-panel v-if="upstreamReady" />
        </a-tab-pane>
      </a-tabs>
    </a-card>

    <a-modal
      v-model:visible="dialogVisible"
      :title="dialogMode === 'create' ? $t('apiKeys.createTitle') : $t('apiKeys.editTitle')"
      width="min(640px, 96vw)"
      :body-style="{ maxHeight: 'min(76vh, calc(100dvh - 148px))', overflowY: 'auto' }"
      role="dialog"
      aria-modal="true"
      :aria-label="dialogMode === 'create' ? $t('apiKeys.createTitle') : $t('apiKeys.editTitle')"
      :cancel-text="$t('common.cancel')"
      :ok-text="submitting ? $t('apiKeys.submitting') : $t('apiKeys.save')"
      :ok-loading="submitting"
      :on-before-ok="
        async () => {
          await submit();
          return false;
        }
      "
    >
      <a-form :model="form" layout="vertical">
        <a-form-item :label="$t('apiKeys.nameLabel')" required>
          <a-input
            v-model="form.name"
            :input-attrs="{ 'aria-label': $t('apiKeys.nameLabel') }"
            :placeholder="$t('apiKeys.namePlaceholder')"
            :max-length="64"
          />
        </a-form-item>

        <a-form-item :label="$t('apiKeys.scopesLabel')">
          <scope-picker
            v-if="dialogVisible"
            v-model="form.scopes"
            :current="editingKey"
            :keys="list"
            :requested="requested"
          />
        </a-form-item>

        <a-form-item :label="$t('apiKeys.expiresLabel')">
          <a-date-picker
            v-model="form.expires_at"
            :input-props="{ 'aria-label': $t('apiKeys.expiresLabel') }"
            format="YYYY-MM-DD HH:mm"
            value-format="YYYY-MM-DD HH:mm"
            allow-clear
            style="width: 100%"
            show-time
          />
        </a-form-item>

        <a-form-item :label="$t('apiKeys.ipLabel')">
          <a-input
            v-model="form.ip_allowlist"
            :input-attrs="{ 'aria-label': $t('apiKeys.ipLabel') }"
            :placeholder="$t('apiKeys.ipPlaceholder')"
          />
        </a-form-item>
      </a-form>
    </a-modal>

    <a-modal
      v-model:visible="secretVisible"
      :title="$t('apiKeys.createdTitle')"
      :footer="false"
      width="560px"
      role="dialog"
      aria-modal="true"
      :aria-label="$t('apiKeys.createdTitle')"
    >
      <div class="secret-box">
        <p class="secret-box__warning">{{ secretWarning }}</p>
        <div class="secret-box__value">
          <code>{{ createdSecret }}</code>
          <a-button size="small" type="outline" @click="copySecret">{{ $t('apiKeys.upstream.copy') }}</a-button>
        </div>
        <div class="secret-box__hint">
          {{ $t('apiKeys.secretWarning') }}
        </div>
        <a-button long type="primary" @click="closeSecret">{{ $t('apiKeys.upstream.saved') }}</a-button>
      </div>
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';
import { Modal } from '@arco-design/web-vue';
import { defineAsyncComponent, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import clientApi from '@/api/client';
import DataState from '@/components/state/DataState.vue';
import type { Client } from '@/domains/developer/explorer';
import { resolveScopeLevelLabel, resolveScopeTheme, scopesDisplay, useApiKeys } from '@/domains/developer/useApiKeys';
import { t } from '@/locales';
import type { ApiKeyRecord } from '@/types/client';

import ScopePicker from './components/ScopePicker.vue';
import UpstreamApiPanel from './components/UpstreamApiPanel.vue';

const ApiMonitor = defineAsyncComponent(() => import('@shared/components/ApiMonitor.vue'));
const ApiExplorer = defineAsyncComponent(() => import('./components/ApiExplorer.vue'));
const SdkCenter = defineAsyncComponent(() => import('./components/SdkCenter.vue'));
const UsagePanel = defineAsyncComponent(() => import('./components/UsagePanel.vue'));
const AutomationPanel = defineAsyncComponent(() => import('./components/AutomationPanel.vue'));
type CredentialTab = 'monitor' | 'webhooks' | 'batches' | 'keys' | 'debug' | 'sdk' | 'logs' | 'upstream';
const keyId = ref<number>();
const sdkLanguage = ref<Client>('python');

const route = useRoute();
const router = useRouter();

function currentTab(): CredentialTab {
  if (route.path === '/client/upstream-api') return 'upstream';
  const tab = route.query.tab;
  return tab === 'monitor' ||
    tab === 'webhooks' ||
    tab === 'batches' ||
    tab === 'debug' ||
    tab === 'sdk' ||
    tab === 'logs' ||
    tab === 'upstream'
    ? tab
    : 'keys';
}
const activeTab = ref<CredentialTab>(currentTab());
watch([() => route.path, () => route.query.tab], () => {
  activeTab.value = currentTab();
});
watch(activeTab, (tab) => {
  if (tab === 'keys') void loadList();
  if (tab === currentTab()) return;
  if (tab === 'upstream') {
    void router.replace({ path: '/client/upstream-api' });
    return;
  }
  void router.replace({ path: '/client/api-keys', query: tab === 'keys' ? {} : { tab } });
});
function openSdk(language: Client) {
  sdkLanguage.value = language;
  activeTab.value = 'sdk';
}
function openMonitoredKey(id: number) {
  const key = list.value.find((item) => item.id === id);
  if (key) openTools(key, 'logs');
}
function openTools(key: ApiKeyRecord, tab: 'debug' | 'logs') {
  keyId.value = key.id;
  activeTab.value = tab;
}

// 魔方财务对接分区挂载即自行加载状态；首次切到该标签才渲染，避免多余的接口请求
const upstreamReady = ref(activeTab.value === 'upstream');

watch(activeTab, (tab) => {
  if (tab === 'upstream') upstreamReady.value = true;
});

const {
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
  loadList,
  openCreateDialog,
  openEditDialog,
  submit,
  toggleStatus,
  removeKey,
  copySecret,
  closeSecret,
} = useApiKeys();

const requested = ref<string[]>([]);
watch(dialogVisible, (open) => {
  if (!open) requested.value = [];
});
function editMissing(scopes: string[]) {
  const record = list.value.find((row) => row.id === keyId.value);
  if (!record || record.status !== 'enabled' || record.is_expired) return;
  requested.value = scopes;
  openEditDialog(record);
}
function confirmRemove(row: ApiKeyRecord) {
  Modal.confirm({
    ...{ role: 'dialog', 'aria-modal': true, 'aria-label': t('apiKeys.deleteTitle') },
    title: t('apiKeys.deleteTitle'),
    content: t('apiKeys.deleteBody', { name: row.name || t('apiKeys.unnamed') }),
    okText: t('apiKeys.deleteConfirm'),
    okButtonProps: { status: 'danger' },
    onBeforeOk: () => removeKey(row),
  });
}

function confirmToggleStatus(row: ApiKeyRecord) {
  if (row.status !== 'enabled') {
    // 启用是无风险操作，直接执行
    void toggleStatus(row);
    return;
  }

  Modal.confirm({
    ...{ role: 'dialog', 'aria-modal': true, 'aria-label': t('apiKeys.disableTitle') },
    title: t('apiKeys.disableTitle'),
    content: t('apiKeys.disableBody', { name: row.name || t('apiKeys.unnamed') }),
    okText: t('apiKeys.disableConfirm'),
    okButtonProps: { status: 'warning' },
    onBeforeOk: () => toggleStatus(row),
  });
}

const columns: TableColumnData[] = [
  { dataIndex: 'key_name', slotName: 'key_name', title: t('apiKeys.columnName'), minWidth: 192 },
  { dataIndex: 'scopes', slotName: 'scopes', title: t('apiKeys.columnScopes'), minWidth: 256 },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 96 },
  { dataIndex: 'expires_at', slotName: 'expires_at', title: t('apiKeys.columnExpiresAt'), minWidth: 160 },
  { dataIndex: 'last_used_at', slotName: 'last_used_at', title: t('apiKeys.columnLastUsedAt'), minWidth: 160 },
  {
    dataIndex: 'operation',
    slotName: 'operation',
    title: t('common.action'),
    width: 304,
    fixed: 'right',
    align: 'right',
  },
];
</script>
<style scoped lang="less">
@import '../record-page.less';

.api-key-hero__body {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 24px;
  flex-wrap: wrap;
}

.api-key-hero__desc {
  margin: 0;
  line-height: 1.7;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
  max-width: 52rem;
}

/* 联动说明：与描述同层级但用提示色，强调两套凭据的影响范围。
   line-height 必须放在 font 简写之后，否则会被 font 里的行高覆盖。 */
.api-key-hero__linkage {
  margin: 8px 0 0;
  color: var(--color-text-3);
  font-size: 12px;
  line-height: 1.5;
  line-height: 1.7;
  max-width: 52rem;
}

.api-key-panel {
  padding-top: 24px;
}

.scope-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.secret-box__warning {
  margin: 0 0 16px;
  color: rgb(var(--warning-6));
  font-size: 14px;
  line-height: 1.5;
}

.secret-box__value {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 16px;
  border-radius: var(--border-radius-medium);
  background: var(--color-bg-1);
  border: thin solid var(--color-border-3);
  margin-bottom: 16px;
}

.secret-box__value code {
  flex: 1;
  overflow-x: auto;
  white-space: nowrap;
  font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
  color: var(--color-text-1);
  font-size: 14px;
}

.secret-box__hint {
  margin-bottom: 24px;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}
</style>
