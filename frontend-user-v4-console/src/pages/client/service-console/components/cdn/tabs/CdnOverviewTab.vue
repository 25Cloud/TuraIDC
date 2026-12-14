<template>
  <section class="console-overview-grid is-cdn">
    <t-card class="console-panel console-panel-wide" :title="$t('serviceConsole.cdn.trafficUsage')" :bordered="false">
      <template #actions>
        <t-button
          v-if="canBuyTrafficPackage"
          variant="text"
          theme="primary"
          :loading="trafficLoading"
          @click="openTrafficPackageDialog"
        >
          {{ detail.traffic?.button_text || $t('serviceConsole.traffic.title') }}
        </t-button>
      </template>
      <div class="detail-grid detail-grid--info">
        <info-cell :label="$t('serviceConsole.trafficUsed')" :value="trafficUsedText" strong />
        <info-cell :label="$t('serviceConsole.trafficLimit')" :value="trafficLimitText" strong />
        <info-cell :label="$t('serviceConsole.trafficRemaining')" :value="trafficRemainingText" strong />
        <info-cell :label="$t('serviceConsole.usageProgress')" :value="trafficPercentText" strong />
      </div>
      <t-progress
        v-if="detail.traffic?.limited && Number(detail.traffic.usage_percent) > 0"
        class="cdn-traffic-progress"
        :percentage="Number(detail.traffic.usage_percent)"
        theme="line"
        color="var(--td-brand-color)"
      />
    </t-card>

    <t-card class="console-panel" :title="$t('serviceConsole.instanceArchive')" :bordered="false">
      <div class="detail-grid detail-grid--stack">
        <info-cell
          :label="$t('serviceConsole.instanceName')"
          :value="detail.name || $t('serviceConsole.instanceHash', { id: serviceId })"
          strong
        />
        <info-cell
          :label="$t('serviceConsole.instanceId')"
          :value="String(detail.id || '--')"
          copyable
          @copy="copyText"
        />
        <info-cell :label="$t('serviceConsole.instanceSpec')" :value="instanceSpecText" strong />
        <div class="detail-cell">
          <span>{{ $t('serviceConsole.instanceStatus') }}</span>
          <t-tag :theme="instanceStatusTheme" variant="light">{{ instanceStatusText }}</t-tag>
        </div>
        <info-cell :label="$t('serviceConsole.createdAt')" :value="detail.created_at || '--'" strong />
      </div>
    </t-card>

    <!-- 面板登录信息：上游（智简魔方）把 CDN 面板地址与账号散落在 host_data 与自定义
         区域 HTML 里，后端 PanelAccessExtractor 已归一化成 detail.panel，这里直接
         展示。LeCDN 的「登录面板」是终端用户自己的 SSO 一次性链接，面板地址可能带
         时效，所以补一条「新标签页打开」的提示。 -->
    <t-card
      v-if="hasPanelAccess"
      class="console-panel console-panel-wide"
      :title="$t('serviceConsole.cdn.panelLogin')"
      :bordered="false"
    >
      <template #actions>
        <t-tag v-if="panelTypeName" variant="light" theme="primary">{{ panelTypeName }}</t-tag>
      </template>
      <div class="detail-grid detail-grid--stack">
        <info-cell :label="$t('serviceConsole.cdn.panelUrl')" :value="panelUrlText" copyable @copy="copyText" />
        <!-- CDN 面板登录（LeCDN / cdnfly）走的是 SSO 一次性链接，而 host_data 里同时
             混着主机 root 凭据，直接摊开会把服务器密码当面板账号展示。所以 CDN 只给
             入口，账号密码仅在明确标注为面板凭据时才展示。 -->
        <info-cell
          v-if="showPanelCredential"
          :label="$t('serviceConsole.cdn.panelAccount')"
          :value="panelUsernameText"
          copyable
          @copy="copyText"
        />
        <info-cell
          v-if="showPanelCredential"
          :label="$t('serviceConsole.cdn.panelPassword')"
          :value="panelPasswordText"
          copyable
          warning
          @copy="copyText"
        />
      </div>
      <t-button
        v-if="panelUrlText !== '--'"
        class="cdn-panel-enter"
        theme="primary"
        variant="outline"
        @click="openPanelUrl"
      >
        {{ $t('serviceConsole.cdn.panelEnter') }}
      </t-button>
      <p v-if="panelUrlText !== '--'" class="cdn-panel-hint">
        {{ $t('serviceConsole.cdn.panelUrlHint') }}
      </p>
    </t-card>

    <t-card class="console-panel" :title="$t('serviceConsole.accelerationProtection')" :bordered="false">
      <div class="detail-grid detail-grid--stack">
        <info-cell :label="$t('serviceConsole.areaLabel.acceleration')" :value="regionText" strong />
        <info-cell :label="$t('serviceConsole.nodeCount')" :value="findSpecValue(['节点数', '节点数量'])" strong />
        <info-cell
          :label="$t('serviceConsole.protection')"
          :value="findSpecValue(['防护', '防御', 'DDOS', 'DDoS'])"
          strong
        />
        <info-cell :label="$t('serviceConsole.originLine')" :value="findSpecValue(['回源', '源站'])" strong />
      </div>
    </t-card>

    <t-card
      class="console-panel console-panel-wide"
      :title="$t('serviceConsole.virtualHost.planSpecs')"
      :bordered="false"
    >
      <div class="detail-grid detail-grid--config">
        <info-cell
          v-for="spec in displaySpecs"
          :key="String(spec.key || spec.label || '')"
          :label="String(spec.label || spec.key || '--')"
          :value="String(spec.value ?? '--')"
          strong
        />
      </div>
    </t-card>

    <t-card
      class="console-panel console-panel-wide"
      :title="$t('serviceConsole.virtualHost.billingInfo')"
      :bordered="false"
    >
      <template #actions>
        <t-button v-if="!isTrialMachine" variant="text" theme="primary" @click="openRenewDialog">
          {{ $t('serviceConsole.virtualHost.renewManage') }}
        </t-button>
      </template>
      <div class="detail-grid">
        <info-cell
          :label="$t('serviceConsole.virtualHost.billingCycle')"
          :value="detail.billing_cycle_label || '--'"
          strong
        />
        <info-cell :label="$t('serviceConsole.virtualHost.renewPrice')" :value="renewPriceText" strong />
        <info-cell
          :label="$t('serviceConsole.virtualHost.expiresAt')"
          :value="detail.expires_at || $t('client.services.longTermValid')"
          strong
          warning
        />
        <info-cell
          :label="$t('serviceConsole.virtualHost.orderNo')"
          :value="detail.invoice?.order_no || '--'"
          copyable
          @copy="copyText"
        />
      </div>
    </t-card>
  </section>
