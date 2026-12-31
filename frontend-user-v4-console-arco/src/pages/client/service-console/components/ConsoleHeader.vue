<template>
  <header class="console-instance-header client-page-heading">
    <div class="console-title-line">
      <button
        type="button"
        class="console-back"
        :aria-label="$t('client.dashboard.quickMyServices')"
        :title="$t('client.dashboard.quickMyServices')"
        @click="backToInstances"
      >
        <icon-arrow-left />
      </button>
      <h1>{{ detail.name || $t('serviceConsole.instanceHash', { id: serviceId }) }}</h1>
      <a-button
        type="text"
        size="small"
        shape="square"
        :aria-label="$t('serviceConsole.rename')"
        :title="$t('serviceConsole.rename')"
        @click="openNameDialog"
      >
        <template #icon><icon-edit /></template>
      </a-button>
      <span v-if="compact" class="console-address">
        <span>{{ compactRegionLabel }}</span
        >{{ serviceRegion }}
      </span>
      <button
        v-else-if="primaryConnectionValues.length"
        type="button"
        class="console-address"
        :aria-label="$t('serviceConsole.copyLabel', { label: primaryConnectionLabel })"
        @click="copyText(primaryConnectionValues[0])"
      >
        <span>{{ primaryConnectionLabel }}</span
        >{{ primaryConnectionValues[0] }}<icon-copy />
      </button>
      <span
        class="console-status"
        :data-tone="serviceStatusText === instanceStatusText ? instanceStatusTheme : resolveServiceStatusTheme(detail)"
      >
        {{ serviceStatusText }}
      </span>
    </div>

    <div class="console-header-actions">
      <template v-if="!compact">
        <a-button
          v-if="availableTabs.includes('vnc') && detail.actions?.vnc"
          :type="isInstanceRunning ? 'primary' : 'secondary'"
          @click="activeTab = 'vnc'"
        >
          {{ $t('serviceConsole.vnc.title') }}
        </a-button>
        <a-button
          v-if="isInstanceRunning"
          :disabled="!detail.actions?.power || actionLoading"
          @click="handlePowerAction('off')"
        >
          {{ $t('serviceConsole.power.off') }}
        </a-button>
        <a-button
          v-else
          :disabled="!detail.actions?.power || actionLoading"
          type="primary"
          @click="handlePowerAction('on')"
        >
          {{ $t('serviceConsole.power.on') }}
        </a-button>
        <a-button :disabled="!detail.actions?.power || actionLoading" @click="handlePowerAction('reboot')">
          {{ $t('serviceConsole.power.reboot') }}
        </a-button>
      </template>
      <a-button :loading="statusSyncing" :disabled="!canSyncStatus || actionLoading" @click="handleSyncStatus">
        {{ $t('serviceConsole.statusSync') }}
      </a-button>
      <a-button v-if="!isTrialMachine" @click="openRenewDialog">{{ $t('serviceConsole.renewLabel') }}</a-button>
      <a-dropdown v-if="!compact" trigger="click" @select="handleMoreClick">
        <a-button>{{ $t('serviceConsole.more') }}<icon-down /></a-button>
        <template #content>
          <a-doption
            v-for="option in moreOptions"
            :key="option.value"
            :value="option.value"
            :disabled="option.disabled"
          >
            {{ option.content }}
          </a-doption>
        </template>
      </a-dropdown>
    </div>
    <div v-if="compact" class="console-panel-meta">
      <span>{{ $t('serviceConsole.instanceIdMeta', { id: detail.id || '--' }) }}</span>
      <span v-if="detail.product?.type_label">{{ detail.product.type_label }}</span>
      <console-remark />
      <console-auto-renew />
    </div>
  </header>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import { IconArrowLeft, IconCopy, IconDown, IconEdit } from '@arco-design/web-vue/es/icon';
import { computed } from 'vue';

import { t } from '@/locales';

import ConsoleAutoRenew from './ConsoleAutoRenew.vue';
import ConsoleRemark from './ConsoleRemark.vue';
import { useServiceConsoleContext } from './context';

