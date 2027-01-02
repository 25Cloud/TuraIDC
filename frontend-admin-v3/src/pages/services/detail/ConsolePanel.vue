<template>
  <div class="service-console admin-console">
    <t-loading :loading="detailLoading" size="small">
      <service-header-panel
        :user-id="props.userId"
        :display-name="displayName"
        :product-text="fieldValue(productText)"
        :refunded-text="$t('services.console.refunded')"
        :spec-chips="specChips"
      >
        <template #badges>
          <t-tag v-if="detail.console_mode === 'nat'" variant="outline">NAT</t-tag>
        </template>
      </service-header-panel>

      <t-alert
        v-if="detail.upstream?.remote_error"
        theme="warning"
        class="console-header-alert"
        :message="String(detail.upstream.remote_error)"
      />

      <t-card class="console-actions-card" :bordered="false">
        <div class="console-header-body">
          <div class="console-header-main">
            <div class="drawer-actions">
              <t-button
                v-if="canPowerOn"
                theme="success"
                size="small"
                :loading="actionLoading"
                @click="handlePowerAction('on')"
                >{{ $t('services.console.powerOn') }}</t-button
              >
              <t-button
                v-if="canPowerOff"
                theme="danger"
                variant="outline"
                size="small"
                :loading="actionLoading"
                @click="handlePowerAction('off')"
                >{{ $t('services.console.powerOff') }}</t-button
              >
              <t-button
                v-if="canReboot"
                theme="warning"
                variant="outline"
                size="small"
                :loading="actionLoading"
                @click="handlePowerAction('reboot')"
                >{{ $t('services.console.reboot') }}</t-button
              >
              <t-button
                theme="default"
                size="small"
                :disabled="!canSyncStatus"
                :loading="statusSyncing"
                @click="handleSyncStatus"
                >{{ $t('services.console.syncInfo') }}</t-button
              >
              <t-button
                v-if="detail.actions?.reinstall"
                theme="default"
                size="small"
                :loading="actionLoading"
                @click="openReinstallDialog"
                >{{ $t('services.console.reinstallOs') }}</t-button
              >
              <!-- 改配：与重装/救援同一套「能对上游下控制指令」判定（actions.reinstall = canExecuteConsoleActions） -->
              <t-button v-if="canChangeHostConfig" theme="default" size="small" @click="hostConfigVisible = true">{{
                $t('services.hostConfig.entry')
              }}</t-button>
              <!-- 修改商品：本地改绑，只要求当前详情有商品 ID，不依赖上游能力 -->
              <t-button v-if="canChangeProduct" theme="default" size="small" @click="productDialogVisible = true">{{
                $t('services.console.changeProduct')
              }}</t-button>
              <t-button
                v-if="canSuspendService"
                theme="warning"
                size="small"
                :loading="adminActionLoading === 'suspend'"
                @click="openSuspendDialog"
                >{{ $t('services.console.suspend') }}</t-button
              >
              <t-button
                v-if="canUnsuspendService"
                theme="success"
                variant="outline"
                size="small"
                :loading="adminActionLoading === 'unsuspend'"
                @click="handleUnsuspendService"
                >{{ $t('services.console.unsuspend') }}</t-button
              >
              <t-button
                v-if="canRenewService"
                theme="primary"
                variant="outline"
                size="small"
                @click="openRenewDialog"
                >{{ $t('services.console.renew') }}</t-button
              >
              <t-button
                theme="default"
                size="small"
                :disabled="!detail.actions?.password_reset"
                @click="openPasswordDialog"
                >{{ $t('services.console.resetPassword') }}</t-button
              >
              <t-button theme="default" size="small" @click="openServiceUpstreamDialog">{{
                $t('services.console.upstreamBind')
              }}</t-button>
              <t-button theme="default" size="small" @click="openServicePricingDialog">{{
                $t('services.console.adjustPrice')
              }}</t-button>
              <t-button theme="default" size="small" @click="openNameDialog">{{
                $t('services.console.rename')
              }}</t-button>
              <t-button
                v-if="detail.actions?.upstream_provision"
                theme="primary"
                size="small"
                :loading="adminActionLoading === 'upstream-provision'"
                @click="openUpstreamProvisionDialog"
                >{{ $t('services.console.upstreamProvision') }}</t-button
              >
              <t-button
                v-if="canRefundService"
                theme="danger"
                size="small"
                :loading="adminActionLoading === 'refund'"
                @click="openServiceRefundDialog"
                >{{ $t('services.console.refund') }}</t-button
              >
            </div>
          </div>
        </div>
      </t-card>
    </t-loading>

    <console-alerts />

    <t-tabs v-model="activeTabModel" theme="normal" class="console-tabs">
      <t-tab-panel v-for="nav in consoleNavItems" :key="nav.key" :value="nav.key" :label="nav.label">
        <component :is="resolveConsoleTabComponent(nav.key)" />
      </t-tab-panel>
    </t-tabs>

    <console-dialogs />

    <t-dialog
      v-model:visible="upstreamProvisionVisible"
      :header="$t('services.console.upstreamProvision')"
      width="480px"
      :confirm-btn="{
        content: $t('services.console.upstreamProvisionConfirm'),
        theme: 'primary',
        loading: adminActionLoading === 'upstream-provision',
      }"
      @cancel="upstreamProvisionVisible = false"
      @confirm="handleUpstreamProvision"
    >
      <div class="upstream-provision">
        <p class="upstream-provision__hint">{{ $t('services.console.upstreamProvisionHint') }}</p>
        <t-checkbox v-model="upstreamProvisionForm.force">{{
          $t('services.console.upstreamProvisionForce')
        }}</t-checkbox>
        <t-input
          v-model="upstreamProvisionForm.remark"
          :placeholder="$t('services.console.upstreamProvisionRemark')"
          :maxlength="200"
        />
      </div>
    </t-dialog>

    <t-dialog
      v-model:visible="serviceUpstreamVisible"
      :header="$t('services.console.upstreamBind')"
      width="520px"
      :confirm-btn="{ content: $t('services.console.save'), loading: serviceUpstreamSubmitting }"
      @cancel="serviceUpstreamVisible = false"
      @confirm="submitServiceUpstream"
    >
      <t-form ref="serviceUpstreamFormRef" :data="serviceUpstreamForm" :rules="serviceUpstreamRules" label-align="top">
        <t-form-item :label="$t('services.console.upstreamInterface')" name="supplier_id">
          <t-select
            v-model="serviceUpstreamForm.supplier_id"
            clearable
            filterable
            :loading="serviceUpstreamLoading"
            :placeholder="$t('services.console.selectUpstreamPlaceholder')"
          >
            <t-option v-for="item in serviceUpstreamOptions" :key="item.id" :label="item.label" :value="item.id" />
          </t-select>
        </t-form-item>
        <t-form-item :label="$t('services.console.upstreamInstanceId')" name="upstream_host_id">
          <t-input-number v-model="serviceUpstreamForm.upstream_host_id" :min="1" style="width: 100%" />
        </t-form-item>
      </t-form>
    </t-dialog>

    <t-dialog
      v-model:visible="servicePricingVisible"
      :header="$t('services.console.adjustPriceTitle')"
      width="620px"
      :confirm-btn="{ content: $t('services.console.save'), loading: servicePricingSubmitting }"
      @cancel="servicePricingVisible = false"
      @confirm="submitServicePricing"
    >
      <t-form ref="servicePricingFormRef" :data="servicePricingForm" :rules="servicePricingRules" label-align="top">
        <t-form-item :label="$t('services.console.purchasePrice')" name="amount">
          <t-input-number v-model="servicePricingForm.amount" :min="0" :decimal-places="2" style="width: 100%" />
        </t-form-item>
        <div v-if="servicePricingEntries.length" class="pricing-list">
          <div v-for="item in servicePricingEntries" :key="item.cycle" class="pricing-row">
            <div>
              <strong>{{ item.label }}</strong>
              <span
                >{{ $t('services.console.basePrice')
                }}{{ item.base_amount ? formatMoney(item.base_amount) : $t('services.console.notConfigured') }}</span
              >
            </div>
            <t-switch v-model="servicePricingForm.locked_pricing[item.cycle].enabled" />
            <t-input-number
              v-model="servicePricingForm.locked_pricing[item.cycle].manual_amount"
              :min="0"
              :decimal-places="2"
              :placeholder="$t('services.console.manualPrice')"
            />
          </div>
          <t-checkbox v-model="servicePricingForm.clear_locked_pricing">{{
            $t('services.console.restoreDefaultRenewPrice')
          }}</t-checkbox>
        </div>
      </t-form>
    </t-dialog>

    <t-dialog
      v-model:visible="serviceRefundVisible"
      :header="$t('services.console.serviceRefund')"
      width="500px"
      :confirm-btn="{
        content: $t('services.console.confirmRefund'),
        theme: 'danger',
        loading: adminActionLoading === 'refund',
      }"
      @cancel="serviceRefundVisible = false"
      @confirm="handleServiceRefund"
    >
      <t-alert theme="warning" :message="$t('services.console.refundTip')" />
      <t-form
        ref="serviceRefundFormRef"
        :data="serviceRefundForm"
        :rules="refundRules"
        label-align="top"
        class="dialog-form"
      >
        <t-form-item :label="$t('services.console.refundAmount')">
          <t-input :value="formatMoney(serviceRefundAmount)" disabled />
        </t-form-item>
        <t-form-item :label="$t('services.console.refundMethod')" name="refund_method">
          <t-radio-group v-model="serviceRefundForm.refund_method">
            <t-radio value="balance">{{ $t('services.console.refundToBalance') }}</t-radio>
            <t-radio value="original" :disabled="!canOriginalServiceRefund">{{
              $t('services.console.refundToOriginal')
            }}</t-radio>
          </t-radio-group>
        </t-form-item>
        <t-form-item :label="$t('services.console.refundReason')" name="remark">
          <t-textarea
            v-model="serviceRefundForm.remark"
            :maxlength="200"
            :placeholder="$t('services.console.refundReasonPlaceholder')"
          />
        </t-form-item>
      </t-form>
    </t-dialog>

    <host-config-dialog
      v-model:visible="hostConfigVisible"
      :user-id="props.userId"
      :service-id="Number(detail.id || 0)"
      @success="handleHostConfigSuccess"
    />

    <service-product-dialog
      v-model:visible="productDialogVisible"
      :user-id="props.userId"
      :service-id="Number(detail.id || 0)"
      :service="detail"
      @success="handleProductChangeSuccess"
    />

    <t-dialog
      v-model:visible="suspendVisible"
      :header="$t('services.console.suspendInstance')"
      width="420px"
      :confirm-btn="{
        content: $t('services.console.confirmSuspend'),
        theme: 'warning',
        loading: adminActionLoading === 'suspend',
      }"
      @cancel="suspendVisible = false"
      @confirm="handleSuspendService"
    >
      <t-alert theme="warning" :message="$t('services.console.suspendTip')" class="dialog-alert" />
      <t-form label-align="top">
        <t-form-item :label="$t('services.console.suspendReason')">
          <t-textarea
            v-model="suspendReason"
            :maxlength="255"
            :placeholder="$t('services.console.suspendReasonPlaceholder')"
          />
        </t-form-item>
      </t-form>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import './console/styles.less';

