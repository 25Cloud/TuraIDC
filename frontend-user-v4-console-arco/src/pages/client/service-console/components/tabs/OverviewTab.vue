<template>
  <section class="instance-overview">
    <div class="instance-sheet instance-summary">
      <section>
        <h2>{{ $t('serviceConsole.basicInfo') }}</h2>
        <div class="detail-grid detail-grid--stack">
          <div class="detail-cell">
            <span>{{ $t('serviceConsole.instanceStatus') }}</span>
            <span class="console-status" :data-tone="instanceStatusTheme">{{ instanceStatusText }}</span>
          </div>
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
          <info-cell :label="$t('serviceConsole.regionLabel')" :value="serviceRegion" />
          <info-cell :label="$t('serviceConsole.createdAt')" :value="detail.created_at || '--'" />
          <console-remark />
        </div>
      </section>

      <section>
        <h2>{{ $t('serviceConsole.configInfo') }}</h2>
        <div class="detail-grid detail-grid--stack">
          <info-cell label="CPU" :value="findSpecValue(['CPU', '核心'])" strong />
          <info-cell :label="$t('serviceConsole.memoryLabel')" :value="findSpecValue(['内存', 'RAM'])" strong />
          <info-cell :label="$t('serviceConsole.systemDisk')" :value="findSpecValue(['系统盘'])" strong />
          <info-cell :label="$t('serviceConsole.bandwidthLabel')" :value="bandwidthText" strong />
          <info-cell :label="$t('serviceConsole.dataDisk')" :value="findSpecValue(['数据盘'])" strong />
          <div class="detail-cell os-cell">
            <span>{{ $t('serviceConsole.os') }}</span>
            <div class="detail-cell-value os-cell__value">
              <strong class="os-cell__name">{{ serviceOs }}</strong>
              <div v-if="canReinstall" class="os-cell__actions">
                <a-button size="small" :disabled="reinstallRunning" type="text" @click="openReinstallDialog()">
                  {{ $t('serviceConsole.osReinstall') }}
                </a-button>
              </div>
            </div>
          </div>
          <info-cell
            v-if="reinstallStatusText"
            :label="$t('serviceConsole.reinstall.status')"
            :value="reinstallStatusText"
          />
        </div>
      </section>

      <section class="instance-package">
        <h2>{{ $t('serviceConsole.virtualHost.billingInfo') }}</h2>
        <div class="detail-grid detail-grid--stack">
          <info-cell
            :label="$t('serviceConsole.instanceSpec')"
            :value="
              String(
                detail.product_full_path ||
                  detail.combined_display_name ||
                  detail.product_display_name ||
                  detail.product?.display_name ||
                  detail.product_spec_display ||
                  detail.product?.type_label ||
                  '--',
              )
            "
            strong
          />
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
            :warning="Boolean(detail.expires_at)"
          />
          <info-cell
            :label="$t('serviceConsole.virtualHost.orderNo')"
            :value="detail.invoice?.order_no || '--'"
            copyable
            @copy="copyText"
          />
        </div>
        <footer>
          <a-button v-if="!isTrialMachine" type="text" @click="openRenewDialog">
            {{ $t('serviceConsole.virtualHost.renewManage') }}
          </a-button>
          <console-auto-renew />
        </footer>
      </section>
    </div>

    <div class="instance-sheet instance-access">
      <section>
        <h2>{{ $t('serviceConsole.networkInfo') }}</h2>
        <div class="detail-grid detail-grid--stack">
          <div class="detail-cell connection-ip-cell">
            <span>{{ primaryConnectionLabel }}</span>
            <div class="detail-cell-value connection-ip-list">
              <template v-if="primaryConnectionValues.length">
                <span class="connection-ip-chip">
                  <strong>{{ primaryConnectionValues[0] }}</strong>
                  <button
                    type="button"
                    class="copy-link"
                    :aria-label="$t('serviceConsole.copyIp', { ip: primaryConnectionValues[0] })"
                    @click="copyText(primaryConnectionValues[0])"
                  >
                    <copy-icon size="16px" />
                  </button>
                </span>
                <a-button
                  v-if="primaryConnectionValues.length > 1"
                  type="text"
                  size="small"
                  @click="ipDialogVisible = true"
                >
                  {{ $t('layout.notice.viewAll') }}
                </a-button>
              </template>
              <strong v-else>--</strong>
            </div>
          </div>
          <div class="detail-cell">
            <span>{{ $t('serviceConsole.internalIp') }}</span>
            <div class="detail-cell-value">
              <template v-if="detail.connection?.internal_ip">
                <strong>{{ detail.connection.internal_ip }}</strong>
                <button
                  type="button"
                  class="copy-link"
                  :aria-label="$t('serviceConsole.copyIp', { ip: detail.connection.internal_ip })"
                  @click="copyText(detail.connection.internal_ip)"
                >
                  <copy-icon size="16px" />
                </button>
              </template>
              <strong v-else>--</strong>
            </div>
          </div>
          <info-cell :label="$t('serviceConsole.ipCount')" :value="serviceIpCount" strong />
        </div>
      </section>
      <section>
        <h2>{{ $t('serviceConsole.loginCredentials') }}</h2>
        <div class="credential-grid">
          <info-cell
            :label="$t('serviceConsole.usernameLabel')"
            :value="detail.connection?.username || '--'"
            copyable
            @copy="copyText"
          />
          <div class="detail-cell">
            <span>{{ $t('serviceConsole.passwordLabel') }}</span>
            <div class="detail-cell-value credential-password-value">
              <strong class="credential-password-text">{{ resolvedPassword }}</strong>
              <a-tooltip
                v-if="hasConnectionPassword"
                :content="showPassword ? $t('serviceConsole.hidePassword') : $t('serviceConsole.showPassword')"
              >
                <button
                  type="button"
                  class="copy-link credential-icon-button"
                  :aria-label="showPassword ? $t('serviceConsole.hidePassword') : $t('serviceConsole.showPassword')"
                  @click="showPassword = !showPassword"
                >
                  <browse-off-icon v-if="showPassword" size="18px" />
                  <browse-icon v-else size="18px" />
                </button>
              </a-tooltip>
              <a-tooltip v-if="hasConnectionPassword" :content="$t('serviceConsole.copyPassword')">
                <button
                  type="button"
                  class="copy-link credential-icon-button"
                  :aria-label="$t('serviceConsole.copyPassword')"
                  @click="copyText(detail.connection?.password || '')"
                >
                  <copy-icon size="18px" />
                </button>
              </a-tooltip>
              <!-- 重置密码紧贴密码值与复制按钮，与操作系统行的「重装系统」保持同一套按钮样式 -->
              <a-button
                v-if="canResetPassword"
                class="credential-reset-button"
                size="small"
                type="text"
                @click="openPasswordDialog"
              >
                {{ $t('serviceConsole.credentialResetPassword') }}
              </a-button>
            </div>
          </div>
          <info-cell
            :label="$t('serviceConsole.portLabel')"
            :value="connectionPortText"
            strong
            copyable
            @copy="copyText"
          />
          <info-cell
            :label="$t('serviceConsole.hostnameLabel')"
            :value="connectionEndpointText"
            copyable
            @copy="copyText"
          />
        </div>
      </section>
    </div>

    <section class="instance-sheet instance-usage">
      <div class="instance-traffic">
        <h2>{{ $t('serviceConsole.cdn.trafficUsage') }}</h2>
        <div class="detail-cell traffic-cell">
          <div class="detail-cell-value traffic-cell__value">
            <strong>{{ trafficText }}</strong>
            <template v-if="trafficPercent !== null">
              <a-progress
                class="traffic-cell__progress"
                type="line"
                :percent="trafficPercent / 100"
                :status="trafficProgressStatus"
                :show-text="false"
                :aria-label="$t('serviceConsole.trafficUsagePercent', { percent: trafficPercentText })"
              />
              <span class="traffic-cell__caption">{{
                $t('serviceConsole.trafficUsagePercent', { percent: trafficPercentText })
              }}</span>
            </template>
          </div>
        </div>
        <a-button v-if="canBuyTrafficPackage" :loading="trafficLoading" type="text" @click="openTrafficPackageDialog">
          {{ detail.traffic?.button_text || $t('serviceConsole.traffic.title') }}
        </a-button>
      </div>
      <!-- 只复用当前实例已预热的监控数据，按需加载模式仍由监控页签发起请求。 -->
      <monitor-tab
        v-if="
          availableTabs.includes('monitor') &&
          monitorState.loaded &&
          monitorState.supported &&
          monitorState.charts.length
        "
        summary
      />
    </section>
  </section>

  <a-modal
    v-model:visible="ipDialogVisible"
    :title="primaryConnectionLabel"
    width="min(384px, calc(100vw - 32px))"
    unmount-on-close
    class="console-operation-modal"
    role="dialog"
    aria-modal="true"
    :aria-label="primaryConnectionLabel"
    :mask-closable="false"
  >
    <div class="ip-dialog-list">
      <div v-for="ip in primaryConnectionValues" :key="ip" class="ip-dialog-item">
        <strong>{{ ip }}</strong>
        <button type="button" class="copy-link" :aria-label="$t('serviceConsole.copyIp', { ip })" @click="copyText(ip)">
          <copy-icon size="16px" />
        </button>
      </div>
    </div>
    <template #footer>
      <a-button v-if="primaryConnectionValues.length > 1" type="outline" @click="copyText(primaryConnectionText)">{{
        $t('serviceConsole.copyAll')
      }}</a-button>
      <a-button type="primary" @click="ipDialogVisible = false">{{ $t('serviceConsole.close') }}</a-button>
    </template>
  </a-modal>
