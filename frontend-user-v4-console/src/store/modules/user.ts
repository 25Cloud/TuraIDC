import { defineStore } from 'pinia';

import { clientAuthApi, clientPasskeyApi } from '@/api/auth';
import { getClientToken, removeClientToken, setClientToken } from '@/app/runtime/session';
import { resetProfileState } from '@/domains/account/profileState';
import { store } from '@/store';
import type { ClientAccountPolicy, ClientAuthSessionPayload, ClientUserInfo } from '@/types/client';
import { setAccountPolicy } from '@/utils/accountPolicy';

const initUserInfo: ClientUserInfo = {
  name: '',
  roles: ['client'],
};

/**
 * 可选功能可用性归一化：后端下发的是 PHP bool，只认 true。
 * 缺键、非对象、历史持久化数据里的旧结构一律当不可用，与 App\Support\OptionalFeature 口径一致。
 */
function normalizeFeatures(raw: unknown): Record<string, boolean> {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return {};

  const features: Record<string, boolean> = {};
  Object.entries(raw as Record<string, unknown>).forEach(([key, value]) => {
    features[key] = value === true;
  });
  return features;
}

function normalizeUserInfo(raw: Record<string, unknown> = {}): ClientUserInfo {
  const nickname = String(raw.nickname || raw.name || raw.email || '').trim();
  const accountPolicy =
    raw.account_policy && typeof raw.account_policy === 'object' && !Array.isArray(raw.account_policy)
      ? (raw.account_policy as ClientAccountPolicy)
      : null;

  // 账户策略要同步给请求拦截器（40301 对话框按缺失项给直达按钮）；
  // 拦截器不能反向 import store，因此这里把快照写进 utils/accountPolicy。
  setAccountPolicy(accountPolicy);

  return {
    ...raw,
    name: nickname || '用户',
    nickname,
    roles: ['client'],
    features: normalizeFeatures(raw.features),
    account_policy: accountPolicy,
  };
}