import { billingCycleLabel as billingCycleLabelOf } from '@shared/billingCycle';
import type { FormInstanceFunctions, FormRule } from 'tdesign-vue-next';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import { computed, reactive, ref } from 'vue';

import { supplierApi } from '@/api/supplier';
import { userApi } from '@/api/user';
import { t } from '@/locales';
import { fieldValue, formatMoney } from '@/utils/format';
import { required } from '@/utils/formRules';
import { isSlowResponseError } from '@/utils/request';
import { errorMessage } from '@/utils/userMessage';

import HostConfigDialog from './components/HostConfigDialog.vue';
import ServiceHeaderPanel from './components/ServiceHeaderPanel.vue';
import ServiceProductDialog from './components/ServiceProductDialog.vue';
import ConsoleAlerts from './console/ConsoleAlerts.vue';
import ConsoleDialogs from './console/ConsoleDialogs.vue';
import { provideServiceConsoleContext } from './console/context';
import { resolveConsoleNavItems, resolveConsoleTabComponent } from './console/registry';
import { useServiceConsole } from './console/useServiceConsole';

defineOptions({ name: 'AdminServiceConsolePanel' });

const props = defineProps<{ userId: string }>();

type Row = Record<string, any>;

const serviceConsole = useServiceConsole(props.userId);
provideServiceConsoleContext(serviceConsole);

