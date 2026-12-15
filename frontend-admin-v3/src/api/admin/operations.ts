import { request } from '@/utils/request';

/**
 * 客户运营：工单满意度、客户关怀、站内信群发。
 */

export interface SatisfactionSummary {
  total: number;
  average: number;
  positive_rate: number;
  distribution: Array<{ rating: number; count: number }>;
}

export interface NegativeTicketRecord {
  id: number;
  subject: string;
  department: string;
  rating: number;
  comment: string;
  rated_at?: string | null;
  user?: { email: string; nickname: string };
  assignee?: { username: string; nickname: string } | null;
}

export interface CustomerCareConfig {
  enabled: boolean;
  expiring_enabled: boolean;
  expiring_days: number;
  low_balance_enabled: boolean;
  low_balance_threshold: string;
  inactive_enabled: boolean;
  inactive_days: number;
  churn_days: number;
  dedupe_days: number;
}

export interface BroadcastBatchRecord {
  id: number;
  title: string;
  status: string;
  status_label: string;
  marketing: boolean;
  target_count: number;
  sent_count: number;
  failed_count: number;
  created_at?: string | null;
  finished_at?: string | null;
}

export const operationsApi = {
  // ── 工单满意度 ──
  satisfactionSummary: (params?: Record<string, unknown>) =>
    request.get<SatisfactionSummary>({ url: '/v2/admin/tickets/satisfaction/summary', params }),

  negativeTickets: (params?: Record<string, unknown>) =>
    request.get<{ list: NegativeTicketRecord[]; total: number; page: number; page_size: number }>({
      url: '/v2/admin/tickets/satisfaction/negative',
      params,
    }),

  // ── 客户关怀 ──
  customerCareConfig: () => request.get<CustomerCareConfig>({ url: '/v2/admin/customer-care/config' }),

  saveCustomerCareConfig: (data: Record<string, unknown>) =>
    request.put<CustomerCareConfig>({ url: '/v2/admin/customer-care/config', data }),

  runCustomerCare: () => request.post<{ summary: Record<string, number> }>({ url: '/v2/admin/customer-care/run' }),

  // ── 站内信群发 ──
  broadcastPreview: (params?: Record<string, unknown>) =>
    request.get<{ count: number }>({ url: '/v2/admin/broadcasts/preview', params }),

  broadcastList: (params?: Record<string, unknown>) =>
    request.get<{ list: BroadcastBatchRecord[]; total: number; page: number; page_size: number }>({
      url: '/v2/admin/broadcasts',
      params,
    }),

  broadcastDetail: (id: number | string) =>
    request.get<{ batch: BroadcastBatchRecord & { content: string; filters: Record<string, unknown> } }>({
      url: `/v2/admin/broadcasts/${id}`,
    }),

  sendBroadcast: (data: Record<string, unknown>) =>
    request.post<{
      id: number;
      status: string;
      target_count: number;
      sent_count: number;
      failed_count: number;
    }>({ url: '/v2/admin/broadcasts', data }),
};

export default operationsApi;
