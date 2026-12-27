import { generateInstancePassword } from '@turaidc/shared/runtime';
import { MessagePlugin } from 'tdesign-vue-next';
import { reactive, ref } from 'vue';

import { t } from '@/locales';

import type { ConsoleServiceDetail } from '../types';
import { createServiceConsoleApi } from './adminServiceApi';
import { resolveErrorMessage } from './useConsoleCore';

export interface UseConsoleDialogsOptions {
  userId: number | string;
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
    userId,
    serviceId,
    detail,
    actionLoading,
    setOperationStatus,
    loadRemoteStatus,
    clearStatusSyncTimer,
    scheduleStatusSync,
    mergeDetail,
  } = options;

  const clientApi = createServiceConsoleApi(userId);

  const nameVisible = ref(false);
  const nameSubmitting = ref(false);
  const nameForm = reactive({ name: '' });

  function openNameDialog() {
    nameForm.name = String(detail.value.custom_service_name || detail.value.name || '');
    nameVisible.value = true;
  }

  async function submitName() {
    nameSubmitting.value = true;
    try {
      const res = await clientApi.updateServiceName(serviceId.value, { name: nameForm.name });
      const payload = res.data || {};
      mergeDetail({
        name: payload.name || nameForm.name,
        custom_service_name: payload.custom_service_name || nameForm.name,
      });
      nameVisible.value = false;
      MessagePlugin.success(t('services.console.instanceNameSaved'));
    } catch (error: unknown) {
      MessagePlugin.error(resolveErrorMessage(error, t('services.console.instanceNameSaveFailed')));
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

  async function submitRemark() {
    remarkSubmitting.value = true;
    try {
      const res = await clientApi.updateServiceRemark(serviceId.value, { remark: remarkForm.remark });
      mergeDetail({ remark: String(res.data?.remark || remarkForm.remark).trim() });
      remarkVisible.value = false;
      MessagePlugin.success(t('services.console.remarkSaved'));
    } catch (error: unknown) {
      MessagePlugin.error(resolveErrorMessage(error, t('services.console.remarkSaveFailed')));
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

  async function submitResetPassword() {
    if (!passwordForm.password || passwordForm.password.length < 8) {
      MessagePlugin.warning(t('services.console.passwordTooShort'));
      return;
    }
    if (passwordForm.password !== passwordForm.password_confirmation) {
      MessagePlugin.warning(t('services.console.passwordMismatch'));
      return;
    }
    actionLoading.value = true;
    try {
      const res = await clientApi.serviceResetPassword(serviceId.value, {
        password: passwordForm.password,
        password_confirmation: passwordForm.password_confirmation,
      });
      const payload = res.data || {};
      setOperationStatus('repassword', t('services.console.resettingPassword'));
      passwordVisible.value = false;
      passwordForm.password = '';
      passwordForm.password_confirmation = '';
      MessagePlugin.success(String(payload.message || t('services.console.resetPasswordSubmitted')));
      clearStatusSyncTimer();
      scheduleStatusSync(() => loadRemoteStatus(true), 1500);
    } catch (error: unknown) {
      MessagePlugin.error(resolveErrorMessage(error, t('services.console.resetPasswordFailed')));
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
