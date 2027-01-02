<template>
  <section class="record-page client-api-keys">
    <t-card class="record-card api-key-hero" :bordered="false">
      <div class="api-key-hero__body">
        <div>
          <h3 class="api-key-hero__title">{{ $t('apiKeys.title') }}</h3>
          <p class="api-key-hero__desc">{{ $t('apiKeys.overview') }}</p>
          <p class="api-key-hero__linkage">{{ $t('apiKeys.linkageNote') }}</p>
        </div>
        <t-button v-if="activeTab === 'keys'" theme="primary" @click="openCreateDialog">{{
          $t('apiKeys.create')
        }}</t-button>
      </div>
    </t-card>

    <t-card v-if="skillInfo" class="record-card api-skill-card" :bordered="false">
      <div class="api-skill-card__head">
        <h3 class="api-skill-card__title">{{ $t('apiKeys.skillTitle') }}</h3>
        <t-tag v-if="skillInfo.version" size="small" variant="light">v{{ skillInfo.version }}</t-tag>
      </div>
      <p class="api-skill-card__desc">{{ $t('apiKeys.skillDesc') }}</p>

      <div class="api-skill-card__row">
        <span class="api-skill-card__label">{{ $t('apiKeys.skillUrlLabel') }}</span>
        <code
          class="api-skill-card__code"
          tabindex="0"
          role="region"
          :aria-label="$t('apiKeys.skillCodeAria', { label: $t('apiKeys.skillUrlLabel') })"
          >{{ skillInfo.skill_url }}</code
        >
        <t-button size="small" variant="text" theme="primary" @click="copySkillText(skillInfo.skill_url)">
          {{ $t('apiKeys.skillCopy') }}
        </t-button>
      </div>

      <div class="api-skill-card__row">
        <span class="api-skill-card__label">{{ $t('apiKeys.skillCommandLabel') }}</span>
        <code
          class="api-skill-card__code"
          tabindex="0"
          role="region"
          :aria-label="$t('apiKeys.skillCodeAria', { label: $t('apiKeys.skillCommandLabel') })"
          >{{ skillInfo.commands.install_by_url }}</code
        >
        <t-button size="small" variant="text" theme="primary" @click="copySkillText(skillInfo.commands.install_by_url)">
          {{ $t('apiKeys.skillCopy') }}
        </t-button>
      </div>

      <p class="api-skill-card__hint">
        {{ $t('apiKeys.skillScopesHint', { scopes: skillInfo.required_scopes.join(' / ') }) }}
      </p>
      <p class="api-skill-card__hint">
        <a :href="skillInfo.manifest_url" target="_blank" rel="noopener noreferrer">
          {{ $t('apiKeys.skillManifest') }}
        </a>
        <span class="api-skill-card__sep">·</span>
        <span>{{ $t('apiKeys.skillApiBase') }}{{ skillInfo.api_base_url }}</span>
      </p>
    </t-card>

    <t-card class="record-card" :bordered="false">
      <t-tabs v-model="activeTab">
        <t-tab-panel value="keys" :label="$t('apiKeys.openApiLabel')">
          <div class="api-key-panel">
            <section class="record-list-card">
              <data-state
                :loading-text="$t('shared.state.loading')"
                :empty-text="$t('shared.state.empty')"
                :loading="loading"
                :empty="!list.length"
                :description="$t('apiKeys.empty')"
                :error="!!listError"
                :error-text="$t('common.loadFailed')"
                :error-detail="listError"
                :retry-text="$t('common.retry')"
                @retry="loadList"
              >
                <t-table class="record-table" row-key="id" :data="list" :columns="columns" :pagination="null" hover>
                  <template #key_name="{ row }">
                    <div class="stack-cell">
                      <strong>{{ row.name || $t('apiKeys.unnamed') }}</strong>
                      <span>{{ row.key_prefix }}••••{{ row.secret_last4 }}</span>
                    </div>
                  </template>
                  <template #scopes="{ row }">
                    <div class="scope-tags">
                      <t-tag
                        v-for="item in scopesDisplay(row.scopes)"
                        :key="item.key"
                        size="small"
                        :theme="resolveScopeTheme(item.level)"
                        variant="light"
                      >
                        {{ item.label }} · {{ resolveScopeLevelLabel(item.level, item.writeOnly) }}
                      </t-tag>
                    </div>
                  </template>
                  <template #status="{ row }">
                    <t-tag :theme="row.status === 'enabled' ? 'success' : 'default'" variant="light">
                      {{ row.status === 'enabled' ? $t('apiKeys.enabledTag') : $t('apiKeys.disabledTag') }}
                    </t-tag>
                  </template>
                  <template #expires_at="{ row }">{{ row.expires_at || $t('apiKeys.neverExpires') }}</template>
                  <template #last_used_at="{ row }">{{ row.last_used_at || $t('apiKeys.neverUsed') }}</template>
                  <template #operation="{ row }">
                    <t-space size="0">
                      <t-button size="small" theme="primary" variant="text" @click="openEditDialog(row)">{{
                        t('client.apiKeys.edit')
                      }}</t-button>
                      <t-button size="small" theme="primary" variant="text" @click="openUsageLogs(row)">{{
                        t('client.apiKeys.logs')
                      }}</t-button>
                      <t-button
                        size="small"
                        variant="text"
                        :theme="row.status === 'enabled' ? 'warning' : 'success'"
                        @click="confirmToggleStatus(row)"
                      >
                        {{ row.status === 'enabled' ? $t('apiKeys.disable') : $t('apiKeys.enable') }}
                      </t-button>
                      <t-button size="small" theme="danger" variant="text" @click="confirmRemove(row)">{{
                        t('components.delete')
                      }}</t-button>
                    </t-space>
                  </template>
                </t-table>

                <div class="record-mobile-list">
                  <article v-for="row in list" :key="row.id" class="record-mobile-card">
                    <div class="record-mobile-card__head">
                      <div class="stack-cell">
                        <strong>{{ row.name || $t('apiKeys.unnamed') }}</strong>
                        <span>{{ row.key_prefix }}••••{{ row.secret_last4 }}</span>
                      </div>
                      <t-tag :theme="row.status === 'enabled' ? 'success' : 'default'" variant="light" size="small">
                        {{ row.status === 'enabled' ? $t('apiKeys.enabledTag') : $t('apiKeys.disabledTag') }}
                      </t-tag>
                    </div>
                    <div class="scope-tags">
                      <t-tag
                        v-for="item in scopesDisplay(row.scopes)"
                        :key="item.key"
                        size="small"
                        :theme="resolveScopeTheme(item.level)"
                        variant="light"
                      >
                        {{ item.label }} · {{ resolveScopeLevelLabel(item.level, item.writeOnly) }}
                      </t-tag>
                    </div>
                    <div class="record-mobile-card__meta">
                      <span>{{ $t('apiKeys.expiresPrefix') }}{{ row.expires_at || $t('apiKeys.neverExpires') }}</span>
                      <span>{{ $t('apiKeys.lastUsedPrefix') }}{{ row.last_used_at || $t('apiKeys.neverUsed') }}</span>
                    </div>
                    <div class="record-mobile-card__actions">
                      <t-button size="small" theme="primary" variant="text" @click="openEditDialog(row)">{{
                        t('client.apiKeys.edit')
                      }}</t-button>
                      <t-button size="small" theme="primary" variant="text" @click="openUsageLogs(row)">{{
                        t('client.apiKeys.logs')
                      }}</t-button>
                      <t-button
                        size="small"
                        variant="text"
                        :theme="row.status === 'enabled' ? 'warning' : 'success'"
                        @click="confirmToggleStatus(row)"
                      >
                        {{ row.status === 'enabled' ? $t('apiKeys.disable') : $t('apiKeys.enable') }}
                      </t-button>
                      <t-button size="small" theme="danger" variant="text" @click="confirmRemove(row)">{{
                        t('components.delete')
                      }}</t-button>
                    </div>
                  </article>
                </div>
              </data-state>
            </section>
          </div>
        </t-tab-panel>

        <t-tab-panel value="monitor" :label="monitorTitle">
          <api-monitor
            v-if="activeTab === 'monitor'"
            :locale="monitorLocale"
            :fetch-report="fetchMonitor"
            :keys="list"
            @logs="openMonitoredKey"
          />
        </t-tab-panel>

        <t-tab-panel value="upstream" :label="$t('apiKeys.upstreamTabLabel')">
          <upstream-api-panel v-if="upstreamReady" />
        </t-tab-panel>
      </t-tabs>
    </t-card>

    <t-dialog
      v-model:visible="dialogVisible"
      :header="dialogMode === 'create' ? $t('apiKeys.createTitle') : $t('apiKeys.editTitle')"
      :confirm-btn="{ content: submitting ? $t('apiKeys.submitting') : $t('apiKeys.save'), loading: submitting }"
      :cancel-btn="$t('common.cancel')"
      width="560px"
      dialog-class-name="api-key-dialog"
      @confirm="submit"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('apiKeys.nameLabel')" required-mark>
          <t-input v-model="form.name" :placeholder="$t('apiKeys.namePlaceholder')" maxlength="64" />
        </t-form-item>

        <t-form-item :label="$t('apiKeys.scopesLabel')">
          <div class="scope-matrix">
            <div
              v-for="group in SCOPE_GROUPS"
              :key="group.key"
              class="scope-matrix__group"
              :data-scope-group="group.key"
            >
              <p class="scope-matrix__group-title">{{ group.label }}</p>
              <div v-for="domain in group.domains" :key="domain.key" class="scope-matrix__row" :data-scope="domain.key">
                <span class="scope-matrix__label">{{ domain.label }}</span>
                <t-radio-group
                  v-model="form.scopes[domain.key]"
                  class="scope-matrix__control"
                  variant="default-filled"
                  :aria-label="domain.label"
                >
                  <t-radio-button value="none">{{ $t('apiKeys.scopeNone') }}</t-radio-button>
                  <t-radio-button v-if="!domain.writeOnly" value="read">{{ $t('apiKeys.scopeRead') }}</t-radio-button>
                  <t-radio-button v-if="!domain.readOnly" value="write">
                    {{ domain.writeOnly ? $t('apiKeys.scopeAllow') : $t('apiKeys.scopeWrite') }}
                  </t-radio-button>
                </t-radio-group>
              </div>
            </div>
            <p class="scope-matrix__tip">{{ $t('apiKeys.scopeHint') }}</p>
          </div>
        </t-form-item>

        <t-form-item :label="$t('apiKeys.expiresLabel')">
          <t-date-picker
            v-model="form.expires_at"
            format="YYYY-MM-DD HH:mm"
            value-type="YYYY-MM-DD HH:mm"
            clearable
            style="width: 100%"
          />
        </t-form-item>

        <t-form-item :label="$t('apiKeys.ipLabel')">
          <t-input v-model="form.ip_allowlist" :placeholder="$t('apiKeys.ipPlaceholder')" />
        </t-form-item>
      </t-form>
    </t-dialog>

    <t-dialog v-model:visible="secretVisible" :header="$t('apiKeys.createdTitle')" :footer="false" width="560px">
      <div class="secret-box">
        <p class="secret-box__warning">{{ secretWarning }}</p>
        <div class="secret-box__value">
          <code>{{ createdSecret }}</code>
          <t-button size="small" theme="primary" variant="outline" @click="copySecret">{{
            $t('apiKeys.upstream.copy')
          }}</t-button>
        </div>
        <div class="secret-box__hint">
          {{ $t('apiKeys.secretWarning') }}
        </div>
        <t-button block theme="primary" @click="closeSecret">{{ $t('apiKeys.upstream.saved') }}</t-button>
      </div>
    </t-dialog>

    <t-drawer
      v-model:visible="logVisible"
      :header="$t('apiKeys.logsTitle', { name: logKey?.name || $t('apiKeys.keyFallback') })"
      size="560px"
      :footer="false"
    >
      <data-state
        :loading-text="$t('shared.state.loading')"
        :empty-text="$t('shared.state.empty')"
        :loading="logLoading"
        :empty="!logs.length"
        :description="$t('apiKeys.upstream.noUsageLogs')"
      >
        <t-table row-key="created_at" :data="logs" :columns="logColumns" :pagination="null" hover />
      </data-state>
    </t-drawer>
  </section>