</template>
<script setup lang="ts">
import {
  IconCopy as CopyIcon,
  IconEye as BrowseIcon,
  IconEyeInvisible as BrowseOffIcon,
} from '@arco-design/web-vue/es/icon';
import { computed, ref } from 'vue';

import ConsoleAutoRenew from '../ConsoleAutoRenew.vue';
import ConsoleRemark from '../ConsoleRemark.vue';
import { useServiceConsoleContext } from '../context';
import { InfoCell } from '../InfoCell';
import MonitorTab from './MonitorTab.vue';

const {
  detail,
  serviceId,
  isTrialMachine,
  monitorState,
  availableTabs,
  showPassword,
  serviceRegion,
  serviceOs,
  primaryConnectionLabel,
  primaryConnectionValues,
  primaryConnectionText,
  connectionEndpointText,
  connectionPortText,
  trafficText,
  trafficPercent,
  trafficPercentText,
  trafficProgressStatus,
  canReinstall,
  reinstallRunning,
  reinstallStatusText,
  canResetPassword,
  instanceStatusText,
  instanceStatusTheme,
  serviceIpCount,
  bandwidthText,
  renewPriceText,
  resolvedPassword,
  findSpecValue,
  openRenewDialog,
  openTrafficPackageDialog,
  openPasswordDialog,
  openReinstallDialog,
  copyText,
  trafficLoading,
} = useServiceConsoleContext();

const ipDialogVisible = ref(false);

const canBuyTrafficPackage = computed(() =>
  Boolean(detail.value.actions?.traffic_package && detail.value.traffic?.purchase_enabled !== false),
);
const hasConnectionPassword = computed(() => String(detail.value.connection?.password || '').trim() !== '');
</script>
