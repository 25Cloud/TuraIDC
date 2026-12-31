<template>
  <section class="profile-page">
    <header class="client-page-heading">
      <h1>{{ pageTitle }}</h1>
    </header>

    <div class="profile-layout">
      <main class="profile-main">
        <div v-if="activeTab === 'profile'" class="profile-panels">
          <section class="profile-panel" aria-labelledby="profile-basic">
            <h2 id="profile-basic">{{ $t('profile.basicInfo') }}</h2>
            <div class="basic-grid">
              <div class="profile-avatar" aria-hidden="true">
                <img v-if="avatarUrl && !avatarFailed" :src="avatarUrl" alt="" @error="avatarFailed = true" />
                <span v-else>{{ Array.from(profileForm.nickname)[0] || $t('layout.header.avatarFallback') }}</span>
              </div>
              <dl class="profile-fields">
                <div>
                  <dt>{{ $t('profile.usernameLabel') }}</dt>
                  <dd>
                    <profile-field
                      field="nickname"
                      :label="$t('profile.usernameLabel')"
                      :value="profileForm.nickname"
                      :busy="profileBusy"
                      :save="updateProfile"
                    />
                  </dd>
                </div>
                <div>
                  <dt>{{ $t('profile.accountId') }}</dt>
                  <dd>
                    <span>{{ profileForm.id || '--' }}</span>
                    <button
                      class="profile-icon"
                      type="button"
                      :disabled="!profileForm.id"
                      :title="$t('profile.copyAccountId')"
                      :aria-label="$t('profile.copyAccountId')"
                      @click="copyText(profileForm.id)"
                    >
                      <service-icon name="file-copy" />
                    </button>
                  </dd>
                </div>
                <div>
                  <dt>{{ $t('profile.agentGroup') }}</dt>
                  <dd>{{ agentGroup?.name || $t('profile.none') }}</dd>
                </div>
              </dl>
              <dl class="profile-fields">
                <div>
                  <dt>{{ $t('profile.accountStatus') }}</dt>
                  <dd>
                    <span :class="profileForm.is_verified ? 'verified' : 'unverified'">
                      {{ profileForm.is_verified ? $t('profile.verified') : $t('profile.unverified') }}
                    </span>
                    <router-link to="/client/verification">
                      {{ profileForm.is_verified ? $t('profile.viewVerification') : $t('profile.verifyNow') }}
                    </router-link>
                  </dd>
                </div>
                <div>
                  <dt>{{ $t('profile.balanceLabel') }}</dt>
                  <dd>
                    <span v-if="balanceHidden" :aria-label="$t('client.dashboard.balanceHidden')">••••</span>
                    <span v-else>{{ balanceText }}</span>
                    <button
                      class="profile-icon"
                      type="button"
                      :title="balanceToggleLabel"
                      :aria-label="balanceToggleLabel"
                      @click="toggleBalance"
                    >
                      <icon-eye-invisible v-if="balanceHidden" />
                      <icon-eye v-else />
                    </button>
                    <router-link to="/client/recharge">{{ $t('client.dashboard.quickTopUp') }}</router-link>
                  </dd>
                </div>
                <div>
                  <dt>{{ $t('profile.registeredAt') }}</dt>
                  <dd>{{ profileForm.createdAt || '--' }}</dd>
                </div>
              </dl>
            </div>
          </section>

          <section class="profile-panel" aria-labelledby="profile-contacts">
            <header class="profile-panel-heading">
              <h2 id="profile-contacts">{{ $t('profile.contacts') }}</h2>
              <router-link to="/client/security">{{ $t('profile.tabs.security') }}</router-link>
            </header>
            <dl class="profile-fields contact-fields">
              <div>
                <dt>{{ $t('profile.securePhone') }}</dt>
                <dd>
                  <span>{{ profileForm.phone || $t('profile.statusUnbound') }}</span>
                  <button
                    type="button"
                    :aria-label="profileForm.phone ? $t('profile.changePhoneTitle') : $t('profile.bindPhoneTitle')"
                    :disabled="profileBusy"
                    @click="openPhoneDialog"
                  >
                    {{ profileForm.phone ? $t('profile.changeBind') : $t('profile.goBind') }}
                  </button>
                </dd>
              </div>
              <div>
                <dt>{{ $t('profile.loginEmailLabel') }}</dt>
                <dd>
                  <span>{{ profileForm.email || $t('profile.statusUnbound') }}</span>
                  <button
                    type="button"
                    :aria-label="profileForm.email ? $t('profile.changeEmailTitle') : $t('profile.bindEmailTitle')"
                    :disabled="profileBusy"
                    @click="openEmailDialog"
                  >
                    {{ profileForm.email ? $t('profile.changeBind') : $t('profile.goBind') }}
                  </button>
                </dd>
              </div>
              <div>
                <dt>{{ $t('profile.qqLabel') }}</dt>
                <dd>
                  <profile-field
                    field="qq"
                    :label="$t('profile.qqLabel')"
                    :value="profileForm.qq"
                    :busy="profileBusy"
                    :save="updateProfile"
                  />
                  <small>{{ $t('profile.qqPlaceholder') }}</small>
                </dd>
              </div>
            </dl>
          </section>
        </div>

        <section
          v-else-if="activeTab === 'security'"
          class="profile-panel security-panel"
          aria-labelledby="security-title"
        >
          <h2 id="security-title">{{ $t('profile.accountProtection') }}</h2>
          <table class="security-list" aria-labelledby="security-title">
            <thead>
              <tr>
                <th scope="col">{{ $t('profile.securityItem') }}</th>
                <th scope="col">{{ $t('common.status') }}</th>
                <th scope="col">{{ $t('common.action') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in securityItems" :key="item.key" class="security-item">
                <th scope="row">
                  <strong>{{ item.name }}</strong>
                  <p>{{ item.desc }}</p>
                </th>
                <td>
                  <span class="security-status">
                    <component :is="item.ready ? SecuritySuccess : SecurityDismiss" aria-hidden="true" />
                    {{ item.tag }}
                  </span>
                </td>
                <td>
                  <button type="button" :disabled="profileBusy" @click="item.action">{{ item.actionLabel }}</button>
                </td>
              </tr>
            </tbody>
          </table>
        </section>

        <a-card v-else-if="activeTab === 'notification'" class="profile-card" :bordered="false">
          <template #extra
            ><a-tag>{{ $t('profile.enabledTag') }} {{ enabledNotificationCount }}</a-tag></template
          >
          <div class="notification-list">
            <article v-for="item in notificationList" :key="item.key" class="notification-item">
              <div>
                <strong>{{ item.name }}</strong>
                <p>{{ item.desc }}</p>
              </div>
              <a-switch v-model="item.enabled" :aria-label="item.name" />
            </article>
          </div>
          <div class="profile-footer">
            <span>{{ t('profile.notificationDisableTip') }}</span>
            <a-button type="primary" :loading="notificationLoading" @click="saveNotificationPreferences">{{
              t('profile.saveSettings')
            }}</a-button>
          </div>
        </a-card>

        <!-- 社交账号绑定：配置驱动的第三方登录，绑定走整页授权后回跳本页 -->
        <a-card
          v-if="activeTab === 'security'"
          class="profile-card"
          :bordered="false"
          :title="t('profile.socialBindings')"
        >
          <div class="social-binding-list">
            <div v-for="row in socialBindingRows" :key="row.key" class="social-binding-item">
              <div>
                <div class="social-binding-item__head">
                  <strong>{{ row.label }}</strong>
                  <a-tag :color="row.bound ? 'green' : 'gray'" size="small">
                    {{ row.bound ? t('profile.socialBound') : t('profile.socialNotBound') }}
                  </a-tag>
                </div>
                <p>{{ row.bound ? t('profile.socialBoundDesc') : t('profile.socialBindDesc') }}</p>
              </div>
              <a-popconfirm
                v-if="row.bound"
                :content="t('profile.socialUnbindConfirm')"
                @ok="unbindSocial(row.channel)"
              >
                <a-button status="danger" type="outline">{{ t('profile.socialUnbind') }}</a-button>
              </a-popconfirm>
              <a-button
                v-else
                type="outline"
                :loading="socialBindingLoading === row.channel"
                @click="bindSocial(row.channel)"
              >
                {{ t('profile.socialBind') }}
              </a-button>
            </div>
            <p v-if="socialBindingRows.length === 0" class="social-binding-empty">
              {{ t('profile.socialEmpty') }}
            </p>
          </div>
        </a-card>
      </main>

      <aside class="profile-aside">
        <a-card :bordered="false" class="account-summary">
          <div class="account-summary__banner">
            <a-avatar
              :size="56"
              class="account-summary__avatar"
              :image-url="avatarUrl && !avatarFailed ? avatarUrl : undefined"
              @error="avatarFailed = true"
            >
              {{ avatarText }}
            </a-avatar>
            <div class="account-summary__identity">
              <div class="account-summary__name">{{ displayName }}</div>
              <div class="account-summary__days">{{ joinedDaysText }}</div>
            </div>
          </div>
          <ul class="account-summary__list">
            <li>
              <span class="account-summary__label">{{ t('profile.accountId') }}</span>
              <button
                type="button"
                class="account-summary__value account-summary__value--copy"
                :title="t('profile.copyAccountId')"
                @click="copyText(profileForm.id)"
              >
                {{ profileForm.id }}
                <service-icon name="file-copy" />
              </button>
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
              <a-tag color="orange" size="small">{{ profileForm.memberLevelName }}</a-tag>
            </li>
            <li>
              <span class="account-summary__label">{{ t('profile.accountStatus') }}</span>
              <a-tag :color="profileForm.is_verified ? 'green' : 'gray'" size="small">
                {{ profileForm.is_verified ? t('profile.verified') : t('profile.unverified') }}
              </a-tag>
            </li>
            <li v-if="agentGroup?.name">
              <span class="account-summary__label">{{ t('profile.agentGroup') }}</span>
              <a-tag color="arcoblue" size="small">{{ agentGroup.name }}</a-tag>
            </li>
          </ul>

          <div v-if="activeTab === 'security'" class="account-summary__section">
            <div class="account-summary__section-head">
              <span class="account-summary__section-title">{{ t('profile.securitySummaryTitle') }}</span>
              <span class="account-summary__section-count">{{
                t('profile.summaryRatio', { done: securityDoneCount, total: securityItems.length })
              }}</span>
            </div>
            <a-progress
              :percent="securityPercent / 100"
              :status="securityPercent >= 80 ? 'success' : securityPercent >= 50 ? 'normal' : 'danger'"
              :show-text="false"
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
            <a-progress
              v-if="notificationPercent > 0"
              :percent="notificationPercent / 100"
              :show-text="false"
              size="small"
              :status="notificationPercent >= 50 ? 'success' : 'warning'"
            />
            <p class="account-summary__section-hint">
              {{
                notificationPercent > 0 ? t('profile.notificationSummaryHint') : t('profile.notificationSummaryNone')
              }}
            </p>
          </div>
        </a-card>
      </aside>
    </div>

    <a-modal
      v-model:visible="passwordDialogVisible"
      :title="passwordMode === 'old' ? $t('profile.changeLoginPassword') : $t('profile.resetPasswordByCode')"
      width="min(30rem, calc(100vw - 2rem))"
      role="dialog"
      aria-modal="true"
      :aria-label="passwordMode === 'old' ? $t('profile.changeLoginPassword') : $t('profile.resetPasswordByCode')"
    >
      <a-form v-if="passwordMode === 'old'" :model="passwordForm" layout="vertical">
        <a-form-item :label="t('profile.oldPasswordLabel')"
          ><a-input
            v-model="passwordForm.oldPassword"
            :input-attrs="{ 'aria-label': t('profile.oldPasswordLabel') }"
            type="password"
        /></a-form-item>
        <a-form-item :label="t('serviceConsole.passwordReset.newPassword')"
          ><a-input
            v-model="passwordForm.newPassword"
            :input-attrs="{ 'aria-label': t('serviceConsole.passwordReset.newPassword') }"
            type="password"
            :placeholder="t('serviceConsole.passwordReset.passwordPlaceholder')"
        /></a-form-item>
        <a-form-item :label="t('clientAuth.register.confirmPasswordLabel')"
          ><a-input
            v-model="passwordForm.confirmPassword"
            :input-attrs="{ 'aria-label': t('clientAuth.register.confirmPasswordLabel') }"
            type="password"
        /></a-form-item>
        <a-button
          v-if="profileForm.phone || profileForm.email"
          type="text"
          class="password-forgot"
          @click="togglePasswordMode"
          >{{ t('profile.forgotOldPassword') }}</a-button
        >
      </a-form>
      <a-form v-else :model="resetForm" layout="vertical">
        <a-tabs v-if="profileForm.phone && profileForm.email" v-model:active-key="resetForm.type">
          <a-tab-pane key="phone" :title="t('profile.phoneVerifyLabel')" />
          <a-tab-pane key="email" :title="t('profile.emailVerifyLabel')" />
        </a-tabs>
        <div v-else-if="profileForm.phone" class="reset-single-tip">{{ t('profile.verifyByPhone') }}</div>
        <div v-else class="reset-single-tip">{{ t('profile.verifyByEmail') }}</div>
        <a-form-item :label="t('profile.verifyTargetLabel')"
          ><a-input
            :input-attrs="{ 'aria-label': t('profile.verifyTargetLabel') }"
            :model-value="resetForm.type === 'phone' ? profileForm.phone : profileForm.email"
            readonly
        /></a-form-item>
        <profile-code-field
          v-model="resetForm.code"
          :label="t('clientAuth.register.codeLabel')"
          :sender="resetCodes[resetForm.type]"
        />
        <a-form-item :label="t('serviceConsole.passwordReset.newPassword')"
          ><a-input
            v-model="resetForm.password"
            :input-attrs="{ 'aria-label': t('serviceConsole.passwordReset.newPassword') }"
            type="password"
            :placeholder="t('serviceConsole.passwordReset.passwordPlaceholder')"
        /></a-form-item>
        <a-form-item :label="t('clientAuth.register.confirmPasswordLabel')"
          ><a-input
            v-model="resetForm.confirmPassword"
            :input-attrs="{ 'aria-label': t('clientAuth.register.confirmPasswordLabel') }"
            type="password"
        /></a-form-item>
        <a-button type="text" class="password-forgot" @click="togglePasswordMode">{{
          t('profile.useOldPassword')
        }}</a-button>
      </a-form>
      <template #footer>
        <a-button type="outline" @click="passwordDialogVisible = false">{{ t('common.cancel') }}</a-button>
        <a-button v-if="passwordMode === 'old'" type="primary" :loading="profileLoading" @click="changePassword">{{
          t('pages.listCard.dialogForm.confirm')
        }}</a-button>
        <a-button v-else type="primary" :loading="profileLoading" @click="submitResetPassword">{{
          t('pages.listCard.dialogForm.confirm')
        }}</a-button>
      </template>
    </a-modal>

    <a-modal
      v-model:visible="phoneDialogVisible"
      :title="profileForm.phone ? $t('profile.changePhoneTitle') : $t('profile.bindPhoneTitle')"
      width="min(30rem, calc(100vw - 2rem))"
      role="dialog"
      aria-modal="true"
      :aria-label="profileForm.phone ? $t('profile.changePhoneTitle') : $t('profile.bindPhoneTitle')"
    >
      <a-form :model="phoneForm" layout="vertical">
        <!-- 已绑定手机号时后端要求 old_code，必须先给出原号码的取证入口 -->
        <template v-if="profileForm.phone">
          <a-form-item :label="t('profile.oldPhoneLabel')"
            ><a-input
              :input-attrs="{ 'aria-label': t('profile.oldPhoneLabel') }"
              :model-value="profileForm.phone"
              readonly
          /></a-form-item>
          <profile-code-field
            v-model="phoneForm.oldCode"
            :label="t('profile.oldPhoneCodeLabel')"
            :sender="oldPhoneCode"
            :placeholder="t('profile.oldPhoneCodePlaceholder')"
          />
        </template>
        <a-form-item :label="t('profile.newPhoneLabel')"
          ><a-input
            v-model="phoneForm.phone"
            :input-attrs="{ 'aria-label': t('profile.newPhoneLabel') }"
            :placeholder="t('profile.newPhoneRequired')"
        /></a-form-item>
        <profile-code-field
          v-model="phoneForm.code"
          :label="t('clientAuth.register.codeLabel')"
          :sender="newPhoneCode"
        />
      </a-form>
      <template #footer>
        <a-button type="outline" @click="phoneDialogVisible = false">{{ t('common.cancel') }}</a-button>
        <a-button type="primary" :loading="profileLoading" @click="submitPhoneChange">{{
          t('pages.listCard.dialogForm.confirm')
        }}</a-button>
      </template>
    </a-modal>

    <a-modal
      v-model:visible="emailDialogVisible"
      :title="profileForm.email ? $t('profile.changeEmailTitle') : $t('profile.bindEmailTitle')"
      width="min(30rem, calc(100vw - 2rem))"
      role="dialog"
      aria-modal="true"
      :aria-label="profileForm.email ? $t('profile.changeEmailTitle') : $t('profile.bindEmailTitle')"
    >
      <a-form :model="emailForm" layout="vertical">
        <!-- 已绑定邮箱时后端要求 old_code，必须先给出原邮箱的取证入口 -->
        <template v-if="profileForm.email">
          <a-form-item :label="t('profile.oldEmailLabel')"
            ><a-input
              :input-attrs="{ 'aria-label': t('profile.oldEmailLabel') }"
              :model-value="profileForm.email"
              readonly
          /></a-form-item>
          <profile-code-field
            v-model="emailForm.oldCode"
            :label="t('profile.oldEmailCodeLabel')"
            :sender="oldEmailCode"
            :placeholder="t('profile.oldEmailCodePlaceholder')"
          />
        </template>
        <a-form-item :label="t('profile.newEmailLabel')"
          ><a-input
            v-model="emailForm.email"
            :input-attrs="{ 'aria-label': t('profile.newEmailLabel') }"
            :placeholder="t('profile.newEmailRequired')"
        /></a-form-item>
        <profile-code-field
          v-model="emailForm.code"
          :label="t('clientAuth.register.codeLabel')"
          :sender="newEmailCode"
        />
      </a-form>
      <template #footer>
        <a-button type="outline" @click="emailDialogVisible = false">{{ t('common.cancel') }}</a-button>
        <a-button type="primary" :loading="profileLoading" @click="submitEmailChange">{{
          t('pages.listCard.dialogForm.confirm')
        }}</a-button>
      </template>
    </a-modal>

    <!-- 两步验证管理：安全页的「管理」入口与登录页共用同一套 2FA 接口 -->
    <two-factor-setup-dialog v-model:visible="twoFactorDialogVisible" @changed="loadTwoFactorStatus" />
    <!-- Passkey 管理：安全页的入口，列表/添加/删除都在里面 -->
    <passkey-manage-dialog v-model:visible="passkeyDialogVisible" @changed="loadPasskeyStatus" />
  </section>
</template>
<script setup lang="ts">
import { IconEye, IconEyeInvisible } from '@arco-design/web-vue/es/icon';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';

import type { OAuthProviderSummary } from '@/api/auth';
import { clientAuthApi } from '@/api/auth';
import SecurityDismiss from '@/assets/security-dismiss.svg';
import SecuritySuccess from '@/assets/security-success.svg';
import PasskeyManageDialog from '@/components/auth/PasskeyManageDialog.vue';
import TwoFactorSetupDialog from '@/components/auth/TwoFactorSetupDialog.vue';
import { useProfile } from '@/domains/account/useProfile';
import { useBalanceVisibility } from '@/domains/finance/useBalanceVisibility';
import { t } from '@/locales';
import { formatDateTime } from '@/utils/format';

import ServiceIcon from '../services/ServiceIcon.vue';
import ProfileCodeField from './ProfileCodeField.vue';
import ProfileField from './ProfileField.vue';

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
  profileBusy,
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
} = useProfile();

const route = useRoute();
const avatarFailed = ref(false);
watch(avatarUrl, () => {
  avatarFailed.value = false;
});
const { balanceHidden, toggleBalance } = useBalanceVisibility();
const balanceToggleLabel = computed(() =>
  balanceHidden.value ? t('client.dashboard.showBalance') : t('client.dashboard.hideBalance'),
);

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
  gap: var(--fs-content-inset);
}

