<template>
  <section class="api-monitor" :aria-label="text('title')" :aria-busy="busy">
    <div class="monitor-toolbar">
      <div class="monitor-period" role="group" :aria-label="text('period')">
        <t-button
          v-for="n in MONITOR_DAYS"
          :key="n"
          size="small"
          :variant="days === n ? 'base' : 'outline'"
          :theme="days === n ? 'primary' : 'default'"
          :aria-pressed="days === n"
          :aria-label="periodLabel(n)"
          :title="periodLabel(n)"
          @click="period(n)"
        >
          {{ periodLabel(n) }}
        </t-button>
      </div>

      <div class="monitor-filters">
        <template v-if="admin">
          <t-input
            v-model="userIdInput"
            class="monitor-filter monitor-filter--user"
            clearable
            :placeholder="text('user')"
            :input-props="{ 'aria-label': text('user'), inputmode: 'numeric' }"
            :aria-label="text('user')"
            :title="text('user')"
            @enter="applyFilters"
            @clear="applyFilters"
          />
          <t-input
            v-model="keyIdInput"
            class="monitor-filter monitor-filter--key"
            clearable
            :placeholder="text('key')"
            :input-props="{ 'aria-label': text('key'), inputmode: 'numeric' }"
            :aria-label="text('key')"
            :title="text('key')"
            @enter="applyFilters"
            @clear="applyFilters"
          />
        </template>
        <t-select
          v-else
          v-model="keyIdInput"
          class="monitor-filter monitor-filter--key"
          clearable
          :placeholder="text('key')"
          :aria-label="text('key')"
          :title="text('key')"
          @change="applyFilters"
        >
          <t-option value="" :label="text('allKeys')" />
          <t-option v-for="item in keyOptions" :key="item.id" :value="String(item.id)" :label="item.label" />
        </t-select>

        <t-select
          v-model="statusInput"
          class="monitor-filter monitor-filter--status"
          clearable
          :placeholder="text('allStatus')"
          :aria-label="text('allStatus')"
          :title="text('allStatus')"
          @change="applyFilters"
        >
          <t-option value="" :label="text('allStatus')" />
          <t-option v-for="code in statusOptions" :key="code" :value="String(code)" :label="'HTTP ' + code" />
        </t-select>
      </div>

      <div class="monitor-actions">
        <t-button
          theme="primary"
          :loading="busy"
          :disabled="busy"
          :aria-label="admin ? text('filter') : text('refresh')"
          :title="admin ? text('filter') : text('refresh')"
          @click="applyFilters"
        >
          {{ admin ? text('filter') : text('refresh') }}
        </t-button>
        <t-button
          variant="outline"
          :disabled="busy"
          :aria-label="text('reset')"
          :title="text('reset')"
          @click="reset"
          >{{ text('reset') }}</t-button
        >
        <t-button
          v-if="showLogsButton"
          variant="text"
          theme="primary"
          :aria-label="text('details')"
          :title="text('details')"
          @click="openLogs"
        >
          {{ text('details') }}
        </t-button>
      </div>
    </div>

    <p v-if="problem === 'invalid'" class="monitor-problem" role="alert">{{ text('invalid') }}</p>

    <div v-else-if="busy" class="monitor-loading" role="status" aria-live="polite">
      <t-loading size="small" />
      <span>{{ text('loading') }}</span>
    </div>

    <t-alert v-else-if="problem === 'forbidden'" class="monitor-alert" theme="warning" :message="text('forbidden')">
      <template #operation>
        <t-button
          size="small"
          variant="text"
          :aria-label="text('retry')"
          :title="text('retry')"
          @click="applyFilters"
          >{{ text('retry') }}</t-button
        >
      </template>
    </t-alert>

    <t-alert v-else-if="problem === 'failed'" class="monitor-alert" theme="error" :message="text('failed')">
      <template #operation>
        <t-button
          size="small"
          variant="text"
          :aria-label="text('retry')"
          :title="text('retry')"
          @click="applyFilters"
          >{{ text('retry') }}</t-button
        >
      </template>
    </t-alert>

    <template v-else-if="report">
      <div class="monitor-meta">
        <span v-if="metaText" class="monitor-meta__range">{{ metaText }}</span>
        <t-tag v-for="tag in appliedTags" :key="tag" size="small" variant="light">{{ tag }}</t-tag>
      </div>

      <p class="monitor-basis">{{ text('timing') }}</p>

      <t-alert
        v-if="limitInfo"
        class="monitor-alert"
        :theme="limitInfo.quiet ? 'success' : 'warning'"
        :message="limitMessage"
      />

      <t-card v-if="alertRows.length" :bordered="false" class="monitor-card monitor-alerts">
        <h3 class="monitor-card__title">{{ text('events') }}</h3>
        <ul class="monitor-alert-list">
          <li v-for="alert in alertRows" :key="alert.__key">
            <span class="monitor-alert-list__time">{{ alert.time || '—' }}</span>
            <span v-if="alert.key_id !== null && alert.key_id > 0">{{ text('key') }} #{{ alert.key_id }}</span>
            <span :class="alert.event.endsWith('_recovered') ? 'is-ok' : 'is-bad'">
              {{ alertEventLabel(alert.event) }}
            </span>
          </li>
        </ul>
      </t-card>

      <t-empty v-if="isEmpty" class="monitor-empty" :description="emptyMessage" />

      <template v-else>
        <t-card :bordered="false" class="monitor-card monitor-metrics">
          <div class="monitor-metrics__grid">
            <div v-for="item in metrics" :key="item.key" class="monitor-metric" :data-metric="item.key">
              <span class="monitor-metric__label">{{ item.label }}</span>
              <strong class="monitor-metric__value" :class="{ 'is-bad': item.alert }">{{ item.value }}</strong>
            </div>
          </div>
          <p v-if="sampleNote" class="monitor-sample">{{ sampleNote }}</p>
        </t-card>

        <t-card v-if="trend.length" :bordered="false" class="monitor-card monitor-trend">
          <div class="monitor-card__head">
            <h3 class="monitor-card__title">{{ text('trend') }}</h3>
            <span v-if="activePoint" class="monitor-legend" aria-live="polite">
              <b>{{ bucketLabel(activePoint, activeIndex) }}</b>
              <span>{{ text('calls') }} {{ formatMonitorNumber(activePoint.calls) }}</span>
              <span class="is-ok">
                {{ text('success') }} {{ formatMonitorNumber(Math.max(0, activePoint.calls - activePoint.failures)) }}
              </span>
              <span class="is-bad">{{ text('failures') }} {{ formatMonitorNumber(activePoint.failures) }}</span>
              <span>{{ text('avg') }} {{ formatMonitorDuration(activePoint.avg_ms) }}</span>
              <span v-if="activePoint.limited"
                >{{ text('limited') }} {{ formatMonitorNumber(activePoint.limited) }}</span
              >
              <span v-if="activePoint.server_errors">
                {{ text('errors') }} {{ formatMonitorNumber(activePoint.server_errors) }}
              </span>
            </span>
          </div>
          <div class="monitor-plot">
            <div class="monitor-scale" aria-hidden="true">
              <span>{{ formatMonitorNumber(peak) }}</span>
              <span>0</span>
            </div>
            <div class="monitor-bars">
              <button
                v-for="(bucket, index) in trend"
                :key="bucket.bucket || bucket.label || index"
                type="button"
                class="monitor-bar"
                :class="{ 'is-active': activeIndex === index }"
                :aria-label="bucketAria(bucket, index)"
                :aria-pressed="activeIndex === index"
                :title="bucketAria(bucket, index)"
                @mouseenter="active = index"
                @focus="active = index"
                @click="active = index"
              >
                <i class="monitor-bar__total" :style="{ height: barHeight(bucket) }">
                  <i
                    v-if="bucket.failures > 0"
                    class="monitor-bar__failed"
                    :style="{ height: failureHeight(bucket) }"
                  ></i>
                </i>
              </button>
            </div>
          </div>
          <div class="monitor-axis" aria-hidden="true">
            <span v-for="(label, index) in axisLabels" :key="index">{{ label }}</span>
          </div>
        </t-card>

        <div class="monitor-grid">
          <t-card :bordered="false" class="monitor-card">
            <h3 class="monitor-card__title">{{ text('analysis') }}</h3>
            <t-empty v-if="!codeRows.length" class="monitor-empty monitor-empty--small" :description="text('none')" />
            <div v-else class="monitor-table-scroll">
              <t-table
                row-key="__key"
                :data="codeRows"
                :columns="codeColumns"
                :pagination="null"
                size="small"
                hover
                table-layout="auto"
              >
                <template #status_label="{ row }">
                  <t-tag size="small" variant="light" :theme="statusTheme(row.status)">{{ row.status_label }}</t-tag>
                </template>
              </t-table>
            </div>
          </t-card>

          <t-card :bordered="false" class="monitor-card">
            <h3 class="monitor-card__title">{{ text('keys') }}</h3>
            <t-empty v-if="!keyRows.length" class="monitor-empty monitor-empty--small" :description="text('noData')" />
            <div v-else class="monitor-table-scroll">
              <t-table
                row-key="__key"
                :data="keyRows"
                :columns="keyColumns"
                :pagination="null"
                size="small"
                hover
                table-layout="auto"
              >
                <template #identity="{ row }">
                  <span class="monitor-identity" :title="row.identity">{{ row.identity }}</span>
                </template>
                <template #failures_label="{ row }">
                  <span :class="{ 'is-bad': row.failures > 0 }">{{ row.failures_label }}</span>
                </template>
              </t-table>
            </div>
          </t-card>

          <t-card v-if="admin" :bordered="false" class="monitor-card">
            <h3 class="monitor-card__title">{{ text('users') }}</h3>
            <t-empty v-if="!userRows.length" class="monitor-empty monitor-empty--small" :description="text('noData')" />
            <div v-else class="monitor-table-scroll">
              <t-table
                row-key="__key"
                :data="userRows"
                :columns="userColumns"
                :pagination="null"
                size="small"
                hover
                table-layout="auto"
              >
                <template #identity="{ row }">
                  <span class="monitor-identity" :title="row.identity">{{ row.identity }}</span>
                </template>
                <template #failures_label="{ row }">
                  <span :class="{ 'is-bad': row.failures > 0 }">{{ row.failures_label }}</span>
                </template>
              </t-table>
            </div>
          </t-card>

          <t-card :bordered="false" class="monitor-card monitor-card--wide">
            <h3 class="monitor-card__title">{{ text('hot') }}</h3>
            <t-empty
              v-if="!routeRows.length"
              class="monitor-empty monitor-empty--small"
              :description="text('noData')"
            />
            <div v-else class="monitor-table-scroll">
              <t-table
                row-key="__key"
                :data="routeRows"
                :columns="routeColumns"
                :pagination="null"
                size="small"
                hover
                table-layout="auto"
              >
                <template #route="{ row }">
                  <code class="monitor-code" :title="row.route">{{ row.route }}</code>
                </template>
                <template #failures_label="{ row }">
                  <span :class="{ 'is-bad': row.failures > 0 }">{{ row.failures_label }}</span>
                </template>
              </t-table>
            </div>
          </t-card>
        </div>

        <t-card :bordered="false" class="monitor-card">
          <h3 class="monitor-card__title">{{ text('recent') }} · {{ formatMonitorNumber(recentRows.length) }}</h3>
          <t-empty v-if="!recentRows.length" class="monitor-empty monitor-empty--small" :description="text('none')" />
          <div v-else class="monitor-table-scroll">
            <t-table
              row-key="__key"
              :data="recentRows"
              :columns="recentColumns"
              :pagination="null"
              size="small"
              hover
              table-layout="auto"
            >
              <template #request="{ row }">
                <code class="monitor-code" :title="row.request">{{ row.request }}</code>
              </template>
              <template #status_label="{ row }">
                <t-tag size="small" variant="light" :theme="statusTheme(row.status)">{{ row.status_label }}</t-tag>
              </template>
              <template #request_id_label="{ row }">
                <code class="monitor-code" :title="row.request_id_label">{{ row.request_id_label }}</code>
              </template>
            </t-table>
          </div>
        </t-card>

        <t-card :bordered="false" class="monitor-card">
          <h3 class="monitor-card__title">{{ text('slowCalls') }} · {{ formatMonitorNumber(slowRows.length) }}</h3>
          <t-empty v-if="!slowRows.length" class="monitor-empty monitor-empty--small" :description="text('noData')" />
          <div v-else class="monitor-table-scroll">
            <t-table
              row-key="__key"
              :data="slowRows"
              :columns="slowColumns"
              :pagination="null"
              size="small"
              hover
              table-layout="auto"
            >
              <template #request="{ row }">
                <code class="monitor-code" :title="row.request">{{ row.request }}</code>
              </template>
              <template #status_label="{ row }">
                <t-tag size="small" variant="light" :theme="statusTheme(row.status)">{{ row.status_label }}</t-tag>
              </template>
            </t-table>
          </div>
        </t-card>
      </template>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