</template>
<script setup lang="ts">
import type { MonitorFilters, MonitorReport } from '@shared/apiMonitor';
import { monitorText } from '@shared/locale/apiMonitor';
import DataState from '@shared/user-v3/components/DataState.vue';
import type { PrimaryTableCol } from 'tdesign-vue-next';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import { computed, defineAsyncComponent, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import clientApi from '@/api/client';
import {
  resolveScopeLevelLabel,
  resolveScopeTheme,
  SCOPE_GROUPS,
  scopesDisplay,
  useApiKeys,
} from '@/domains/developer/useApiKeys';
import { useApiSkill } from '@/domains/developer/useApiSkill';
import { i18n, t } from '@/locales';
import type { ApiKeyRecord } from '@/types/client';

import UpstreamApiPanel from './components/UpstreamApiPanel.vue';

type CredentialTab = 'keys' | 'monitor' | 'upstream';

const ApiMonitor = defineAsyncComponent(() => import('@shared/components/ApiMonitor.vue'));

const { info: skillInfo } = useApiSkill();

/** 复制成功/失败都给出明确反馈：静默失败会让用户以为没点到 */
async function copySkillText(text: string) {
  try {
    await navigator.clipboard.writeText(text);
    MessagePlugin.success(t('apiKeys.skillCopied'));
  } catch {
    MessagePlugin.warning(t('apiKeys.skillCopyFailed'));
  }
}

const route = useRoute();
const router = useRouter();

/**
 * 开放接口密钥、调用监控与魔方财务对接分区共用一页，用页内标签区分。
 *
 * 支持 ?tab=upstream 直达魔方财务对接分区：旧的 /client/upstream-api 路由
 * 跳转过来时靠它落到正确分区；?tab=monitor 直达仅本人数据的调用监控。
 */
function resolveTab(): CredentialTab {
  const tab = route.query.tab;
  return tab === 'upstream' || tab === 'monitor' ? tab : 'keys';
}

const activeTab = ref<CredentialTab>(resolveTab());

watch(activeTab, (tab) => {
  const query = tab === 'keys' ? {} : { tab };
  void router.replace({ path: '/client/api-keys', query });
});

const monitorLocale = computed(() => i18n.global.locale.value);
const monitorTitle = computed(() => monitorText(monitorLocale.value, 'title'));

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
  submitting,
  form,
  secretVisible,
  createdSecret,
  secretWarning,
  logVisible,
  logLoading,
  logKey,
  logs,
  openCreateDialog,
  openEditDialog,
  submit,
  toggleStatus,
  removeKey,
  copySecret,
  openUsageLogs,
  closeSecret,
  loadList,
} = useApiKeys();