.profile-main {
  min-width: 0;
}

.profile-panels {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--fs-content-inset);
  max-width: 1360px;
  margin-inline: auto;
  font: var(--fs-body-size) / var(--fs-body-line) var(--fs-font-family);
  color: var(--color-text-1);
  overflow-wrap: anywhere;

  a,
  button {
    color: rgb(var(--primary-6));
    text-decoration: none;
    transition: color 0.3s;

    &:hover {
      color: rgb(var(--primary-5));
      text-decoration: underline;
    }
  }

  button {
    border: none;
    background: transparent;
    padding: 0;
    font: inherit;
    cursor: pointer;
    min-height: var(--fs-control-height);
    margin-block: -3.5px;

    &:disabled {
      color: var(--color-text-4);
      cursor: default;
    }
  }

  .profile-icon {
    display: inline-grid;
    place-items: center;
    width: var(--fs-control-height);
    margin-inline: -5px;
    color: var(--color-text-2);
    font-size: 16px;

    &:hover {
      color: rgb(var(--primary-6));
    }
  }
}

.profile-panel {
  container-type: inline-size;
  padding: var(--fs-content-inset);
  background: var(--color-bg-2);
  box-shadow: var(--fs-panel-shadow);

  h2 {
    font-size: 14px;
    font-weight: 700;
    line-height: 30px;
  }
  > h2,
  .profile-panel-heading {
    margin: -9px 0 8px;
  }
}