import type { MonitorBucket, MonitorCall, MonitorDays, MonitorFilters, MonitorReport } from '../apiMonitor';
import {
  formatMonitorDuration,
  formatMonitorNumber,
  formatMonitorPercent,
  isMonitorReportPayload,
  MONITOR_DAYS,
  normalizeId,
  normalizeMonitorDays,
  normalizeMonitorReport,
  normalizeMonitorStatus,
  toFiniteNumber,
} from '../apiMonitor';
import type { ApiMonitorMessageKey } from '../locale/apiMonitor';
import { monitorDynamicText, monitorText } from '../locale/apiMonitor';

const props = withDefaults(
  defineProps<{
    /** 管理端传 true：显示 user_id 筛选与用户排行，并把 403 作为权限提示。 */
    admin?: boolean;
    /** 当前界面语言（zh_CN / zh_TW / zh_HK / en_US），由页面传入 i18n 当前 locale。 */
    locale?: string;
    /** 监控接口调用函数。客户端包装器内部会剥掉 user_id。 */
    fetchReport: (filters: MonitorFilters) => Promise<MonitorReport | null | undefined>;
    /** 客户端把本人密钥列表传入，渲染「密钥」下拉；管理端不使用。 */
    keys?: { id?: number | string | null; name?: string | null }[];
  }>(),
  { admin: false, locale: 'zh_CN', keys: () => [] },
);

