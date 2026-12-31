import { Message, Modal } from '@arco-design/web-vue';
import { reactive, ref } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';

import { resolveErrorMessage } from './useConsoleCore';

export interface UseConsoleRescueOptions {
  serviceId: { value: number };
  actionLoading: { value: boolean };
  setOperationStatus: (_type: string, _label: string) => void;
  loadRemoteStatus: (_silent: boolean) => Promise<void>;
  clearStatusSyncTimer: () => void;
  scheduleStatusSync: (_callback: () => void, _delay: number) => void;
}

export function useConsoleRescue(options: UseConsoleRescueOptions) {
  const { serviceId, actionLoading, setOperationStatus, loadRemoteStatus, clearStatusSyncTimer, scheduleStatusSync } =
    options;

  const rescueVisible = ref(false);
  const rescueState = reactive({
    system: '1' as '1' | '2',
  });

  function openRescueDialog() {
    rescueState.system = '1';
    rescueVisible.value = true;
  }

  async function submitRescue(): Promise<boolean> {
    const id = serviceId.value;
    if (!id || actionLoading.value) return false;
    const confirmed = await new Promise<boolean>((resolve) => {
      Modal.confirm({
        title: t('serviceConsole.rescue.confirmHeader'),
        content: t('serviceConsole.rescue.confirmBody'),
        okText: t('serviceConsole.rescue.confirmBtn'),
        cancelText: t('common.cancel'),
        okButtonProps: { status: 'warning' },
        maskClosable: false,
        onOk: () => resolve(true),
        onCancel: () => resolve(false),
        onClose: () => resolve(false),
      });
    });
    if (!confirmed || serviceId.value !== id || actionLoading.value) return false;

    actionLoading.value = true;
    try {
      const res = await clientApi.serviceRescue(id, { system: rescueState.system });
      const payload = res.data || {};
      setOperationStatus('rescue', t('serviceConsole.rescue.entering'));
      rescueVisible.value = false;
      Message.success(String(payload.message || t('serviceConsole.rescue.submitted')));
      clearStatusSyncTimer();
      scheduleStatusSync(() => loadRemoteStatus(true), 1500);
      return true;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.rescue.failed')));
      return false;
    } finally {
      actionLoading.value = false;
    }
  }

  return {
    rescueVisible,
    rescueState,
    openRescueDialog,
    submitRescue,
  };
}
