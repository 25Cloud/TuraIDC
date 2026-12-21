<template>
  <section class="profile-page">
    <header class="client-page-heading">
      <h1>{{ pageTitle }}</h1>
    </header>

    <div class="profile-layout">
      <main class="profile-main">
        <t-card v-if="activeTab === 'profile'" class="profile-card" :bordered="false">
          <template #actions
            ><t-tag variant="light">{{ $t('profile.basicInfo') }}</t-tag></template
          >
          <t-form label-align="left" label-width="6rem" class="profile-form">
            <t-form-item :label="$t('profile.usernameLabel')"
              ><t-input v-model="profileForm.nickname" maxlength="50" :placeholder="$t('profile.usernamePlaceholder')"
            /></t-form-item>
            <t-form-item :label="$t('profile.qqLabel')">
              <t-input v-model="profileForm.qq" maxlength="20" :placeholder="$t('profile.qqPlaceholder')" />
            </t-form-item>
            <t-form-item :label="$t('profile.loginEmailLabel')"
              ><t-input :value="profileForm.email || '--'" readonly
            /></t-form-item>
          </t-form>
          <div class="profile-footer">
            <span>{{ $t('profile.saveHint') }}</span>
            <t-button theme="primary" :loading="profileLoading" @click="updateProfile">{{
              $t('profile.saveProfile')
            }}</t-button>
          </div>
        </t-card>

        <t-card v-else-if="activeTab === 'security'" class="profile-card" :bordered="false">
          <div class="security-list">
            <article v-for="item in securityItems" :key="item.key" class="security-item">
              <div>
                <div class="security-item__head">
                  <strong>{{ item.name }}</strong>
                  <t-tag :theme="item.theme" variant="light">{{ item.tag }}</t-tag>
                </div>
                <p>{{ item.desc }}</p>
              </div>
              <t-button theme="primary" variant="text" @click="item.action">{{ item.actionLabel }}</t-button>
            </article>
          </div>
        </t-card>

        <!-- 社交账号绑定：配置驱动的第三方登录（oauth_providers 表）。
           绑定走整页授权跳转，回来由 redirect_to 落回本页。 -->
        <t-card
          v-if="activeTab === 'security'"
          class="profile-card"
          :bordered="false"
          :title="t('profile.socialBindings')"
        >
          <div class="social-binding-list">
            <div v-for="row in socialBindingRows" :key="row.key" class="security-item">
              <div>
                <div class="security-item__head">
                  <strong>{{ row.label }}</strong>
                  <t-tag :theme="row.bound ? 'success' : 'default'" variant="light">
                    {{ row.bound ? t('profile.socialBound') : t('profile.socialNotBound') }}
                  </t-tag>
                </div>
                <p>{{ row.bound ? t('profile.socialBoundDesc') : t('profile.socialBindDesc') }}</p>
              </div>
              <t-popconfirm
                v-if="row.bound"
                :content="t('profile.socialUnbindConfirm')"
                @confirm="unbindSocial(row.channel)"
              >
                <t-button variant="outline" theme="danger">{{ t('profile.socialUnbind') }}</t-button>
              </t-popconfirm>
              <t-button
                v-else
                theme="primary"
                variant="outline"
                :loading="socialBindingLoading === row.channel"
                @click="bindSocial(row.channel)"
              >
                {{ t('profile.socialBind') }}
              </t-button>
            </div>
            <p v-if="socialBindingRows.length === 0" class="social-binding-empty">
              {{ t('profile.socialEmpty') }}
            </p>
          </div>
        </t-card>

        <t-card v-else-if="activeTab === 'notification'" class="profile-card" :bordered="false">
          <template #actions
            ><t-tag variant="light">{{ $t('profile.enabledTag') }} {{ enabledNotificationCount }}</t-tag></template
          >
          <div class="notification-list">
            <article v-for="item in notificationList" :key="item.key" class="notification-item">
              <div>
                <strong>{{ item.name }}</strong>
                <p>{{ item.desc }}</p>
              </div>
              <t-switch v-model="item.enabled" />
            </article>
          </div>
          <div class="profile-footer">
            <span>{{ t('profile.notificationDisableTip') }}</span>
            <t-button theme="primary" :loading="notificationLoading" @click="saveNotificationPreferences">{{
              t('profile.saveSettings')
            }}</t-button>
          </div>
        </t-card>
      </main>

      <!--
        账号概览：身份类信息（账号 ID / 注册时间 / 余额 / 实名 / 代理分组）只在这里出现一次，
        不再和被编辑的表单混在一起——表单只管「能改的东西」，右侧卡片只读且窄屏落到下方。
      -->
      <aside class="profile-aside">
        <t-card :bordered="false" class="account-summary">
          <div class="account-summary__banner">
            <!-- 填了 QQ 就有官方头像；没填或加载失败退回昵称首字母占位 -->
            <t-avatar
              v-if="profileForm.avatar"
              size="56px"
              class="account-summary__avatar"
              :image="profileForm.avatar"
              @error="avatarFailed = true"
            />
            <t-avatar v-if="!profileForm.avatar || avatarFailed" size="56px" class="account-summary__avatar">
              {{ avatarText }}
            </t-avatar>
            <div class="account-summary__identity">
              <div class="account-summary__name">{{ displayName }}</div>
              <div class="account-summary__days">{{ joinedDaysText }}</div>
            </div>
          </div>
          <ul class="account-summary__list">
            <li>
              <span class="account-summary__label">{{ t('profile.accountId') }}</span>
              <span
                class="account-summary__value account-summary__value--copy"
                :title="t('profile.copyAccountId')"
                @click="copyText(profileForm.id)"
                >{{ profileForm.id }}<copy-icon class="account-summary__copy-icon"
              /></span>
            </li>
            <li>
              <span class="account-summary__label">{{ t('profile.registeredAt') }}</span>
              <span class="account-summary__value">{{ registeredAtText }}</span>
            </li>
            <li>
              <span class="account-summary__label">{{ t('profile.balanceLabel') }}</span>
              <span class="account-summary__value account-summary__value--strong">{{ balanceText }}</span>
            </li>
            <li>
              <span class="account-summary__label">{{ t('profile.lastLoginAt') }}</span>
              <span class="account-summary__value">{{ lastLoginText }}</span>
            </li>
            <li v-if="profileForm.lastLoginIp">
              <span class="account-summary__label">{{ t('profile.lastLoginIp') }}</span>
              <span class="account-summary__value">{{ profileForm.lastLoginIp }}</span>
            </li>
            <li v-if="profileForm.memberLevelName">
              <span class="account-summary__label">{{ t('profile.memberLevel') }}</span>
              <t-tag theme="warning" variant="light" size="small">{{ profileForm.memberLevelName }}</t-tag>
            </li>
            <li>
              <span class="account-summary__label">{{ t('profile.accountStatus') }}</span>
              <t-tag :theme="profileForm.is_verified ? 'success' : 'default'" variant="light" size="small">
                {{ profileForm.is_verified ? t('profile.verified') : t('profile.unverified') }}
              </t-tag>
            </li>
            <li v-if="agentGroup?.name">
              <span class="account-summary__label">{{ t('profile.agentGroup') }}</span>
              <t-tag theme="primary" variant="light" size="small">{{ agentGroup.name }}</t-tag>
            </li>
          </ul>

          <!--
            分区概览：右侧那一列在安全/提醒页不该只是身份信息，顺手给出「还差什么」，
            这样用户不用把左边每一条都读一遍才知道自己还有几项没做。
          -->
          <div v-if="activeTab === 'security'" class="account-summary__section">
            <div class="account-summary__section-head">
              <span class="account-summary__section-title">{{ t('profile.securitySummaryTitle') }}</span>
              <span class="account-summary__section-count">{{
                t('profile.summaryRatio', { done: securityDoneCount, total: securityItems.length })
              }}</span>
            </div>
            <t-progress
              :percentage="securityPercent"
              theme="line"
              :status="securityPercent >= 80 ? 'success' : securityPercent >= 50 ? 'warning' : 'error'"
              :label="false"
              size="small"
            />
            <p v-if="securityPending.length" class="account-summary__section-hint">
              {{ t('profile.securitySummaryPending', { items: securityPending.join('、') }) }}
            </p>
            <p v-else class="account-summary__section-hint">{{ t('profile.securitySummaryDone') }}</p>
          </div>

          <div v-else-if="activeTab === 'notification'" class="account-summary__section">
            <div class="account-summary__section-head">
              <span class="account-summary__section-title">{{ t('profile.notificationSummaryTitle') }}</span>
              <span class="account-summary__section-count">{{
                t('profile.summaryRatio', { done: enabledNotificationCount, total: notificationList.length })
              }}</span>
            </div>
            <!-- 0% 时只留一句提示：空进度条看起来像一条分隔线，反而让人以为坏了 -->
            <t-progress
              v-if="notificationPercent > 0"
              :percentage="notificationPercent"
              theme="line"
              :label="false"
              size="small"
              :status="notificationPercent >= 50 ? 'success' : 'warning'"
            />
            <p class="account-summary__section-hint">
              {{
                notificationPercent > 0 ? t('profile.notificationSummaryHint') : t('profile.notificationSummaryNone')
              }}
            </p>
          </div>
        </t-card>
      </aside>
    </div>

    <t-dialog
      v-model:visible="passwordDialogVisible"
      :header="passwordMode === 'old' ? $t('profile.changeLoginPassword') : $t('profile.resetPasswordByCode')"
      width="min(30rem, calc(100vw - 2rem))"
    >
      <t-form v-if="passwordMode === 'old'" label-align="top">
        <t-form-item :label="t('profile.oldPasswordLabel')"
          ><t-input v-model="passwordForm.oldPassword" type="password"
        /></t-form-item>
        <t-form-item :label="t('serviceConsole.passwordReset.newPassword')"
          ><t-input
            v-model="passwordForm.newPassword"
            type="password"
            :placeholder="t('serviceConsole.passwordReset.passwordPlaceholder')"
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.confirmPasswordLabel')"
          ><t-input v-model="passwordForm.confirmPassword" type="password"
        /></t-form-item>
        <t-button variant="text" theme="primary" class="password-forgot" @click="togglePasswordMode">{{
          t('profile.forgotOldPassword')
        }}</t-button>
      </t-form>
      <t-form v-else label-align="top">
        <t-tabs v-if="profileForm.phone && profileForm.email" v-model="resetForm.type" theme="normal">
          <t-tab-panel value="phone" :label="t('profile.phoneVerifyLabel')" />
          <t-tab-panel value="email" :label="t('profile.emailVerifyLabel')" />
        </t-tabs>
        <div v-else-if="profileForm.phone" class="reset-single-tip">{{ t('profile.verifyByPhone') }}</div>
        <div v-else class="reset-single-tip">{{ t('profile.verifyByEmail') }}</div>
        <t-form-item :label="t('profile.verifyTargetLabel')"
          ><t-input :value="resetForm.type === 'phone' ? profileForm.phone : profileForm.email" readonly
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.codeLabel')">
          <div class="bind-code-row">
            <t-input v-model="resetForm.code" :placeholder="t('profile.codeRequired')" maxlength="6" />
            <t-button variant="outline" :disabled="resetCountdown > 0" @click="sendResetCode">
              {{ resetCountdown > 0 ? `${resetCountdown}s` : $t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </t-form-item>
        <t-form-item :label="t('serviceConsole.passwordReset.newPassword')"
          ><t-input
            v-model="resetForm.password"
            type="password"
            :placeholder="t('serviceConsole.passwordReset.passwordPlaceholder')"
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.confirmPasswordLabel')"
          ><t-input v-model="resetForm.confirmPassword" type="password"
        /></t-form-item>
        <t-button variant="text" theme="primary" class="password-forgot" @click="togglePasswordMode">{{
          t('profile.useOldPassword')
        }}</t-button>
      </t-form>
      <template #footer>
        <t-button variant="outline" @click="passwordDialogVisible = false">{{ t('common.cancel') }}</t-button>
        <t-button v-if="passwordMode === 'old'" theme="primary" :loading="profileLoading" @click="changePassword">{{
          t('pages.listCard.dialogForm.confirm')
        }}</t-button>
        <t-button v-else theme="primary" :loading="profileLoading" @click="submitResetPassword">{{
          t('pages.listCard.dialogForm.confirm')
        }}</t-button>
      </template>
    </t-dialog>

    <t-dialog
      v-model:visible="phoneDialogVisible"
      :header="profileForm.phone ? $t('profile.changePhoneTitle') : $t('profile.bindPhoneTitle')"
      width="min(30rem, calc(100vw - 2rem))"
    >
      <t-form label-align="top">
        <!-- 已绑定手机号时后端要求 old_code，必须先给出原号码的取证入口 -->
        <template v-if="profileForm.phone">
          <t-form-item :label="t('profile.oldPhoneLabel')"><t-input :value="profileForm.phone" readonly /></t-form-item>
          <t-form-item :label="t('profile.oldPhoneCodeLabel')">
            <div class="bind-code-row">
              <t-input v-model="phoneForm.oldCode" :placeholder="t('profile.oldPhoneCodePlaceholder')" maxlength="6" />
              <t-button variant="outline" :disabled="phoneOldCountdown > 0" @click="sendPhoneOldVerificationCode">
                {{ phoneOldCountdown > 0 ? `${phoneOldCountdown}s` : $t('clientAuth.register.sendCode') }}
              </t-button>
            </div>
          </t-form-item>
        </template>
        <t-form-item :label="t('profile.newPhoneLabel')"
          ><t-input v-model="phoneForm.phone" :placeholder="t('profile.newPhoneRequired')"
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.codeLabel')">
          <div class="bind-code-row">
            <t-input v-model="phoneForm.code" :placeholder="t('profile.codeRequired')" maxlength="6" />
            <t-button variant="outline" :disabled="phoneCountdown > 0" @click="sendPhoneVerificationCode">
              {{ phoneCountdown > 0 ? `${phoneCountdown}s` : $t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </t-form-item>
      </t-form>
      <template #footer>
        <t-button variant="outline" @click="phoneDialogVisible = false">{{ t('common.cancel') }}</t-button>
        <t-button theme="primary" :loading="profileLoading" @click="submitPhoneChange">{{
          t('pages.listCard.dialogForm.confirm')
        }}</t-button>
      </template>
    </t-dialog>

    <t-dialog
      v-model:visible="emailDialogVisible"
      :header="profileForm.email ? $t('profile.changeEmailTitle') : $t('profile.bindEmailTitle')"
      width="min(30rem, calc(100vw - 2rem))"
    >
      <t-form label-align="top">
        <!-- 已绑定邮箱时后端要求 old_code，必须先给出原邮箱的取证入口 -->
        <template v-if="profileForm.email">
          <t-form-item :label="t('profile.oldEmailLabel')"><t-input :value="profileForm.email" readonly /></t-form-item>
          <t-form-item :label="t('profile.oldEmailCodeLabel')">
            <div class="bind-code-row">
              <t-input v-model="emailForm.oldCode" :placeholder="t('profile.oldEmailCodePlaceholder')" maxlength="6" />
              <t-button variant="outline" :disabled="emailOldCountdown > 0" @click="sendEmailOldVerificationCode">
                {{ emailOldCountdown > 0 ? `${emailOldCountdown}s` : $t('clientAuth.register.sendCode') }}
              </t-button>
            </div>
          </t-form-item>
        </template>
        <t-form-item :label="t('profile.newEmailLabel')"
          ><t-input v-model="emailForm.email" :placeholder="t('profile.newEmailRequired')"
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.codeLabel')">
          <div class="bind-code-row">
            <t-input v-model="emailForm.code" :placeholder="t('profile.codeRequired')" maxlength="6" />
            <t-button variant="outline" :disabled="emailCountdown > 0" @click="sendEmailVerificationCode">
              {{ emailCountdown > 0 ? `${emailCountdown}s` : $t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </t-form-item>
      </t-form>
      <template #footer>
        <t-button variant="outline" @click="emailDialogVisible = false">{{ t('common.cancel') }}</t-button>
        <t-button theme="primary" :loading="profileLoading" @click="submitEmailChange">{{
          t('pages.listCard.dialogForm.confirm')
        }}</t-button>
      </template>
    </t-dialog>

    <!-- 两步验证管理：安全页的「管理」入口与登录页共用同一套 2FA 接口 -->
    <two-factor-setup-dialog v-model:visible="twoFactorDialogVisible" @changed="loadTwoFactorStatus" />
    <!-- Passkey 管理：安全页那条入口的弹窗，列表/添加/删除都在里面 -->
    <passkey-manage-dialog v-model:visible="passkeyDialogVisible" @changed="loadPasskeyStatus" />
  </section>
</template>
<script setup lang="ts">
import { CopyIcon } from 'tdesign-icons-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';

import type { OAuthProviderSummary } from '@/api/auth';
import { clientAuthApi } from '@/api/auth';
import PasskeyManageDialog from '@/components/auth/PasskeyManageDialog.vue';
import TwoFactorSetupDialog from '@/components/auth/TwoFactorSetupDialog.vue';
import { useProfile } from '@/domains/account/useProfile';
import { t } from '@/locales';
import { formatDateTime } from '@/utils/format';

// 三个路由共用本组件，按路由决定展示哪个分区
const SECTION_BY_ROUTE: Record<string, 'profile' | 'security' | 'notification'> = {
  ClientProfile: 'profile',
  ClientSecurity: 'security',
  ClientNotification: 'notification',
};

// 只存 i18n key，翻译在 pageTitle 里做，切换语言时才会重新求值
const SECTION_TITLE_KEYS: Record<string, string> = {
  profile: 'profile.tabs.personal',
  security: 'profile.tabs.security',
  notification: 'profile.tabs.notification',
};

const {
  activeTab,
  profileLoading,
  notificationLoading,
  passwordDialogVisible,
  phoneDialogVisible,
  emailDialogVisible,
  twoFactorDialogVisible,
  loadTwoFactorStatus,
  passkeyDialogVisible,
  loadPasskeyStatus,
  passwordMode,
  profileForm,
  agentGroup,
  passwordForm,
  resetForm,
  resetCountdown,
  phoneForm,
  emailForm,
  phoneCountdown,
  emailCountdown,
  phoneOldCountdown,
  emailOldCountdown,
  notificationList,
  balanceText,
  enabledNotificationCount,
  securityItems,
  copyText,
  updateProfile,
  changePassword,
  togglePasswordMode,
  sendResetCode,
  submitResetPassword,
  sendPhoneVerificationCode,
  sendEmailVerificationCode,
  sendPhoneOldVerificationCode,
  sendEmailOldVerificationCode,
  submitPhoneChange,
  submitEmailChange,
  saveNotificationPreferences,
  handleProfileTabChange,
} = useProfile();

const route = useRoute();

// 三个路由复用同一组件实例，路由变化时同步当前分区
watch(
  () => route.name,
  (name) => {
    const section = SECTION_BY_ROUTE[String(name)];
    if (section) {
      handleProfileTabChange(section);
    }
  },
  { immediate: true },
);

const pageTitle = computed(() =>
  SECTION_TITLE_KEYS[activeTab.value] ? t(SECTION_TITLE_KEYS[activeTab.value]) : t('profile.tabs.settings'),
);

// 账号概览卡：昵称/头像只在这里取一次，不跟表单里的可编辑值重复展示
const displayName = computed(() => profileForm.nickname || profileForm.email || t('profile.usernamePlaceholder'));
const avatarText = computed(() => {
  const name = String(displayName.value || '').trim();
  return name === '' ? 'U' : name.slice(0, 1).toUpperCase();
});

// QQ 头像偶尔会 404（号没设头像 / 接口限流），失败后退回首字母占位，别留个破图
const avatarFailed = ref(false);

/** 注册天数：拿不到注册时间时退回一句中性文案，不显示「第 0 天」 */
const joinedDaysText = computed(() => {
  const started = new Date(String(profileForm.createdAt || '')).getTime();
  if (!Number.isFinite(started) || started <= 0) {
    return t('profile.summaryHint');
  }
  const days = Math.max(1, Math.floor((Date.now() - started) / 86_400_000) + 1);
  return t('profile.summaryDays', { days });
});

/** 注册时间按 `YYYY-MM-DD HH:mm` 展示，别把后端 ISO 原文直接摆给用户 */
const registeredAtText = computed(() => formatDateTime(profileForm.createdAt));

/** 最近登录：从没登录过（新账号或被重置）时给一句明确文案，而不是空白或 1970 */
const lastLoginText = computed(() =>
  profileForm.lastLoginAt ? formatDateTime(profileForm.lastLoginAt) : t('profile.neverLogin'),
);

// 分区概览：安全项按 securityItems 的完成状态计数（theme 为 success 视为已完成），
// 提醒项按开关计数。两个数字都来自左侧同一份数据，不会出现左右不一致。
const securityDoneCount = computed(() => securityItems.value.filter((item) => item.theme === 'success').length);
const securityPercent = computed(() => {
  const total = securityItems.value.length;
  return total === 0 ? 0 : Math.round((securityDoneCount.value / total) * 100);
});
const securityPending = computed(() =>
  securityItems.value.filter((item) => item.theme !== 'success').map((item) => item.name),
);
const notificationPercent = computed(() => {
  const total = notificationList.length;
  return total === 0 ? 0 : Math.round((enabledNotificationCount.value / total) * 100);
});

// ── 社交账号绑定（配置驱动的第三方登录）──
const socialBindingRows = ref<Array<{ key: string; channel: string; label: string; bound: boolean }>>([]);
const socialBindingLoading = ref('');

async function loadSocialBindingRows() {
  let boundChannels = new Set<string>();
  try {
    const bindingsResponse = await clientAuthApi.socialBindings();
    boundChannels = new Set((bindingsResponse.data?.bindings ?? []).map((b) => String(b.channel)));
  } catch {
    // 绑定接口失败按「全部未绑」处理，按钮仍可发起绑定
  }

  let providers: OAuthProviderSummary[] = [];
  try {
    const providersResponse = await clientAuthApi.oauthProviders();
    providers = providersResponse.data?.list ?? [];
  } catch {
    // 同上：配置接口失败时不展示任何第三方入口
  }

  socialBindingRows.value = providers.map((provider) => ({
    key: provider.code,
    channel: provider.code,
    label: provider.name,
    bound: boundChannels.has(provider.code),
  }));
}

/**
 * 发起绑定：整页跳转到服务商授权页，redirect_to 指回本页。
 * 授权完成后后端只发一个一次性 exchange code，回原页面消费。
 */
async function bindSocial(provider: string) {
  socialBindingLoading.value = provider;
  try {
    const response = await clientAuthApi.oauthStart(provider, 'bind', route.path);
    const url = response.data?.url ?? '';
    if (url) {
      window.location.href = url;
    }
  } finally {
    socialBindingLoading.value = '';
  }
}

async function unbindSocial(channel: string) {
  await clientAuthApi.socialUnbind(channel);
  await loadSocialBindingRows();
}

onMounted(() => {
  void loadSocialBindingRows();
});
</script>
<style scoped lang="less">
.profile-page {
  display: grid;
  // 分区已拆分为左侧「账户设置」菜单项，页内不再需要二级导航
  grid-template-columns: minmax(0, 1fr);
  gap: var(--td-comp-margin-m);
  // padding 由 Starter 布局层统一提供
}

.client-page-heading {
  grid-column: 1 / -1;

  h1 {
    margin: 0;
    color: var(--td-text-color-primary);
    font: var(--td-font-title-large);
  }
}

.profile-card {
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
}

.profile-main {
  min-width: 0;
}

.profile-form {
  max-width: 46rem;
}

/* ===== 账号概览（右侧只读卡） ===== */
.profile-layout {
  display: grid;
  /* 概览卡宽度固定，主栏吃掉剩余宽度；表单再用 max-width 收住输入框长度 */
  grid-template-columns: minmax(0, 1fr) 20rem;
  gap: var(--td-comp-margin-m);
  align-items: start;
}

.profile-aside {
  min-width: 0;
  position: sticky;
  top: var(--td-comp-margin-m);
}

.account-summary {
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
  overflow: hidden;

  :deep(.t-card__body) {
    padding: 0;
  }
}

.account-summary__banner {
  display: flex;
  gap: var(--td-comp-margin-m);
  align-items: center;
  padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
  color: #fff;
  background: linear-gradient(135deg, var(--td-brand-color), var(--td-brand-color-active));
}

.account-summary__avatar {
  flex: none;
  font-weight: 600;
  font-size: 1.375rem;
  color: #fff;
  background: rgb(255 255 255 / 22%);
}

.account-summary__identity {
  min-width: 0;
}

.account-summary__name {
  overflow: hidden;
  font: var(--td-font-title-small);
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.account-summary__days {
  margin-top: var(--td-comp-margin-xxs);
  font: var(--td-font-body-small);
  opacity: 0.85;
}

.account-summary__list {
  margin: 0;
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-l) var(--td-comp-paddingTB-l);
  list-style: none;

  li {
    display: flex;
    gap: var(--td-comp-margin-s);
    align-items: center;
    justify-content: space-between;
    padding: var(--td-comp-margin-s) 0;

    & + li {
      border-top: thin solid var(--td-border-color);
    }
  }
}

.account-summary__label {
  flex: none;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

.account-summary__value {
  min-width: 0;
  color: var(--td-text-color-primary);
  font: var(--td-font-body-medium);
  text-align: right;
  word-break: break-all;
}

.account-summary__value--strong {
  font-weight: 600;
  color: var(--td-brand-color);
}

/* 账号 ID 可点复制：给足触控高度，移动端也点得准 */
.account-summary__value--copy {
  display: inline-flex;
  gap: 0.25rem;
  align-items: center;
  min-height: 24px;
  cursor: pointer;

  &:hover {
    color: var(--td-brand-color);
  }
}

.account-summary__copy-icon {
  font-size: 0.875rem;
  color: var(--td-text-color-placeholder);
}

/* 分区概览（安全 / 提醒页）：接在身份信息下方，用分隔线与上方区分 */
.account-summary__section {
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-l) var(--td-comp-paddingTB-l);
  border-top: thin solid var(--td-border-color);
}

.account-summary__section-head {
  display: flex;
  gap: var(--td-comp-margin-s);
  align-items: baseline;
  justify-content: space-between;
  margin-bottom: var(--td-comp-margin-xs);
}

.account-summary__section-title {
  color: var(--td-text-color-primary);
  font: var(--td-font-body-medium);
  font-weight: 600;
}

.account-summary__section-count {
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

.account-summary__section-hint {
  margin: var(--td-comp-margin-s) 0 0;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
  line-height: 1.6;
}

.bind-code-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 0.5rem;
  width: 100%;

  .t-button {
    min-width: 8.5rem;
    white-space: nowrap;
  }
}

.password-forgot {
  margin-top: -0.25rem;
  font-size: 0.8125rem;
  color: var(--td-brand-color);
  cursor: pointer;
  user-select: none;

  &:hover {
    text-decoration: underline;
  }
}

.reset-single-tip {
  margin-bottom: var(--td-comp-margin-s);
  font-size: 0.8125rem;
  color: var(--td-text-color-secondary);
}

.profile-footer {
  display: flex;
  gap: var(--td-comp-margin-m);
  align-items: center;
  justify-content: space-between;
  margin-top: var(--td-comp-margin-l);
  padding-top: var(--td-comp-margin-m);
  color: var(--td-text-color-secondary);
  border-top: thin dashed var(--td-border-color);
  font: var(--td-font-body-small);
}

.security-list,
.notification-list {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
}

.security-item,
.notification-item {
  display: flex;
  gap: var(--td-comp-margin-m);
  align-items: center;
  justify-content: space-between;
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  p {
    margin: var(--td-comp-margin-xs) 0 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.security-item__head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
  align-items: center;
}

.agent-list {
  display: grid;
  gap: var(--td-comp-margin-s);
  max-width: 32rem;
  margin: var(--td-comp-margin-m) auto 0;

  span {
    padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
    color: var(--td-text-color-primary);
    background: var(--td-bg-color-component);
    border-radius: var(--td-radius-medium);
  }
}

@media (max-width: @screen-sm-max) {
  .profile-page {
    grid-template-columns: 1fr;
    gap: var(--td-comp-margin-s);
  }

  /* 平板及以下：概览卡落到表单下方，不再吸顶 */
  .profile-layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .profile-aside {
    position: static;
  }

  .client-page-heading {
    h1 {
      font: var(--td-font-title-medium);
    }
  }

  // 表单标签顶部对齐，输入框占满整行
  .profile-form {
    :deep(.t-form__label) {
      width: auto !important;
      min-width: 0 !important;
      padding-right: 0;
      padding-bottom: var(--td-comp-margin-xxs);
    }

    :deep(.t-form__controls) {
      width: 100% !important;
      margin-left: 0 !important;
    }
  }

  // 账户安全 / 消息提醒在手机端保持左右分栏，操作按钮不再掉到下一行
  .security-item,
  .notification-item {
    flex-direction: row;
    align-items: center;
    gap: var(--td-comp-margin-s);

    > :first-child {
      flex: 1;
      min-width: 0;
    }

    :deep(.t-button),
    :deep(.t-switch) {
      flex-shrink: 0;
    }
  }

  // 底部操作区：说明文字在上，按钮整行铺满，并留出手机安全区避免被Home 条裁切
  .profile-footer {
    flex-direction: column;
    align-items: stretch;
    gap: var(--td-comp-margin-s);
    padding-bottom: calc(env(safe-area-inset-bottom) + var(--td-comp-margin-xs));

    :deep(.t-button) {
      width: 100%;
      min-width: 0;
    }
  }

  .profile-footer {
    .t-button {
      align-self: stretch;
    }
  }
}
</style>
