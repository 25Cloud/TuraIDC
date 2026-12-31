import { Message, Modal } from '@arco-design/web-vue';
import { reactive, ref } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type {
  ConsoleSelectOption,
  FinanceLedgerRecord,
  FinanceLedgerSummary,
  MonitorChartRecord,
  MonitorRangePayload,
  NatForwardingRecord,
  PagedList,
  ServiceIsoBootOrderOption,
  ServiceIsoImage,
  ServiceOperationLogRecord,
  ServiceOperationLogSummary,
  ServiceSnapshotRecord,
  SnapshotDisk,
  SnapshotPolicy,
} from '@/types/client';

import { resolveErrorMessage } from './useConsoleCore';

type MonitorRangePreset = '3h' | '24h' | '7d' | '30d';

function createEmptyLogsState() {
  return {
    loading: false,
    /** 是否已经拿到过一份有效数据 */
    loaded: false,
    error: '',
    list: [] as ServiceOperationLogRecord[],
    total: 0,
    page: 1,
    page_size: 10,
    category: '',
    keyword: '',
    summary: {
      total: 0,
      today_total: 0,
      latest_created_at: '',
      service_name: '',
    } as ServiceOperationLogSummary,
  };
}

function createEmptyFinanceState() {
  return {
    loading: false,
    /** 是否已经拿到过一份有效数据 */
    loaded: false,
    list: [] as FinanceLedgerRecord[],
    total: 0,
    error: '',
    page: 1,
    page_size: 10,
    summary: {
      total_in: '0.00',
      total_out: '0.00',
      refund_in: '0.00',
      total_count: 0,
    } as FinanceLedgerSummary,
  };
}

export interface UseConsoleTabsOptions {
  serviceId: { value: number };
}

