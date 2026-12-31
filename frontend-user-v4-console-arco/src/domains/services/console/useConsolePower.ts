import { Message, Modal } from '@arco-design/web-vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type { ConsoleRuntimeInfo, ConsoleServiceDetail } from '@/types/client';

import { mergeConsoleDetail, normalizeConsoleDetail, resolveErrorMessage } from './useConsoleCore';

export const POWER_LABEL_KEYS: Record<string, string> = {
  on: 'serviceConsole.power.on',
  off: 'serviceConsole.power.off',
  reboot: 'serviceConsole.power.reboot',
  hard_off: 'serviceConsole.power.hardOff',
  hard_reboot: 'serviceConsole.power.hardReboot',
};

export const OPTIMISTIC_POWER_DETAIL: Record<string, { runtime: ConsoleRuntimeInfo }> = {
  on: {
    runtime: {
      power_state: 'starting',
      power_label: t('serviceConsole.power.starting'),
      description: t('serviceConsole.power.starting'),
    },
  },
  off: {
    runtime: {
      power_state: 'stopping',
      power_label: t('serviceConsole.power.stopping'),
      description: t('serviceConsole.power.stopping'),
    },
  },
  hard_off: {
    runtime: {
      power_state: 'stopping',
      power_label: t('serviceConsole.power.stopping'),
      description: t('serviceConsole.power.stopping'),
    },
  },
  reboot: {
    runtime: {
      power_state: 'rebooting',
      power_label: t('serviceConsole.power.rebooting'),
      description: t('serviceConsole.power.rebooting'),
    },
  },
  hard_reboot: {
    runtime: {
      power_state: 'rebooting',
      power_label: t('serviceConsole.power.rebooting'),
      description: t('serviceConsole.power.rebooting'),
    },
  },
};

export interface UseConsolePowerOptions {
  serviceId: { value: number };
  detail: { value: ConsoleServiceDetail };
  actionLoading: { value: boolean };
  setOperationStatus: (_type: string, _label: string) => void;
  clearOperationStatus: (_type?: string) => void;
  loadRemoteStatus: (_silent: boolean) => Promise<void>;
  clearStatusSyncTimer: () => void;
  scheduleStatusSync: (_callback: () => void, _delay: number) => void;
}

export function useConsolePower(options: UseConsolePowerOptions) {
  const {
    serviceId,
    detail,
    actionLoading,
    setOperationStatus,
    clearOperationStatus,
    loadRemoteStatus,
    clearStatusSyncTimer,
    scheduleStatusSync,
  } = options;

  function handlePowerAction(action: string) {
    const id = serviceId.value;
    if (!id || actionLoading.value || !detail.value.actions?.power) return;
    const label = POWER_LABEL_KEYS[action] ? t(POWER_LABEL_KEYS[action]) : action;
    Modal.confirm({
      title: t('serviceConsole.power.confirmHeader', { label }),
      content: t('serviceConsole.power.confirmBody', {
        name: detail.value.name || `#${id}`,
        label,
      }),
      okText: t('serviceConsole.power.confirmBtn', { label }),
      cancelText: t('common.cancel'),
      okButtonProps: { status: ['hard_off', 'hard_reboot'].includes(action) ? 'danger' : 'warning' },
      maskClosable: false,
      async onBeforeOk() {
        if (serviceId.value !== id || actionLoading.value || !detail.value.actions?.power) return false;
        const previousDetail = normalizeConsoleDetail(detail.value);
        const optimisticPatch = OPTIMISTIC_POWER_DETAIL[action];
        if (optimisticPatch) {
          detail.value = mergeConsoleDetail(detail.value, optimisticPatch);
          setOperationStatus(
            'power',
            String(optimisticPatch.runtime.power_label || t('serviceConsole.power.operating', { label })),
          );
        } else {
          setOperationStatus('power', t('serviceConsole.power.operating', { label }));
        }
        actionLoading.value = true;
        try {
          const res = await clientApi.servicePower(id, { action });
          const payload = res.data || {};
          Message.success(payload.message || t('serviceConsole.power.dispatched', { label }));
          clearStatusSyncTimer();
          scheduleStatusSync(() => loadRemoteStatus(true), 1500);
          return true;
        } catch (error: unknown) {
          detail.value = previousDetail;
          clearOperationStatus('power');
          Message.error(resolveErrorMessage(error, t('serviceConsole.power.failed', { label })));
          return false;
        } finally {
          actionLoading.value = false;
        }
      },
    });
  }

  return {
    handlePowerAction,
    POWER_LABEL_KEYS,
    OPTIMISTIC_POWER_DETAIL,
  };
}

export interface UseConsoleAutoRenewOptions {
  serviceId: { value: number };
  autoRenewLoading: { value: boolean };
  mergeDetail: (_patch: Partial<ConsoleServiceDetail>) => void;
}

export function useConsoleAutoRenew(options: UseConsoleAutoRenewOptions) {
  const { serviceId, autoRenewLoading, mergeDetail } = options;

  async function handleToggleAutoRenew(value: unknown) {
    const id = serviceId.value;
    if (!id || autoRenewLoading.value) return;
    const enabled = Boolean(value);
    autoRenewLoading.value = true;
    try {
      const { data } = await clientApi.updateAutoRenew(id, { auto_renew: enabled ? 1 : 0 });
      if (serviceId.value !== id) return;
      mergeDetail({ auto_renew: data.auto_renew, auto_renewal: data.auto_renewal });
      Message.success(
        enabled ? t('serviceConsole.power.autoRenewEnabled') : t('serviceConsole.power.autoRenewDisabled'),
      );
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.power.autoRenewFailed')));
    } finally {
      autoRenewLoading.value = false;
    }
  }

  return {
    handleToggleAutoRenew,
  };
}
