import { request } from '@/utils/request';

import type {
  InvoiceDetailResponse,
  InvoiceListParams,
  InvoiceRecord,
  NewCustomerDailySummary,
  NewCustomerSummaryParams,
  OrderListParams,
  OrderRecord,
  RechargeListParams,
  RechargeRecord,
} from './types';

interface V2AdminOrderDetailPayload {
  order?: Record<string, unknown> | null;
}

interface V2AdminInvoiceDetailPayload {
  invoice?: Record<string, unknown> | null;
}

function normalizeV2AdminInvoiceDetail(payload: V2AdminInvoiceDetailPayload): InvoiceDetailResponse {
  const invoice = toRecord(payload.invoice);
  const basic = toRecord(invoice.basic);
  const display = toRecord(invoice.display);
  const financial = toRecord(invoice.financial);
  const order = toRecord(invoice.order);
  const product = toRecord(invoice.product);
  const configuration = toRecord(invoice.configuration);
  const paymentChain = toRecord(invoice.payment_chain);
  const audit = toRecord(invoice.audit);
  const actions = toRecord(invoice.actions);
  const timestamps = toRecord(invoice.timestamps);

  return {
    invoice: {
      id: invoice.id,
      invoice_no: basic.invoice_no,
      user_id: toRecord(invoice.user).id,
      product_spec_snapshot: display.product_spec_snapshot,
      product_spec_display: display.product_spec_display,
      product_display_name: display.product_display_name,
      combined_display_name: display.combined_display_name,
      user: invoice.user,
      order_id: order.id,
      order: invoice.order,
      product_id: product.id,
      product: invoice.product,
      service: invoice.service,
      type: basic.type,
      type_label: basic.type_label,
      scene: invoice.scene,
      amount: financial.amount,
      discount: financial.discount,
      paid_amount: financial.paid_amount,
      payable_amount: financial.payable_amount,
      status: basic.status,
      status_label: basic.status_label,
      raw_status: basic.raw_status,
      raw_status_label: basic.raw_status_label,
      billing_cycle: basic.billing_cycle,
      quantity: basic.quantity,
      summary: display.summary,
      due_date: basic.due_date,
      paid_at: financial.paid_at,
      created_at: timestamps.created_at,
      updated_at: timestamps.updated_at,
      trace_id: audit.trace_id,
      refund_trace_id: audit.refund_trace_id,
      config_snapshot: configuration.config_snapshot,
      config_pricing_snapshot: configuration.config_pricing_snapshot,
      coupon_snapshot: configuration.coupon_snapshot,
      payment_summary: paymentChain.payment_summary,
      can_cancel: actions.can_cancel,
    } as InvoiceRecord,
    payments: Array.isArray(paymentChain.payments) ? (paymentChain.payments as Record<string, unknown>[]) : [],
    items: Array.isArray(invoice.items) ? (invoice.items as Record<string, unknown>[]) : [],
    logs: Array.isArray(invoice.logs) ? (invoice.logs as Record<string, unknown>[]) : [],
  };
}