const emit = defineEmits<{ logs: [id: number] }>();

const text = (key: ApiMonitorMessageKey, values?: Record<string, string | number>) =>
  monitorText(props.locale, key, values);
const dynamicText = (key: string, values?: Record<string, string | number>) =>
  monitorDynamicText(props.locale, key, values);

const days = ref<MonitorDays>(1);
const statusInput = ref('');
const keyIdInput = ref('');
const userIdInput = ref('');

const report = ref<MonitorReport | null>(null);
const applied = ref<MonitorFilters>({ days: 1 });
const busy = ref(false);
const problem = ref<'' | 'invalid' | 'failed' | 'forbidden'>('');
const active = ref(0);

/** 请求序号：筛选连续变化时只接受最后一次请求的结果，避免旧响应覆盖新筛选。 */
let sequence = 0;

function periodLabel(value: number): string {
  return value === 1 ? text('today') : text('days', { n: value });
}

function hasInput(value: unknown): boolean {
  return value !== '' && value !== null && value !== undefined;
}

function isForbiddenError(error: unknown): boolean {
  if (!error || typeof error !== 'object') return false;
  const candidate = error as { response?: { status?: unknown }; status?: unknown; code?: unknown };
  const status = Number(candidate.response?.status ?? candidate.status);
  if (status === 403) return true;
  const code = Number(candidate.code);
  return code === 403 || code === 40300;
}