export const useUserStore = defineStore('user', {
  state: () => ({
    token: getClientToken() || '',
    profileHydrated: false,
    userInfo: { ...initUserInfo },
  }),
  getters: {
    roles: (state) => state.userInfo?.roles || ['client'],
    info: (state) => state.userInfo,
    /**
     * 可选功能可用性（插件提供能力、页面托管在核心）。
     * 侧栏与路由 meta.requiresFeature 都按它判定；后端缺键一律视为不可用。
     */
    features: (state): Record<string, boolean> => normalizeFeatures(state.userInfo?.features),
  },
  actions: {
    syncTokenFromSession() {
      this.token = getClientToken() || '';
      if (!this.token) {
        this.profileHydrated = false;
      }
    },
    clearLocalSession() {
      removeClientToken();
      if (typeof window !== 'undefined') {
        window.localStorage.removeItem('client_user');
      }
      this.token = '';
      this.profileHydrated = false;
      this.userInfo = { ...initUserInfo };
      // 退出登录 / 会话失效时一并清空账户设置的共享资料，
      // 避免下一个登录的人看到上一个账号的昵称、实名信息等
      resetProfileState();
      // 账户策略快照同理：不清会让提示条与 40301 对话框带上一个账号的缺失项
      setAccountPolicy(null);
    },
    async clientLogin(loginData: Record<string, unknown>) {
      const res = await clientAuthApi.login(loginData);
      const payload = res.data as ClientAuthSessionPayload | undefined;
      // 已启用两步验证：这一步只是挑战，会话尚未建立。绝不能写 token、
      // 也不能把 userInfo 标成已加载，否则页面会以为已登录并跳进控制台。
      if (payload?.requires_2fa === true) {
        return res;
      }
      this.applySessionPayload(payload);
      return res;
    },
    async clientLoginByCode(loginData: Record<string, unknown>) {
      const res = await clientAuthApi.loginByCode(loginData);
      const payload = res.data as ClientAuthSessionPayload | undefined;
      if (payload?.requires_2fa === true) {
        return res;
      }
      this.applySessionPayload(payload);
      return res;
    },

    /**
     * Passkey 登录：断言在页面侧完成，这里只负责把后端签发的会话落到 store。
     *
     * 与密码登录共用 applySessionPayload；passkey 是强因子，服务端不会再回
     * requires_2fa（与管理员侧同口径），所以这里不需要挑战分支。
     */
    async clientLoginWithPasskey(data: Record<string, unknown>) {
      const res = await clientPasskeyApi.login({
        challenge_token: String(data.challenge_token || ''),
        user_id: Number(data.user_id || 0),
        credential_id: String(data.credential_id || ''),
        client_data_json: String(data.client_data_json || ''),
        authenticator_data: String(data.authenticator_data || ''),
        signature: String(data.signature || ''),
      });
      this.applySessionPayload(res.data as ClientAuthSessionPayload | undefined);
      return res;
    },
    /**
     * 两步验证第二步：凭 challenge_token 换正式会话。
     * 成功后的落地方式与密码登录完全一致（token + 用户资料）。
     */
    async verifyTwoFactorLogin(data: Record<string, unknown>) {
      const res = await clientAuthApi.verifyTwoFactorLogin({
        challenge_token: String(data.challenge_token || ''),
        ...(data.recovery_code ? { recovery_code: String(data.recovery_code) } : {}),
        ...(data.code ? { code: String(data.code) } : {}),
      });
      this.applySessionPayload(res.data as ClientAuthSessionPayload | undefined);
      return res;
    },
    /** 把一次成功登录的返回写进会话（密码 / 验证码 / 第三方 / 2FA 第二步共用） */
    applySessionPayload(payload: ClientAuthSessionPayload | undefined) {
      const token = String(payload?.token || '');
      if (token) {
        setClientToken(token);
        this.token = token;
      }
      this.userInfo = normalizeUserInfo(payload?.user || {});
      this.profileHydrated = true;
    },
    async login(loginData: Record<string, unknown>) {
      return this.clientLogin(loginData);
    },
    /**
     * 第三方登录已绑定账号时，后端直接签发 token，这里按与密码登录一致的方式落地会话。
     *
     * 单独一个 action 而不是复用 clientLogin：那条路会再打一次 /login，
     * 而第三方登录没有密码可提交。
     */
    applySocialSession(token: string, user: unknown) {
      const normalizedToken = String(token || '');
      if (normalizedToken) {
        setClientToken(normalizedToken);
        this.token = normalizedToken;
      }
      this.userInfo = normalizeUserInfo((user || {}) as Record<string, unknown>);
      this.profileHydrated = true;
    },
    async clientRegister(data: Record<string, unknown>) {
      const res = await clientAuthApi.register(data);
      const payload = res.data as ClientAuthSessionPayload | undefined;
      const token = String(payload?.token || '');
      if (token) {
        setClientToken(token);
        this.token = token;
      }
      this.userInfo = normalizeUserInfo(payload?.user || {});
      this.profileHydrated = true;
      return res;
    },
    async exchangeLoginAsCode(code: string) {
      const res = await clientAuthApi.exchangeLoginAsCode({ code });
      const token = String(res.data?.token || '');
      if (token) {
        setClientToken(token);
        this.token = token;
      }
      await this.getUserInfo();
      return res;
    },
    async getUserInfo() {
      const res = await clientAuthApi.info();
      this.userInfo = normalizeUserInfo(res.data || {});
      this.syncTokenFromSession();
      this.profileHydrated = true;
      return this.userInfo;
    },
    async logout() {
      try {
        if (this.token) {
          await clientAuthApi.logout();
        }
      } catch {
        // Logout must always clear the local client session even if the API is unavailable.
      } finally {
        this.clearLocalSession();
      }
    },
  },
  persist: {
    key: 'client_user',
    pick: ['userInfo'],
  },
});

export function getUserStore() {
  return useUserStore(store);
}
