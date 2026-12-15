<template>
  <div class="operations-page">
    <t-tabs v-model="activeTab">
      <t-tab-panel value="satisfaction" :label="$t('operations.tabSatisfaction')" />
      <t-tab-panel v-if="canManageSettings" value="care" :label="$t('operations.tabCare')" />
      <t-tab-panel v-if="canManageSettings" value="broadcast" :label="$t('operations.tabBroadcast')" />
    </t-tabs>

    <!-- ── 工单满意度 ── -->
    <template v-if="activeTab === 'satisfaction'">
      <section class="operations-metrics">
        <t-card v-for="item in satisfactionCards" :key="item.key" :bordered="false" :loading="satisfactionLoading">
          <span class="metric-label">{{ item.label }}</span>
          <strong class="metric-value">{{ item.value }}</strong>
        </t-card>
      </section>

      <t-card :bordered="false" :title="$t('operations.ratingDistribution')">
        <div v-for="item in distribution" :key="item.rating" class="rating-bar">
          <span class="rating-bar__label">{{ item.rating }} ★</span>
          <div class="rating-bar__track">
            <div class="rating-bar__fill" :style="{ width: ratingPercent(item.count) }" />
          </div>
          <span class="rating-bar__count">{{ item.count }}</span>
        </div>
      </t-card>

      <t-card :bordered="false" :title="$t('operations.negativeTickets')">
        <t-alert v-if="!negativeTickets.length" theme="info" :message="$t('operations.noNegative')" />

        <t-table v-else row-key="id" :data="negativeTickets" :columns="negativeColumns">
          <template #rating="{ row }">
            <t-tag :theme="row.rating <= 2 ? 'danger' : 'warning'" variant="light">{{ row.rating }} ★</t-tag>
          </template>
        </t-table>
      </t-card>
    </template>

    <!-- ── 客户关怀 ── -->
    <template v-if="activeTab === 'care'">
      <t-card :bordered="false" :loading="careLoading">
        <div class="operations-head">
          <div>
            <h2 class="operations-head__title">{{ $t('operations.careTitle') }}</h2>
            <p class="operations-head__desc">{{ $t('operations.careDesc') }}</p>
          </div>
          <t-button theme="primary" variant="outline" :loading="careRunning" @click="runCare">
            {{ $t('operations.runNow') }}
          </t-button>
        </div>

        <t-form label-align="top" class="care-form">
          <t-form-item>
            <t-checkbox v-model="careForm.enabled">{{ $t('operations.careEnabled') }}</t-checkbox>
          </t-form-item>

          <t-divider align="left">{{ $t('operations.sceneExpiring') }}</t-divider>
          <t-form-item>
            <t-checkbox v-model="careForm.expiring_enabled">{{ $t('operations.enable') }}</t-checkbox>
          </t-form-item>
          <t-form-item :label="$t('operations.expiringDays')">
            <t-input-number v-model="careForm.expiring_days" :min="1" :max="90" />
          </t-form-item>

          <t-divider align="left">{{ $t('operations.sceneLowBalance') }}</t-divider>
          <t-form-item>
            <t-checkbox v-model="careForm.low_balance_enabled">{{ $t('operations.enable') }}</t-checkbox>
          </t-form-item>
          <t-form-item :label="$t('operations.lowBalanceThreshold')">
            <t-input v-model="careForm.low_balance_threshold" />
          </t-form-item>

          <t-divider align="left">{{ $t('operations.sceneInactive') }}</t-divider>
          <t-form-item>
            <t-checkbox v-model="careForm.inactive_enabled">{{ $t('operations.enable') }}</t-checkbox>
          </t-form-item>
          <t-form-item :label="$t('operations.inactiveDays')">
            <t-input-number v-model="careForm.inactive_days" :min="7" :max="365" />
          </t-form-item>
          <t-form-item :label="$t('operations.churnDays')">
            <t-input-number v-model="careForm.churn_days" :min="30" :max="730" />
            <p class="form-hint">{{ $t('operations.churnDaysHint') }}</p>
          </t-form-item>

          <t-form-item :label="$t('operations.dedupeDays')">
            <t-input-number v-model="careForm.dedupe_days" :min="1" :max="90" />
          </t-form-item>

          <t-form-item>
            <t-button theme="primary" :loading="careSaving" :disabled="!careLoaded" @click="saveCare">{{
              $t('common.save')
            }}</t-button>
          </t-form-item>
        </t-form>
      </t-card>
    </template>

    <!-- ── 站内信群发 ── -->
    <template v-if="activeTab === 'broadcast'">
      <t-card :bordered="false">
        <div class="operations-head">
          <div>
            <h2 class="operations-head__title">{{ $t('operations.broadcastTitle') }}</h2>
            <p class="operations-head__desc">{{ $t('operations.broadcastDesc') }}</p>
          </div>
          <t-button theme="primary" variant="outline" @click="openBroadcastDialog">
            {{ $t('operations.newBroadcast') }}
          </t-button>
        </div>

        <t-alert v-if="!broadcasts.length" theme="info" :message="$t('operations.noBroadcasts')" />

        <t-table v-else row-key="id" :data="broadcasts" :columns="broadcastColumns">
          <template #status="{ row }">
            <t-tag
              :theme="row.status === 'done' ? 'success' : row.status === 'failed' ? 'danger' : 'warning'"
              variant="light"
            >
              {{ row.status_label }}
            </t-tag>
          </template>
          <template #progress="{ row }">
            {{ row.sent_count }} / {{ row.target_count }}
            <span v-if="row.failed_count > 0" class="broadcast-failed">（{{ row.failed_count }} 失败）</span>
          </template>
        </t-table>
      </t-card>
    </template>

    <!-- 群发对话框 -->
    <t-dialog
      v-model:visible="broadcastDialogVisible"
      :header="$t('operations.newBroadcast')"
      :confirm-btn="{ content: $t('operations.sendAction'), loading: sending }"
      width="680px"
      @confirm="sendBroadcast"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('operations.fieldTitle')" required>
          <t-input v-model="broadcastForm.title" :maxlength="200" />
        </t-form-item>
        <t-form-item :label="$t('operations.fieldContent')" required>
          <t-textarea v-model="broadcastForm.content" :autosize="{ minRows: 5, maxRows: 10 }" />
        </t-form-item>

        <t-form-item :label="$t('operations.fieldFilters')">
          <t-space direction="vertical" class="broadcast-filters">
            <t-select v-model="broadcastForm.filters.status" clearable :placeholder="$t('operations.filterStatus')">
              <t-option :value="1" :label="$t('operations.statusNormal')" />
              <t-option :value="0" :label="$t('operations.statusDisabled')" />
            </t-select>
            <t-select v-model="broadcastForm.filters.verified" clearable :placeholder="$t('operations.filterVerified')">
              <t-option :value="2" :label="$t('operations.verifiedYes')" />
              <t-option :value="0" :label="$t('operations.verifiedNo')" />
            </t-select>
          </t-space>
        </t-form-item>

        <t-form-item>
          <t-checkbox v-model="broadcastForm.marketing">{{ $t('operations.marketingFlag') }}</t-checkbox>
          <p class="form-hint">{{ $t('operations.marketingHint') }}</p>
        </t-form-item>

        <t-alert
          v-if="previewCount !== null"
          theme="info"
          :message="$t('operations.previewCount', { count: previewCount })"
        />
      </t-form>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

