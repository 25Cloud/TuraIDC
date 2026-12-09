import { request } from '@/utils/request';

export interface AdminOrderQuotePayload {
  user_id: number;
  product_id: number;
  billing_cycle: string;
  quantity?: number;
  config?: Record<string, unknown>;
  user_coupon_id?: number | null;
}

export interface AdminOrderQuoteResult {
  product_id?: number;
  quote_token?: string;
  quote_expires_at?: string;
  billing_cycle?: string;
  quantity?: number;
  base_amount?: string;
  config_amount?: string;
  setup_fee?: string;
  subtotal_amount?: string;
  discount_amount?: string;
  total_amount?: string;
  original_total_amount?: string;
  agent_amount?: string;
  agent_discount_rate?: string | number;
  coupon?: Record<string, unknown> | null;
  available_coupons?: Array<Record<string, unknown>>;
  [key: string]: unknown;
}

export interface AdminOrderStorePayload extends AdminOrderQuotePayload {
  quote_token: string;
  settle?: 'invoice' | 'paid';
  remark?: string;
}

export const adminOrderApi = {
  quote: (data: AdminOrderQuotePayload) => request.post<AdminOrderQuoteResult>({ url: '/v2/admin/orders/quote', data }),
  store: (data: AdminOrderStorePayload) =>
    request.post<{ invoice?: Record<string, unknown>; settled?: boolean }>({ url: '/v2/admin/orders', data }),
};
