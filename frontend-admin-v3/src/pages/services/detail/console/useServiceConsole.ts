import { getStatusLabel, getStatusTagType, SERVICE_STATUS_MAP } from '@shared/statusConfig';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onUnmounted, ref, watch } from 'vue';

import { t } from '@/locales';
import { formatMoney } from '@/utils/format';
import { isSlowResponseError } from '@/utils/request';

import { createServiceConsoleApi } from './composables/adminServiceApi';
import {
  copyText,
  DEFAULT_TAB,
  findSpecValue,
  isNatConsole,
  normalizeConsoleDetail,
} from './composables/useConsoleCore';
import { useConsoleDetail } from './composables/useConsoleDetail';
import { useConsoleDialogs } from './composables/useConsoleDialogs';
import { useConsoleAutoRenew, useConsolePower } from './composables/useConsolePower';
import { useConsoleReinstall } from './composables/useConsoleReinstall';
import { useConsoleRenew } from './composables/useConsoleRenew';
import { useConsoleRescue } from './composables/useConsoleRescue';
import { useConsoleSecurity } from './composables/useConsoleSecurity';
import { useConsoleTabs } from './composables/useConsoleTabs';
import { useConsoleTrafficPackages } from './composables/useConsoleTrafficPackages';
import { useConsoleVnc } from './composables/useConsoleVnc';
import type { ConsoleServiceDetail } from './types';

/** TDesign t-tag theme 取值（收敛字符串返回值，避免模板类型不匹配） */
export type ConsoleTagTheme = 'default' | 'success' | 'warning' | 'primary' | 'danger';

/** 与用户端 useServiceCenter 对齐的状态辅助（管理端基于 shared/statusConfig 实现） */
export function resolveServiceStatusLabel(status?: number | string): string {
  return getStatusLabel(SERVICE_STATUS_MAP, (status ?? '') as string);
}

export function resolveTdesignStatusTheme(detail: ConsoleServiceDetail): ConsoleTagTheme {
  return getStatusTagType(SERVICE_STATUS_MAP, (detail.status ?? '') as string) as ConsoleTagTheme;
}

/**
 * 管理端实例控制台总编排：与用户端同名 composable 返回结构保持一致，
 * 差异在于所有请求经 createServiceConsoleApi 注入所属用户 ID。
 */
