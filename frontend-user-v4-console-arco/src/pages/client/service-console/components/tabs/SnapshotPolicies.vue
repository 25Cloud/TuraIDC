<template>
  <a-card :title="$t('serviceConsole.snapshot.policies')" :bordered="false">
    <template #extra>
      <a-button type="primary" :disabled="busy" @click="edit()">{{ $t('serviceConsole.snapshot.addPolicy') }}</a-button>
    </template>
    <a-typography-paragraph type="secondary">{{ $t('serviceConsole.snapshot.policyHelp') }}</a-typography-paragraph>
    <a-empty v-if="!snapshotState.policies.length" :description="$t('serviceConsole.snapshot.emptyPolicy')" />
    <article v-for="policy in snapshotState.policies" :key="policy.id" class="policy">
      <div class="policy-row">
        <strong>{{ policy.name }}</strong>
        <a-space>
          <a-button size="small" :disabled="busy" @click="edit(policy)">{{
            $t('serviceConsole.snapshot.editPolicy')
          }}</a-button>
          <a-popconfirm :content="$t('serviceConsole.snapshot.deleteConfirm')" @ok="change('delete', policy.id)">
            <a-button size="small" status="danger" :disabled="busy || !!policy.disks.length">{{
              $t('serviceConsole.snapshot.deletePolicy')
            }}</a-button>
          </a-popconfirm>
        </a-space>
      </div>
      <a-space wrap>
        <span>{{ policy.weekdays.map(weekday).join(' / ') }}</span>
        <span>{{ policy.hours.map(hour).join(', ') }}</span>
        <a-tag>{{ $t('serviceConsole.snapshot.retention', { days: policy.keep_days }) }}</a-tag>
        <a-tag v-if="policy.overwrite" color="orange">{{ $t('serviceConsole.snapshot.overwrite') }}</a-tag>
      </a-space>
      <div v-for="disk in snapshotState.disks" :key="disk.key" class="policy-row">
        <span>{{ disk.name }}</span>
        <a-popconfirm
          v-if="policy.disks.includes(disk.key)"
          :content="$t('serviceConsole.snapshot.detachConfirm')"
          @ok="change('detach', policy.id, disk.key)"
        >
          <a-button size="small" :disabled="busy">{{ $t('serviceConsole.snapshot.detach') }}</a-button>
        </a-popconfirm>
        <a-button v-else type="outline" size="small" :disabled="busy" @click="change('attach', policy.id, disk.key)">{{
          $t('serviceConsole.snapshot.attach')
        }}</a-button>
      </div>
    </article>
    <a-modal
      v-model:visible="visible"
      :title="$t(form.id ? 'serviceConsole.snapshot.editPolicy' : 'serviceConsole.snapshot.addPolicy')"
      width="min(490px, calc(100vw - 32px))"
      :ok-loading="busy"
      :on-before-ok="save"
      :mask-closable="false"
      unmount-on-close
    >
      <a-form layout="vertical" :model="form">
        <a-form-item :label="$t('serviceConsole.snapshot.nameLabel')" field="name">
          <a-input v-model="form.name" :max-length="64" />
        </a-form-item>
        <a-form-item :label="$t('serviceConsole.snapshot.weekdays')" field="weekdays">
          <a-checkbox-group v-model="form.weekdays" :options="days" />
        </a-form-item>
        <a-form-item :label="$t('serviceConsole.snapshot.hours')" field="hours">
          <a-select v-model="form.hours" multiple :options="hours" />
        </a-form-item>
        <a-form-item :label="$t('serviceConsole.snapshot.keepDays')" field="keep_days">
          <a-input-number v-model="form.keep_days" :min="1" :max="365" :precision="0" />
        </a-form-item>
        <a-checkbox v-model="form.overwrite">{{ $t('serviceConsole.snapshot.overwrite') }}</a-checkbox>
      </a-form>
    </a-modal>
  </a-card>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import { reactive, ref } from 'vue';

import clientApi from '@/api/client';
import { resolveErrorMessage } from '@/domains/services/console/useConsoleCore';
import { t } from '@/locales';
import type { SnapshotPolicy } from '@/types/client';

import { useServiceConsoleContext } from '../context';

const { serviceId, snapshotState, loadSnapshots } = useServiceConsoleContext();
const instance = serviceId.value;
const busy = ref(false);
const visible = ref(false);
const weekday = (day: number) =>
  new Date(2024, 0, day).toLocaleDateString(document.documentElement.lang.replace('_', '-') || 'zh-CN', {
    weekday: 'short',
  });
const hour = (value: number) => `${String(value).padStart(2, '0')}:00`;
const days = Array.from({ length: 7 }, (_, i) => ({ value: i + 1, label: weekday(i + 1) }));
const hours = Array.from({ length: 24 }, (_, i) => ({ value: i, label: hour(i) }));
const form = reactive({
  id: '',
  name: '',
  weekdays: [] as number[],
  hours: [] as number[],
  keep_days: 7,
  overwrite: false,
});

function edit(policy?: SnapshotPolicy) {
  form.id = policy?.id ?? '';
  form.name = policy?.name ?? '';
  form.weekdays = policy ? [...policy.weekdays] : days.map((d) => d.value);
  form.hours = policy ? [...policy.hours] : [2];
  form.keep_days = policy?.keep_days ?? 7;
  form.overwrite = policy?.overwrite ?? false;
  visible.value = true;
}

function save() {
  if (!form.name.trim() || !form.weekdays.length || !form.hours.length || !form.keep_days) {
    Message.warning(t('serviceConsole.snapshot.requiredPolicy'));
    return false;
  }
  return change(form.id ? 'update' : 'create', form.id);
}

async function change(action: string, policyId: string, disk?: string) {
  if (busy.value || serviceId.value !== instance) return false;
  busy.value = true;
  try {
    await clientApi.changeSnapshotPolicy(instance, {
      action,
      ...(policyId ? { policy_id: policyId } : {}),
      ...(disk ? { disk_key: disk } : {}),
      ...(['create', 'update'].includes(action)
        ? {
            name: form.name.trim(),
            weekdays: form.weekdays,
            hours: form.hours,
            keep_days: form.keep_days,
            overwrite: form.overwrite,
          }
        : {}),
    });
    Message.success(t('serviceConsole.snapshot.policyChanged'));
    if (serviceId.value === instance) await loadSnapshots();
    return true;
  } catch (error) {
    Message.error(resolveErrorMessage(error, t('serviceConsole.snapshot.policyFailed')));
    return false;
  } finally {
    busy.value = false;
  }
}
</script>
<style scoped lang="less">
.policy {
  display: grid;
  gap: 12px;
  padding: 16px 0;
  border-top: 1px solid var(--color-border-2);
  overflow-wrap: anywhere;
}
.policy-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
</style>