const {
  detail,
  detailLoading,
  statusSyncing,
  actionLoading,
  activeTab,
  availableTabs,
  consoleAreaLabels,
  canSyncStatus,
  handleSyncStatus,
  handlePowerAction,
  openRenewDialog,
  openReinstallDialog,
  openPasswordDialog,
  openNameDialog,
  loadDetailBase,
  startBindSyncPolling,
} = serviceConsole;

const activeTabModel = computed({
  get: () => activeTab.value,
  set: (value: string) => {
    activeTab.value = value;
  },
});

const consoleNavItems = computed(() => resolveConsoleNavItems(availableTabs.value, consoleAreaLabels.value));

const detailRow = computed(() => detail.value as unknown as Row);
const displayName = computed(() => {
  const d = detailRow.value;
  return (
    d.custom_service_name ||
    d.name ||
    d.product_display_name ||
    d.product_full_path ||
    d.product?.display_name ||
    d.domain ||
    t('services.console.serviceLabel', { id: detail.value.id })
  );
});
const productText = computed(
  () => detailRow.value.product_display_name || detailRow.value.product_full_path || detail.value.product?.display_name,
);
const specChips = computed(() =>
  (Array.isArray(detail.value.specs) ? detail.value.specs : []).map((item) => ({
    label: String(item.label || item.name || '-'),
    value: String(item.value ?? '-'),
  })),
);
const canPowerOn = computed(() => {
  const available = detail.value.actions?.available || [];
  return Array.isArray(available) && available.includes('power:on') && detail.value.runtime?.power_state !== 'running';
});
const canPowerOff = computed(() => {
  const available = detail.value.actions?.available || [];
  return Array.isArray(available) && available.includes('power:off') && detail.value.runtime?.power_state === 'running';
});
const canReboot = computed(() => {
  const available = detail.value.actions?.available || [];
  return (
    Array.isArray(available) && available.includes('power:reboot') && detail.value.runtime?.power_state === 'running'
  );
});
const canSuspendService = computed(
  () => Number(detail.value.status) === 1 && Number(detail.value.upstream?.host_id || 0) > 0,
);
const canUnsuspendService = computed(
  () => Number(detail.value.status) === 2 && Number(detail.value.upstream?.host_id || 0) > 0,
);
const canRenewService = computed(() => ![0, 4, 5, 6].includes(Number(detail.value.status)));
const canRefundService = computed(() => {
  const status = Number(detail.value.status);
  if ([0, 5, 6].includes(status)) return false;
  const available = detail.value.actions?.available;
  return !Array.isArray(available) || available.includes('refund');
});