.profile-panel-heading {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
}

.basic-grid {
  display: grid;
  grid-template-columns: 1fr 3fr 4fr;
  margin-inline: -10px;

  > * {
    margin-inline: 10px;
  }
}

.profile-avatar {
  display: grid;
  place-items: center;
  width: 64px;
  height: 64px;
  border-radius: 19px;
  background: var(--fs-nav-avatar);
  color: white;
  font-size: 18px;
  overflow: hidden;

  img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
}

.profile-fields {
  display: grid;
  min-width: 0;
  gap: 16px;
  align-content: start;
  line-height: 25px;
  font-variant-numeric: tabular-nums;

  > div {
    display: grid;
    grid-template-columns: 120px minmax(0, 1fr);
  }
  dt {
    padding-inline-end: 10px;
  }
  dt,
  small {
    color: var(--color-text-3);
    font-size: inherit;
  }
  dd {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0 10px;
  }
  .verified {
    color: rgb(var(--success-6));
  }
  .unverified {
    color: rgb(var(--warning-6));
  }
}

.contact-fields > div {
  grid-template-columns: 150px minmax(0, 1fr);
}

@container (width < 920px) {
  .basic-grid {
    grid-template-columns: 84px minmax(0, 1fr) minmax(0, 1fr);
    .profile-fields > div {
      grid-template-columns: 94px minmax(0, 1fr);
    }
  }
}