function normalizeV2AdminOrderDetail(payload: V2AdminOrderDetailPayload): OrderRecord {
  const order = toRecord(payload.order);
  const basic = toRecord(order.basic);
  const financial = toRecord(order.financial);
  const invoice = toRecord(order.invoice);
  const product = toRecord(order.product);
  const coupon = toRecord(order.coupon);
  const configuration = toRecord(order.configuration);
  const paymentChain = toRecord(order.payment_chain);
  const audit = toRecord(order.audit);
  const timestamps = toRecord(order.timestamps);

  return {
    id: order.id as OrderRecord['id'],
    order_no: basic.order_no as string | undefined,
    type: basic.type as string | undefined,
    type_label: basic.type_label as string | undefined,
    status: basic.status as number | string | undefined,
    status_label: basic.status_label as string | undefined,
    billing_cycle: basic.billing_cycle as string | undefined,
    quantity: basic.quantity as number | string | undefined,
    remark: basic.remark,
    amount: financial.amount as number | string | undefined,
    discount: financial.discount as number | string | undefined,
    paid_amount: financial.paid_amount as number | string | undefined,
    paid_at: financial.paid_at as string | undefined,
    user_id: toRecord(order.user).id as number | string | undefined,
    user: order.user as Record<string, unknown> | undefined,
    invoice_id: invoice.id,
    invoice: order.invoice as Record<string, unknown> | null,
    product_id: product.id,
    product_name: product.name as string | undefined,
    product_full_path: product.full_path as string | undefined,
    product_type: product.type as string | undefined,
    service: order.service as Record<string, unknown> | null,
    coupon: order.coupon,
    coupon_code: coupon.code,
    config_snapshot: configuration.config_snapshot,
    config_pricing_snapshot: configuration.config_pricing_snapshot,
    service_snapshot: configuration.service_snapshot as Record<string, unknown> | null | undefined,
    payments: Array.isArray(paymentChain.payments) ? paymentChain.payments : [],
    trace_id: audit.trace_id,
    created_at: timestamps.created_at as string | undefined,
    updated_at: timestamps.updated_at as string | undefined,
  };
}

function toRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' ? (value as Record<string, unknown>) : {};
}

export const invoiceApi = {
  list: (params: InvoiceListParams) =>
    request.get<{ list?: InvoiceRecord[]; total?: number; page?: number; page_size?: number }>({
      url: '/v2/admin/invoices',
      params,
    }),
  detail: async (id: number | string) =>
    normalizeV2AdminInvoiceDetail(await request.get<V2AdminInvoiceDetailPayload>({ url: `/v2/admin/invoices/${id}` })),
  cancel: (id: number | string) => request.post({ url: `/v2/admin/invoices/${id}/cancellations` }),
};

export const orderApi = {
  list: (params: OrderListParams) =>
    request.get<{ list?: OrderRecord[]; total?: number; page?: number; page_size?: number }>({
      url: '/v2/admin/orders',
      params,
    }),
  detail: async (id: number | string) =>
    normalizeV2AdminOrderDetail(await request.get<V2AdminOrderDetailPayload>({ url: `/v2/admin/orders/${id}` })),
};

export const financeMenuApi = {
  recharges: (params: RechargeListParams) =>
    request.get<{ list?: RechargeRecord[]; total?: number; page?: number; page_size?: number }>({
      url: '/v2/admin/finance/recharges',
      params,
    }),
  newCustomerDailySummary: (params: NewCustomerSummaryParams) =>
    request.get<NewCustomerDailySummary>({
      url: '/v2/admin/finance/new-customer-daily-summary',
      params,
    }),
  renewalOrders: (params: OrderListParams) =>
    request.get<{ list?: OrderRecord[]; total?: number; page?: number; page_size?: number }>({
      url: '/v2/admin/finance/renewal-orders',
      params,
    }),
  upgradeOrders: (params: OrderListParams) =>
    request.get<{ list?: OrderRecord[]; total?: number; page?: number; page_size?: number }>({
      url: '/v2/admin/finance/upgrade-orders',
      params,
    }),
};

/*
 * 支付渠道对账。
 *
 * 列表接口与其它 finance 接口一致：后端走 ApiResponseBuilder::pagination，
 * 形状是 { list, total, page, page_size }，页面按 ledger 页既有方式消费。
 */

export interface PaymentReconciliationGatewayOption {
  value: string;
  label: string;
}

export interface PaymentReconciliationBatch {
  id: number;
  gateway_key: string;
  period_start?: string;
  period_end?: string;
  source?: string;
  file_name?: string | null;
  format?: string;
  channel_rows?: number;
  local_rows?: number;
  matched_rows?: number;
  amount_mismatch_rows?: number;
  channel_only_rows?: number;
  local_only_rows?: number;
  channel_total_amount?: string | number | null;
  local_total_amount?: string | number | null;
  diff_total_amount?: string | number | null;
  status?: string;
  operator?: string | null;
  created_at?: string;
  /** 仅批次详情接口返回 */
  match_rate?: number;
  gateway_label?: string;
}

