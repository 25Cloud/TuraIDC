import { Message } from '@arco-design/web-vue';
import { useCountdown } from '@vueuse/core';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import type { ClientTwoFactorStatus } from '@/api/auth';
import { clientAuthApi, clientPasskeyApi, clientTwoFactorApi } from '@/api/auth';
import { useGeeTestCaptcha } from '@/composables/useGeeTestCaptcha';
import {
  agentGroup,
  isProfileDataLoaded,
  notificationList,
  profileForm,
  resetProfileState,
  setProfileDataLoaded,
} from '@/domains/account/profileState';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import type { ClientUserInfo } from '@/types/client';
import { getErrorMessage, reportRequestError } from '@/utils/error';
import { copyText as copyShared } from '@/utils/format';

type ProfileTab = 'profile' | 'security' | 'agent' | 'notification';

const PROFILE_TABS = new Set<ProfileTab>(['profile', 'security', 'agent', 'notification']);

export function useProfile() {
  const router = useRouter();
  const route = useRoute();
  const userStore = useUserStore();
  const { runWithCaptcha } = useGeeTestCaptcha({
    onPrompt: () => Message.warning(t('profile.captchaRequired')),
  });
  const activeTab = ref<ProfileTab>('profile');
  const profileLoading = ref(false);
  const profileRefreshing = ref(false);
  const profileBusy = computed(() => profileLoading.value || profileRefreshing.value || !profileForm.id);
  const passwordDialogVisible = ref(false);
  const phoneDialogVisible = ref(false);
  const emailDialogVisible = ref(false);
  const twoFactorDialogVisible = ref(false);
  const twoFactorStatus = ref<ClientTwoFactorStatus | null>(null);

  // Passkey 管理：列表与弹窗状态放在这里，安全页那一条只读它
  const passkeyDialogVisible = ref(false);
  const passkeyList = ref<Array<{ id: number; label: string; created_at: string | null; last_used_at: string | null }>>(
    [],
  );
  const passkeyLoaded = ref(false);
  const notificationLoading = ref(false);
  const phoneForm = reactive({ phone: '', code: '', oldCode: '' });
  const emailForm = reactive({ email: '', code: '', oldCode: '' });
  const passwordForm = reactive({ oldPassword: '', newPassword: '', confirmPassword: '' });
  const passwordMode = ref<'old' | 'reset'>('old');
  const resetForm = reactive({ type: 'phone' as 'phone' | 'email', code: '', password: '', confirmPassword: '' });
  const avatarUrl = computed(() => String(userStore.info?.avatar || '').trim());
  const balanceText = computed(() => `¥${profileForm.cash_balance || '0.00'}`);
  const enabledNotificationCount = computed(() => notificationList.filter((item) => item.enabled).length);
  const securityItems = computed(() => [
    {
      key: 'verification',
      name: t('profile.realNameAuth'),
      desc: profileForm.real_name
        ? `${profileForm.real_name}${profileForm.id_card_masked ? ` · ${profileForm.id_card_masked}` : ''}`
        : t('profile.verifiedDesc'),
      ready: Boolean(profileForm.is_verified),
      tag: profileForm.is_verified ? t('profile.statusDone') : t('profile.statusPending'),
      actionLabel: profileForm.is_verified ? t('profile.viewVerification') : t('profile.verifyNow'),
      action: () => router.push('/client/verification'),
    },
    {
      key: 'phone',
      name: t('profile.securePhone'),
      desc: profileForm.phone || t('profile.phoneDesc'),
      ready: Boolean(profileForm.phone),
      tag: profileForm.phone ? t('profile.statusBound') : t('profile.statusUnbound'),
      actionLabel: profileForm.phone ? t('profile.changeBind') : t('profile.goBind'),
      action: () => openPhoneDialog(),
    },
    {
      key: 'email',
      name: t('profile.secureEmail'),
      desc: profileForm.email || t('profile.emailDesc'),
      ready: Boolean(profileForm.email),
      tag: profileForm.email ? t('profile.statusBound') : t('profile.statusUnbound'),
      actionLabel: profileForm.email ? t('profile.changeBind') : t('profile.goBind'),
      action: () => openEmailDialog(),
    },
    {
      key: 'password',
      name: t('profile.loginPassword'),
      desc: t('account.password.tips'),
      ready: true,
      tag: t('profile.statusSet'),
      actionLabel: t('profile.changePassword'),
      action: () => openPasswordDialog(),
    },
    {
      key: 'twoFactor',
      name: t('profile.twoFactorName'),
      desc: twoFactorStatus.value?.enabled ? t('profile.twoFactorEnabledDesc') : t('profile.twoFactorDisabledDesc'),
      theme: twoFactorStatus.value?.enabled ? 'success' : 'warning',
      tag: twoFactorStatus.value?.enabled ? t('twoFactor.statusEnabled') : t('twoFactor.statusDisabled'),
      actionLabel: t('profile.twoFactorManage'),
      action: () => openTwoFactorDialog(),
    },
    {
      key: 'passkey',
      name: t('profile.passkeyName'),
      desc: passkeyLoaded.value
        ? t('profile.passkeyBoundDesc', { count: passkeyList.value.length })
        : t('profile.passkeyDesc'),
      theme: passkeyList.value.length > 0 ? 'success' : 'warning',
      tag:
        passkeyList.value.length > 0
          ? t('profile.passkeyBoundTag', { count: passkeyList.value.length })
          : t('profile.statusUnbound'),
      actionLabel: passkeyList.value.length > 0 ? t('profile.passkeyManage') : t('profile.passkeyAdd'),
      action: () => openPasskeyDialog(),
    },
  ]);

  // 原联系方式、新联系方式、重置密码分别计时。关闭弹窗只清表单，不重置发送间隔。
  let disposed = false;
  onBeforeUnmount(() => {
    disposed = true;
  });

  function useCodeSender(channel: 'phone' | 'email', usage: 'old' | 'new' | 'reset') {
    const sending = ref(false);
    const { remaining, start } = useCountdown(0);
    const disabled = computed(() => profileBusy.value || sending.value || remaining.value > 0);

    async function send() {
      if (disabled.value) return;
      const isPhone = channel === 'phone';
      const current = profileForm[channel];
      const target = usage === 'new' ? (isPhone ? phoneForm.phone : emailForm.email).trim() : current;
      if (!target) {
        const key =
          usage === 'new'
            ? isPhone
              ? 'profile.newPhoneRequired'
              : 'profile.newEmailRequired'
            : isPhone
              ? 'profile.phoneNotBound'
              : 'profile.emailNotBound';
        Message.warning(t(key));
        return;
      }

      sending.value = true;
      try {
        await runWithCaptcha(
          async (captcha) => {
            if (isPhone) {
              const purpose = {
                old: 'verify_bound_phone',
                new: current ? 'change_phone' : 'bind_phone',
                reset: 'reset_password',
              }[usage];
              await clientAuthApi.sendPhoneCode({ phone: target, purpose, captcha });
            } else {
              const purpose = usage === 'old' ? 'verify_bound_email' : undefined;
              await clientAuthApi.sendEmailCode({ email: target, purpose, captcha });
            }
          },
          { scene: isPhone ? 'phone_code' : 'email_code' },
        );
        if (disposed) return;
        start(60);
        const oldMessage = isPhone ? 'profile.codeSentToOldPhone' : 'profile.codeSentToOldEmail';
        Message.success(t(usage === 'old' ? oldMessage : 'profile.codeSent'));
      } catch (error: unknown) {
        if (!disposed) reportRequestError(error, t('profile.codeSendFailed'));
      } finally {
        sending.value = false;
      }
    }

    return reactive({ remaining, disabled, send });
  }

  const oldPhoneCode = useCodeSender('phone', 'old');
  const newPhoneCode = useCodeSender('phone', 'new');
  const oldEmailCode = useCodeSender('email', 'old');
  const newEmailCode = useCodeSender('email', 'new');
  const resetCodes = { phone: useCodeSender('phone', 'reset'), email: useCodeSender('email', 'reset') };

  watch(
    () => resetForm.type,
    () => {
      resetForm.code = '';
    },
  );

  function openPasswordDialog() {
    passwordMode.value = 'old';
    passwordForm.oldPassword = '';
    passwordForm.newPassword = '';
    passwordForm.confirmPassword = '';
    resetForm.type = profileForm.phone ? 'phone' : 'email';
    resetForm.code = '';
    resetForm.password = '';
    resetForm.confirmPassword = '';
    passwordDialogVisible.value = true;
  }

  function openTwoFactorDialog() {
    twoFactorDialogVisible.value = true;
  }

  /**
   * 拉取两步验证状态（只读）。失败时保持 null：安全页仍展示入口，
   * 只是状态标签回落到「未开启」，不阻断其它安全项的展示。
   */
  async function loadTwoFactorStatus() {
    try {
      const response = await clientTwoFactorApi.status();
      twoFactorStatus.value = response?.data ?? null;
    } catch {
      twoFactorStatus.value = null;
    }
  }

  /**
   * 拉取已绑定的通行密钥（只读）：安全页那条要显示「已绑定 N 个 / 未绑定」，
   * 而状态来自后端，不能靠前端猜。失败时按「未绑定」展示——入口仍然可用，
   * 用户点进去能在弹窗里看到真实错误。
   */
  async function loadPasskeyStatus() {
    try {
      const response = await clientPasskeyApi.list();
      passkeyList.value = Array.isArray(response?.data?.items) ? response.data.items : [];
      passkeyLoaded.value = true;
    } catch {
      passkeyList.value = [];
      passkeyLoaded.value = false;
    }
  }

  function openPasskeyDialog() {
    passkeyDialogVisible.value = true;
  }

  function togglePasswordMode() {
    passwordMode.value = passwordMode.value === 'old' ? 'reset' : 'old';
  }

  async function submitResetPassword() {
    if (profileBusy.value) return;
    if (!resetForm.code || resetForm.code.length !== 6) {
      Message.warning(t('profile.codeRequired'));
      return;
    }
    if (!resetForm.password) {
      Message.warning(t('profile.newPasswordRequired'));
      return;
    }
    // 这里此前只判空。后端 ResetPasswordRequest 是 min:8，短密码会一路发出去再被 422 打回。
    if (resetForm.password.length < 8) {
      Message.warning(t('profile.passwordMinLength'));
      return;
    }
    if (resetForm.password !== resetForm.confirmPassword) {
      Message.warning(t('profile.passwordMismatch'));
      return;
    }
    profileLoading.value = true;
    try {
      const account = resetForm.type === 'phone' ? profileForm.phone : profileForm.email;
      await clientAuthApi.resetPassword({
        account,
        code: resetForm.code,
        password: resetForm.password,
        password_confirmation: resetForm.confirmPassword,
      });
      Message.success(t('profile.passwordResetSuccess'));
      passwordDialogVisible.value = false;
      await userStore.logout();
      router.push('/client/login');
    } catch (error: unknown) {
      reportRequestError(error, t('profile.passwordResetFailed'));
    } finally {
      profileLoading.value = false;
    }
  }

  function openPhoneDialog() {
    phoneForm.phone = '';
    phoneForm.code = '';
    phoneForm.oldCode = '';
    phoneDialogVisible.value = true;
  }

  function openEmailDialog() {
    emailForm.email = '';
    emailForm.code = '';
    emailForm.oldCode = '';
    emailDialogVisible.value = true;
  }

  async function submitPhoneChange() {
    if (profileBusy.value) return;
    if (!phoneForm.phone) {
      Message.warning(t('profile.newPhoneRequired'));
      return;
    }
    if (!phoneForm.code || phoneForm.code.length !== 6) {
      Message.warning(t('profile.codeRequired'));
      return;
    }
    if (profileForm.phone && (!phoneForm.oldCode || phoneForm.oldCode.length !== 6)) {
      Message.warning(t('profile.oldPhoneCodeRequired'));
      return;
    }
    profileLoading.value = true;
    try {
      await clientAuthApi.updatePhone({
        phone: phoneForm.phone,
        code: phoneForm.code,
        old_code: phoneForm.oldCode || undefined,
      });
      Message.success(t('profile.phoneUpdated'));
      phoneDialogVisible.value = false;
      await loadProfile();
    } catch (error: unknown) {
      reportRequestError(error, t('profile.phoneUpdateFailed'));
    } finally {
      profileLoading.value = false;
    }
  }

  async function submitEmailChange() {
    if (profileBusy.value) return;
    if (!emailForm.email) {
      Message.warning(t('profile.newEmailRequired'));
      return;
    }
    if (!emailForm.code || emailForm.code.length !== 6) {
      Message.warning(t('profile.codeRequired'));
      return;
    }
    if (profileForm.email && (!emailForm.oldCode || emailForm.oldCode.length !== 6)) {
      Message.warning(t('profile.oldEmailCodeRequired'));
      return;
    }
    profileLoading.value = true;
    try {
      await clientAuthApi.updateEmail({
        email: emailForm.email,
        code: emailForm.code,
        old_code: emailForm.oldCode || undefined,
      });
      Message.success(t('profile.emailUpdated'));
      emailDialogVisible.value = false;
      await loadProfile();
    } catch (error: unknown) {
      reportRequestError(error, t('profile.emailUpdateFailed'));
    } finally {
      profileLoading.value = false;
    }
  }

  function hydrateProfile(info: ClientUserInfo = {}) {
    profileForm.id = String(info.id || '');
    profileForm.email = String(info.email || '');
    profileForm.nickname = String(info.nickname || info.name || '');
    profileForm.phone = String(info.phone || '');
    profileForm.qq = String(info.qq || '');
    profileForm.cash_balance = String(info.cash_balance || '0.00');
    profileForm.createdAt = String(info.created_at || '');
    profileForm.lastLoginAt = String(info.last_login_at || '');
    profileForm.lastLoginIp = String(info.last_login_ip || '');
    profileForm.avatar = String(info.avatar || '');
    profileForm.memberLevelName = String(info.member_level?.name || '');
    profileForm.is_verified = Number(info.is_verified || 0);
    profileForm.real_name = String(info.real_name || '');
    profileForm.id_card_masked = String(info.id_card_masked || '');
    agentGroup.value = info.agent_group || null;
  }

  async function loadProfile() {
    // 首屏可先展示缓存，等最新昵称返回后再允许编辑，避免保存 QQ 时带上旧昵称。
    profileRefreshing.value = true;
    try {
      hydrateProfile(await userStore.getUserInfo());
    } finally {
      profileRefreshing.value = false;
    }
  }

  async function copyText(text: string) {
    await copyShared(text, { successMsg: t('profile.copySuccess') });
  }

  function handleProfileTabChange(value: unknown) {
    if (typeof value === 'string' && PROFILE_TABS.has(value as ProfileTab)) {
      activeTab.value = value as ProfileTab;
    }
  }

  async function updateProfile(field: 'nickname' | 'qq', input: string) {
    if (profileBusy.value) return false;
    const value = input.trim();
    if (field === 'nickname' && !value) {
      Message.warning(t('profile.usernameRequired'));
      return false;
    }
    if (field === 'nickname' && value.length > 50) {
      Message.warning(t('profile.usernameMaxLength'));
      return false;
    }
    if (field === 'qq' && value && !/^\d{5,20}$/.test(value)) {
      Message.warning(t('profile.qqFormatInvalid'));
      return false;
    }

    // 接口总会写入昵称，只有传了 qq 才更新 QQ。另一行未保存的草稿不能一起提交。
    const payload = field === 'nickname' ? { nickname: value } : { nickname: profileForm.nickname, qq: value };
    profileLoading.value = true;
    try {
      await clientAuthApi.updateProfile(payload);
      await loadProfile();
      Message.success(t('profile.updated'));
      return true;
    } catch (error: unknown) {
      // 拦截器已给过反馈（含 40301 账户策略补齐对话框）时不再重复提示。
      reportRequestError(error, t('profile.profileSaveFailed'));
      return false;
    } finally {
      profileLoading.value = false;
    }
  }

  async function changePassword() {
    if (profileBusy.value) return;
    if (!passwordForm.oldPassword || !passwordForm.newPassword) {
      Message.warning(t('profile.passwordInfoRequired'));
      return;
    }
    // 与 submitResetPassword 同口径：后端 UpdatePasswordRequest 的 newPassword 是 min:8。
    if (passwordForm.newPassword.length < 8) {
      Message.warning(t('profile.newPasswordMinLength'));
      return;
    }
    if (passwordForm.newPassword !== passwordForm.confirmPassword) {
      Message.warning(t('profile.passwordMismatch'));
      return;
    }
    profileLoading.value = true;
    try {
      await clientAuthApi.changePassword({
        oldPassword: passwordForm.oldPassword,
        newPassword: passwordForm.newPassword,
        confirmPassword: passwordForm.confirmPassword,
      });
      Message.success(t('profile.passwordChanged'));
      passwordDialogVisible.value = false;
      await userStore.logout();
      router.push('/client/login');
    } catch (error: unknown) {
      reportRequestError(error, t('profile.updateFailed'));
    } finally {
      profileLoading.value = false;
    }
  }

  async function loadNotificationPreferences() {
    try {
      const response = await clientAuthApi.notificationPreferences();
      const data = response.data || {};
      notificationList.forEach((item) => {
        item.enabled = Boolean(data[item.key]);
      });
    } catch {
      // 通知设置失败时使用默认关闭状态，不影响资料页主体。
    }
  }

  async function saveNotificationPreferences() {
    notificationLoading.value = true;
    try {
      const settings = Object.fromEntries(notificationList.map((item) => [item.key, item.enabled]));
      await clientAuthApi.updateNotificationPreferences(settings);
      Message.success(t('profile.settingsSaved'));
    } catch (error: unknown) {
      Message.error(getErrorMessage(error, t('profile.saveFailed')));
    } finally {
      notificationLoading.value = false;
    }
  }

  // 在资料页点账户策略的绑定入口时，路由只变更查询参数，组件不会重新挂载。
  watch(
    () => (route.name === 'ClientProfile' ? route.query.bind : undefined),
    (bind) => {
      if (bind !== 'phone' && bind !== 'email') return;
      if (bind === 'phone') openPhoneDialog();
      else openEmailDialog();

      const nextQuery = { ...route.query };
      delete nextQuery.bind;
      void router.replace({ path: route.path, query: nextQuery, hash: route.hash });
    },
    { immediate: true },
  );

  onMounted(() => {
    // 已有数据才复用。若共享数据为空（例如会话被清理过），照常重新拉取，
    // 避免页面停在空状态；复用时只用内存里的用户信息同步展示字段，
    // 不发网络请求，也不会覆盖消息提醒里尚未保存的开关改动。
    // profileForm 是跨组件共享状态，必须确认已加载的资料属于当前登录账号：
    // 否则切换账号后会把上一个账号的资料当成当前账号展示。
    const currentUserId = userStore.info?.id != null ? String(userStore.info.id) : '';
    const loadedUserId = profileForm.id != null ? String(profileForm.id) : '';
    const isSameAccount = currentUserId !== '' && loadedUserId !== '' && currentUserId === loadedUserId;

    if (isProfileDataLoaded() && loadedUserId !== '' && isSameAccount) {
      if (userStore.info) {
        hydrateProfile(userStore.info as ClientUserInfo);
      }
      return;
    }

    // 账号不一致（或共享状态无归属）：清掉旧账号残留，避免被当作当前账号资料
    if (loadedUserId !== '' && !isSameAccount) {
      resetProfileState();
    }

    // 先填入路由守卫已取回的资料，避免换绑弹窗短暂显示首次绑定表单。
    if (userStore.profileHydrated) hydrateProfile(userStore.info);
    setProfileDataLoaded(true);
    void Promise.all([loadProfile(), loadNotificationPreferences(), loadTwoFactorStatus(), loadPasskeyStatus()]).catch(
      () => {
        // 拉取失败时复位标记，下次进入页面会自动重试，不会停在空状态
        setProfileDataLoaded(false);
      },
    );
  });

  return {
    activeTab,
    profileLoading,
    profileBusy,
    notificationLoading,
    passwordDialogVisible,
    phoneDialogVisible,
    emailDialogVisible,
    twoFactorDialogVisible,
    twoFactorStatus,
    openTwoFactorDialog,
    loadTwoFactorStatus,
    passkeyDialogVisible,
    passkeyList,
    loadPasskeyStatus,
    passwordMode,
    profileForm,
    agentGroup,
    passwordForm,
    resetForm,
    resetCodes,
    phoneForm,
    emailForm,
    newPhoneCode,
    newEmailCode,
    oldPhoneCode,
    oldEmailCode,
    notificationList,
    avatarUrl,
    balanceText,
    enabledNotificationCount,
    securityItems,
    copyText,
    updateProfile,
    openPhoneDialog,
    openEmailDialog,
    changePassword,
    togglePasswordMode,
    submitResetPassword,
    submitPhoneChange,
    submitEmailChange,
    saveNotificationPreferences,
    handleProfileTabChange,
  };
}