/** 监控面板只展示当前登录用户的数据：包装器不会带 user_id 参数。 */
async function fetchMonitor(filters: MonitorFilters): Promise<MonitorReport> {
  const response = await clientApi.apiKeyMonitor(filters);
  return response.data;
}

function openMonitoredKey(id: number): void {
  const key = list.value.find((item) => item.id === id);
  if (key) openUsageLogs(key);
}

function confirmRemove(row: ApiKeyRecord) {
  const dialog = DialogPlugin.confirm({
    header: t('apiKeys.deleteTitle'),
    body: t('apiKeys.deleteBody', { name: row.name || t('apiKeys.unnamed') }),
    theme: 'warning',
    confirmBtn: { content: t('apiKeys.deleteConfirm'), theme: 'danger' },
    onConfirm: async () => {
      await removeKey(row);
      dialog.destroy();
    },
  });
}

function confirmToggleStatus(row: ApiKeyRecord) {
  if (row.status !== 'enabled') {
    // 启用是无风险操作，直接执行
    void toggleStatus(row);
    return;
  }

  const dialog = DialogPlugin.confirm({
    header: t('apiKeys.disableTitle'),
    body: t('apiKeys.disableBody', { name: row.name || t('apiKeys.unnamed') }),
    theme: 'warning',
    confirmBtn: { content: t('apiKeys.disableConfirm'), theme: 'warning' },
    onConfirm: async () => {
      await toggleStatus(row);
      dialog.destroy();
    },
  });
}