/** 读取并校验当前输入；非法输入不发请求，直接提示。 */
function readFilters(): MonitorFilters | 'invalid' {
  const next: MonitorFilters = { days: normalizeMonitorDays(days.value) };

  if (hasInput(keyIdInput.value)) {
    const keyId = normalizeId(keyIdInput.value);
    if (keyId === undefined) return 'invalid';
    next.key_id = keyId;
  }

  if (props.admin && hasInput(userIdInput.value)) {
    const userId = normalizeId(userIdInput.value);
    if (userId === undefined) return 'invalid';
    next.user_id = userId;
  }

  if (hasInput(statusInput.value)) {
    const status = normalizeMonitorStatus(statusInput.value);
    if (status === undefined) return 'invalid';
    next.status = status;
  }

  return next;
}

async function load(): Promise<void> {
  const seq = ++sequence;
  const filters = readFilters();

  report.value = null;
  if (typeof filters === 'string') {
    busy.value = false;
    problem.value = 'invalid';
    return;
  }

  problem.value = '';
  busy.value = true;

  try {
    const payload = await props.fetchReport(filters);
    if (seq !== sequence) return;
    if (!isMonitorReportPayload(payload)) throw new Error('invalid monitor payload');

    const normalized = normalizeMonitorReport(payload);
    report.value = normalized;
    applied.value = filters;
    active.value = Math.max(0, normalized.trend.length - 1);
  } catch (error) {
    if (seq !== sequence) return;
    report.value = null;
    problem.value = props.admin && isForbiddenError(error) ? 'forbidden' : 'failed';
  } finally {
    if (seq === sequence) busy.value = false;
  }
}

function applyFilters(): void {
  void load();
}

function period(value: number): void {
  days.value = normalizeMonitorDays(value);
  void load();
}

function reset(): void {
  days.value = 1;
  statusInput.value = '';
  keyIdInput.value = '';
  userIdInput.value = '';
  active.value = 0;
  void load();
}

function openLogs(): void {
  const keyId = applied.value.key_id;
  if (!props.admin && keyId !== undefined) emit('logs', keyId);
}

onMounted(() => {
  void load();
});

onBeforeUnmount(() => {
  sequence++;
});

const summary = computed(() => report.value?.summary ?? null);

/** 后端固定返回 summary.calls；若个别字段缺失，用 trend 求和兜底，避免误判为空。 */
const callsTotal = computed(() => {
  const total = toFiniteNumber(summary.value?.calls);
  if (total !== null) return total;
  return (report.value?.trend ?? []).reduce((sum, bucket) => sum + bucket.calls, 0);
});