@container (width < 720px) {
  .basic-grid {
    grid-template-columns: 84px minmax(0, 1fr);
    row-gap: 16px;
    .profile-avatar {
      grid-row: span 2;
    }
  }

  .contact-fields > div {
    grid-template-columns: 94px minmax(0, 1fr);
  }
}

@media (width <= 768px) {
  .profile-panel > h2,
  .profile-panel .profile-panel-heading {
    margin-top: 0;
  }
  .profile-panels button {
    margin-block: 0;
  }
  .profile-panels a {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
  }
  .basic-grid {
    row-gap: 8px;
  }
  .profile-fields {
    gap: 8px;

    dt {
      padding-block: 9.5px;
    }
    dd {
      min-height: 44px;
    }
  }
}

@container (width < 480px) {
  .basic-grid {
    grid-template-columns: minmax(0, 1fr);
    .profile-avatar {
      grid-row: auto;
    }
    .profile-fields > div {
      grid-template-columns: 32% minmax(0, 1fr);
    }
  }

  .contact-fields > div {
    grid-template-columns: 32% minmax(0, 1fr);
  }
  .contact-fields small {
    flex-basis: 100%;
    line-height: 18px;
  }
}

.password-forgot {
  margin-top: -0.25rem;
  font-size: 0.8125rem;
  color: rgb(var(--primary-6));
  cursor: pointer;
  user-select: none;

  &:hover {
    text-decoration: underline;
  }
}