const columns: PrimaryTableCol[] = [
  { colKey: 'key_name', title: t('apiKeys.columnName'), minWidth: '12rem' },
  { colKey: 'scopes', title: t('apiKeys.columnScopes'), minWidth: '16rem' },
  { colKey: 'status', title: t('common.status'), width: '6rem' },
  { colKey: 'expires_at', title: t('apiKeys.columnExpiresAt'), minWidth: '10rem' },
  { colKey: 'last_used_at', title: t('apiKeys.columnLastUsedAt'), minWidth: '10rem' },
  { colKey: 'operation', title: t('common.action'), width: '16rem', fixed: 'right', align: 'right' },
];

const logColumns: PrimaryTableCol[] = [
  { colKey: 'created_at', title: t('common.time'), minWidth: '10rem' },
  { colKey: 'method', title: t('common.method'), width: '5rem' },
  { colKey: 'path', title: t('apiKeys.upstream.logPath'), minWidth: '14rem' },
  { colKey: 'status_code', title: t('common.status'), width: '5rem' },
  { colKey: 'ip', title: 'IP', minWidth: '8rem' },
  { colKey: 'duration_ms', title: t('apiKeys.columnDuration'), width: '6rem' },
];
</script>
<style scoped lang="less">
@import '../record-page.less';