const isEmpty = computed(() => report.value !== null && callsTotal.value <= 0);

const emptyMessage = computed(() =>
  applied.value.status !== undefined || applied.value.key_id !== undefined || applied.value.user_id !== undefined
    ? text('emptyFiltered')
    : text('empty'),
);

const metaText = computed(() => {
  const current = report.value;
  if (!current) return '';
  const parts: string[] = [];
  if (current.from || current.as_of) parts.push(`${current.from || '—'} — ${current.as_of || '—'}`);
  if (current.timezone) parts.push(current.timezone);
  return parts.join(' · ');
});

const appliedTags = computed(() => {
  if (!report.value) return [];
  const tags: string[] = [periodLabel(applied.value.days)];
  if (applied.value.status !== undefined) tags.push(`HTTP ${applied.value.status}`);
  if (applied.value.key_id !== undefined) tags.push(`${text('key')} #${applied.value.key_id}`);
  if (applied.value.user_id !== undefined) tags.push(`${text('user')} #${applied.value.user_id}`);
  return tags;
});

const sampleNote = computed(() => {
  const current = report.value;
  if (!current) return '';
  const sample = current.summary.sample;
  const limit = current.sample_limit ?? current.summary.sample_limit;
  if (limit !== null) {
    if (current.summary.sample_from) {
      return text('sampleWithFrom', {
        limit: formatMonitorNumber(limit),
        n: formatMonitorNumber(sample),
        from: current.summary.sample_from,
      });
    }
    return text('sampleNoFrom', { limit: formatMonitorNumber(limit), n: formatMonitorNumber(sample) });
  }
  return text('sampleNoLimit', { n: formatMonitorNumber(sample) });
});

const limitInfo = computed(() => report.value?.limit ?? null);
const limitMessage = computed(() => {
  const current = limitInfo.value;
  if (!current) return '';
  return `${text(current.quiet ? 'quiet' : 'limiting')} ${current.time || '—'}`;
});

const alertRows = computed(() =>
  (report.value?.alerts ?? []).map((alert, index) => ({
    ...alert,
    __key: alert.id !== null ? `alert-${alert.id}` : `alert-i-${index}`,
  })),
);

function alertEventLabel(event: string): string {
  if (!event) return '—';
  const key = `event_${event}`;
  const translated = dynamicText(key);
  return translated === key ? event : translated;
}

const metrics = computed(() => {
  const current = summary.value;
  if (!current) return [];
  return [
    { key: 'calls', label: text('calls'), value: formatMonitorNumber(callsTotal.value), alert: false },
    { key: 'rate', label: text('rate'), value: formatMonitorPercent(current.success_rate), alert: false },
    {
      key: 'failures',
      label: text('failures'),
      value: formatMonitorNumber(current.failures),
      alert: current.failures > 0,
    },
    { key: 'limited', label: text('limited'), value: formatMonitorNumber(current.limited), alert: current.limited > 0 },
    {
      key: 'errors',
      label: text('errors'),
      value: formatMonitorNumber(current.server_errors),
      alert: current.server_errors > 0,
    },
    {
      key: 'unassigned',
      label: text('unassigned'),
      value: formatMonitorNumber(current.unassigned),
      alert: current.unassigned > 0,
    },
    { key: 'avg', label: text('avg'), value: formatMonitorDuration(current.avg_ms), alert: false },
    { key: 'p95', label: text('p95'), value: formatMonitorDuration(current.p95), alert: false },
  ];
});

const trend = computed(() => report.value?.trend ?? []);
const activeIndex = computed(() => Math.min(Math.max(active.value, 0), Math.max(trend.value.length - 1, 0)));
const activePoint = computed<MonitorBucket | null>(() => trend.value[activeIndex.value] ?? null);
const peak = computed(() => Math.max(1, ...trend.value.map((bucket) => bucket.calls)));

function bucketLabel(bucket: MonitorBucket, index: number): string {
  return bucket.label || bucket.bucket || String(index + 1);
}

function bucketAria(bucket: MonitorBucket, index: number): string {
  return [
    bucketLabel(bucket, index),
    `${text('calls')} ${formatMonitorNumber(bucket.calls)}`,
    `${text('failures')} ${formatMonitorNumber(bucket.failures)}`,
    `${text('duration')} ${formatMonitorDuration(bucket.avg_ms)}`,
  ].join(' · ');
}

function barHeight(bucket: MonitorBucket): string {
  return bucket.calls > 0 ? `${Math.max(1, (bucket.calls * 100) / peak.value)}%` : '0%';
}

function failureHeight(bucket: MonitorBucket): string {
  return bucket.calls > 0 ? `${Math.min(100, (bucket.failures * 100) / bucket.calls)}%` : '0%';
}