import type {
  BroadcastBatchRecord,
  CustomerCareConfig,
  NegativeTicketRecord,
  SatisfactionSummary,
} from '@/api/admin/operations';
import operationsApi from '@/api/admin/operations';
import { AdminPermissions, hasPermissionInList } from '@/constants/permissions';
import { useUserStore } from '@/store';

defineOptions({ name: 'AdminOperations' });

const { t } = useI18n();

// 关怀与群发接口要求 settings.manage，满意度只要求 ticket.list。
// 按权限裁剪 tab：只有 ticket.list 的角色不该看到点了会被拒的按钮。
const userStore = useUserStore();
const canManageSettings = computed(() =>
  hasPermissionInList(userStore.userInfo?.permissions || [], AdminPermissions.SETTINGS_MANAGE),
);

const activeTab = ref<'satisfaction' | 'care' | 'broadcast'>('satisfaction');

// ── 满意度 ──
const satisfactionLoading = ref(false);
const satisfaction = ref<SatisfactionSummary>({ total: 0, average: 0, positive_rate: 0, distribution: [] });
const negativeTickets = ref<NegativeTicketRecord[]>([]);

const satisfactionCards = computed(() => [
  { key: 'total', label: t('operations.metricTotal'), value: String(satisfaction.value.total) },
  { key: 'average', label: t('operations.metricAverage'), value: satisfaction.value.average.toFixed(2) },
  { key: 'positive', label: t('operations.metricPositive'), value: `${satisfaction.value.positive_rate}%` },
]);

