import { Message } from '@arco-design/web-vue';
import { generateInstancePassword } from '@turaidc/shared/runtime';
import { reactive, ref } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type { ConsoleServiceDetail } from '@/types/client';

import { resolveErrorMessage } from './useConsoleCore';

export interface UseConsoleDialogsOptions {
  serviceId: { value: number };
  detail: { value: ConsoleServiceDetail };
  actionLoading: { value: boolean };
  setOperationStatus: (_type: string, _label: string) => void;
  loadRemoteStatus: (_silent: boolean) => Promise<void>;
  clearStatusSyncTimer: () => void;
  scheduleStatusSync: (_callback: () => void, _delay: number) => void;
  mergeDetail: (_patch: Partial<ConsoleServiceDetail>) => void;
}

export function useConsoleDialogs(options: UseConsoleDialogsOptions) {
  const {
    serviceId,
    detail,
    actionLoading,
    setOperationStatus,
    loadRemoteStatus,
    clearStatusSyncTimer,
    scheduleStatusSync,
    mergeDetail,
  } = options;

  const nameVisible = ref(false);
  const nameSubmitting = ref(false);
  const nameForm = reactive({ name: '' });

  function openNameDialog() {
    nameForm.name = String(detail.value.custom_service_name || detail.value.name || '');
    nameVisible.value = true;
  }

  async function submitName(): Promise<boolean> {
    if (nameSubmitting.value) return false;
    nameSubmitting.value = true;
    try {
      const res = await clientApi.updateServiceName(serviceId.value, { name: nameForm.name });
      const payload = res.data || {};
      mergeDetail({
        name: payload.name || nameForm.name,
        custom_service_name: payload.custom_service_name || nameForm.name,
      });
      nameVisible.value = false;
      Message.success(t('serviceConsole.instanceNameSaved'));
      return true;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.errors.nameSaveFailed')));
      return false;
    } finally {
      nameSubmitting.value = false;
    }
  }

  const remarkVisible = ref(false);
  const remarkSubmitting = ref(false);
  const remarkForm = reactive({ remark: '' });

  function openRemarkDialog() {
    remarkForm.remark = String(detail.value.remark || '');
    remarkVisible.value = true;
  }

  async function submitRemark(): Promise<boolean> {
    if (remarkSubmitting.value) return false;
    remarkSubmitting.value = true;
    try {
      const res = await clientApi.updateServiceRemark(serviceId.value, { remark: remarkForm.remark });
      mergeDetail({ remark: String(res.data?.remark || remarkForm.remark).trim() });
      remarkVisible.value = false;
      Message.success(t('serviceConsole.remarkSaved'));
      return true;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.errors.remarkSaveFailed')));
      return false;
    } finally {
      remarkSubmitting.value = false;
    }
  }

  const passwordVisible = ref(false);
  const passwordForm = reactive({ password: '', password_confirmation: '' });

  function openPasswordDialog() {
    passwordForm.password = '';
    passwordForm.password_confirmation = '';
    passwordVisible.value = true;
  }

  function generateStrongPassword() {
    const password = generateInstancePassword();
    passwordForm.password = password;
    passwordForm.password_confirmation = password;
  }

  async function submitResetPassword(): Promise<boolean> {
    if (actionLoading.value) return false;
    if (!passwordForm.password || passwordForm.password.length < 8) {
      Message.warning(t('serviceConsole.passwordTooShort'));
      return false;
    }
    if (passwordForm.password !== passwordForm.password_confirmation) {
      Message.warning(t('serviceConsole.passwordMismatch'));
      return false;
    }
    actionLoading.value = true;
    try {
      const res = await clientApi.serviceResetPassword(serviceId.value, {
        password: passwordForm.password,
        password_confirmation: passwordForm.password_confirmation,
      });
      const payload = res.data || {};
      setOperationStatus('repassword', t('serviceConsole.errors.passwordResetting'));
      passwordVisible.value = false;
      passwordForm.password = '';
      passwordForm.password_confirmation = '';
      Message.success(String(payload.message || t('serviceConsole.errors.passwordSubmitted')));
      clearStatusSyncTimer();
      scheduleStatusSync(() => loadRemoteStatus(true), 1500);
      return true;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.errors.passwordResetFailed')));
      return false;
    } finally {
      actionLoading.value = false;
    }
  }

  return {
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
  };
}
