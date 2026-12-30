import type { MonitorFilters, MonitorReport } from '@shared/apiMonitor';
import { buildMonitorParams } from '@shared/apiMonitor';

import { request } from '@/utils/request';

export interface OpenApiConfigPayload {
  enabled?: number;
  require_phone?: number;
  require_verified?: number;
  max_keys_per_user?: number;
  rate_limit?: number;
  write_rate_limit?: number;
  usage_log_retention_days?: number;
}

export interface OpenApiKeyUser {
  id?: number;
  email?: string;
  phone?: string;
  nickname?: string;
  status?: number;
}

export interface OpenApiKeyRecord {
  id: number;
  name?: string;
  key_prefix?: string;
  secret_last4?: string;
  scopes?: Record<string, 'read' | 'write'>;
  expires_at?: string | null;
  ip_allowlist?: string[];
  status?: 'enabled' | 'disabled';
  last_used_at?: string | null;
  created_at?: string;
  user?: OpenApiKeyUser | null;
}

export interface OpenApiUsageLogRecord {
  id?: number;
  user_id?: number;
  method?: string;
  path?: string;
  status_code?: number;
  ip?: string;
  duration_ms?: number;
  created_at?: string;
}

export interface OpenApiKeyListResponse {
  list?: OpenApiKeyRecord[];
  total?: number;
  page?: number;
  page_size?: number;
}

export interface OpenApiUsageLogListResponse {
  list?: OpenApiUsageLogRecord[];
  total?: number;
  page?: number;
  page_size?: number;
}

export const openApiApi = {
  getConfig: async () => {
    const response = await request.get<OpenApiConfigPayload>({ url: '/v2/admin/open-api/config' });
    return response;
  },
  /**
   * 全站开放接口调用监控。
   *
   * - days / status / key_id / user_id 均按主分支后端校验范围传参；
   * - 关闭通用重试（监控失败由页面内联提示重试，避免 5xx 时叠发多次请求）；
   * - 关闭 GET 自动时间戳，改用 Cache-Control/Pragma 请求头配合后端 private, no-store。
   */
  monitor: async (filters: MonitorFilters) => {
    const response = await request.get<MonitorReport>(
      {
        url: '/v2/admin/open-api/monitor',
        params: buildMonitorParams(filters, { admin: true }),
        headers: { 'Cache-Control': 'no-cache', Pragma: 'no-cache' },
      },
      { retry: { count: 0, delay: 0 }, joinTime: false },
    );
    return response;
  },
  saveConfig: (data: OpenApiConfigPayload) =>
    request.put<OpenApiConfigPayload>({ url: '/v2/admin/open-api/config', data }),
  keys: async (params?: Record<string, unknown>) => {
    const response = await request.get<OpenApiKeyListResponse>({ url: '/v2/admin/open-api/keys', params });
    return {
      list: response.list || [],
      total: Number(response.total || 0),
      page: Number(response.page || 1),
      page_size: Number(response.page_size || 20),
    };
  },
  setStatus: (id: number | string, status: 'enabled' | 'disabled') =>
    request.patch<{ key: OpenApiKeyRecord }>({ url: `/v2/admin/open-api/keys/${id}/status`, data: { status } }),
  remove: (id: number | string) => request.delete({ url: `/v2/admin/open-api/keys/${id}` }),
  usageLogs: async (id: number | string, params?: Record<string, unknown>) => {
    const response = await request.get<OpenApiUsageLogListResponse>({
      url: `/v2/admin/open-api/keys/${id}/usage-logs`,
      params,
    });
    return {
      list: response.list || [],
      total: Number(response.total || 0),
      page: Number(response.page || 1),
      page_size: Number(response.page_size || 20),
    };
  },
  // 魔方财务上游链路审计（channel=zjmf_upstream）：该链路日志 api_key_id=0 哨兵，
  // 无法用上面按密钥 id 的接口取到
  upstreamUsageLogs: async (params?: Record<string, unknown>) => {
    const response = await request.get<OpenApiUsageLogListResponse>({
      url: '/v2/admin/open-api/upstream-usage-logs',
      params,
    });
    return {
      list: response.list || [],
      total: Number(response.total || 0),
      page: Number(response.page || 1),
      page_size: Number(response.page_size || 20),
    };
  },
};