/**
 * 改配入口的显隐：沿用「能对上游下控制指令」这一档判定。
 *
 * 后端 `ServiceTransformService::buildConsoleActions()` 里 `reinstall` / `rescue` 都取自
 * `canExecuteConsoleActions`（服务由可控上游提供 + 状态允许 + 上游运行态正常，面板型产品一律 false），
 * 改配同样只在服务可控上游时才有意义，所以直接复用同一个 flag，不新增判断字段。
 */
const canChangeHostConfig = computed(() => Boolean(detail.value.actions?.reinstall));

/**
 * 修改商品入口的显隐：本地改绑只依赖当前实例的商品 ID，
 * 不跟上流能力挂钩——上游不可用时也要能改绑商品归属。
 */
const canChangeProduct = computed(() => Number(detail.value.product?.id || 0) > 0);

// ==================== 管理端专属操作 ====================
const adminActionLoading = ref('');

// 实例改配：上游规格变了就重拉一次控制台详情（复用既有 loadDetailBase，不另建拉取链路）
const hostConfigVisible = ref(false);

async function handleHostConfigSuccess() {
  await loadDetailBase();
}

const productDialogVisible = ref(false);

// 修改商品成功后重新拉取详情：商品展示名、金额与续费周期都由后端按新商品重算
async function handleProductChangeSuccess() {
  await loadDetailBase();
}