.reset-single-tip {
  margin-bottom: 12px;
  font-size: 0.8125rem;
  color: var(--color-text-2);
}

.profile-footer {
  display: flex;
  gap: 16px;
  align-items: center;
  justify-content: space-between;
  margin-top: 24px;
  padding-top: 16px;
  color: var(--color-text-2);
  border-top: thin dashed var(--color-border-2);
  font-size: 12px;
  line-height: 1.5;
}

.security-panel {
  width: 100%;
  max-width: 1360px;
  margin-inline: auto;
  color: var(--color-text-1);
  font: var(--fs-body-size) / var(--fs-body-line) var(--fs-font-family);
  overflow-wrap: anywhere;
}

.security-list {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;

  th,
  td {
    text-align: left;
    vertical-align: middle;
    border-bottom: 1px solid var(--color-border-2);
  }

  thead th {
    height: 40px;
    padding: 0 10px;
    color: var(--color-text-3);
    font-weight: 700;

    &:first-child {
      width: 55%;
    }
    &:last-child {
      width: 20%;
    }
  }
}

.security-item {
  th,
  td {
    padding: 14px 10px;
    font-weight: 400;
    transition: background-color 0.1s linear;
  }

  strong {
    display: block;
    font-size: 14px;
    line-height: 22px;
    font-weight: 400;
    color: #111827;
  }

  p {
    margin: 2px 0 0;
    color: #6b7280;
  }

  button {
    padding: 0;
    border: 0;
    min-height: var(--fs-control-height);
    background: transparent;
    color: rgb(var(--primary-6));
    cursor: pointer;
    font: inherit;
    text-align: left;
    overflow-wrap: anywhere;

    &:hover {
      text-decoration: underline;
    }
    &:disabled {
      color: var(--color-text-4);
      cursor: default;
    }
    &:focus-visible {
      outline: 2px solid rgb(var(--primary-6));
      outline-offset: 2px;
    }
  }

  &:focus-within td,
  &:focus-within th {
    background: var(--color-fill-1);
  }
}

