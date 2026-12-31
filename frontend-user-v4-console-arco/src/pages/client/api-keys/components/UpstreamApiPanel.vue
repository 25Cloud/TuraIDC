<template>
  <data-state
    :loading-text="$t('shared.state.loading')"
    :empty-text="$t('shared.state.empty')"
    :loading="loading"
    :empty="false"
    :error="!!loadError"
    :error-text="$t('common.loadFailed')"
    :error-detail="loadError"
    :retry-text="$t('common.retry')"
    @retry="loadStatus"
  >
    <a-alert v-if="!status || !accessEndpoint" type="error">
      {{ loadError || $t('apiKeys.upstream.loadFailed') }}
      <template #action>
        <a-button size="small" @click="loadStatus">{{ $t('result.serverError.reload') }}</a-button>
      </template>
    </a-alert>
    <div v-else class="upstream-panel">
      <a-alert class="upstream-state" :type="status.enabled ? 'success' : 'warning'" show-icon>
        <template #title>
          {{ status.enabled ? $t('apiKeys.upstream.enabled') : $t('apiKeys.upstream.disabledState') }}
        </template>
        {{ status.enabled ? $t('apiKeys.upstream.enabledHint') : $t('apiKeys.upstream.disabledHint') }}
      </a-alert>
      <upstream-endpoints :endpoint="accessEndpoint" @copy="copyText" />
      <a-form :model="policyForm" layout="vertical" class="upstream-form">
        <a-form-item :label="$t('apiKeys.upstream.apiUsername')">
          <div class="upstream-field">
            <a-input
              :input-attrs="{ 'aria-label': $t('apiKeys.upstream.apiUsername') }"
              :model-value="status?.username || $t('apiKeys.upstream.notGenerated')"
              readonly
            />
            <a-button v-if="status?.username" size="small" type="outline" @click="copyText(status.username)">
              {{ $t('apiKeys.upstream.copy') }}
            </a-button>
          </div>
        </a-form-item>

        <a-form-item :label="$t('apiKeys.upstream.apiPassword')">
          <div class="upstream-password-state">
            <span>{{
              status.has_password ? $t('apiKeys.upstream.passwordSet') : $t('apiKeys.upstream.passwordUnset')
            }}</span>
            <span v-if="status.last_used_at">{{ $t('apiKeys.upstream.lastUsedAt') }}{{ status.last_used_at }}</span>
          </div>
        </a-form-item>

        <a-form-item :label="$t('apiKeys.upstream.ipAllowlistLabel')">
          <a-input
            v-model="policyForm.ip_allowlist"
            :input-attrs="{ 'aria-label': $t('apiKeys.upstream.ipAllowlistLabel') }"
            :placeholder="$t('apiKeys.upstream.ipAllowlistPlaceholder')"
          />
          <template #extra>{{ $t('apiKeys.upstream.ipAllowlistHint') }}</template>
        </a-form-item>

        <a-form-item :label="$t('apiKeys.upstream.expiresAtLabel')">
          <a-date-picker
            v-model="policyForm.expires_at"
            :input-props="{ 'aria-label': $t('apiKeys.upstream.expiresAtLabel') }"
            format="YYYY-MM-DD HH:mm"
            value-format="YYYY-MM-DD HH:mm"
            allow-clear
            style="width: 100%"
            show-time
          />
          <template #extra>{{ $t('apiKeys.upstream.expiresAtHint') }}</template>
        </a-form-item>
      </a-form>

      <a-space class="upstream-actions" size="small" wrap>
        <a-button v-if="!status?.enabled" type="primary" :loading="submitting" @click="enable">
          {{ $t('apiKeys.upstream.enable') }}
        </a-button>
        <template v-else>
          <a-button type="outline" :loading="submitting" @click="savePolicy">{{
            $t('apiKeys.upstream.savePolicy')
          }}</a-button>
          <a-button type="outline" :loading="submitting" @click="openUsageLogs">{{
            $t('apiKeys.upstream.usageLogs')
          }}</a-button>
          <a-button type="outline" :loading="submitting" @click="confirmResetPassword">{{
            $t('apiKeys.upstream.resetPassword')
          }}</a-button>
          <a-button status="danger" type="outline" :loading="submitting" @click="confirmDisable">
            {{ $t('apiKeys.upstream.disable') }}
          </a-button>
        </template>
      </a-space>

      <p v-if="status?.is_expired" class="upstream-warning">{{ $t('apiKeys.upstream.expiredWarning') }}</p>

      <a-drawer
        v-model:visible="logVisible"
        :title="$t('apiKeys.upstream.usageLogsTitle')"
        width="560px"
        :footer="false"
        role="dialog"
        aria-modal="true"
        :aria-label="$t('apiKeys.upstream.usageLogsTitle')"
      >
        <data-state
          :loading-text="$t('shared.state.loading')"
          :empty-text="$t('shared.state.empty')"
          :loading="logLoading"
          :empty="!logs.length"
          :description="$t('apiKeys.upstream.noUsageLogs')"
        >
          <a-table row-key="created_at" :data="logs" :columns="logColumns" :pagination="false" hoverable />
        </data-state>
      </a-drawer>
    </div>
  </data-state>

  <a-modal
    v-model:visible="credentialVisible"
    :title="credentialTitle"
    :footer="false"
    :closable="false"
    :mask-closable="false"
    width="40rem"
    role="dialog"
    aria-modal="true"
    :aria-label="credentialTitle"
    @close="closeCredential"
  >
    <div class="credential-box">
      <p class="credential-box__warning">{{ $t('apiKeys.upstream.credentialWarning') }}</p>
      <div class="credential-box__row">
        <span class="credential-box__label">{{ $t('apiKeys.upstream.username') }}</span>
        <div class="credential-box__value">
          <code>{{ credential?.username }}</code>
          <a-button size="small" type="outline" @click="copyText(String(credential?.username || ''))">
            {{ $t('apiKeys.upstream.copy') }}
          </a-button>
        </div>
      </div>
      <div class="credential-box__row">
        <span class="credential-box__label">{{ $t('apiKeys.upstream.password') }}</span>
        <div class="credential-box__value">
          <code>{{ credential?.password }}</code>
          <a-button size="small" type="outline" @click="copyText(String(credential?.password || ''))">
            {{ $t('apiKeys.upstream.copy') }}
          </a-button>
        </div>
      </div>
      <upstream-endpoints v-if="accessEndpoint" :endpoint="accessEndpoint" @copy="copyText" />
      <a-button long type="primary" @click="closeCredential">{{ $t('apiKeys.upstream.saved') }}</a-button>
    </div>
  </a-modal>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';
