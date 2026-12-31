import { Message, Modal } from '@arco-design/web-vue';
import { computed, reactive, ref } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type { ServiceReinstallOption } from '@/types/client';

import { resolveErrorMessage } from './useConsoleCore';

export interface UseConsoleReinstallOptions {
  serviceId: { value: number };
  actionLoading: { value: boolean };
  loadRemoteStatus: (_silent: boolean) => Promise<void>;
  loadReinstallStatus: () => Promise<void>;
  scheduleStatusSync: (_callback: () => void, _delay: number) => void;
  reinstallRunning: { value: boolean };
}

interface ReinstallGroupOption {
  group_name: string;
  items: ServiceReinstallOption[];
}

export function useConsoleReinstall(options: UseConsoleReinstallOptions) {
  const { serviceId, actionLoading, loadRemoteStatus, loadReinstallStatus, scheduleStatusSync, reinstallRunning } =
    options;

  const reinstallVisible = ref(false);
  const reinstallState = reactive({
    loading: false,
    os: [] as ServiceReinstallOption[],
    os_group: '',
    os_id: '',
    request_timeout_ms: 0,
  });

  const reinstallGroupedOptions = computed<ReinstallGroupOption[]>(() => {
    const groups: Record<string, ReinstallGroupOption> = {};
    for (const item of reinstallState.os) {
      const groupName = String(item.group_name || t('serviceConsole.reinstall.defaultGroup'));
      if (!groups[groupName]) {
        groups[groupName] = { group_name: groupName, items: [] };
      }
      groups[groupName].items.push(item);
    }
    return Object.values(groups);
  });

  const currentReinstallOptions = computed<ServiceReinstallOption[]>(
    () => reinstallGroupedOptions.value.find((item) => item.group_name === reinstallState.os_group)?.items || [],
  );

  async function openReinstallDialog() {
    if (reinstallRunning.value) return;
    reinstallVisible.value = true;
    reinstallState.loading = true;
    reinstallState.os = [];
    reinstallState.os_group = '';
    reinstallState.os_id = '';
    reinstallState.request_timeout_ms = 0;
    try {
      const res = await clientApi.serviceReinstallOptions(serviceId.value);
      const payload = res.data || {};
      const timeout = Number(payload.request_timeout_ms);
      reinstallState.request_timeout_ms = Number.isFinite(timeout) && timeout >= 18000 ? Math.min(timeout, 120000) : 0;
      reinstallState.os = Array.isArray(payload.os) ? payload.os : [];
      const firstGroup = reinstallGroupedOptions.value[0];
      reinstallState.os_group = firstGroup?.group_name || '';
      reinstallState.os_id = String(firstGroup?.items?.[0]?.os_id || '');
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.errors.reinstallOptionsFailed')));
    } finally {
      reinstallState.loading = false;
    }
  }

  function handleReinstallGroupChange(value: unknown) {
    reinstallState.os_group = String(value || '');
    const group = reinstallGroupedOptions.value.find((item) => item.group_name === reinstallState.os_group);
    reinstallState.os_id = String(group?.items?.[0]?.os_id || '');
  }

  async function submitReinstall(): Promise<boolean> {
    const id = serviceId.value;
    if (!id || actionLoading.value || reinstallRunning.value) return false;
    if (!reinstallState.os_id) {
      Message.warning(t('serviceConsole.reinstall.selectOsVersion'));
      return false;
    }

    const confirmed = await new Promise<boolean>((resolve) => {
      Modal.confirm({
        title: t('serviceConsole.reinstall.confirmHeader'),
        content: t('serviceConsole.reinstall.confirmBody'),
        okText: t('serviceConsole.reinstall.confirmBtn'),
        cancelText: t('common.cancel'),
        okButtonProps: { status: 'danger' },
        maskClosable: false,
        onOk: () => resolve(true),
        onCancel: () => resolve(false),
        onClose: () => resolve(false),
      });
    });
    if (!confirmed || serviceId.value !== id || actionLoading.value || reinstallRunning.value) return false;

    actionLoading.value = true;
    try {
      const res = await clientApi.serviceReinstall(
        id,
        { os_id: reinstallState.os_id },
        reinstallState.request_timeout_ms ? { timeout: reinstallState.request_timeout_ms } : undefined,
      );
      if (serviceId.value !== id) return false;
      reinstallVisible.value = false;
      Message.info(res.data?.message || res.message || t('serviceConsole.reinstall.submitted'));
      scheduleStatusSync(() => {
        void loadRemoteStatus(true);
      }, 1500);
      await loadReinstallStatus();
      return true;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.reinstall.failed')));
      return false;
    } finally {
      actionLoading.value = false;
    }
  }

  return {
    reinstallVisible,
    reinstallState,
    reinstallGroupedOptions,
    currentReinstallOptions,
    openReinstallDialog,
    handleReinstallGroupChange,
    submitReinstall,
  };
}
