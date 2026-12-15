import { request } from '@/utils/request';

/**
 * 税务发票（开票）管理端接口。
 *
 * 注意与 finance.ts 里的 invoices（账单）区分：
 * 账单是"该收多少"，这里是"把已付账单开成税务发票"。
 */

export interface TaxInvoiceApplicationRecord {
  id: number;
  application_no: string;
  user_id: number;
  company_name: string;
  tax_no: string;
  invoice_kind: string;
  invoice_kind_label: string;
  amount: string;
  status: string;
  status_label: string;
  reject_reason: string;
  invoice_count: number;
  created_at?: string | null;
  reviewed_at?: string | null;
  issued_at?: string | null;
}

export interface TaxInvoiceApplicationDetail extends TaxInvoiceApplicationRecord {
  title_snapshot?: Record<string, unknown>;
  remark?: string;
  express_company?: string;
  express_no?: string;
  license_path?: string;
  contact_name?: string;
  contact_phone?: string;
  user?: {
    id: number;
    email: string;
    nickname: string;
    phone: string;
  };
}

export interface TaxInvoiceIssuedRecord {
  id: number;
  tax_invoice_no: string;
  invoice_code: string;
  amount: string;
  status: string;
  status_label: string;
  file_path: string;
  voided_at?: string | null;
  void_reason: string;
}

export interface TaxInvoiceListParams {
  page?: number;
  page_size?: number;
  status?: string;
  invoice_kind?: string;
  keyword?: string;
  user_id?: number;
  start_date?: string;
  end_date?: string;
}

export const taxInvoiceApi = {
  applications: (params?: TaxInvoiceListParams) =>
    request.get<{ list: TaxInvoiceApplicationRecord[]; total: number; page: number; page_size: number }>({
      url: '/v2/admin/tax-invoices/applications',
      params,
    }),

  detail: (id: number | string) =>
    request.get<{
      application: TaxInvoiceApplicationDetail;
      invoices: Array<{ invoice_id: number; invoice_no: string; amount: string; paid_at?: string | null }>;
      tax_invoices: TaxInvoiceIssuedRecord[];
    }>({
      url: `/v2/admin/tax-invoices/applications/${id}`,
    }),

  approve: (id: number | string) =>
    request.post<{ status: string; status_label: string }>({
      url: `/v2/admin/tax-invoices/applications/${id}/approve`,
    }),

  reject: (id: number | string, reason: string) =>
    request.post<{ status: string; status_label: string }>({
      url: `/v2/admin/tax-invoices/applications/${id}/reject`,
      data: { reason },
    }),

  issue: (id: number | string, data: { tax_invoice_no: string; invoice_code?: string; file_path?: string }) =>
    request.post<{ id: number; tax_invoice_no: string }>({
      url: `/v2/admin/tax-invoices/applications/${id}/issue`,
      data,
    }),

  ship: (id: number | string, data: { express_company: string; express_no: string }) =>
    request.post<{ status: string; status_label: string }>({
      url: `/v2/admin/tax-invoices/applications/${id}/ship`,
      data,
    }),

  voidTaxInvoice: (taxInvoiceId: number | string, reason: string) =>
    request.post<{ status: string; status_label: string }>({
      url: `/v2/admin/tax-invoices/${taxInvoiceId}/void`,
      data: { reason },
    }),
};

export default taxInvoiceApi;