export function useConsoleTabs(options: UseConsoleTabsOptions) {
  const { serviceId } = options;

  const monitorState = reactive({
    loading: false,
    /** 是否已经拿到过一份有效数据：区分「首次加载遮罩」与「后台刷新保留内容」 */
    loaded: false,
    range: '3h' as MonitorRangePreset,
    window: null as MonitorRangePayload | null,
    supported: true,
    message: '',
    error: '',
    charts: [] as MonitorChartRecord[],
  });

  const natState = reactive({
    loading: false,
    /** 是否已经拿到过一份有效数据：区分「首次加载遮罩」与「后台刷新保留内容」 */
    loaded: false,
    submitting: false,
    supported: true,
    message: '',
    error: '',
    can_create: false,
    protocols: [] as ConsoleSelectOption[],
    list: [] as NatForwardingRecord[],
  });
  const natVisible = ref(false);
  const natForm = reactive({ name: '', ext_port: '', int_port: '', protocol: '' });

  /** 快照 / 备份面板（同一接口返回两段列表） */
  const snapshotState = reactive({
    loading: false,
    /** 是否已经拿到过一份有效数据 */
    loaded: false,
    submitting: false,
    supported: true,
    message: '',
    error: '',
    can_create: false,
    disks: [] as SnapshotDisk[],
    policies: [] as SnapshotPolicy[],
    scheduled: false,
    policyLoadFailed: false,
    snapshots: [] as ServiceSnapshotRecord[],
    backups: [] as ServiceSnapshotRecord[],
  });
  const snapshotVisible = ref(false);
  // 选择值按字符串收取，提交时仍沿用后端要求的快照类型。
  const snapshotForm = reactive({ name: '', type: 'snap', disk_key: '', keep_days: 7 });

  /** ISO / 启动项面板 */
  const isoState = reactive({
    loading: false,
    /** 是否已经拿到过一份有效数据 */
    loaded: false,
    submitting: false,
    supported: true,
    message: '',
    error: '',
    can_mount: false,
    can_unmount: false,
    can_set_bootorder: false,
    current_iso: '',
    current_iso_name: '',
    bootorder: '',
    bootorder_label: '',
    bootorder_options: [] as ServiceIsoBootOrderOption[],
    images: [] as ServiceIsoImage[],
  });
  const isoForm = reactive({ iso_id: '' });

  const logsState = reactive(createEmptyLogsState());
  const financeState = reactive(createEmptyFinanceState());
  const loadedTabs = reactive({
    monitor: false,
    security: false,
    nat: false,
    snapshot: false,
    iso: false,
    logs: false,
    finance: false,
  });

  /**
   * 切换实例时复位「已加载」标记。
   *
   * 遮罩判定用的 loaded 必须一起复位，否则会拿着上一个实例的 true 直接渲染新面板的
   * 空态 —— 看起来像「这个实例没有数据」，其实是残留标记。
   */
  function resetLazyTabs() {
    // 同时失效四个槽位的在途请求：切实例后晚返回的旧实例响应不得写入新面板，
    // 也不得把旧实例的数据行留在新实例的面板里。
    monitorRequestSeq += 1;
    natRequestSeq += 1;
    snapshotRequestSeq += 1;
    isoRequestSeq += 1;
    logsRequestSeq += 1;
    financeRequestSeq += 1;
    loadedTabs.monitor = false;
    loadedTabs.security = false;
    loadedTabs.nat = false;
    loadedTabs.snapshot = false;
    loadedTabs.iso = false;
    loadedTabs.logs = false;
    loadedTabs.finance = false;
    monitorState.loaded = false;
    monitorState.error = '';
    natState.loaded = false;
    natState.error = '';
    snapshotState.loaded = false;
    snapshotState.scheduled = false;
    snapshotState.policyLoadFailed = false;
    snapshotState.disks = [];
    snapshotState.policies = [];
    snapshotVisible.value = false;
    snapshotState.error = '';
    snapshotState.snapshots = [];
    snapshotState.backups = [];
    snapshotVisible.value = false;
    isoState.loaded = false;
    isoState.error = '';
    isoState.images = [];
    isoState.bootorder_options = [];
    isoForm.iso_id = '';
    logsState.loaded = false;
    logsState.error = '';
    financeState.loaded = false;
    financeState.error = '';
  }

  // 并发守卫：监控的时间范围切换/刷新、日志与流水的翻页筛选都会重复触发同一槽位；
  // 跨实例复用面板时，旧实例的慢响应还可能把上一个实例的数据写进当前面板。
  let monitorRequestSeq = 0;
  let natRequestSeq = 0;
  let snapshotRequestSeq = 0;
  let isoRequestSeq = 0;
  let logsRequestSeq = 0;
  let financeRequestSeq = 0;

  async function loadMonitor(force = false) {
    const seq = ++monitorRequestSeq;
    const id = serviceId.value;
    monitorState.loading = true;
    monitorState.error = '';
    try {
      const params: Record<string, unknown> = { range: monitorState.range };
      if (force) params.fresh = 1;
      const res = await clientApi.serviceMonitorBatch(id, params, { timeout: 12000 });
      if (seq !== monitorRequestSeq || serviceId.value !== id) return;
      const payload = res.data || {};
      monitorState.supported = payload.supported !== false;
      monitorState.message = String(payload.message || '');
      monitorState.window = payload.range || null;
      monitorState.charts = Array.isArray(payload.charts) ? payload.charts : [];
      monitorState.loaded = true;
    } catch (error: unknown) {
      if (seq !== monitorRequestSeq || serviceId.value !== id) return;
      monitorState.error = resolveErrorMessage(error, t('serviceConsole.errors.monitorLoadFailed'));
    } finally {
      if (seq === monitorRequestSeq && serviceId.value === id) {
        monitorState.loading = false;
      }
    }
  }

  async function loadNatForwardings() {
    const seq = ++natRequestSeq;
    const id = serviceId.value;
    natState.loading = true;
    natState.error = '';
    try {
      const res = await clientApi.serviceNatForwardings(id);
      if (seq !== natRequestSeq || serviceId.value !== id) return;
      const payload = res.data || {};
      natState.supported = payload.supported !== false;
      natState.message = String(payload.message || '');
      natState.error = String(payload.error || '');
      natState.can_create = Boolean(payload.can_create);
      natState.protocols = Array.isArray(payload.protocols) ? payload.protocols : [];
      natState.list = Array.isArray(payload.list) ? payload.list : [];
      natState.loaded = true;
    } catch (error: unknown) {
      if (seq !== natRequestSeq || serviceId.value !== id) return;
      natState.error = resolveErrorMessage(error, t('serviceConsole.errors.natLoadFailed'));
    } finally {
      if (seq === natRequestSeq && serviceId.value === id) {
        natState.loading = false;
      }
    }
  }

  function openNatForwardingDialog() {
    natForm.name = '';
    natForm.ext_port = '';
    natForm.int_port = '';
    natForm.protocol = String(natState.protocols[0]?.value || '');
    natVisible.value = true;
  }

  async function submitNatForwarding(): Promise<boolean> {
    if (natState.submitting) return false;
    const name = natForm.name.trim();
    const externalPort = natForm.ext_port.trim();
    const internalPort = natForm.int_port.trim();
    const protocol = natForm.protocol.trim();

    if (!name || !internalPort || !protocol) {
      Message.warning(t('serviceConsole.portForward.incomplete'));
      return false;
    }

    if (!isValidPort(internalPort) || (externalPort !== '' && !isValidPort(externalPort))) {
      Message.warning(t('serviceConsole.portForward.invalidRange'));
      return false;
    }

    natState.submitting = true;
    try {
      const response = await clientApi.createNatForwarding(serviceId.value, {
        name,
        ext_port: externalPort || undefined,
        int_port: internalPort,
        protocol,
      });
      natVisible.value = false;
      const message = String((response.data as { message?: unknown } | undefined)?.message || '').trim();
      Message.success(message || t('serviceConsole.nat.createSuccess'));
      await loadNatForwardings();
      return true;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.nat.createFailed')));
      return false;
    } finally {
      natState.submitting = false;
    }
  }

  function deleteNatForwarding(forwarding: NatForwardingRecord) {
    const forwardingId = Number(forwarding.id || 0);
    if (!forwardingId || forwarding.can_delete === false) return;

    const id = serviceId.value;
    Modal.confirm({
      title: t('serviceConsole.nat.deleteHeader'),
      content: t('serviceConsole.nat.deleteBody', { name: String(forwarding.name || forwardingId) }),
      okButtonProps: { status: 'warning' },
      okText: t('common.confirmDelete'),
      cancelText: t('common.cancel'),
      maskClosable: false,
      onBeforeOk: async () => {
        if (serviceId.value !== id || natState.submitting) return false;
        natState.submitting = true;
        try {
          const response = await clientApi.deleteNatForwarding(id, forwardingId);
          const message = String((response.data as { message?: unknown } | undefined)?.message || '').trim();
          Message.success(message || t('serviceConsole.nat.deleteSuccess'));
          await loadNatForwardings();
          return true;
        } catch (error: unknown) {
          Message.error(resolveErrorMessage(error, t('serviceConsole.nat.deleteFailed')));
          return false;
        } finally {
          natState.submitting = false;
        }
      },
    });
  }

  /**
   * 拉快照 / 备份列表。
   *
   * 一个接口同时回两段列表与 supported/error 三态；前端只负责展示与二次确认，
   * 驱动支不支持由后端 `supported` 说了算。
   */
  async function loadSnapshots() {
    const seq = ++snapshotRequestSeq;
    const id = serviceId.value;
    snapshotState.loading = true;
    snapshotState.error = '';
    try {
      const res = await clientApi.serviceSnapshots(id);
      if (seq !== snapshotRequestSeq || serviceId.value !== id) return;
      const payload = res.data || {};
      snapshotState.supported = payload.supported !== false;
      snapshotState.message = String(payload.message || '');
      snapshotState.error = String(payload.error || '');
      snapshotState.disks = Array.isArray(payload.disks) ? payload.disks : [];
      snapshotState.scheduled = Array.isArray(payload.disks);
      snapshotState.policyLoadFailed = snapshotState.scheduled && !Array.isArray(payload.policies);
      snapshotState.policies = payload.policies ?? [];
      snapshotState.can_create =
        Boolean(payload.can_create) && (!snapshotState.scheduled || snapshotState.disks.length > 0);
      snapshotState.snapshots = Array.isArray(payload.snapshots) ? payload.snapshots : [];
      snapshotState.backups = Array.isArray(payload.backups) ? payload.backups : [];
      snapshotState.loaded = true;
    } catch (error: unknown) {
      if (seq !== snapshotRequestSeq || serviceId.value !== id) return;
      snapshotState.snapshots = [];
      snapshotState.backups = [];
      snapshotState.can_create = false;
      snapshotState.scheduled = false;
      snapshotState.error = resolveErrorMessage(error, t('serviceConsole.errors.snapshotLoadFailed'));
    } finally {
      if (seq === snapshotRequestSeq && serviceId.value === id) {
        snapshotState.loading = false;
      }
    }
  }

  function openSnapshotDialog() {
    snapshotForm.name = '';
    snapshotForm.type = 'snap';
    snapshotForm.disk_key = snapshotState.disks[0]?.key ?? '';
    snapshotForm.keep_days = 7;
    snapshotVisible.value = true;
  }

  async function submitSnapshot(): Promise<boolean> {
    if (snapshotState.submitting) return false;

    const name = snapshotForm.name.trim();
    if (name === '') {
      Message.warning(t('serviceConsole.snapshot.nameRequired'));
      return false;
    }

    snapshotState.submitting = true;
    try {
      const response = await clientApi.createServiceSnapshot(serviceId.value, {
        name,
        type: snapshotForm.type,
        ...(snapshotState.scheduled ? { disk_key: snapshotForm.disk_key, keep_days: snapshotForm.keep_days } : {}),
      });
      snapshotVisible.value = false;
      Message.success(resolveBackendMessage(response.data, t('serviceConsole.snapshot.createSuccess')));
      await loadSnapshots();
      return true;
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.snapshot.createFailed')));
      return false;
    } finally {
      snapshotState.submitting = false;
    }
  }

  function deleteSnapshot(record: ServiceSnapshotRecord) {
    const snapshotId = record.id;
    if (snapshotId === undefined || snapshotId === null || record.can_delete === false) return;

    const name = String(record.name || snapshotId);
    const id = serviceId.value;
    Modal.confirm({
      title: t('serviceConsole.snapshot.deleteHeader'),
      content: t('serviceConsole.snapshot.deleteBody', { name }),
      okButtonProps: { status: 'warning' },
      okText: t('common.confirmDelete'),
      cancelText: t('common.cancel'),
      maskClosable: false,
      onBeforeOk: async () => {
        if (serviceId.value !== id || snapshotState.submitting) return false;
        snapshotState.submitting = true;
        try {
          const response = await clientApi.deleteServiceSnapshot(id, snapshotId);
          Message.success(resolveBackendMessage(response.data, t('serviceConsole.snapshot.deleteSuccess')));
          await loadSnapshots();
          return true;
        } catch (error: unknown) {
          Message.error(resolveErrorMessage(error, t('serviceConsole.snapshot.deleteFailed')));
          return false;
        } finally {
          snapshotState.submitting = false;
        }
      },
    });
  }

  /** 回滚会覆盖实例数据，所以必须走二次确认（文案里明说「实例数据将被覆盖」） */
  function restoreSnapshot(record: ServiceSnapshotRecord) {
    const snapshotId = record.id;
    if (snapshotId === undefined || snapshotId === null || record.can_restore === false) return;

    const name = String(record.name || snapshotId);
    const id = serviceId.value;
    Modal.confirm({
      title: t('serviceConsole.snapshot.restoreHeader'),
      content: t('serviceConsole.snapshot.restoreBody', { name }),
      okButtonProps: { status: 'warning' },
      okText: t('serviceConsole.snapshot.restoreConfirm'),
      cancelText: t('common.cancel'),
      maskClosable: false,
      onBeforeOk: async () => {
        if (serviceId.value !== id || snapshotState.submitting) return false;
        snapshotState.submitting = true;
        try {
          const response = await clientApi.restoreServiceSnapshot(id, snapshotId);
          Message.success(resolveBackendMessage(response.data, t('serviceConsole.snapshot.restoreSuccess')));
          await loadSnapshots();
          return true;
        } catch (error: unknown) {
          Message.error(resolveErrorMessage(error, t('serviceConsole.snapshot.restoreFailed')));
          return false;
        } finally {
          snapshotState.submitting = false;
        }
      },
    });
  }

  /** ISO / 启动项面板：镜像列表、当前挂载、启动项选项都由后端下发 */
  async function loadIsoPanel() {
    const seq = ++isoRequestSeq;
    const id = serviceId.value;
    isoState.loading = true;
    isoState.error = '';
    try {
      const res = await clientApi.serviceIsoPanel(id);
      if (seq !== isoRequestSeq || serviceId.value !== id) return;
      const payload = res.data || {};
      isoState.supported = payload.supported !== false;
      isoState.message = String(payload.message || '');
      isoState.error = String(payload.error || '');
      isoState.can_mount = Boolean(payload.can_mount);
      isoState.can_unmount = Boolean(payload.can_unmount);
      isoState.can_set_bootorder = Boolean(payload.can_set_bootorder);
      isoState.current_iso = String(payload.current_iso || '');
      isoState.current_iso_name = String(payload.current_iso_name || '');
      isoState.bootorder = String(payload.bootorder || '');
      isoState.bootorder_label = String(payload.bootorder_label || '');
      isoState.bootorder_options = Array.isArray(payload.bootorder_options) ? payload.bootorder_options : [];
      isoState.images = Array.isArray(payload.images) ? payload.images : [];
      // 已挂载的镜像不在候选里时清掉旧选择，避免下一次挂载带上过期 id
      if (isoForm.iso_id !== '' && !isoState.images.some((item) => String(item.id) === isoForm.iso_id)) {
        isoForm.iso_id = '';
      }
      isoState.loaded = true;
    } catch (error: unknown) {
      if (seq !== isoRequestSeq || serviceId.value !== id) return;
      isoState.images = [];
      isoState.bootorder_options = [];
      isoState.error = resolveErrorMessage(error, t('serviceConsole.errors.isoLoadFailed'));
    } finally {
      if (seq === isoRequestSeq && serviceId.value === id) {
        isoState.loading = false;
      }
    }
  }

  async function mountIso() {
    if (isoState.submitting) return;

    const isoId = isoForm.iso_id.trim();
    if (isoId === '') {
      Message.warning(t('serviceConsole.iso.selectRequired'));
      return;
    }

    isoState.submitting = true;
    try {
      const response = await clientApi.mountServiceIso(serviceId.value, { iso_id: isoId });
      isoForm.iso_id = '';
      Message.success(resolveBackendMessage(response.data, t('serviceConsole.iso.mountSuccess')));
      await loadIsoPanel();
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.iso.mountFailed')));
    } finally {
      isoState.submitting = false;
    }
  }

  async function unmountIso() {
    if (isoState.submitting) return;

    isoState.submitting = true;
    try {
      const response = await clientApi.unmountServiceIso(serviceId.value);
      Message.success(resolveBackendMessage(response.data, t('serviceConsole.iso.unmountSuccess')));
      await loadIsoPanel();
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.iso.unmountFailed')));
    } finally {
      isoState.submitting = false;
    }
  }

  /** 启动项改完立即提交；失败时回拉一次面板，把单选框复原成后端真实值 */
  async function setIsoBootOrder(value: unknown) {
    const bootorder = String(value ?? '').trim();
    if (bootorder === '' || bootorder === isoState.bootorder || isoState.submitting) return;

    isoState.submitting = true;
    try {
      const response = await clientApi.setServiceIsoBootOrder(serviceId.value, { bootorder });
      Message.success(resolveBackendMessage(response.data, t('serviceConsole.iso.bootOrderSuccess')));
    } catch (error: unknown) {
      Message.error(resolveErrorMessage(error, t('serviceConsole.iso.bootOrderFailed')));
    } finally {
      isoState.submitting = false;
    }

    await loadIsoPanel();
  }

  /**
   * @param silent 预热阶段传 true：不出 toast，错误留在面板内由错误态统一呈现
   */
  async function loadLogs(silent = false) {
    const seq = ++logsRequestSeq;
    const id = serviceId.value;
    logsState.loading = true;
    logsState.error = '';
    try {
      const params: Record<string, unknown> = { page: logsState.page, page_size: logsState.page_size };
      if (logsState.category) params.category = logsState.category;
      if (logsState.keyword.trim()) params.keyword = logsState.keyword.trim();
      const res = await clientApi.serviceOperationLogs(id, params);
      if (seq !== logsRequestSeq || serviceId.value !== id) return;
      const payload: PagedList<ServiceOperationLogRecord> & { summary?: ServiceOperationLogSummary } = res.data || {
        list: [],
        total: 0,
      };
      logsState.list = Array.isArray(payload.list) ? payload.list : [];
      logsState.total = Number(payload.total || 0);
      logsState.summary = { ...logsState.summary, ...(payload.summary || {}) };
      logsState.loaded = true;
    } catch (error: unknown) {
      if (seq !== logsRequestSeq || serviceId.value !== id) return;
      logsState.error = resolveErrorMessage(error, t('serviceConsole.errors.logsLoadFailed'));
      if (!silent) Message.error(logsState.error);
    } finally {
      if (seq === logsRequestSeq && serviceId.value === id) {
        logsState.loading = false;
      }
    }
  }

  /**
   * @param silent 预热阶段传 true：不出 toast，错误留在面板内由错误态统一呈现
   */
  async function loadFinanceLogs(silent = false) {
    const seq = ++financeRequestSeq;
    const id = serviceId.value;
    financeState.loading = true;
    try {
      financeState.error = '';
      const params: Record<string, unknown> = {
        page: financeState.page,
        page_size: financeState.page_size,
        tab: 'invoices',
        service_id: id,
      };
      const [listRes, summaryRes] = await Promise.all([
        clientApi.financeLedger(params),
        clientApi.financeLedgerSummary({ tab: 'invoices', service_id: id }),
      ]);
      if (seq !== financeRequestSeq || serviceId.value !== id) return;
      const listPayload: PagedList<FinanceLedgerRecord> = listRes.data || { list: [], total: 0 };
      const summaryPayload = summaryRes.data || {};
      financeState.list = Array.isArray(listPayload.list) ? listPayload.list : [];
      financeState.total = Number(listPayload.total || 0);
      financeState.summary = { ...financeState.summary, ...summaryPayload };
      financeState.loaded = true;
    } catch (error: unknown) {
      if (seq !== financeRequestSeq || serviceId.value !== id) return;
      financeState.list = [];
      financeState.total = 0;
      financeState.error = resolveErrorMessage(error, t('serviceConsole.errors.financeLoadFailed'));
      if (!silent) Message.error(financeState.error);
    } finally {
      if (seq === financeRequestSeq && serviceId.value === id) {
        financeState.loading = false;
      }
    }
  }

  return {
    monitorState,
    natState,
    natVisible,
    natForm,
    snapshotState,
    snapshotVisible,
    snapshotForm,
    isoState,
    isoForm,
    logsState,
    financeState,
    loadedTabs,
    resetLazyTabs,
    loadMonitor,
    loadNatForwardings,
    openNatForwardingDialog,
    submitNatForwarding,
    deleteNatForwarding,
    loadSnapshots,
    openSnapshotDialog,
    submitSnapshot,
    deleteSnapshot,
    restoreSnapshot,
    loadIsoPanel,
    mountIso,
    unmountIso,
    setIsoBootOrder,
    loadLogs,
    loadFinanceLogs,
  };
}

/** 写操作后端只回一句人话，优先用它；拿不到才退回本地文案 */
function resolveBackendMessage(payload: unknown, fallback: string): string {
  const message = String((payload as { message?: unknown } | undefined)?.message || '').trim();

  return message !== '' ? message : fallback;
}

function isValidPort(value: string): boolean {
  const port = Number(value);

  return Number.isInteger(port) && port >= 1 && port <= 65535;
}