.security-status {
  display: flex;
  align-items: center;
  gap: 5px;

  svg {
    flex: none;
    width: 16px;
    height: 16px;
  }
}

body[arco-theme='dark'] .security-item {
  strong {
    color: var(--color-text-1);
  }
  p {
    color: var(--color-text-2);
  }
}

@container (width < 640px) {
  .security-list {
    display: block;
    thead {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip-path: inset(50%);
    }
    tbody {
      display: block;
    }
  }

  .security-item {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, auto);
    gap: 4px 12px;
    align-items: center;
    padding-block: 12px;
    border-top: 1px solid var(--color-border-2);

    th,
    td {
      padding: 0;
      border: 0;
    }
    th {
      grid-column: 1 / -1;
    }
    button {
      min-width: 44px;
      min-height: 44px;
      text-align: right;
    }
    td:last-child {
      text-align: right;
    }
  }
}

.notification-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.notification-item {
  display: flex;
  gap: 16px;
  align-items: center;
  justify-content: space-between;
  padding: 16px 16px;
  background: var(--color-bg-2);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);

  p {
    margin: 8px 0 0;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
  }
}

.agent-list {
  display: grid;
  gap: 12px;
  max-width: 32rem;
  margin: 16px auto 0;

  span {
    padding: 8px 16px;
    color: var(--color-text-1);
    background: var(--color-fill-2);
    border-radius: var(--border-radius-medium);
  }
}