/**
 * compact：面板型控制台模式（CDN / 虚拟主机共用）。
 * 头部剔除云主机语义（公网/内网 IP、开关机、重启、重装系统、重置密码、救援模式），
 * 只留状态同步与续费。
 *
 * compactRegionLabel：紧凑模式下的区域字段名。CDN 说「加速区域」，
 * 虚拟主机说「机房区域」，由调用方按控制台类别传入。
 */
withDefaults(defineProps<{ compact?: boolean; compactRegionLabel?: string }>(), {
  compactRegionLabel: t('serviceConsole.areaLabel.acceleration'),
});

const {
  detail,
  serviceId,
  statusSyncing,
  actionLoading,
  activeTab,
  availableTabs,
  router,
  copyText,
  isTrialMachine,
  canSyncStatus,
  serviceRegion,
  primaryConnectionLabel,
  primaryConnectionValues,
  instanceStatusTheme,
  serviceStatusText,
  instanceStatusText,
  resolveServiceStatusTheme,
  openNameDialog,
  handleSyncStatus,
  handlePowerAction,
  openRenewDialog,
  openPasswordDialog,
  openReinstallDialog,
  reinstallRunning,
  openRescueDialog,
  openUpgradeDialog,
} = useServiceConsoleContext();

function backToInstances() {
  const from = router.options.history.state.back;
  if (typeof from === 'string' && router.resolve(from).path === '/client/services') {
    router.back();
    return;
  }
  void router.push('/client/services');
}

const moreOptions = computed(() => [
  {
    content: t('serviceConsole.menu.resetPassword'),
    value: 'password',
    disabled: !detail.value.actions?.password_reset,
  },
  {
    content: t('serviceConsole.menu.reinstall'),
    value: 'reinstall',
    disabled: !detail.value.actions?.reinstall || reinstallRunning.value,
  },
  { content: t('serviceConsole.menu.rescue'), value: 'rescue', disabled: !detail.value.actions?.rescue },
  {
    content: t('serviceConsole.power.hardOff'),
    value: 'hard_off',
    disabled: !detail.value.actions?.power || !detail.value.actions.available?.includes('hard_off'),
  },
  {
    content: t('serviceConsole.power.hardReboot'),
    value: 'hard_reboot',
    disabled: !detail.value.actions?.power || !detail.value.actions.available?.includes('hard_reboot'),
  },
  { content: t('serviceConsole.menu.upgrade'), value: 'upgrade', disabled: !hasUpgradeEntry.value },
  {
    content: t('serviceConsole.menu.snapshot'),
    value: 'snapshot',
    disabled: !availableTabs.value.includes('snapshot'),
  },
  { content: t('serviceConsole.menu.sshKey'), value: 'ssh_key', disabled: true },
  { content: t('serviceConsole.menu.disk'), value: 'disk', disabled: true },
]);

const hasUpgradeEntry = computed(() => Boolean(detail.value.actions?.upgrade ?? false));

const isInstanceRunning = computed(() => instanceStatusTheme.value === 'success');

function handleMoreCommand(command: string) {
  if (command === 'hard_off' || command === 'hard_reboot') {
    handlePowerAction(command);
    return;
  }

  if (command === 'password') {
    openPasswordDialog();
    return;
  }

  if (command === 'reinstall') {
    void openReinstallDialog();
    return;
  }

  if (command === 'rescue') {
    openRescueDialog();
    return;
  }

  if (command === 'upgrade') {
    // 配置项升级（补差价）：打开对话框后再拉 preview
    void openUpgradeDialog();
    return;
  }

  if (command === 'snapshot' && availableTabs.value.includes('snapshot')) {
    activeTab.value = 'snapshot';
    return;
  }

  if (command === 'ssh_key' || command === 'disk') {
    Message.info(t('serviceConsole.upstreamFeatureUnsupported'));
  }
}

function handleMoreClick(payload: string | number | Record<string, unknown> | undefined) {
  const command = typeof payload === 'object' && payload !== null ? payload.value : payload;
  handleMoreCommand(String(command));
}
</script>