const upstreamProvisionVisible = ref(false);
const upstreamProvisionForm = reactive({ force: false, remark: '' });

const serviceUpstreamVisible = ref(false);
const serviceUpstreamLoading = ref(false);
const serviceUpstreamSubmitting = ref(false);
const serviceUpstreamFormRef = ref<FormInstanceFunctions>();
const serviceUpstreamForm = reactive({
  supplier_id: undefined as number | undefined,
  upstream_host_id: undefined as number | undefined,
});
const serviceUpstreamOptions = ref<Array<{ id: number; label: string }>>([]);
const serviceUpstreamRules: Record<string, FormRule[]> = {
  supplier_id: [
    { validator: validateUpstreamPair, message: t('services.cdnConsole.upstreamInstanceIdRequired'), type: 'error' },
  ],
  upstream_host_id: [
    { validator: validateUpstreamPair, message: t('services.cdnConsole.upstreamInterfaceRequired'), type: 'error' },
  ],
};

const servicePricingVisible = ref(false);
const servicePricingSubmitting = ref(false);
const servicePricingFormRef = ref<FormInstanceFunctions>();
const servicePricingForm = reactive({
  amount: 0,
  locked_pricing: {} as Record<
    string,
    { enabled: boolean; base_amount?: number | string | null; manual_amount?: number | null | '' }
  >,
  clear_locked_pricing: false,
});
const servicePricingRules: Record<string, FormRule[]> = {
  amount: [required(t('services.console.purchasePriceRequired'))],
};
const servicePricingEntries = computed(() =>
  Object.entries(servicePricingForm.locked_pricing || {}).map(([cycle, item]) => ({
    cycle,
    label: billingCycleLabel(cycle),
    base_amount: item?.base_amount || null,
  })),
);

const serviceRefundVisible = ref(false);
const serviceRefundFormRef = ref<FormInstanceFunctions>();
const serviceRefundForm = reactive({ refund_method: 'balance' as 'balance' | 'original', remark: '' });
const refundRules: Record<string, FormRule[]> = {
  refund_method: [required(t('services.console.refundMethodRequired'))],
  remark: [required(t('services.console.refundReasonRequired'))],
};
const canOriginalServiceRefund = computed(() => (detailRow.value.refund as Row | undefined)?.can_original !== false);
const serviceRefundAmount = computed(
  () =>
    (detailRow.value.refund as Row | undefined)?.amount ??
    detail.value.amount ??
    (detailRow.value.order as Row | undefined)?.amount ??
    0,
);

const suspendVisible = ref(false);
const suspendReason = ref('');

function openUpstreamProvisionDialog() {
  upstreamProvisionForm.force = false;
  upstreamProvisionForm.remark = '';
  upstreamProvisionVisible.value = true;
}

async function handleUpstreamProvision() {
  adminActionLoading.value = 'upstream-provision';
  try {
    await userApi.provisionUpstreamService(props.userId, detail.value.id, {
      force: upstreamProvisionForm.force,
      remark: upstreamProvisionForm.remark || undefined,
    });
    MessagePlugin.success(t('services.console.upstreamProvisionSuccess'));
    upstreamProvisionVisible.value = false;
    await loadDetailBase();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('services.console.upstreamProvisionFailed')));
  } finally {
    adminActionLoading.value = '';
  }
}