import { Modal } from '@arco-design/web-vue';
import { computed } from 'vue';

import DataState from '@/components/state/DataState.vue';
import { useUpstreamApi } from '@/domains/developer/useUpstreamApi';
import { t } from '@/locales';

import UpstreamEndpoints from './UpstreamEndpoints.vue';

const {
  loading,
  status,
  loadError,
  loadStatus,
  submitting,
  credentialVisible,
  credential,
  credentialTitle,
  logVisible,
  logLoading,
  logs,
  policyForm,
  enable,
  disable,
  resetPassword,
  savePolicy,
  openUsageLogs,
  copyText,
  closeCredential,
} = useUpstreamApi();

// 状态与一次性凭据均返回财务登录地址。保留实际 API 域名和部署前缀，避免误用控制台域名。
const accessEndpoint = computed(() => {
  const loginUrl = credential.value?.login_url ?? status.value?.login_url;
  return loginUrl?.match(/^(https?:\/\/[^?#\s]+\/api\/v2\/zjmf)\/zjmf_api_login\/?$/)?.[1];
});

const logColumns: TableColumnData[] = [
  { dataIndex: 'created_at', title: t('common.time'), minWidth: 160 },
  { dataIndex: 'method', title: t('common.method'), width: 80 },
  { dataIndex: 'path', title: t('apiKeys.upstream.logPath'), minWidth: 224 },
  { dataIndex: 'status_code', title: t('common.status'), width: 80 },
  { dataIndex: 'ip', title: 'IP', minWidth: 128 },
];

function confirmDisable() {
  Modal.confirm({
    ...{ role: 'dialog', 'aria-modal': true, 'aria-label': t('apiKeys.upstream.disableConfirmTitle') },
    title: t('apiKeys.upstream.disableConfirmTitle'),
    content: t('apiKeys.upstream.disableConfirmBody'),
    okText: t('apiKeys.upstream.disableConfirmBtn'),
    okButtonProps: { status: 'danger' },
    onBeforeOk: () => disable(),
  });
}

function confirmResetPassword() {
  Modal.confirm({
    ...{ role: 'dialog', 'aria-modal': true, 'aria-label': t('apiKeys.upstream.resetConfirmTitle') },
    title: t('apiKeys.upstream.resetConfirmTitle'),
    content: t('apiKeys.upstream.resetConfirmBody'),
    okText: t('apiKeys.upstream.resetConfirmBtn'),
    okButtonProps: { status: 'warning' },
    onBeforeOk: () => resetPassword(),
  });
}
</script>
<style scoped>
.upstream-panel {
  padding-top: 8px;
}

.upstream-state {
  margin-bottom: 20px;
}

.upstream-form {
  max-width: 48rem;
}

.upstream-field {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
}

.upstream-field :deep(.arco-input-wrapper) {
  flex: 1;
}

.upstream-password-state {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 16px;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.upstream-actions {
  margin-top: 16px;
}

.upstream-warning {
  margin: 16px 0 0;
  color: rgb(var(--warning-6));
  font-size: 12px;
  line-height: 1.5;
}

.credential-box__warning {
  margin: 0 0 16px;
  color: rgb(var(--warning-6));
  font-size: 14px;
  line-height: 1.5;
}

.credential-box__row {
  margin-bottom: 16px;
}

.credential-box__label {
  display: block;
  margin-bottom: 8px;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.credential-box__value {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 16px;
  border-radius: var(--border-radius-medium);
  background: var(--color-bg-1);
  border: thin solid var(--color-border-3);
}

.credential-box__value code {
  flex: 1;
  min-width: 0;
  overflow-x: auto;
  white-space: nowrap;
  font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
  color: var(--color-text-1);
  font-size: 14px;
  line-height: 1.5;
}
</style>
