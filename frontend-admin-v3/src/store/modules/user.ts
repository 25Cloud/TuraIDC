import { defineStore } from 'pinia';

import type { AdminTwoFactorVerifyLoginPayload } from '@/api/auth';
import { adminAuthApi, adminPasskeyApi, adminTwoFactorApi } from '@/api/auth';
import { getAdminToken, removeAdminToken, setAdminToken } from '@/app/runtime/session';
import { t } from '@/locales';
import { usePermissionStore } from '@/store';
import type { UserInfo } from '@/types/interface';

const InitUserInfo: UserInfo = {
  name: '', // 用户名，用于展示在页面右上角头像处
  roles: [], // 前端权限模型使用 如果使用请配置modules/permission-fe.ts使用
};

/** 登录接口的返回：正常签发 token，或两步验证挑战（token 为空串） */
interface AdminLoginResponse {
  token: string;
  admin?: Partial<UserInfo> & { permissions?: string[] };
  features?: Record<string, boolean>;
  requires_2fa?: boolean;
  challenge_token?: string;
  methods?: string[];
  expires_at?: string;
}

export const useUserStore = defineStore('user', {
  state: () => ({
    token: getAdminToken() || '',
    userInfo: { ...InitUserInfo },
  }),
  getters: {
    roles: (state) => {
      return state.userInfo?.roles;
    },
  },
  actions: {
    async login(userInfo: Record<string, unknown>) {
      const username = String(userInfo.username || userInfo.account || '');
      const payload = {
        ...userInfo,
        username,
      };
      const res = (await adminAuthApi.login(payload)) as AdminLoginResponse;

      // 已启用两步验证：这一步拿到的只是挑战，绝不能写 token 或用户信息，
      // 否则前端会以为已登录、路由守卫放行，等于把 2FA 绕过去了。
      if (res?.requires_2fa === true) {
        return res;
      }

      this.applySession(res);
      return res;
    },
    /**
     * 两步验证登录第二步：凭 challenge_token + 验证码（或恢复码）换正式 token。
     * 成功后与密码直登完全一致地落地会话。
     */
    async verifyTwoFactorLogin(data: AdminTwoFactorVerifyLoginPayload) {
      const res = (await adminTwoFactorApi.verifyLogin(data)) as AdminLoginResponse;
      this.applySession(res);
      return res;
    },
    /** Passkey 无密码登录：断言通过后与密码直登同构地落地会话 */
    async loginWithPasskey(data: {
      challenge_token: string;
      user_id: number;
      credential_id: string;
      client_data_json: string;
      authenticator_data: string;
      signature: string;
    }) {
      const res = (await adminPasskeyApi.login(data)) as AdminLoginResponse;
      this.applySession(res);
      return res;
    },
    /** 把一次成功登录的返回写进 store 与会话存储（密码直登与 2FA 第二步共用） */
    applySession(res: AdminLoginResponse) {
      setAdminToken(res.token);
      this.token = res.token;
      const admin = res.admin || {};
      const role = typeof admin.role === 'string' && admin.role ? admin.role : '';
      this.userInfo = {
        name: admin.nickname || admin.username || admin.email || t('common.administrator'),
        roles: role ? [role] : [],
        permissions: admin.permissions || [],
        features: res.features || {},
        ...admin,
      };
    },
    syncTokenFromSession() {
      this.token = getAdminToken() || '';
    },
    async getUserInfo() {
      const token = getAdminToken();
      if (!token) {
        this.token = '';
        this.userInfo = { ...InitUserInfo };
        throw new Error(t('common.notLoggedIn'));
      }
      this.token = token;
      const res = (await adminAuthApi.info()) as {
        admin?: Partial<UserInfo> & { permissions?: string[] };
        features?: Record<string, boolean>;
      };
      const admin = res.admin || {};
      const role = typeof admin.role === 'string' && admin.role ? admin.role : '';
      this.userInfo = {
        name: admin.nickname || admin.username || admin.email || t('common.administrator'),
        roles: role ? [role] : [],
        permissions: admin.permissions || [],
        features: res.features || {},
        ...admin,
      };
      // 与 Cookie 中的最新 token 保持一致，避免 localStorage 残留旧值
      this.syncTokenFromSession();
      return this.userInfo;
    },
    async logout() {
      try {
        if (this.token) {
          await adminAuthApi.logout();
        }
      } catch {
        // 本地退出优先，接口失败不阻断清理 token。
      } finally {
        this.token = '';
        this.userInfo = { ...InitUserInfo };
        removeAdminToken();
      }
    },
    // 仅清理本地会话（token + userInfo），不调用后端 logout 接口。
    // 用于落地登录页时清理已失效的残留会话，避免误触发后端调用。
    resetLocalSession() {
      this.token = '';
      this.userInfo = { ...InitUserInfo };
      removeAdminToken();
    },
  },
  persist: {
    afterHydrate: () => {
      const permissionStore = usePermissionStore();
      permissionStore.initRoutes();
    },
    key: 'user',
    // token 单一由 Cookie/session 管理（setAdminToken），避免与 localStorage 双存储不同步。
    // 仅持久化 userInfo，减少刷新后重复请求 getUserInfo。
    pick: ['userInfo'],
  },
});