async function openServiceUpstreamDialog() {
  await loadServiceUpstreamOptions();
  serviceUpstreamForm.supplier_id = Number((detail.value.upstream as Row | undefined)?.supplier_id || 0) || undefined;
  serviceUpstreamForm.upstream_host_id = Number(detail.value.upstream?.host_id || 0) || undefined;
  serviceUpstreamVisible.value = true;
  serviceUpstreamFormRef.value?.clearValidate?.();
}

async function loadServiceUpstreamOptions() {
  if (serviceUpstreamOptions.value.length) return;
  serviceUpstreamLoading.value = true;
  try {
    const response = await supplierApi.list({ status: 1, page: 1, page_size: 100 });
    serviceUpstreamOptions.value = (Array.isArray(response.list) ? response.list : [])
      .map((item: Row) => {
        const id = Number(item.id || 0);
        const upstreamBinding =
          item.upstream_binding && typeof item.upstream_binding === 'object' ? (item.upstream_binding as Row) : {};
        const type = item.provider_label || upstreamBinding.provider_key || t('services.console.upstreamFallback');
        return { id, label: `${item.name || `接口 #${item.id}`} · ${type}` };
      })
      .filter((item) => item.id > 0);
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('services.console.loadUpstreamFailed')));
  } finally {
    serviceUpstreamLoading.value = false;
  }
}

async function submitServiceUpstream() {
  const result = await serviceUpstreamFormRef.value?.validate?.();
  if (!isValidationPass(result)) return;
  serviceUpstreamSubmitting.value = true;
  try {
    await userApi.updateServiceMeta(props.userId, detail.value.id, {
      supplier_id: serviceUpstreamForm.supplier_id ? Number(serviceUpstreamForm.supplier_id) : null,
      upstream_host_id: serviceUpstreamForm.upstream_host_id ? Number(serviceUpstreamForm.upstream_host_id) : null,
    });
    serviceUpstreamVisible.value = false;
    // 上游派生字段要等后台同步任务回填，此刻还没到，先提示「正在同步」
    MessagePlugin.info(t('services.console.upstreamBindSyncing'));
    await loadDetailBase();
    // 上游数据由后台同步任务回填（队列每分钟消费一次），这里轮询等它回来
    startBindSyncPolling();
  } catch (error) {
    if (isSlowResponseError(error)) {
      // 上游响应过慢：绑定请求已提交、后台仍在处理，用中性提示代替红色失败
      MessagePlugin.info(t('services.console.upstreamBindPending'));
    } else {
      MessagePlugin.error(errorMessage(error, t('services.console.updateUpstreamFailed')));
    }
  } finally {
    serviceUpstreamSubmitting.value = false;
  }
}

function openServicePricingDialog() {
  servicePricingForm.amount = toNumber(detail.value.amount);
  servicePricingForm.locked_pricing = createLockedPricingForm(detailRow.value);
  servicePricingForm.clear_locked_pricing = false;
  servicePricingVisible.value = true;
  servicePricingFormRef.value?.clearValidate?.();
}

async function submitServicePricing() {
  const result = await servicePricingFormRef.value?.validate?.();
  if (!isValidationPass(result)) return;
  const payload: Row = { amount: toNumber(servicePricingForm.amount) };
  if (servicePricingForm.clear_locked_pricing) {
    payload.clear_locked_pricing = true;
  } else {
    payload.locked_pricing = Object.entries(servicePricingForm.locked_pricing).reduce(
      (resultMap, [cycle, item]) => {
        resultMap[cycle] = {
          enabled: Boolean(item.enabled),
          manual_amount:
            item.manual_amount === '' || item.manual_amount === null || item.manual_amount === undefined
              ? null
              : toNumber(item.manual_amount),
        };
        return resultMap;
      },
      {} as Record<string, { enabled: boolean; manual_amount: number | null }>,
    );
  }
  servicePricingSubmitting.value = true;
  try {
    await userApi.updateServiceMeta(props.userId, detail.value.id, payload);
    servicePricingVisible.value = false;
    MessagePlugin.success(t('services.cdnConsole.priceUpdated'));
    await loadDetailBase();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('services.console.updatePriceFailed')));
  } finally {
    servicePricingSubmitting.value = false;
  }
}

