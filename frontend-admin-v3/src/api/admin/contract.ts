import { request } from '@/utils/request';

/**
 * 合同管理接口。
 *
 * 合同与订单同属交易文件，权限沿用 order.manage。
 */

export interface ContractRecord {
  id: number;
  contract_no: string;
  user_id: number;
  title: string;
  amount: string;
  status: string;
  status_label: string;
  sign_method: string;
  sign_method_label: string;
  signed_at?: string | null;
  effective_at?: string | null;
  expires_at?: string | null;
  remark: string;
  created_at?: string | null;
}

export interface ContractTemplateRecord {
  id: number;
  name: string;
  description: string;
  enabled: boolean;
  content: string;
  updated_at?: string | null;
}

export const contractApi = {
  templates: () => request.get<{ list: ContractTemplateRecord[] }>({ url: '/v2/admin/contracts/templates' }),

  placeholders: () =>
    request.get<{ list: Array<{ key: string; label: string }> }>({ url: '/v2/admin/contracts/placeholders' }),

  saveTemplate: (data: Record<string, unknown>) =>
    request.post<{ id: number }>({ url: '/v2/admin/contracts/templates', data }),

  deleteTemplate: (id: number | string) => request.delete<null>({ url: `/v2/admin/contracts/templates/${id}` }),

  list: (params?: Record<string, unknown>) =>
    request.get<{ list: ContractRecord[]; total: number; page: number; page_size: number }>({
      url: '/v2/admin/contracts',
      params,
    }),

  detail: (id: number | string) =>
    request.get<{ contract: ContractRecord & { content: string; user?: Record<string, unknown> } }>({
      url: `/v2/admin/contracts/${id}`,
    }),

  create: (userId: number | string, data: Record<string, unknown>) =>
    request.post<{ id: number; contract_no: string }>({ url: `/v2/admin/users/${userId}/contracts`, data }),

  transition: (id: number | string, data: Record<string, unknown>) =>
    request.post<{ status: string; status_label: string }>({
      url: `/v2/admin/contracts/${id}/transitions`,
      data,
    }),
};

export default contractApi;