</template>
<script setup lang="ts">
import { computed } from 'vue';

import { t } from '@/locales';

import { useServiceConsoleContext } from '../../context';
import { InfoCell } from '../../InfoCell';

const {
  detail,
  serviceId,
  instanceStatusText,
  instanceStatusTheme,
  renewPriceText,
  trafficLoading,
  findSpecValue,
  openRenewDialog,
  openTrafficPackageDialog,
  copyText,
} = useServiceConsoleContext();

const specs = computed(() => (Array.isArray(detail.value.specs) ? detail.value.specs : []));

const panel = computed(() => detail.value.panel || null);

const panelUrlText = computed(() => String(panel.value?.panel_url || '').trim() || '--');
const panelUsernameText = computed(() => String(panel.value?.panel_username || '').trim() || '--');
const panelPasswordText = computed(() => String(panel.value?.panel_password || '').trim() || '--');

const hasPanelAccess = computed(
  () => panelUrlText.value !== '--' || panelUsernameText.value !== '--' || panelPasswordText.value !== '--',
);

/** 面板类型展示名（cdn / panel 等，来自 PanelAccessExtractor 的归一化结果） */
const panelTypeName = computed(() => String(panel.value?.panel_type || '').trim());

/**
 * 是否展示面板账号密码。
 *
 * CDN 的面板既可能给 SSO 链接（LeCDN 的 jwt_login、cdnfly 的登录跳转），也可能在
 * host_data 里塞主机 root 凭据；后者不是面板账号，展示出来等于把服务器密码摆到
 * 控制台首页。所以判定为 CDN 面板时只保留「进入面板」入口。
 */
const showPanelCredential = computed(() => panelTypeName.value !== 'cdn');

/**
 * 打开上游面板。用 noopener/noreferrer 隔离：LeCDN 的 SSO 链接把 token 放在
 * query 里，不能通过 referrer 泄漏给第三方。
 */
function openPanelUrl(): void {
  const url = panelUrlText.value;
  if (url === '--') return;
  window.open(url, '_blank', 'noopener,noreferrer');
}

/** 试用机（上游下发 ontrial）不支持续费，隐藏续费入口 */
const isTrialMachine = computed(
  () =>
    String(detail.value.billing_cycle || '')
      .trim()
      .toLowerCase() === 'ontrial',
);

const canBuyTrafficPackage = computed(() =>
  Boolean(detail.value.actions?.traffic_package && detail.value.traffic?.purchase_enabled !== false),
);

const trafficUsedText = computed(() => detail.value.traffic?.usage_label || '0G');
const trafficLimitText = computed(() => detail.value.traffic?.limit_label || t('serviceConsole.traffic.unlimited'));
const trafficRemainingText = computed(
  () => detail.value.traffic?.remaining_label || t('serviceConsole.traffic.unlimited'),
);
const trafficPercentText = computed(() => {
  const percent = Number(detail.value.traffic?.usage_percent);
  if (!detail.value.traffic?.limited || !Number.isFinite(percent) || percent <= 0) return '--';
  return `${percent.toFixed(percent % 1 === 0 ? 0 : 1)}%`;
});

const instanceSpecText = computed(() =>
  String(
    detail.value.product_full_path ||
      detail.value.combined_display_name ||
      detail.value.product_display_name ||
      detail.value.product?.display_name ||
      detail.value.product?.type_label ||
      '--',
  ),
);

/**
 * 节点区域：上游下发的 label 是「节点区域」，另一些实例用「加速区域/区域/地区」，
 * 这里按包含匹配（findSpecValue 内部是 includes），「节点区域」能命中「区域」。
 */
const regionText = computed(() => {
  const matched = findSpecValue(['节点区域', '加速区域', '区域', '地区'], '');
  if (matched) return matched;
  return String(detail.value.machine_category?.label || '--');
});

interface OverviewSpec {
  key?: unknown;
  label?: unknown;
  value?: unknown;
}

/** 套餐参数：只展示有值的规格项，避免满屏 '--' */
const displaySpecs = computed<OverviewSpec[]>(() =>
  (specs.value as OverviewSpec[])
    .filter((spec) => {
      const value = String(spec?.value ?? '').trim();
      return value !== '' && value !== '--';
    })
    .slice(0, 12),
);
</script>
<style scoped lang="less">
.cdn-panel-enter {
  margin-top: var(--td-comp-margin-s);
}

.cdn-panel-hint {
  margin: var(--td-comp-margin-s) 0 0;
  color: var(--td-text-color-placeholder);
  font: var(--td-font-body-small);
  line-height: 1.6;
}
</style>