@media (max-width: @screen-sm-max) {
  .profile-page {
    grid-template-columns: 1fr;
    gap: 12px;
  }

  // 消息提醒在手机端保持左右分栏。
  .notification-item {
    flex-direction: row;
    align-items: center;
    gap: 12px;

    > :first-child {
      flex: 1;
      min-width: 0;
    }

    :deep(.arco-btn),
    :deep(.arco-switch) {
      flex-shrink: 0;
    }
  }

  // 底部操作区：说明文字在上，按钮整行铺满，并留出手机安全区避免被Home 条裁切
  .profile-footer {
    flex-direction: column;
    align-items: stretch;
    gap: 12px;
    padding-bottom: calc(env(safe-area-inset-bottom) + 8px);

    :deep(.arco-btn) {
      width: 100%;
      min-width: 0;
    }
  }

  .profile-footer {
    .arco-btn {
      align-self: stretch;
    }
  }
}

/* ===== 账号概览（右侧只读卡） ===== */
.profile-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 20rem;
  gap: var(--fs-content-inset);
  align-items: start;
  max-width: 1360px;
  margin-inline: auto;
}

.profile-aside {
  position: sticky;
  top: 16px;
  min-width: 0;
}

.account-summary {
  overflow: hidden;
  background: var(--color-bg-2);
  border: 1px solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
  box-shadow: 0 2px 10px rgb(0 0 0 / 6%);

  :deep(.arco-card-body) {
    padding: 0;
  }
}