export interface PaymentReconciliationItemRecord {
  id: number;
  mismatch_type: string;
  mismatch_type_label?: string;
  payment_no?: string | null;
  trade_no?: string | null;
  channel_amount?: string | number | null;
  local_amount?: string | number | null;
  diff_amount?: string | number | null;
  paid_at?: string | null;
  detail?: string | null;
  resolved_at?: string | null;
  resolved_by?: string | null;
  resolve_note?: string | null;
}

export interface PaymentReconciliationBatchDetail {
  batch: PaymentReconciliationBatch;
  items: PaymentReconciliationItemRecord[];
}

export interface PaymentReconciliationListParams {
  gateway_key?: string;
  start_date?: string;
  end_date?: string;
  page?: number;
  page_size?: number;
}

export interface PaymentReconciliationImportSummary {
  gateway_key?: string;
  period_start?: string;
  period_end?: string;
  channel_rows?: number;
  local_rows?: number;
  matched_rows?: number;
  amount_mismatch_rows?: number;
  channel_only_rows?: number;
  local_only_rows?: number;
  duplicate_rows?: number;
  channel_total_amount?: string | number;
  local_total_amount?: string | number;
  diff_total_amount?: string | number;
  dry_run?: boolean;
  skipped_rows?: number;
  batch_id?: number | null;
}

export interface PaymentFeeSummaryRow {
  gateway_key: string;
  gateway_label?: string;
  payment_count?: number;
  gross_amount?: string | number;
  fee_amount?: string | number;
  net_amount?: string | number;
  fee_coverage?: number;
}

export interface PaymentFeeSummary {
  period_start?: string;
  period_end?: string;
  gateways?: PaymentFeeSummaryRow[];
  totals?: {
    payment_count?: number;
    gross_amount?: string | number;
    fee_amount?: string | number;
    net_amount?: string | number;
    fee_coverage?: number;
  };
}

/** 与 ledger 页消费的分页形状一致：list / total / page / page_size */
export interface PaymentReconciliationListResult {
  list: PaymentReconciliationBatch[];
  total: number;
  page: number;
  page_size: number;
}

export const paymentReconciliationApi = {
  options: () =>
    request.get<{ gateways?: PaymentReconciliationGatewayOption[] }>({
      url: '/v2/admin/finance/reconciliation-options',
    }),

  list: async (params: PaymentReconciliationListParams): Promise<PaymentReconciliationListResult> => {
    // 后端用 ApiResponseBuilder::pagination 包装，形状是 { list, total, page, page_size }，
    // 与 ledger / invoices 等财务列表接口一致（不是 Laravel paginator 原生形状）
    const payload = await request.get<Partial<PaymentReconciliationListResult>>({
      url: '/v2/admin/finance/reconciliations',
      params,
    });

    return {
      list: Array.isArray(payload?.list) ? payload.list : [],
      total: Number(payload?.total || 0),
      page: Number(payload?.page || 1),
      page_size: Number(payload?.page_size || 20),
    };
  },

  detail: (id: number | string, params?: { mismatch_type?: string; resolved?: string }) =>
    request.get<PaymentReconciliationBatchDetail>({
      url: `/v2/admin/finance/reconciliations/${id}`,
      params,
    }),

  /** 结算单内容由前端读成文本后以 content 提交，不走 multipart */
  import: (data: {
    gateway_key: string;
    period_start: string;
    period_end: string;
    content: string;
    dry_run?: boolean;
  }) =>
    request.post<PaymentReconciliationImportSummary>({
      url: '/v2/admin/finance/reconciliations',
      data,
    }),

  resolveItem: (id: number | string, note: string) =>
    request.post<{
      id: number;
      resolved_at?: string | null;
      resolved_by?: string | null;
      resolve_note?: string | null;
    }>({
      url: `/v2/admin/finance/reconciliation-items/${id}/resolve`,
      data: { note },
    }),

  feeSummary: (params: { start_date: string; end_date: string; gateway_key?: string }) =>
    request.get<PaymentFeeSummary>({
      url: '/v2/admin/finance/payment-fee-summary',
      params,
    }),
};
