import { computed, reactive, ref, shallowRef } from 'vue';

import type { ApiEnvelope, ClientFinanceListParams, PagedList } from '@/types/client';

import { resolveQuickDateRange } from './dateFilters';

export type QuickFilter = 'all' | 'week' | 'month' | 'pending';

export function useFinanceList<T>(
  fetchRecords: (params: ClientFinanceListParams) => Promise<ApiEnvelope<PagedList<T>>>,
  failureMessage: string,
) {
  const list = shallowRef<T[]>([]);
  const total = ref(0);
  const loading = ref(false);
  const listError = ref('');
  const filters = reactive({
    page: 1,
    page_size: 10,
    keyword: '',
    status: undefined as number | string | undefined,
    type: undefined as string | undefined,
    start_date: '',
    end_date: '',
  });
  const quickFilter = ref<QuickFilter | null>('all');
  const invalidDates = computed(() => Boolean(filters.end_date && filters.start_date > filters.end_date));
  let requestId = 0;

  async function loadList() {
    // 快速切换条件时，只有最后一次请求可以更新结果和加载状态。
    const id = ++requestId;
    if (invalidDates.value) {
      loading.value = false;
      return;
    }
    loading.value = true;
    listError.value = '';
    const { page, page_size, keyword, status, type, start_date, end_date } = filters;
    const params: ClientFinanceListParams = { page, page_size };
    if (keyword?.trim()) params.keyword = keyword.trim();
    if (status != null && status !== '') params.status = status;
    if (type) params.type = type;
    if (start_date) params.start_date = start_date;
    if (end_date) params.end_date = end_date;

    try {
      const { data } = await fetchRecords(params);
      if (id !== requestId) return;
      list.value = Array.isArray(data?.list) ? data.list : [];
      total.value = Number(data?.total || 0);
      if (total.value > 0 && page > Math.ceil(total.value / page_size)) {
        filters.page = Math.ceil(total.value / page_size);
        await loadList();
      }
    } catch (error) {
      if (id !== requestId) return;
      list.value = [];
      total.value = 0;
      listError.value = error instanceof Error && error.message ? error.message : failureMessage;
    } finally {
      if (id === requestId) loading.value = false;
    }
  }

  function search() {
    filters.page = 1;
    if (!filters.start_date && !filters.end_date) {
      quickFilter.value = filters.status === 0 ? 'pending' : 'all';
    }
    void loadList();
  }

  function changeDates(start = '', end = '') {
    filters.start_date = start;
    filters.end_date = end;
    quickFilter.value = null;
    search();
  }

  function applyQuickFilter(key: QuickFilter) {
    quickFilter.value = key;
    filters.status = key === 'pending' ? 0 : undefined;
    filters.type = undefined;
    const range = resolveQuickDateRange(key);
    filters.start_date = range.start_date || '';
    filters.end_date = range.end_date || '';
    search();
  }

  function reset() {
    filters.keyword = '';
    applyQuickFilter('all');
  }

  return {
    list,
    total,
    loading,
    listError,
    filters,
    quickFilter,
    invalidDates,
    search,
    changeDates,
    applyQuickFilter,
    reset,
    loadList,
  };
}
