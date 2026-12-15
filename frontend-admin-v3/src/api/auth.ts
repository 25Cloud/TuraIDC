import { request } from '@/utils/request';

export interface AdminLoginPayload {
  username?: string;
  account?: string;
  password?: string;
  [key: string]: unknown;
}

export interface AdminProfilePayload {
  nickname?: string;
}

export interface AdminPasswordPayload {
  current_password: string;
  password: string;
  password_confirmation: string;
}

/** 两步验证登录挑战：token 为空串，必须先用 challenge_token 换正式 token */
export interface AdminTwoFactorChallengePayload {
  requires_2fa: true;
  token: '';
  challenge_token: string;
  methods: string[];
  expires_at: string;
  expires_in: number;
}

export interface AdminTwoFactorStatusPayload {
  enabled: boolean;
  pending_setup: boolean;
  enabled_at: string | null;
  last_used_at: string | null;
  recovery_codes_remaining: number;
  locked_until: string | null;
}

export interface AdminTwoFactorSetupPayload {
  secret: string;
  otpauth_uri: string;
  recovery_codes: string[];
  setup_token: string;
  expires_in: number;
}

/**
 * 两步验证 step-up 载荷：关闭 / 重新生成恢复码都必须带上登录密码，
 * 再加一个当前验证码或一个恢复码（服务端两者缺一不可）。
 */
export interface AdminTwoFactorStepUpPayload {
  password: string;
  code?: string;
  recovery_code?: string;
}

export interface AdminTwoFactorVerifyLoginPayload {
  challenge_token: string;
  code?: string;
  recovery_code?: string;
}

/** step-up 表单的本地状态（关闭 / 重新生成恢复码共用） */
export interface TwoFactorStepUpValue {
  password: string;
  code: string;
  recoveryCode: string;
  useRecoveryCode: boolean;
}

export const adminAuthApi = {
  login: (data: AdminLoginPayload) =>
    request.post({
      url: '/v2/admin/login',
      data,
      requestOptions: {
        // 登录失败不重试，避免重复请求触发后端限流（throttle:5,1）
        retry: { count: 0, delay: 1000 },
        withToken: false,
      },
    }),
  info: () => request.get({ url: '/v2/admin/auth/info' }),
  updateProfile: (data: AdminProfilePayload) => request.put({ url: '/v2/admin/auth/profile', data }),
  updatePassword: (data: AdminPasswordPayload) => request.put({ url: '/v2/admin/auth/password', data }),
  logout: () => request.post({ url: '/v2/admin/auth/logout' }),
};

/**
 * 两步验证接口。
 *
 * 登录第二步（verifyLogin）免鉴权、不重试：它和 /login 共用 5 次/分钟的限流，
 * 自动重试会把用户自己的配额烧光。
 */
export const adminTwoFactorApi = {
  status: () => request.get({ url: '/v2/admin/auth/2fa/status' }),
  setup: () => request.post({ url: '/v2/admin/auth/2fa/setup' }),
  enable: (data: { setup_token: string; code: string }) => request.post({ url: '/v2/admin/auth/2fa/enable', data }),
  disable: (data: AdminTwoFactorStepUpPayload) => request.post({ url: '/v2/admin/auth/2fa/disable', data }),
  regenerateRecoveryCodes: (data: AdminTwoFactorStepUpPayload) =>
    request.post({ url: '/v2/admin/auth/2fa/recovery-codes', data }),
  verifyLogin: (data: AdminTwoFactorVerifyLoginPayload) =>
    request.post({
      url: '/v2/admin/login/2fa',
      data,
      requestOptions: {
        retry: { count: 0, delay: 1000 },
        withToken: false,
      },
    }),
  /** 超管重置某个管理员的两步验证（staff.manage 权限） */
  resetStaff: (staffId: number) => request.delete({ url: `/v2/admin/staff/${staffId}/2fa` }),
};

/**
 * Passkey（WebAuthn）接口。
 *
 * 登录两步（loginOptions / login）免鉴权且不重试：与 /login 共用限流，
 * 自动重试会烧掉用户自己的配额。
 */
export interface AdminPasskeyCredential {
  id: number;
  label: string;
  transports: string[];
  created_at: string | null;
  last_used_at: string | null;
}

export interface AdminPasskeyPublicKeyOptions {
  publicKey: Record<string, unknown>;
  challenge_token: string;
  user_id?: number;
}

export const adminPasskeyApi = {
  list: () => request.get({ url: '/v2/admin/auth/passkey' }),
  registerOptions: () => request.post({ url: '/v2/admin/auth/passkey/register/options' }),
  register: (data: {
    challenge_token: string;
    client_data_json: string;
    attestation_object: string;
    label?: string;
    transports?: string[];
  }) => request.post({ url: '/v2/admin/auth/passkey/register', data }),
  remove: (credentialId: number) => request.delete({ url: `/v2/admin/auth/passkey/${credentialId}` }),
  loginOptions: (username: string) =>
    request.post({
      url: '/v2/admin/auth/passkey/login/options',
      data: { username },
      requestOptions: { retry: { count: 0, delay: 1000 }, withToken: false },
    }),
  login: (data: {
    challenge_token: string;
    user_id: number;
    credential_id: string;
    client_data_json: string;
    authenticator_data: string;
    signature: string;
  }) =>
    request.post({
      url: '/v2/admin/auth/passkey/login',
      data,
      requestOptions: { retry: { count: 0, delay: 1000 }, withToken: false },
    }),
};