.account-summary__banner {
  display: flex;
  gap: 16px;
  align-items: center;
  padding: 20px 20px;
  color: #fff;
  background: linear-gradient(135deg, rgb(var(--primary-6)), rgb(var(--primary-5)));
}

.account-summary__avatar {
  flex: none;
  color: #fff;
  font-size: 1.375rem;
  font-weight: 600;
  background: rgb(255 255 255 / 22%);
}

.account-summary__identity {
  min-width: 0;
}

.account-summary__name {
  overflow: hidden;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.5;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.account-summary__days {
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.5;
  opacity: 0.85;
}

.account-summary__list {
  margin: 0;
  padding: 8px 20px 16px;
  list-style: none;

  li {
    display: flex;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
    padding: 8px 0;

    & + li {
      border-top: 1px solid var(--color-border-2);
    }
  }
}

.account-summary__label {
  flex: none;
  color: var(--color-text-3);
  font-size: 12px;
  line-height: 1.5;
}

.account-summary__value {
  min-width: 0;
  color: var(--color-text-1);
  font-size: 13px;
  line-height: 1.5;
  text-align: right;
  word-break: break-all;
}

.account-summary__value--strong {
  font-weight: 600;
  color: rgb(var(--primary-6));
}

.account-summary__value--copy {
  display: inline-flex;
  gap: 4px;
  align-items: center;
  min-height: 24px;
  padding: 0;
  font: inherit;
  font-size: 13px;
  background: transparent;
  border: none;
  cursor: pointer;

  &:hover {
    color: rgb(var(--primary-6));
  }
}

.account-summary__section {
  padding: 16px 20px 16px;
  border-top: 1px solid var(--color-border-2);
}

.account-summary__section-head {
  display: flex;
  gap: 8px;
  align-items: baseline;
  justify-content: space-between;
  margin-bottom: 4px;
}

.account-summary__section-title {
  color: var(--color-text-1);
  font-size: 13px;
  font-weight: 600;
}

.account-summary__section-count {
  color: var(--color-text-3);
  font-size: 12px;
}

.account-summary__section-hint {
  margin: 8px 0 0;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.6;
}

.social-binding-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.social-binding-item {
  display: flex;
  gap: 16px;
  align-items: center;
  justify-content: space-between;
  padding: 16px;
  background: var(--color-bg-2);
  border: 1px solid var(--color-border-2);
  border-radius: var(--border-radius-medium);

  p {
    margin: 8px 0 0;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
  }
}

.social-binding-item__head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.social-binding-empty {
  margin: 0;
  color: var(--color-text-3);
  font-size: 12px;
}

@media (max-width: @screen-sm-max) {
  .profile-layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .profile-aside {
    position: static;
  }
}
</style>