const axisLabels = computed(() => {
  const rows = trend.value;
  if (rows.length === 0) return [];
  const positions =
    rows.length > 2 ? [0, Math.floor(rows.length / 2), rows.length - 1] : rows.length === 2 ? [0, 1] : [0];
  return positions.map((position) => bucketLabel(rows[position], position));
});

function statusTheme(status: number | null): 'default' | 'success' | 'warning' | 'danger' {
  if (status === null) return 'default';
  if (status >= 500) return 'danger';
  if (status >= 400) return 'warning';
  if (status >= 200 && status < 300) return 'success';
  return 'default';
}

const HINT_STATUSES = new Set([400, 401, 403, 404, 409, 422, 429]);

function hintText(status: number | null): string {
  if (status !== null && status >= 500) return dynamicText('hint500');
  if (status !== null && HINT_STATUSES.has(status)) return dynamicText(`hint${status}`);
  return dynamicText('hintOther');
}

function idLabel(value: number | null): string {
  return value !== null && value > 0 ? `#${value}` : '—';
}

function requestLabel(row: MonitorCall): string {
  const method = row.method.trim();
  const path = row.path.trim();
  if (!method && !path) return '—';
  if (!method) return path.startsWith('/') ? path : `/${path}`;
  if (!path) return method;
  return `${method} /${path.replace(/^\/+/, '')}`;
}

const statusOptions = computed(() => {
  const set = new Set<number>([400, 401, 403, 404, 409, 422, 429, 500, 502, 503, 504]);
  for (const row of report.value?.codes ?? []) {
    if (row.status !== null && row.status >= 400 && row.status <= 599) set.add(row.status);
  }
  if (applied.value.status !== undefined) set.add(applied.value.status);
  return Array.from(set).sort((a, b) => a - b);
});

const keyOptions = computed(() => {
  const seen = new Set<number>();
  const rows: { id: number; label: string }[] = [];
  for (const item of props.keys ?? []) {
    const id = normalizeId(item?.id);
    if (id === undefined || seen.has(id)) continue;
    seen.add(id);
    const name = typeof item?.name === 'string' ? item.name.trim() : '';
    rows.push({ id, label: name ? `#${id} ${name}` : `#${id}` });
  }
  return rows;
});

const showLogsButton = computed(
  () =>
    !props.admin &&
    applied.value.key_id !== undefined &&
    keyOptions.value.some((item) => item.id === applied.value.key_id),
);

const codeRows = computed(() =>
  (report.value?.codes ?? []).map((row, index) => ({
    __key: `code-${row.status ?? 'x'}-${row.business ?? 'x'}-${index}`,
    status: row.status,
    status_label: row.status !== null ? String(Math.trunc(row.status)) : '—',
    business_label: row.business !== null ? String(row.business) : '—',
    calls_label: formatMonitorNumber(row.calls),
    hint: hintText(row.status),
  })),
);

const keyRows = computed(() =>
  (report.value?.keys ?? []).map((row, index) => ({
    __key: row.id !== null ? `key-${row.id}` : `key-i-${index}`,
    identity: row.id !== null ? `#${row.id}${row.name ? ` ${row.name}` : ''}` : row.name || '—',
    calls_label: formatMonitorNumber(row.calls),
    failures_label: formatMonitorNumber(row.failures),
    failures: row.failures,
  })),
);

const userRows = computed(() =>
  (report.value?.users ?? []).map((row, index) => ({
    __key: row.id !== null ? `user-${row.id}` : `user-i-${index}`,
    identity: row.id !== null ? `#${row.id}` : '—',
    calls_label: formatMonitorNumber(row.calls),
    failures_label: formatMonitorNumber(row.failures),
    failures: row.failures,
  })),
);

const routeRows = computed(() =>
  (report.value?.routes ?? []).map((row, index) => ({
    __key: `route-${index}-${row.route}`,
    route: row.route || '—',
    calls_label: formatMonitorNumber(row.calls),
    failures_label: formatMonitorNumber(row.failures),
    failures: row.failures,
    avg_label: formatMonitorDuration(row.avg_ms),
  })),
);

function mapCallRows(prefix: string, rows: MonitorCall[]) {
  return rows.map((row, index) => ({
    __key: row.id !== null ? `${prefix}-${row.id}` : `${prefix}-i-${index}`,
    time: row.time || '—',
    user_label: idLabel(row.user_id),
    key_label: idLabel(row.key_id),
    request: requestLabel(row),
    status: row.status,
    status_label: row.status !== null ? String(Math.trunc(row.status)) : '—',
    business_label: row.business !== null ? String(row.business) : '—',
    ms_label: formatMonitorDuration(row.ms),
    request_id_label: row.request_id || '—',
  }));
}