const distribution = computed(() => satisfaction.value.distribution ?? []);

const negativeColumns = computed(() => [
  { colKey: 'subject', title: t('operations.colSubject'), ellipsis: true },
  { colKey: 'rating', title: t('operations.colRating'), width: 90 },
  { colKey: 'comment', title: t('operations.colComment'), ellipsis: true },
  { colKey: 'rated_at', title: t('operations.colRatedAt'), width: 170 },
]);

// ── 客户关怀 ──
const careLoading = ref(false);
const careSaving = ref(false);
/** 配置是否已成功读取；为 false 时禁止保存，避免默认值覆盖线上配置 */
const careLoaded = ref(false);
const careRunning = ref(false);
const careForm = reactive<CustomerCareConfig>({
  enabled: false,
  expiring_enabled: true,
  expiring_days: 7,
  low_balance_enabled: true,
  low_balance_threshold: '50.00',
  inactive_enabled: false,
  inactive_days: 30,
  churn_days: 180,
  dedupe_days: 7,
});

// ── 群发 ──
const broadcasts = ref<BroadcastBatchRecord[]>([]);
const broadcastDialogVisible = ref(false);
const sending = ref(false);
const previewCount = ref<number | null>(null);
const broadcastForm = reactive({
  title: '',
  content: '',
  marketing: false,
  filters: { status: undefined as number | undefined, verified: undefined as number | undefined },
});

const broadcastColumns = computed(() => [
  { colKey: 'title', title: t('operations.fieldTitle'), ellipsis: true },
  { colKey: 'status', title: t('operations.colStatus'), width: 110 },
  { colKey: 'progress', title: t('operations.colProgress'), width: 160 },
  { colKey: 'created_at', title: t('operations.colCreatedAt'), width: 170 },
]);

function ratingPercent(count: number): string {
  const max = Math.max(...distribution.value.map((item) => item.count), 1);

  return `${Math.round((count / max) * 100)}%`;
}

async function loadSatisfaction(): Promise<void> {
  satisfactionLoading.value = true;
  try {
    const [summary, negative] = await Promise.all([
      operationsApi.satisfactionSummary(),
      operationsApi.negativeTickets({ page: 1, page_size: 20 }),
    ]);
    satisfaction.value = summary;
    negativeTickets.value = negative.list ?? [];
  } catch {
    // 拦截器已提示
  } finally {
    satisfactionLoading.value = false;
  }
}

async function loadCare(): Promise<void> {
  careLoading.value = true;
  try {
    const config = await operationsApi.customerCareConfig();
    Object.assign(careForm, config);
    // 只有真正读到配置才允许保存。否则 careForm 还是默认值，
    // 用户点保存会把「启用」等默认值写回去，覆盖线上真实配置。
    careLoaded.value = true;
  } catch {
    careLoaded.value = false;
    // 拦截器已提示
  } finally {
    careLoading.value = false;
  }
}