function openServiceRefundDialog() {
  serviceRefundForm.refund_method = 'balance';
  serviceRefundForm.remark = '';
  serviceRefundVisible.value = true;
  serviceRefundFormRef.value?.clearValidate?.();
}

async function handleServiceRefund() {
  const result = await serviceRefundFormRef.value?.validate?.();
  if (!isValidationPass(result)) return;
  adminActionLoading.value = 'refund';
  try {
    const response = await userApi.refundService(props.userId, detail.value.id, {
      refund_method: serviceRefundForm.refund_method,
      amount: serviceRefundAmount.value,
      remark: serviceRefundForm.remark,
    });
    MessagePlugin.success(response.message || t('services.console.refundSuccess'));
    serviceRefundVisible.value = false;
    await loadDetailBase();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('services.console.refundFailed')));
  } finally {
    adminActionLoading.value = '';
  }
}

function openSuspendDialog() {
  suspendReason.value = '';
  suspendVisible.value = true;
}

async function handleSuspendService() {
  adminActionLoading.value = 'suspend';
  try {
    const response = await userApi.serviceSuspend(props.userId, detail.value.id, {
      reason: suspendReason.value,
    });
    MessagePlugin.success(response.message || t('services.console.instanceSuspended'));
    suspendVisible.value = false;
    await loadDetailBase();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('services.console.suspendFailed')));
  } finally {
    adminActionLoading.value = '';
  }
}

function handleUnsuspendService() {
  const dialog = DialogPlugin.confirm({
    header: t('services.console.resumeConfirmTitle'),
    body: t('services.console.resumeConfirmBody'),
    confirmBtn: t('services.cdnConsole.confirmUnbind'),
    theme: 'warning',
    async onConfirm() {
      adminActionLoading.value = 'unsuspend';
      try {
        const response = await userApi.serviceUnsuspend(props.userId, detail.value.id);
        MessagePlugin.success(response.message || t('services.console.instanceResumed'));
        dialog.hide();
        await loadDetailBase();
      } catch (error) {
        MessagePlugin.error(errorMessage(error, t('services.console.resumeFailed')));
      } finally {
        adminActionLoading.value = '';
      }
    },
  });
}

function validateUpstreamPair() {
  const supplierId = Number(serviceUpstreamForm.supplier_id || 0);
  const hostId = Number(serviceUpstreamForm.upstream_host_id || 0);
  return (supplierId <= 0 && hostId <= 0) || (supplierId > 0 && hostId > 0);
}

function createLockedPricingForm(current: Row = {}) {
  const cycles = Array.isArray(current.renew_pricing_cycles) ? current.renew_pricing_cycles : [];
  return cycles.reduce(
    (result, item) => {
      const cycle = String(item?.billing_cycle || '').trim();
      if (!cycle) return result;
      result[cycle] = {
        enabled: Boolean(item?.enabled),
        base_amount: item?.base_amount || null,
        manual_amount: item?.manual_amount || '',
      };
      return result;
    },
    {} as Record<
      string,
      { enabled: boolean; base_amount?: number | string | null; manual_amount?: number | null | '' }
    >,
  );
}

function billingCycleLabel(value: unknown) {
  return billingCycleLabelOf(value) || fieldValue(value);
}

function isValidationPass(result: unknown) {
  return result === true || result === undefined;
}

function toNumber(value: unknown) {
  const num = Number(value);
  return Number.isFinite(num) ? num : 0;
}
</script>