const recentRows = computed(() => mapCallRows('recent', report.value?.recent ?? []));
const slowRows = computed(() => mapCallRows('slow', report.value?.slow ?? []));

const codeColumns = computed(() => [
  { colKey: 'status_label', title: text('httpStatus'), width: '5.5rem' },
  { colKey: 'business_label', title: text('code'), width: '6.5rem' },
  { colKey: 'calls_label', title: text('failures'), width: '6rem' },
  { colKey: 'hint', title: text('action'), minWidth: '13rem' },
]);

const keyColumns = computed(() => [
  { colKey: 'identity', title: text('key'), minWidth: '12rem' },
  { colKey: 'calls_label', title: text('calls'), width: '6rem' },
  { colKey: 'failures_label', title: text('failures'), width: '6rem' },
]);

const userColumns = computed(() => [
  { colKey: 'identity', title: text('user'), minWidth: '9rem' },
  { colKey: 'calls_label', title: text('calls'), width: '6rem' },
  { colKey: 'failures_label', title: text('failures'), width: '6rem' },
]);

const routeColumns = computed(() => [
  { colKey: 'route', title: text('endpoint'), minWidth: '16rem' },
  { colKey: 'calls_label', title: text('calls'), width: '6rem' },
  { colKey: 'failures_label', title: text('failures'), width: '6rem' },
  { colKey: 'avg_label', title: text('avg'), width: '7.5rem' },
]);

const recentColumns = computed(() => {
  const columns = [
    { colKey: 'time', title: text('time'), width: '10rem' },
    ...(props.admin ? [{ colKey: 'user_label', title: text('user'), width: '6.5rem' }] : []),
    { colKey: 'key_label', title: text('key'), width: '6rem' },
    { colKey: 'request', title: text('endpoint'), minWidth: '14rem' },
    { colKey: 'status_label', title: text('httpStatus'), width: '5rem' },
    { colKey: 'business_label', title: text('code'), width: '6rem' },
    { colKey: 'ms_label', title: text('duration'), width: '6.5rem' },
    { colKey: 'request_id_label', title: text('request'), minWidth: '10rem' },
  ];
  return columns;
});

const slowColumns = computed(() => {
  const columns = [
    { colKey: 'time', title: text('time'), width: '10rem' },
    ...(props.admin ? [{ colKey: 'user_label', title: text('user'), width: '6.5rem' }] : []),
    { colKey: 'key_label', title: text('key'), width: '6rem' },
    { colKey: 'request', title: text('endpoint'), minWidth: '14rem' },
    { colKey: 'status_label', title: text('httpStatus'), width: '5rem' },
    { colKey: 'ms_label', title: text('duration'), width: '6.5rem' },
  ];
  return columns;
});
</script>

<style scoped>
.api-monitor {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
  min-width: 0;
  max-width: 100%;
  padding-top: var(--td-comp-margin-m);
  color: var(--td-text-color-primary);
  font: var(--td-font-body-small);
  line-height: 1.6;
  font-variant-numeric: tabular-nums;
}

.monitor-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--td-comp-margin-s);
  min-width: 0;
}

.monitor-period {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 0;
}

.monitor-filters {
  display: flex;
  flex: 1 1 auto;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
  min-width: 0;
}

.monitor-filter {
  width: 9.5rem;
  max-width: 100%;
}

.monitor-filter--status {
  width: 10.5rem;
}

.monitor-actions {
  display: inline-flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-xs);
  margin-left: auto;
}

.monitor-problem {
  margin: 0;
  color: var(--td-error-color);
}

.monitor-loading {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--td-comp-margin-s);
  min-height: 12rem;
  color: var(--td-text-color-secondary);
}

.monitor-alert {
  margin: 0;
  min-width: 0;
}

.monitor-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--td-comp-margin-xs);
  color: var(--td-text-color-secondary);
  font-size: 12px;
}

.monitor-meta__range {
  overflow-wrap: anywhere;
}

.monitor-basis {
  margin: calc(-1 * var(--td-comp-margin-xs)) 0 0;
  color: var(--td-text-color-secondary);
  font-size: 12px;
  line-height: 1.7;
  overflow-wrap: anywhere;
}

.monitor-card {
  min-width: 0;
  background: var(--td-bg-color-secondarycontainer);
  border-radius: var(--td-radius-medium);
}

.monitor-card__head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: var(--td-comp-margin-xs) var(--td-comp-margin-m);
}

.monitor-card__title {
  margin: 0;
  color: var(--td-text-color-primary);
  font: var(--td-font-title-small);
  font-weight: 600;
}