async function saveCare(): Promise<void> {
  if (!careLoaded.value) {
    MessagePlugin.warning(t('operations.careLoadRequired'));
    return;
  }

  careSaving.value = true;
  try {
    await operationsApi.saveCustomerCareConfig({ ...careForm });
    MessagePlugin.success(t('operations.careSaved'));
  } catch {
    // 拦截器已提示
  } finally {
    careSaving.value = false;
  }
}

async function runCare(): Promise<void> {
  careRunning.value = true;
  try {
    const result = await operationsApi.runCustomerCare();
    const summary = result.summary ?? {};

    // 业务开关关着时后端返回 status=disabled 且没有计数。
    // 直接展示「0 人」会让运营以为「跑了但没人符合条件」，
    // 实际是压根没跑。
    if (summary.status === 'disabled') {
      MessagePlugin.warning(t('operations.careRunDisabled'));
      return;
    }

    MessagePlugin.success(
      t('operations.careRunResult', {
        expiring: summary.expiring ?? 0,
        lowBalance: summary.low_balance ?? 0,
        inactive: summary.inactive ?? 0,
      }),
    );
  } catch {
    // 拦截器已提示
  } finally {
    careRunning.value = false;
  }
}

async function loadBroadcasts(): Promise<void> {
  try {
    const response = await operationsApi.broadcastList({ page: 1, page_size: 20 });
    broadcasts.value = response.list ?? [];
  } catch {
    broadcasts.value = [];
  }
}

function openBroadcastDialog(): void {
  broadcastForm.title = '';
  broadcastForm.content = '';
  broadcastForm.marketing = false;
  broadcastForm.filters = { status: undefined, verified: undefined };
  previewCount.value = null;
  broadcastDialogVisible.value = true;
}

async function sendBroadcast(): Promise<void> {
  if (!broadcastForm.title.trim() || !broadcastForm.content.trim()) {
    MessagePlugin.warning(t('operations.fieldContent'));
    return;
  }

  sending.value = true;
  try {
    const result = await operationsApi.sendBroadcast({
      title: broadcastForm.title.trim(),
      content: broadcastForm.content.trim(),
      marketing: broadcastForm.marketing,
      filters: broadcastForm.filters,
    });
    MessagePlugin.success(t('operations.sendResult', { sent: result.sent_count, total: result.target_count }));
    broadcastDialogVisible.value = false;
    await loadBroadcasts();
  } catch {
    // 拦截器已提示
  } finally {
    sending.value = false;
  }
}

// 筛选条件变化时实时预览影响人数：发送前必须让人知道会发给多少人
//
// 用请求序号丢弃过期响应：先请求「停用用户 1 人」再切到「正常用户 100 人」时，
// 若前者后返回会把 1 写进 previewCount，而实际发送用的是新筛选（100 人）。
// 预览与真实发送人数不一致，是群发里最危险的一类误导。
let previewSeq = 0;

watch(
  () => [broadcastForm.filters.status, broadcastForm.filters.verified],
  async () => {
    if (!broadcastDialogVisible.value) return;

    const seq = ++previewSeq;

    try {
      const response = await operationsApi.broadcastPreview({ ...broadcastForm.filters });
      // 只接受最后一次请求的结果
      if (seq === previewSeq) {
        previewCount.value = response.count;
      }
    } catch {
      // 失败分支同样要校验序号，否则旧请求的失败会清空新预览
      if (seq === previewSeq) {
        previewCount.value = null;
      }
    }
  },
);

onMounted(async () => {
  // 无 settings.manage 的角色不请求关怀与群发接口：
  // 后端会 403，白白让页面进错误态。
  const tasks = [loadSatisfaction()];
  if (canManageSettings.value) {
    tasks.push(loadCare(), loadBroadcasts());
  }
  await Promise.all(tasks);
});
</script>
