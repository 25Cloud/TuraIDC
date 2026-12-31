import { Message, Modal } from '@arco-design/web-vue';
import { ORDER_STATUS_MAP, ORDER_TYPE_MAP, toSelectOptions } from '@turaidc/shared/statusConfig';
import { onMounted, ref, shallowRef } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type { OrderRecord } from '@/types/client';
import { reportRequestError } from '@/utils/error';
import { formatMoney } from '@/utils/format';

import { useFinanceList } from './useFinanceList';

export const ORDER_STATUS_OPTIONS = toSelectOptions(ORDER_STATUS_MAP, false);

export const ORDER_TYPE_OPTIONS = ['new', 'renew', 'upgrade'].map((value) => ({
  label: ORDER_TYPE_MAP[value] || value,
  value,
}));

function getErrorMessage(error: unknown, fallback: string) {
  return error instanceof Error && error.message ? error.message : fallback;
}

export { formatMoney };

export function orderProductDisplay(row: Pick<OrderRecord, 'product_full_path' | 'product_name'> | null | undefined) {
  return String(row?.product_full_path || row?.product_name || '').trim() || '--';
}

export function useOrderList() {
  const records = useFinanceList(clientApi.orders, t('finance.messages.orderListLoadFailed'));
  const canceling = ref(false);

  function cancelOrder(row: OrderRecord) {
    const dialog = Modal.confirm({
      ...{ role: 'dialog', 'aria-modal': true, 'aria-label': t('finance.messages.cancelOrderTitle') },
      title: t('finance.messages.cancelOrderTitle'),
      content: t('finance.messages.cancelOrderTip'),
      okText: t('orders.index.confirmCancel'),
      cancelText: t('orders.index.rethink'),
      async onBeforeOk() {
        dialog.update({ okLoading: true });
        canceling.value = true;
        try {
          await clientApi.cancelOrder(row.id);
          Message.success(t('orders.index.canceled'));
          await records.loadList();
          dialog.close();
        } catch (error: unknown) {
          Message.error(getErrorMessage(error, t('finance.messages.cancelOrderFailed')));
        } finally {
          canceling.value = false;
          dialog.update({ okLoading: false });
        }

        return false;
      },
    });
  }

  onMounted(records.loadList);

  return { records, canceling, cancelOrder };
}

export function useOrderDetail() {
  const loading = ref(false);
  const canceling = ref(false);
  const detail = shallowRef<OrderRecord | null>(null);

  // 并发守卫：快速切换订单详情时丢弃晚返回的旧请求结果。
  let requestSeq = 0;

  async function loadDetail(id: number | string) {
    const validId = Number(id);
    if (!Number.isInteger(validId) || validId <= 0) {
      // 无效 ID（0/负数/NaN）：失效进行中的请求并复位详情与加载态，避免调用接口。
      invalidateDetail();
      return;
    }
    const seq = ++requestSeq;
    loading.value = true;
    try {
      const res = await clientApi.orderDetail(validId);
      if (seq !== requestSeq) {
        return;
      }
      detail.value = res.data || null;
    } catch (error: unknown) {
      if (seq !== requestSeq) {
        return;
      }
      detail.value = null;
      reportRequestError(error, t('finance.messages.orderDetailLoadFailed'));
    } finally {
      if (seq === requestSeq) {
        loading.value = false;
      }
    }
  }

  function invalidateDetail(): void {
    requestSeq += 1; // 使进行中的旧请求失效
    detail.value = null;
    loading.value = false;
  }

  function cancelOrder(onSuccess?: () => void) {
    if (!detail.value) return;
    const row = detail.value;
    const dialog = Modal.confirm({
      ...{ role: 'dialog', 'aria-modal': true, 'aria-label': t('finance.messages.cancelOrderTitle') },
      title: t('finance.messages.cancelOrderTitle'),
      content: t('finance.messages.cancelOrderTip'),
      okText: t('orders.index.confirmCancel'),
      cancelText: t('orders.index.rethink'),
      async onBeforeOk() {
        dialog.update({ okLoading: true });
        canceling.value = true;
        try {
          await clientApi.cancelOrder(row.id);
          Message.success(t('orders.index.canceled'));
          await loadDetail(row.id);
          onSuccess?.();
          dialog.close();
        } catch (error: unknown) {
          Message.error(getErrorMessage(error, t('finance.messages.cancelOrderFailed')));
        } finally {
          canceling.value = false;
          dialog.update({ okLoading: false });
        }

        return false;
      },
    });
  }

  return {
    loading,
    canceling,
    detail,
    loadDetail,
    invalidateDetail,
    cancelOrder,
  };
}
