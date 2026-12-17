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

  // 返回结构随业务开关变化：
  //   - 关闭时：{ status: 'disabled', reason: 'config_disabled' }
  //   - 启用时：{ status: 'ok', expiring: n, low_balance: n, inactive: n, skipped: n }
  // 用宽松的联合类型而不是 Record<string, number>：后者会让 status 字段
  // 被当成数字，调用方写 result.status === 'disabled' 时类型检查通不过。
  runCustomerCare: () =>
    request.post<{
      summary: {
        status?: 'ok' | 'disabled';
        reason?: string;
        expiring?: number;
        low_balance?: number;
        inactive?: number;
        skipped?: number;
      };
    }>({ url: '/v2/admin/customer-care/run' }),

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