.api-key-hero__body {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-l);
  flex-wrap: wrap;
}

.api-key-hero__title {
  margin: 0 0 var(--td-comp-margin-xs);
  font: var(--td-font-title-medium);
  color: var(--td-text-color-primary);
}

.api-key-hero__desc {
  margin: 0;
  line-height: 1.7;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
  max-width: 52rem;
}

/* 联动说明：与描述同层级但用提示色，强调两套凭据的影响范围。
   line-height 必须放在 font 简写之后，否则会被 font 里的行高覆盖。 */
.api-key-hero__linkage {
  margin: var(--td-comp-margin-xs) 0 0;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
  line-height: 1.7;
  max-width: 52rem;
}

.api-key-panel {
  padding-top: var(--td-comp-margin-l);
}

.scope-tags {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-xxs);
}

.scope-matrix {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
}

.scope-matrix__group {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
}

.scope-matrix__group + .scope-matrix__group {
  padding-top: var(--td-comp-margin-m);
  border-top: thin solid var(--td-component-border);
}

.scope-matrix__group-title {
  margin: 0;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
  font-weight: 600;
}

.scope-matrix__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-xs) var(--td-comp-margin-l);
}

.scope-matrix__label {
  flex: 1 1 7rem;
  min-width: 0;
  color: var(--td-text-color-primary);
  font: var(--td-font-body-medium);
  overflow-wrap: anywhere;
}

.scope-matrix__control {
  flex: 0 0 auto;
  max-width: 100%;
}

/* 20 个权限域让表单变长：限制弹窗内容区高度并内部滚动，保存/取消按钮常驻可见 */
:global(.api-key-dialog .t-dialog__body) {
  max-height: calc(100vh - 20rem);
  max-height: calc(100dvh - 20rem);
  overflow-y: auto;
}

.scope-matrix__tip {
  margin: var(--td-comp-margin-xs) 0 0;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

.secret-box__warning {
  margin: 0 0 var(--td-comp-margin-m);
  color: var(--td-warning-color);
  font: var(--td-font-body-medium);
}

.secret-box__value {
  display: flex;
  align-items: center;
  gap: var(--td-comp-margin-s);
  padding: var(--td-comp-paddingLR-m);
  border-radius: var(--td-radius-medium);
  background: var(--td-bg-color-secondarycontainer);
  border: thin solid var(--td-component-border);
  margin-bottom: var(--td-comp-margin-m);
}

.secret-box__value code {
  flex: 1;
  overflow-x: auto;
  white-space: nowrap;
  font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
  color: var(--td-text-color-primary);
  font-size: 14px;
}

.secret-box__hint {
  margin-bottom: var(--td-comp-margin-l);
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

.api-skill-card__head {
  display: flex;
  align-items: center;
  gap: var(--td-comp-margin-s);
  margin-bottom: var(--td-comp-margin-s);
}

.api-skill-card__title {
  margin: 0;
  font: var(--td-font-title-small);
  color: var(--td-text-color-primary);
}

.api-skill-card__desc {
  margin: 0 0 var(--td-comp-margin-l);
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

.api-skill-card__row {
  display: flex;
  align-items: center;
  gap: var(--td-comp-margin-s);
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  margin-bottom: var(--td-comp-margin-s);
  border-radius: var(--td-radius-medium);
  background: var(--td-bg-color-secondarycontainer);
  border: thin solid var(--td-component-border);
}

.api-skill-card__label {
  flex: 0 0 auto;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

.api-skill-card__code {
  flex: 1;
  min-width: 0;
  overflow-x: auto;
  white-space: nowrap;
  font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
  font-size: 13px;
  color: var(--td-text-color-primary);
}

.api-skill-card__hint {
  margin: 0 0 var(--td-comp-margin-xs);
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
  word-break: break-all;
}

.api-skill-card__sep {
  margin: 0 var(--td-comp-margin-xs);
}
</style>
