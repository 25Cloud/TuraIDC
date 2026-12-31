import { Message } from '@arco-design/web-vue';
import { computed, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';

import clientApi from '@/api/client';
import { formatMoney } from '@/domains/services/useServiceCenter';
import { t } from '@/locales';
import type {
  ServiceTrafficPackageOption,
  ServiceTrafficPackagePreview,
  ServiceTrafficPackageQuote,
} from '@/types/client';

import { resolveErrorMessage } from './useConsoleCore';

export interface UseConsoleTrafficPackagesOptions {
  serviceId: { value: number };
}

export function useConsoleTrafficPackages(options: UseConsoleTrafficPackagesOptions) {
  const { serviceId } = options;
  const router = useRouter();

  const trafficVisible = ref(false);
  const trafficLoading = ref(false);
  const trafficQuoting = ref(false);
  const trafficSubmitting = ref(false);
  const trafficData = ref<ServiceTrafficPackagePreview | null>(null);
  const trafficQuote = ref<ServiceTrafficPackageQuote | null>(null);
  const trafficForm = reactive({ target_value: 0 });

  const trafficPackages = computed<ServiceTrafficPackageOption[]>(() =>
    Array.isArray(trafficData.value?.packages) ? trafficData.value.packages : [],
  );

  const selectedTrafficPackage = computed<ServiceTrafficPackageOption | null>(() => {
    const targetValue = Number(trafficForm.target_value || 0);
    return trafficPackages.value.find((item) => Number(item.target_value || 0) === targetValue) || null;
  });

  const trafficPayableAmount = computed(() =>
    formatMoney(trafficQuote.value?.pricing?.amount ?? selectedTrafficPackage.value?.price ?? 0),
  );

  async function loadTrafficPackages() {
    trafficLoading.value = true;
    trafficQuote.value = null;
    try {
      const res = await clientApi.serviceTrafficPackages(serviceId.value);
      trafficData.value = res.data || null;

      const packages = Array.isArray(res.data?.packages) ? res.data.packages : [];
      const firstTargetValue = Number(packages[0]?.target_value || 0);
      trafficForm.target_value = firstTargetValue;

      if (firstTargetValue > 0) {
        await quoteTrafficPackage(firstTargetValue);
      }
    } catch (error: unknown) {
      trafficData.value = null;
      Message.error(resolveErrorMessage(error, t('serviceConsole.errors.trafficPackagesLoadFailed')));
    } finally {
      trafficLoading.value = false;
    }
  }

  async function quoteTrafficPackage(value?: unknown) {
    const targetValue = Number(value ?? trafficForm.target_value ?? 0);
    trafficForm.target_value = targetValue;
    trafficQuote.value = null;

    if (targetValue <= 0) {
      return;
    }

    trafficQuoting.value = true;
    try {
      const res = await clientApi.quoteTrafficPackage(serviceId.value, {
        target_value: targetValue,
      });
      trafficQuote.value = res.data || null;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.errors.trafficQuoteFailed')));
    } finally {
      trafficQuoting.value = false;
    }
  }

  async function openTrafficPackageDialog() {
    trafficVisible.value = true;
    trafficData.value = null;
    trafficQuote.value = null;
    trafficForm.target_value = 0;
    await loadTrafficPackages();
  }

  async function handleTrafficPackageChange(value: unknown) {
    await quoteTrafficPackage(value);
  }

  async function submitTrafficPackageOrder(): Promise<boolean> {
    if (trafficSubmitting.value) return false;
    const targetValue = Number(trafficForm.target_value || 0);
    if (targetValue <= 0) {
      Message.warning(t('serviceConsole.traffic.selectTier'));
      return false;
    }

    trafficSubmitting.value = true;
    try {
      const res = await clientApi.createTrafficPackageOrder(serviceId.value, {
        target_value: targetValue,
      });
      const invoiceId = Number(res.data?.id || 0);
      trafficVisible.value = false;
      Message.success(t('serviceConsole.traffic.billCreated'));
      await router.push(invoiceId > 0 ? `/client/invoices/${invoiceId}/pay` : '/client/invoices');
      return true;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.errors.trafficInvoiceFailed')));
      return false;
    } finally {
      trafficSubmitting.value = false;
    }
  }

  return {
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
  };
}
