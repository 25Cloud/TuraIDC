<template>
  <section class="usage">
    <div class="toolbar">
      <div class="picker"><key-picker v-model:key-id="keyId" :keys="keys" /></div>
      <a-button :disabled="!keyId" :loading="loading" @click="load">{{ $t('developer.refresh') }}</a-button>
    </div>
    <a-alert v-if="error" type="error">{{ error }}</a-alert>
    <template v-if="today">
      <div class="summary">
        <div v-for="item in metrics" :key="item.label">
          <small>{{ item.label }}</small
          ><strong>{{ item.value }}</strong>
        </div>
      </div>
      <section v-if="report?.insights" class="insights">
        <strong>{{ $t('developer.diagnosis') }}</strong>
        <span
          >TuraIDC · {{ report.insights.version || $t('developer.unknownVersion') }} · {{ $t('developer.recommended') }}
          {{ report.insights.recommended }}</span
        >
        <small v-if="missing.length"
          >{{ $t('developer.missing') }} {{ missing.map((d) => `${d}:read`).join(', ') }}</small
        >
        <a-button
          v-if="missing.length && active"
          type="text"
          size="small"
          @click="
            $emit(
              'grant',
              missing.map((d) => `${d}:read`),
            )
          "
          >{{ $t('tools.resolve') }}</a-button
        >
        <a-alert v-for="alert in report.insights.alerts" :key="alert" type="warning">{{
          $t(`developer.warn${alert}`)
        }}</a-alert>
        <strong>{{ $t('developer.ranking', { count: report.insights.sample }) }}</strong>
        <div class="scroll">
          <table>
            <thead>
              <tr>
                <th>{{ $t('apiKeys.upstream.logPath') }}</th>
                <th>{{ $t('developer.calls') }}</th>
                <th>P95 (ms)</th>
                <th>{{ $t('developer.failures') }}</th>
                <th>{{ $t('developer.errors') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="entry in report.insights.ranking" :key="entry.route">
                <td>
                  <code>{{ entry.route }}</code>
                </td>
                <td>{{ entry.calls }}</td>
                <td>{{ entry.p95 }}</td>
                <td>{{ entry.failures }}</td>
                <td>
                  <div v-for="(count, statusCode) in entry.errors" :key="statusCode">
                    {{ statusCode }} {{ reason(Number(statusCode)) }} × {{ count }}
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <template v-if="report.insights.invoices.length">
          <strong>{{ $t('developer.reconcile') }}</strong>
          <div v-for="bill in report.insights.invoices" :key="bill.id" class="bill">
            <code>{{ bill.number }}</code> <span>¥ {{ bill.amount }}</span>
            <a-tag :color="bill.state === 'review' ? 'orange' : 'blue'">{{ $t(`developer.bill${bill.state}`) }}</a-tag>
          </div>
        </template>
      </section>
      <strong>{{ $t('developer.trend') }}</strong>
      <div class="trend">
        <div v-for="day in report?.trend" :key="day.day">
          <span
            >{{ day.calls }} / <b>{{ day.failures }}</b></span
          >
          <div class="track">
            <div class="bar" :style="{ height: `${(day.calls / peak) * 100}%` }">
              <i :style="{ height: `${(day.failures / (day.calls || 1)) * 100}%` }" />
            </div>
          </div>
          <small>{{ day.day.slice(5) }}</small>
        </div>
      </div>
    </template>
    <div class="toolbar">
      <a-input v-model="path" allow-clear :placeholder="$t('apiKeys.upstream.logPath')" @press-enter="apply" />
      <a-input v-model="requestId" allow-clear :placeholder="$t('developer.requestId')" @press-enter="apply" />
      <a-range-picker v-model="dates" value-format="YYYY-MM-DD" />
      <a-select v-model="status" allow-clear :placeholder="$t('common.status')">
        <a-option value="errors">{{ $t('developer.errors') }}</a-option>
        <a-option v-for="code in ['2xx', '4xx', '5xx']" :key="code" :value="code">{{ code }}</a-option>
      </a-select>
      <a-button type="primary" :disabled="!keyId" @click="apply">{{ $t('developer.filter') }}</a-button>
      <a-button :disabled="!keyId || loading" :loading="exporting" @click="download">{{
        $t('developer.exportLogs')
      }}</a-button>
    </div>
    <div class="log-view">
      <a-table :data="rows" :loading="loading" row-key="index" :pagination="false" :scroll="{ x: 1180 }">
        <template #columns>
          <a-table-column :title="$t('common.time')" data-index="created_at" :width="170" />
          <a-table-column :title="$t('apiKeys.upstream.logPath')" :width="260">
            <template #cell="{ record }"
              ><code>{{ record.method }} /{{ record.path?.replace(/^\/+/, '') }}</code></template
            >
          </a-table-column>
          <a-table-column :title="$t('common.status')" :width="180">
            <template #cell="{ record }">
              <a-tag :color="record.status_code >= 400 ? 'red' : 'green'">{{ record.status_code }}</a-tag>
              {{ reason(record.status_code) }}
              <a-button
                v-if="record.requiredScope"
                size="mini"
                type="text"
                :title="record.requiredScope"
                @click="$emit('grant', [record.requiredScope])"
                >{{ $t('tools.resolve') }}</a-button
              >
            </template>
          </a-table-column>
          <a-table-column :title="$t('developer.bizCode')" data-index="business_code" :width="108" />
          <a-table-column :title="$t('developer.requestId')" :width="220"
            ><template #cell="{ record }"
              ><code>{{ record.request_id || '—' }}</code></template
            ></a-table-column
          >
          <a-table-column title="IP" data-index="ip" :width="150" />
          <a-table-column :title="`${$t('apiKeys.columnDuration')} (ms)`" data-index="duration_ms" :width="104" />
        </template>
      </a-table>
    </div>
    <a-pagination
      v-if="report?.total"
      :total="report.total"
      :current="page"
      :page-size="20"
      simple
      show-total
      @change="go"
    />
  </section>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import { computed, ref, shallowRef, watch } from 'vue';

import clientApi from '@/api/client';
import type { Operation } from '@/domains/developer/explorer';
import { t } from '@/locales';
import type { ApiKeyRecord, ApiUsageReport } from '@/types/client';

import KeyPicker from './KeyPicker.vue';

const props = defineProps<{ keys: ApiKeyRecord[] }>();
defineEmits<{ grant: [scopes: string[]] }>();
const current = computed(() => props.keys.find((row) => row.id === keyId.value));
const active = computed(() => current.value?.status === 'enabled' && !current.value.is_expired);
const operations = shallowRef<Operation[]>([]);
const missing = computed(() => report.value?.insights?.missing.filter((d) => !current.value?.scopes?.[d]) || []);
// 403 也可能由 IP 限制引起。只对能匹配已发布接口且当前确实缺失的权限提供入口。
function missingScope(method?: string, path?: string) {
  if (!active.value || !path) return '';
  const segments = path.replace(/^\/+/, '').split('?')[0].split('/');
  const operation = operations.value.find((op) => {
    if (op.method !== method) return false;
    const parts = op.path.slice(1).split('/');
    return (
      parts.length === segments.length &&
      parts.every(
        (part, index) => part === segments[index] || (/^\{\w+\}$/.test(part) && /^\d+$/.test(segments[index])),
      )
    );
  });
  if (!operation?.scope) return '';
  const [domain, level] = operation.scope.split(':');
  const granted = current.value?.scopes?.[domain];
  return granted === level || granted === 'write' ? '' : operation.scope;
}
const keyId = defineModel<number>('keyId');
const report = ref<ApiUsageReport>();
const loading = ref(false);
const exporting = ref(false);
const error = ref('');
const page = ref(1);
const dates = ref<string[]>([]);
const status = ref('');
const path = ref('');
const requestId = ref('');
const filters = ref<Record<string, string>>({});
const rows = computed(
  () =>
    report.value?.list.map((row, index) => ({
      ...row,
      index,
      requiredScope: row.status_code === 403 ? missingScope(row.method, row.path) : '',
    })) || [],
);
const today = computed(() => report.value?.trend?.at(-1));
const peak = computed(() => Math.max(1, ...(report.value?.trend?.map((d) => d.calls) || [])));
const metrics = computed(() => [
  { label: t('developer.today'), value: today.value?.calls },
  {
    label: t('developer.successRate'),
    value: today.value?.success_rate == null ? '—' : `${today.value.success_rate}%`,
  },
  { label: t('developer.failures'), value: today.value?.failures },
  { label: t('developer.latency'), value: today.value?.avg_ms == null ? '—' : `${today.value.avg_ms} ms` },
]);
function selection() {
  const result: Record<string, string> = {};
  if (path.value.trim()) result.path = path.value.trim();
  if (requestId.value.trim()) result.request_id = requestId.value.trim();
  if (dates.value?.length === 2) [result.from, result.to] = dates.value;
  if (status.value) result.status = status.value;
  return result;
}
function go(n: number) {
  page.value = n;
  void load();
}
function apply() {
  filters.value = selection();
  go(1);
}
async function download() {
  const id = keyId.value;
  if (!id || exporting.value) return;
  exporting.value = true;
  try {
    const { data } = await clientApi.apiKeyUsageLogs(id, { ...selection(), export: 1 });
    if (keyId.value !== id) return;
    const fields = ['created_at', 'method', 'path', 'status_code', 'business_code', 'request_id', 'ip', 'duration_ms'];
    function escape(value: unknown) {
      const raw = String(value ?? '');
      return `"${/^[\s=+@-]/.test(raw) ? "'" : ''}${raw.replaceAll('"', '""')}"`;
    }
    const csv = [fields.join(','), ...data.list.map((row) => fields.map((field) => escape(row[field])).join(','))].join(
      '\r\n',
    );
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(['\ufeff', csv], { type: 'text/csv;charset=utf-8' }));
    a.download = `api-usage-${id}.csv`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  } catch {
    Message.error(t('apiKeys.logsLoadFailed'));
  } finally {
    exporting.value = false;
  }
}
function reason(status: number) {
  if (status >= 500) return t('developer.serverError');
  return [400, 401, 403, 404, 409, 422, 429].includes(status) ? t(`developer.http${status}`) : '';
}
let seq = 0;
async function load() {
  const current = ++seq;
  error.value = '';
  report.value = undefined;
  loading.value = !!keyId.value;
  if (!keyId.value) return;
  try {
    const { data } = await clientApi.apiKeyUsageLogs(keyId.value, {
      ...filters.value,
      page: page.value,
      page_size: 20,
    });
    if (seq === current) report.value = data;
  } catch {
    if (seq === current) error.value = t('apiKeys.logsLoadFailed');
  } finally {
    if (seq === current) loading.value = false;
  }
}
watch(keyId, apply, { immediate: true });
watch(report, async (value) => {
  if (operations.value.length || !value?.list.some((row) => row.status_code === 403)) return;
  try {
    operations.value = (await clientApi.developerCatalog()).data?.catalog?.detail || [];
  } catch {
    /* 文档不可用时仍显示原始日志 */
  }
});
</script>
<style scoped>
.insights {
  display: grid;
  min-width: 0;
  gap: 10px;
}
.scroll {
  min-width: 0;
  overflow: auto;
}
.insights table {
  width: 100%;
  border-collapse: collapse;
  white-space: nowrap;
}
.insights th,
.insights td {
  text-align: left;
  padding: 9px 12px;
  border-bottom: 1px solid var(--color-border-2);
}
.insights th {
  background: var(--color-fill-2);
}
.bill {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
}
.usage {
  display: grid;
  gap: 16px;
  grid-template-columns: minmax(0, 1fr);
  padding-top: 20px;
  font-size: 13px;
  color: var(--color-text-2);
}
.toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
}
.picker {
  width: min(100%, 300px);
}
.log-view {
  min-width: 0;
  overflow: auto;
}
code {
  font-size: 12px;
  overflow-wrap: anywhere;
}
.toolbar > :deep(.arco-input-wrapper) {
  width: min(100%, 190px);
}
.toolbar > :deep(.arco-select) {
  width: 150px;
}
.toolbar > :deep(.arco-picker) {
  max-width: 100%;
}
.summary,
.trend {
  display: grid;
  gap: 10px;
  grid-template-columns: repeat(4, minmax(0, 1fr));
}
.summary div {
  background: var(--color-fill-1);
  padding: 14px;
}
.summary strong {
  display: block;
  font-size: 22px;
  line-height: 1.6;
  color: var(--color-text-1);
}
.trend {
  grid-template-columns: repeat(7, minmax(0, 1fr));
  text-align: center;
  gap: 3px;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.track {
  height: 54px;
  display: flex;
  align-items: flex-end;
  justify-content: center;
  border-bottom: 1px solid var(--color-border-2);
  margin: 6px 0;
}
.bar {
  width: min(48%, 44px);
  background: rgb(var(--primary-5));
}
.bar i {
  display: block;
  background: rgb(var(--danger-5));
}
.trend b {
  color: rgb(var(--danger-6));
}
@media (max-width: 700px) {
  .summary {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