export function useServiceConsole(userId: number | string) {
  const showPassword = ref(true);
  const consoleApi = createServiceConsoleApi(userId);

  // Core detail state
  const detailComposable = useConsoleDetail({ userId });
  const {
    detail,
    detailLoading,
    statusSyncing,
    actionLoading,
    autoRenewLoading,
    activeTab,
    operationStatus,
    serviceId,
    availableTabs,
    consoleAreaLabels,
    canManageConsole,
    canSyncStatus,
    clearStatusSyncTimer,
    scheduleStatusSync,
    setOperationStatus,
    clearOperationStatus,
    mergeDetail,
    loadDetailBase,
    loadRemoteStatus,
    refreshHostStatus,
    startBindSyncPolling,
    bootstrap,
  } = detailComposable;
  const route = detailComposable.route;

  // Power management
  const { handlePowerAction } = useConsolePower({
    userId,
    serviceId,
    detail,
    actionLoading,
    setOperationStatus,
    clearOperationStatus,
    loadRemoteStatus,
    clearStatusSyncTimer,
    scheduleStatusSync,
  });

  // Auto-renew toggle
  const { handleToggleAutoRenew } = useConsoleAutoRenew({
    userId,
    serviceId,
    detail,
    autoRenewLoading,
    mergeDetail,
  });

  // Renew dialog
  const {
    renewVisible,
    renewLoading,
    renewSubmitting,
    renewData,
    renewForm,
    renewAmount,
    renewOriginalAmount,
    renewAgentDiscountRate,
    renewAgentGroupName,
    renewHasAgentDiscount,
    renewCoupons,
    openRenewDialog,
    handleRenewCycleChange,
    handleRenewCouponChange,
    submitRenew,
  } = useConsoleRenew({ userId, serviceId });

  const {
    trafficVisible,
    trafficLoading,
    trafficQuoting,
    trafficSubmitting,
    trafficData,
    trafficQuote,
    trafficForm,
    trafficPackages,
    selectedTrafficPackage,
    trafficPayableAmount,
    openTrafficPackageDialog,
    handleTrafficPackageChange,
    submitTrafficPackageOrder,
  } = useConsoleTrafficPackages({ userId, serviceId });

  // Security groups
  const {
    securityState,
    activeSecurityGroup,
    groupVisible,
    groupForm,
    ruleVisible,
    ruleForm,
    isPortDisabled,
    isAllPortProtocol,
    onProtocolChange,
    loadSecurityGroups,
    loadSecurityGroupRules,
    selectSecurityGroup,
    openSecurityGroupDialog,
    openSecurityRuleDialog,
    submitSecurityGroup,
    applySecurityGroup,
    deleteSecurityGroup,
    submitSecurityRule,
    deleteSecurityRule,
  } = useConsoleSecurity({ userId, serviceId });

  // Reinstall dialog
  const {
    reinstallVisible,
    reinstallState,
    reinstallGroupedOptions,
    currentReinstallOptions,
    openReinstallDialog,
    handleReinstallGroupChange,
    submitReinstall,
  } = useConsoleReinstall({
    userId,
    serviceId,
    actionLoading,
    setOperationStatus,
    loadRemoteStatus,
    clearStatusSyncTimer,
    scheduleStatusSync,
    normalizeDetail: normalizeConsoleDetail,
    mergeDetail,
  });

  // Rescue mode dialog
  const { rescueVisible, rescueState, openRescueDialog, submitRescue } = useConsoleRescue({
    userId,
    serviceId,
    actionLoading,
    setOperationStatus,
    loadRemoteStatus,
    clearStatusSyncTimer,
    scheduleStatusSync,
  });

  // VNC
  const { vncUrl, handleOpenVnc } = useConsoleVnc({
    userId,
    serviceId,
    actionLoading,
    activeTab,
  });

  // Simple dialogs (name, remark, password)
  const {
    nameVisible,
    nameSubmitting,
    nameForm,
    openNameDialog,
    submitName,
    remarkVisible,
    remarkSubmitting,
    remarkForm,
    openRemarkDialog,
    submitRemark,
    passwordVisible,
    passwordForm,
    openPasswordDialog,
    generateStrongPassword,
    submitResetPassword,
  } = useConsoleDialogs({
    userId,
    serviceId,
    detail,
    actionLoading,
    setOperationStatus,
    loadRemoteStatus,
    clearStatusSyncTimer,
    scheduleStatusSync,
    mergeDetail,
  });

  // Tab-specific data loaders
  const {
    monitorState,
    natState,
    logsState,
    financeState,
    loadedTabs,
    resetLazyTabs,
    loadMonitor,
    loadNatForwardings,
    natVisible,
    natForm,
    openNatForwardingDialog,
    submitNatForwarding,
    deleteNatForwarding,
    loadLogs,
    loadFinanceLogs,
  } = useConsoleTabs({ userId, serviceId });

  // Sync status handler
  async function handleSyncStatus() {
    statusSyncing.value = true;
    try {
      const { detailStatus, powerUnavailable } = await refreshHostStatus();
      if (detailStatus === 'timeout') {
        // 上游回源太慢，本次没等到结果：同步请求已提交、后台仍在同步，
        // 用中性提示代替红色失败，避免误导运维
        MessagePlugin.info(t('services.console.syncStatusPending'));
        return;
      }
      if (detailStatus === 'failed') {
        // 详情刷新真的失败，loadDetailBase 已经给过错误提示，这里不再补一条成功
        return;
      }
      if (powerUnavailable) {
        MessagePlugin.warning(t('services.console.statusSyncedPartial'));
      } else {
        MessagePlugin.success(
          detail.value.actions?.module_status
            ? t('services.console.statusSynced')
            : t('services.console.statusRefreshed'),
        );
      }
    } catch (error: unknown) {
      const runtimeError = error as { message?: string };
      if (isSlowResponseError(error)) {
        MessagePlugin.info(t('services.console.syncStatusPending'));
        return;
      }
      MessagePlugin.error(String(runtimeError?.message || '').trim() || t('services.console.syncStatusFailed'));
    } finally {
      statusSyncing.value = false;
    }
  }

  // Detail derivatives
  const serviceRegion = computed(
    () =>
      String(detail.value.machine_category?.label || '').trim() ||
      findSpecValue(detail, ['区域', '地区', '机房', 'region'], '--'),
  );
  const serviceOs = computed(
    () => String(detail.value.upstream?.os || '').trim() || findSpecValue(detail, ['操作系统', 'os'], '--'),
  );
  const primaryConnectionLabel = computed(() =>
    isNatConsole(detail.value) ? t('services.console.remoteAddress') : t('services.console.publicIp'),
  );
  const publicIpValues = computed(() => {
    const connection = detail.value.connection || {};

    return normalizeConnectionValues([
      connection.dedicated_ip,
      detail.value.upstream?.dedicated_ip,
      connection.assigned_ips,
    ]);
  });
  const primaryConnectionValues = computed(() => {
    const connection = detail.value.connection || {};

    if (isNatConsole(detail.value)) {
      return normalizeConnectionValues([connection.nat_remote_address || connection.nat_remote_host]);
    }

    return publicIpValues.value;
  });
  const primaryConnectionText = computed(() =>
    primaryConnectionValues.value.length ? primaryConnectionValues.value.join(' / ') : '--',
  );

  // 实例主机名（如 srv056469099）：优先实例自身 domain，缺失时回落连接记录里的 hostname。
  // 连接地址（独立 IP 时的 IP / NAT 远程地址）由 primaryConnection* 在连接信息区域展示，不在此处替换。
  const instanceHostnameText = computed(
    () => String(detail.value.domain || '').trim() || String(detail.value.connection?.hostname || '').trim() || '--',
  );
  const connectionPortText = computed(() => {
    const port = Number(detail.value.connection?.nat_remote_port || detail.value.connection?.port || 0);
    return Number.isFinite(port) && port > 0 ? String(port) : '--';
  });
  const instanceStatusText = computed(() => {
    const operationLabel = String(operationStatus.label || '').trim();
    if (operationLabel) return operationLabel;
    const runtimeLabel = String(detail.value.runtime?.power_label || '').trim();
    if (runtimeLabel) return runtimeLabel;
    const runtimeDescription = String(detail.value.runtime?.description || '').trim();
    if (runtimeDescription) return runtimeDescription;
    return resolveServiceStatusLabel(detail.value.status);
  });
  const instanceStatusTheme = computed<ConsoleTagTheme>(() => {
    const text = instanceStatusText.value;
    if (/运行中|运行|正常|已开通|开机|成功|完成/.test(text)) return 'success';
    if (/创建中|开机中|关机中|重启中|启动中|重置密码中|重装系统中|处理中|同步中|执行中/.test(text)) return 'warning';
    if (/失败|错误|异常|超时|欠费|锁定/.test(text)) return 'danger';
    if (/已关机|关机|已停止|停止|已暂停|暂停|未开通|待开通/.test(text)) return 'default';
    return resolveTdesignStatusTheme(detail.value);
  });
  const serviceIpCount = computed(() => {
    if (publicIpValues.value.length) {
      return t('services.console.countUnit', { count: publicIpValues.value.length });
    }
    return findSpecValue(
      detail,
      ['IP数量', 'IP 数量', 'ip'],
      primaryConnectionText.value !== '--' ? t('services.console.countUnit', { count: 1 }) : '--',
    );
  });
  const bandwidthText = computed(() => findSpecValue(detail, ['带宽', '宽带', 'bandwidth'], '--'));
  const renewPriceText = computed(() => formatMoney(detail.value.amount));
  const autoRenewLabel = computed(() =>
    Number(detail.value.auto_renew) === 1 ? t('services.console.autoRenewOn') : t('services.console.autoRenewOff'),
  );
  const resolvedPassword = computed(() => {
    const password = String(detail.value.connection?.password || '').trim();

    if (password !== '') {
      return showPassword.value ? password : '••••••••';
    }

    return detail.value.connection?.has_password ? t('services.console.passwordSet') : '--';
  });

  // Copy helper with toast
  async function copyTextWithToast(value: unknown) {
    await copyText(value, {
      successMsg: t('services.console.contentCopied'),
      errorMsg: t('services.console.copyUnsupported'),
    });
  }

  // Route watchers
  watch(
    () => route.params.id,
    () => {
      resetLazyTabs();
      void bootstrap();
    },
    { immediate: true },
  );

  watch(activeTab, async (tab) => {
    if (!availableTabs.value.includes(tab)) {
      activeTab.value = DEFAULT_TAB;
      return;
    }
    if (tab === 'monitor' && !loadedTabs.monitor) {
      loadedTabs.monitor = true;
      await loadMonitor();
    }
    if (tab === 'security' && !loadedTabs.security) {
      loadedTabs.security = true;
      await loadSecurityGroups();
    }
    if (tab === 'nat' && !loadedTabs.nat) {
      loadedTabs.nat = true;
      await loadNatForwardings();
    }
    if (tab === 'logs' && !loadedTabs.logs) {
      loadedTabs.logs = true;
      await loadLogs();
    }
    if (tab === 'finance' && !loadedTabs.finance) {
      loadedTabs.finance = true;
      await loadFinanceLogs();
    }
  });

  onUnmounted(() => {
    clearStatusSyncTimer();
  });

  return {
    // State refs
    detail,
    detailLoading,
    statusSyncing,
    actionLoading,
    autoRenewLoading,
    showPassword,
    activeTab,
    vncUrl,
    renewVisible,
    renewLoading,
    renewSubmitting,
    renewData,
    renewForm,
    trafficVisible,
    trafficLoading,
    trafficQuoting,
    trafficSubmitting,
    trafficData,
    trafficQuote,
    trafficForm,
    nameVisible,
    nameSubmitting,
    nameForm,
    remarkVisible,
    remarkSubmitting,
    remarkForm,
    passwordVisible,
    passwordForm,
    reinstallVisible,
    reinstallState,
    rescueVisible,
    rescueState,
    monitorState,
    securityState,
    activeSecurityGroup,
    groupVisible,
    groupForm,
    ruleVisible,
    ruleForm,
    isPortDisabled,
    isAllPortProtocol,
    onProtocolChange,
    natState,
    natVisible,
    natForm,
    logsState,
    financeState,

    // Computed
    consoleApi,
    serviceId,
    availableTabs,
    consoleAreaLabels,
    canManageConsole,
    canSyncStatus,
    serviceRegion,
    serviceOs,
    primaryConnectionLabel,
    primaryConnectionValues,
    primaryConnectionText,
    instanceHostnameText,
    connectionPortText,
    instanceStatusText,
    instanceStatusTheme,
    serviceIpCount,
    bandwidthText,
    renewPriceText,
    autoRenewLabel,
    resolvedPassword,
    renewAmount,
    renewOriginalAmount,
    renewAgentDiscountRate,
    renewAgentGroupName,
    renewHasAgentDiscount,
    renewCoupons,
    trafficPackages,
    selectedTrafficPackage,
    trafficPayableAmount,
    reinstallGroupedOptions,
    currentReinstallOptions,

    // Helper functions
    findSpecValue: (aliases: string[], fallback = '--') => findSpecValue(detail, aliases, fallback),
    resolveServiceStatusLabel,
    resolveTdesignStatusTheme,
    formatMoney,
    copyText: copyTextWithToast,

    // Action handlers
    handleSyncStatus,
    handlePowerAction,
    openRenewDialog,
    handleRenewCycleChange,
    handleRenewCouponChange,
    submitRenew,
    openTrafficPackageDialog,
    handleTrafficPackageChange,
    submitTrafficPackageOrder,
    openNameDialog,
    submitName,
    openRemarkDialog,
    submitRemark,
    openPasswordDialog,
    generateStrongPassword,
    submitResetPassword,
    openReinstallDialog,
    handleReinstallGroupChange,
    submitReinstall,
    openRescueDialog,
    submitRescue,
    handleToggleAutoRenew,
    loadMonitor,
    loadSecurityGroups,
    loadSecurityGroupRules,
    selectSecurityGroup,
    openSecurityGroupDialog,
    openSecurityRuleDialog,
    submitSecurityGroup,
    applySecurityGroup,
    deleteSecurityGroup,
    submitSecurityRule,
    deleteSecurityRule,
    loadNatForwardings,
    openNatForwardingDialog,
    submitNatForwarding,
    deleteNatForwarding,
    loadLogs,
    loadFinanceLogs,
    handleOpenVnc,

    // Detail loaders（供入口页面挂载管理端专属操作后刷新）
    loadDetailBase,
    loadRemoteStatus,
    startBindSyncPolling,
    bootstrap,
  };
}

// Re-export utilities for external use
export { mergeConsoleDetail, normalizeConsoleDetail } from './composables/useConsoleCore';

function normalizeConnectionValues(values: unknown[]): string[] {
  const normalized: string[] = [];

  for (const value of values) {
    const items = Array.isArray(value) ? value : [value];
    for (const item of items) {
      const candidates = String(item || '').split(/[\s,，;；、]+/);
      for (const candidate of candidates) {
        const text = candidate.trim();
        if (text !== '' && text !== '--' && !normalized.includes(text)) {
          normalized.push(text);
        }
      }
    }
  }

  return normalized;
}