.is-ok {
  color: var(--td-success-color);
}

.is-bad {
  color: var(--td-error-color);
}

.monitor-metrics__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(8.5rem, 1fr));
  gap: var(--td-comp-margin-s);
}

.monitor-metric {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-s);
  background: var(--td-bg-color-container);
  border-radius: var(--td-radius-small);
}

.monitor-metric__label {
  color: var(--td-text-color-secondary);
  font-size: 12px;
}

.monitor-metric__value {
  color: var(--td-text-color-primary);
  font: var(--td-font-title-large);
  font-weight: 600;
  overflow-wrap: anywhere;
}

.monitor-metric__value.is-bad {
  color: var(--td-error-color);
}

.monitor-sample {
  margin: var(--td-comp-margin-s) 0 0;
  color: var(--td-text-color-secondary);
  font-size: 12px;
  line-height: 1.7;
  overflow-wrap: anywhere;
}

.monitor-legend {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 4px 12px;
  color: var(--td-text-color-secondary);
  font-size: 12px;
}

.monitor-legend b {
  color: var(--td-text-color-primary);
}

.monitor-plot {
  display: flex;
  height: 9rem;
  margin-top: var(--td-comp-margin-m);
}

.monitor-scale {
  display: flex;
  flex: 0 0 auto;
  flex-direction: column;
  justify-content: space-between;
  align-items: flex-end;
  min-width: 2.6rem;
  padding-right: 8px;
  color: var(--td-text-color-secondary);
  font-size: 12px;
}

.monitor-bars {
  display: flex;
  flex: 1 1 auto;
  align-items: flex-end;
  min-width: 0;
  border-bottom: 1px solid var(--td-border-level-1-color);
  background: repeating-linear-gradient(to bottom, var(--td-border-level-1-color) 0 1px, transparent 1px 25%);
}

.monitor-bar {
  display: flex;
  flex: 1 1 0;
  align-items: flex-end;
  justify-content: center;
  min-width: 0;
  height: 100%;
  padding: 0 1px;
  border: 0;
  background: transparent;
  cursor: pointer;
}

.monitor-bar:hover,
.monitor-bar.is-active {
  background: var(--td-brand-color-light);
}

.monitor-bar:focus-visible {
  outline: 2px solid var(--td-brand-color);
  outline-offset: 1px;
}

.monitor-bar__total {
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
  width: 84%;
  max-width: 2.6rem;
  overflow: hidden;
  background: var(--td-brand-color);
  border-radius: 2px 2px 0 0;
}

.monitor-bar__failed {
  display: block;
  width: 100%;
  background: var(--td-error-color);
}

.monitor-axis {
  display: flex;
  justify-content: space-between;
  gap: var(--td-comp-margin-s);
  margin: 6px 4px 0 2.6rem;
  color: var(--td-text-color-secondary);
  font-size: 12px;
}

.monitor-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--td-comp-margin-m);
  min-width: 0;
}

.monitor-card--wide {
  grid-column: 1 / -1;
}

.monitor-table-scroll {
  width: 100%;
  max-width: 100%;
  margin-top: var(--td-comp-margin-s);
  overflow-x: auto;
}

.monitor-identity {
  display: inline-block;
  max-width: 16rem;
  overflow-wrap: anywhere;
}

.monitor-code {
  display: inline-block;
  max-width: 100%;
  color: var(--td-text-color-primary);
  font-family: var(--td-font-family-mono, ui-monospace, SFMono-Regular, Menlo, Consolas, monospace);
  font-size: 12px;
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.monitor-empty {
  padding: var(--td-comp-paddingTB-l) 0;
}

.monitor-empty--small {
  padding: var(--td-comp-paddingTB-m) 0;
}

.monitor-alert-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  max-height: 12rem;
  margin: var(--td-comp-margin-s) 0 0;
  padding: 0;
  overflow: auto;
  list-style: none;
}

.monitor-alert-list li {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 4px 12px;
  min-width: 0;
}

.monitor-alert-list__time {
  color: var(--td-text-color-secondary);
  font-size: 12px;
}

@media (max-width: 900px) {
  .monitor-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .monitor-card--wide {
    grid-column: auto;
  }
}

@media (max-width: 640px) {
  .monitor-filters {
    width: 100%;
  }

  .monitor-filter,
  .monitor-filter--status {
    flex: 1 1 8rem;
    width: auto;
  }

  .monitor-actions {
    width: 100%;
    margin-left: 0;
  }

  .monitor-metrics__grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .monitor-plot {
    height: 7rem;
  }

  .monitor-axis {
    margin-left: 2.2rem;
  }
}
</style>
