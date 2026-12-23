import { request } from '@/utils/request';

/** oauth_providers 表的管理端视图（密钥只回「是否已配置」） */
export interface OAuthProviderRecord {
  id: number;
  code: string;
  name: string;
  driver: string;
  enabled: boolean;
  client_id: string;
  has_client_secret: boolean;
  auth_url: string;
  token_url: string;
  userinfo_url: string;
  scopes: string;
  issuer: string;
  auto_register: boolean;
  email_claim_enabled: boolean;
  sort_order: number;
  icon: string;
  callback_url: string;
}

export interface OAuthProviderSavePayload {
  code: string;
  name: string;
  driver: string;
  enabled?: boolean;
  client_id?: string;
  /** 留空表示不修改既有密钥 */
  client_secret?: string;
  auth_url?: string;
  token_url?: string;
  userinfo_url?: string;
  scopes?: string;
  issuer?: string;
  auto_register?: boolean;
  email_claim_enabled?: boolean;
  sort_order?: number;
  icon?: string;
}

export const oauthProvidersApi = {
  list: () =>
    request.get<{ list: OAuthProviderRecord[]; callback_url: string }>({
      url: '/v2/admin/oauth-providers',
    }),
  save: (data: OAuthProviderSavePayload, id?: number | null) =>
    id
      ? request.put<{ id?: number }>({ url: `/v2/admin/oauth-providers/${id}`, data })
      : request.post<{ id?: number }>({ url: '/v2/admin/oauth-providers', data }),
  remove: (id: number) => request.delete({ url: `/v2/admin/oauth-providers/${id}` }),
};
