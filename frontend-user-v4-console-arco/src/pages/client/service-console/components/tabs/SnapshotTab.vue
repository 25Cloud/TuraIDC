<!--
  快照 / 备份面板。

  三态与安全组 / NAT 面板保持一致（PanelState 负责渲染）：
  - supported === false：整块换成后端 message 的不支持说明，不出现任何操作按钮；
  - error 非空：红色错误块 + 重试；
  - 都正常但两段列表都为空：空态，文案用后端 message（形如「当前暂无快照」）。

  写操作（新建 / 回滚 / 删除）都要二次确认或表单校验，全部由 useConsoleTabs 统一处理。
-->
<template>
  <section class="console-panel-section">
    <a-card :title="$t('serviceConsole.snapshot.title')" :bordered="false">
      <template #extra>
        <a-space>
          <a-button :loading="snapshotState.loading" @click="loadSnapshots">{{
            $t('serviceConsole.refresh')
          }}</a-button>
          <a-button
            v-if="snapshotState.can_create && snapshotState.supported !== false"
            :disabled="snapshotState.submitting"
            type="primary"
            @click="openSnapshotDialog"
          >
            {{ $t('serviceConsole.snapshot.create') }}
          </a-button>
        </a-space>
      </template>

      <panel-state
        :loading="snapshotState.loading"
        :loaded="snapshotState.loaded"
        :error="snapshotState.error"
        :unsupported="snapshotState.supported === false"
        :unsupported-text="snapshotState.message || $t('serviceConsole.snapshot.unsupported')"
        :empty="!hasAnyRecord"
        :empty-text="snapshotState.message || $t('serviceConsole.snapshot.empty')"
        @retry="loadSnapshots"
      >
        <div class="snapshot-section">
          <div class="snapshot-section__header">
            <h4>{{ $t('serviceConsole.snapshot.snapTitle') }}</h4>
            <span class="snapshot-section__count">{{ snapshotState.snapshots.length }}</span>
          </div>
          <a-table
            v-if="snapshotState.snapshots.length"
            row-key="id"
            size="small"
            :data="snapshotState.snapshots"
            :columns="snapshotColumns"
            :pagination="false"
          >
            <template #size_gb="{ record }">{{ formatSize(record.size_gb) }}</template>
            <template #operation="{ record }">
              <a-space size="small">
                <a-button
                  v-if="record.can_restore !== false"
                  size="small"
                  :disabled="snapshotState.submitting"
                  type="text"
                  @click="restoreSnapshot(record)"
                >
                  {{ $t('serviceConsole.snapshot.restore') }}
                </a-button>
                <a-button
                  v-if="record.can_delete !== false"
                  size="small"
                  :disabled="snapshotState.submitting"
                  type="text"
                  status="danger"
                  @click="deleteSnapshot(record)"
                >
                  {{ $t('serviceConsole.snapshot.delete') }}
                </a-button>
              </a-space>
            </template>
          </a-table>
          <p v-else class="snapshot-section__empty">{{ $t('serviceConsole.snapshot.snapEmpty') }}</p>
        </div>

        <div v-if="!snapshotState.scheduled" class="snapshot-section">
          <div class="snapshot-section__header">
            <h4>{{ $t('serviceConsole.snapshot.backupTitle') }}</h4>
            <span class="snapshot-section__count">{{ snapshotState.backups.length }}</span>
          </div>
          <a-table
            v-if="snapshotState.backups.length"
            row-key="id"
            size="small"
            :data="snapshotState.backups"
            :columns="snapshotColumns"
            :pagination="false"
          >
            <template #size_gb="{ record }">{{ formatSize(record.size_gb) }}</template>
            <template #operation="{ record }">
              <a-space size="small">
                <a-button
                  v-if="record.can_restore !== false"
                  size="small"
                  :disabled="snapshotState.submitting"
                  type="text"
                  @click="restoreSnapshot(record)"
                >
                  {{ $t('serviceConsole.snapshot.restore') }}
                </a-button>
                <a-button
                  v-if="record.can_delete !== false"
                  size="small"
                  :disabled="snapshotState.submitting"
                  type="text"
                  status="danger"
                  @click="deleteSnapshot(record)"
                >
                  {{ $t('serviceConsole.snapshot.delete') }}
                </a-button>
              </a-space>
            </template>
          </a-table>
          <p v-else class="snapshot-section__empty">{{ $t('serviceConsole.snapshot.backupEmpty') }}</p>
        </div>
      </panel-state>
    </a-card>

    <template v-if="snapshotState.scheduled">
      <a-alert v-if="snapshotState.policyLoadFailed" type="warning">{{
        $t('serviceConsole.snapshot.policyLoadFailed')
      }}</a-alert>
      <snapshot-policies v-else :key="serviceId" />
    </template>
    <a-modal
      v-model:visible="snapshotVisible"
      :title="$t('serviceConsole.snapshot.createTitle')"
      :ok-text="$t('serviceConsole.snapshot.submit')"
      :cancel-text="$t('common.cancel')"
      :ok-loading="snapshotState.submitting"
      width="min(448px, calc(100vw - 32px))"
      unmount-on-close
      :on-before-ok="submitSnapshot"
      class="console-operation-modal"
      role="dialog"
      aria-modal="true"
      :aria-label="$t('serviceConsole.snapshot.createTitle')"
      :mask-closable="false"
    >
      <a-form :model="snapshotForm" layout="vertical">
        <a-form-item :label="$t('serviceConsole.snapshot.nameLabel')" field="name">
          <a-input v-model="snapshotForm.name" :placeholder="$t('serviceConsole.snapshot.namePlaceholder')" />
        </a-form-item>
        <template v-if="snapshotState.scheduled">
          <a-form-item :label="$t('serviceConsole.snapshot.disk')" field="disk_key">
            <a-select v-model="snapshotForm.disk_key">
              <a-option v-for="disk in snapshotState.disks" :key="disk.key" :value="disk.key">{{ disk.name }}</a-option>
            </a-select>
          </a-form-item>
          <a-form-item :label="$t('serviceConsole.snapshot.keepDays')" field="keep_days">
            <a-input-number v-model="snapshotForm.keep_days" :min="1" :max="365" :precision="0" />
          </a-form-item>
        </template>
        <a-form-item v-else :label="$t('serviceConsole.snapshot.typeLabel')" field="type">
          <a-select
            v-model="snapshotForm.type"
            v-model:popup-visible="selectPopups.field1"
            role="combobox"
            :aria-label="$t('serviceConsole.snapshot.typeLabel')"
            :aria-expanded="Boolean(selectPopups.field1)"
          >
            <a-option
              v-for="option in snapshotTypeOptions"
              :key="String(option.value)"
              :value="option.value"
              :label="option.label"
              role="option"
              :aria-selected="String(snapshotForm.type ?? '') === String(option.value ?? '')"
            />
          </a-select>
        </a-form-item>
      </a-form>
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import { computed, reactive } from 'vue';

import { t } from '@/locales';

import { snapshotColumns } from '../../composables/useConsoleTables';
import { useServiceConsoleContext } from '../context';
import PanelState from '../PanelState.vue';
import SnapshotPolicies from './SnapshotPolicies.vue';

const {
  serviceId,
  snapshotState,
  snapshotVisible,
  snapshotForm,
  loadSnapshots,
  openSnapshotDialog,
  submitSnapshot,
  deleteSnapshot,
  restoreSnapshot,
} = useServiceConsoleContext();

const hasAnyRecord = computed(() => snapshotState.snapshots.length > 0 || snapshotState.backups.length > 0);

const snapshotTypeOptions = computed(() => [
  { label: t('serviceConsole.snapshot.typeSnap'), value: 'snap' },
  { label: t('serviceConsole.snapshot.typeBackup'), value: 'backup' },
]);

/** 上游给的是 GB 数字；没有值就留空，不编造容量 */
function formatSize(value: unknown): string {
  const size = Number(value);
  if (!Number.isFinite(size) || size <= 0) return '--';

  return `${size} GB`;
}

const selectPopups = reactive<Record<string, boolean>>({});
</script>
