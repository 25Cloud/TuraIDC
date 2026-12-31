<template>
  <section class="client-verification">
    <loading-state :loading="loading" :text="$t('verification.loading')">
      <a-card class="verification-status-card" :bordered="false">
        <div class="verification-status-card__main">
          <div>
            <span class="verification-status-card__label">{{ $t('verification.currentStatus') }}</span>
            <h1>{{ statusTitle }}</h1>
            <p>{{ statusDescription }}</p>
          </div>
          <div class="verification-status-card__actions">
            <a-tag :color="statusTheme">{{ statusLabel }}</a-tag>
            <a-button type="primary" @click="openVerificationEntry">
              {{ isVerified ? $t('verification.viewInfo') : $t('verification.verifyNow') }}
            </a-button>
          </div>
        </div>

        <div class="verification-meta-grid">
          <article class="verification-meta-item">
            <span>{{ $t('verification.name') }}</span>
            <strong>{{ form.real_name || '--' }}</strong>
          </article>
          <article class="verification-meta-item">
            <span>{{ $t('verification.idCard') }}</span>
            <strong>{{ form.id_card_masked || '--' }}</strong>
          </article>
          <article v-if="showVerifiedAt" class="verification-meta-item">
            <span>{{ $t('verification.verifiedAt') }}</span>
            <strong>{{ verifiedAt }}</strong>
          </article>
          <article class="verification-meta-item">
            <span>{{ $t('verification.loginEmail') }}</span>
            <strong>{{ form.email || '--' }}</strong>
          </article>
          <article class="verification-meta-item">
            <span>{{ $t('verification.boundPhone') }}</span>
            <strong>{{ form.phone || '--' }}</strong>
          </article>
        </div>
      </a-card>

      <!-- 认证流程与温馨提示只在未认证/待认证时给出指引；已认证只保留结果与后续动作 -->
      <div v-if="!isVerified" class="verification-guide-grid">
        <a-card class="verification-guide-card" :bordered="false">
          <h2>{{ $t('verification.flow') }}</h2>
          <ol>
            <li>{{ $t('verification.step1') }}</li>
            <li>{{ $t('verification.step2') }}</li>
            <li>{{ $t('verification.step3') }}</li>
          </ol>
        </a-card>
        <a-card class="verification-guide-card" :bordered="false">
          <h2>{{ $t('verification.notice') }}</h2>
          <ul>
            <li>{{ $t('verification.tip1') }}</li>
            <li>{{ $t('verification.tip2') }}</li>
            <li>{{ $t('verification.tip3') }}</li>
          </ul>
        </a-card>
      </div>
    </loading-state>

    <a-modal
      v-model:visible="showVerificationDialog"
      :title="$t('verification.dialogHeader')"
      width="min(32rem, calc(100vw - 32px))"
      unmount-on-close
      role="dialog"
      aria-modal="true"
      :aria-label="$t('verification.dialogHeader')"
      :cancel-text="$t('common.cancel')"
      :ok-text="$t('verification.submitVerification')"
      :ok-loading="verificationLoading"
      :ok-button-props="{ disabled: !canSubmit }"
      :on-before-ok="
        async () => {
          await submitVerification();
          return false;
        }
      "
      @cancel="handleVerificationDialogClose"
    >
      <p v-if="!verificationUrl && verificationMessage" class="verification-message">
        {{ verificationMessage }}
      </p>
      <a-form v-if="!verificationUrl" :model="verificationForm" layout="vertical" class="verification-form">
        <a-form-item :label="$t('verification.realNameLabel')" required>
          <a-input
            v-model="verificationForm.realName"
            :input-attrs="{ 'aria-label': $t('verification.realNameLabel') }"
            :placeholder="$t('verification.realNamePlaceholder')"
          />
        </a-form-item>
        <a-form-item :label="$t('verification.idCardLabel')" required>
          <a-input
            v-model="verificationForm.idCard"
            :input-attrs="{ 'aria-label': $t('verification.idCardLabel') }"
            :max-length="18"
            :placeholder="$t('verification.idCardPlaceholder')"
          />
        </a-form-item>
      </a-form>

      <div v-else class="verification-qrcode-panel">
        <qrcode-vue :value="verificationUrl" :size="260" level="H" render-as="svg" />
        <p>{{ $t('verification.scanHint') }}</p>
        <p class="verification-countdown" :class="{ expired: isVerificationQrExpired }">
          {{
            isVerificationQrExpired
              ? $t('verification.qrInvalidShort')
              : $t('verification.qrExpiresIn', { time: verificationCountdownText })
          }}
        </p>
        <p v-if="verificationMessage" class="verification-message">{{ verificationMessage }}</p>
        <div class="verification-link-actions">
          <a-button type="outline" :loading="verificationLoading" @click="refreshVerificationLink">{{
            $t('verification.refreshQrcode')
          }}</a-button>
          <a-button type="primary" :loading="checkingStatus" @click="checkVerificationStatus(false)">{{
            $t('verification.checkStatus')
          }}</a-button>
          <a-button type="outline" :loading="closingSession" @click="closeVerificationSession(false)">{{
            $t('verification.closeSession')
          }}</a-button>
          <a-button
            v-if="canRestartVerification"
            status="warning"
            type="outline"
            :loading="verificationLoading"
            @click="restartVerification"
          >
            {{ $t('verification.reverify') }}
          </a-button>
        </div>
      </div>
      <template v-if="verificationUrl" #footer>
        <a-button @click="handleVerificationDialogClose">{{ $t('common.cancel') }}</a-button>
      </template>
    </a-modal>

    <a-modal
      v-model:visible="showVerifiedInfoDialog"
      :title="$t('verification.realName')"
      width="min(28rem, calc(100vw - 32px))"
      role="dialog"
      aria-modal="true"
      :aria-label="$t('verification.realName')"
      :ok-text="$t('serviceConsole.close')"
      hide-cancel
    >
      <div class="verified-info-dialog">
        <a-tag color="green">{{ $t('verification.verifiedTag') }}</a-tag>
        <h2>{{ $t('verification.realName') }}</h2>
        <p>{{ $t('verification.nameLine', { name: form.real_name || '--' }) }}</p>
        <p>{{ $t('verification.idCardLine', { idCard: form.id_card_masked || '--' }) }}</p>
      </div>
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted } from 'vue';

import LoadingState from '@/components/state/LoadingState.vue';

const QrcodeVue = defineAsyncComponent(() => import('qrcode.vue'));

import { useVerification } from '@/domains/account/useVerification';
import { useUserStore } from '@/store';

const {
  loading,
  verificationLoading,
  checkingStatus,
  closingSession,
  showVerificationDialog,
  showVerifiedInfoDialog,
  verificationUrl,
  verificationCountdownText,
  isVerificationQrExpired,
  canRestartVerification,
  verificationMessage,
  form,
  verificationForm,
  isVerified,
  statusTheme,
  statusLabel,
  statusTitle,
  statusDescription,
  canSubmit,
  loadProfile,
  openVerificationEntry,
  submitVerification,
  refreshVerificationLink,
  checkVerificationStatus,
  restartVerification,
  closeVerificationSession,
  handleCallbackQuery,
  handleVerificationDialogClose,
} = useVerification();

const userStore = useUserStore();

// 认证时间直接取后端 userinfo 的 verified_at，照原值展示；
// 后端没返回时整条结果项不渲染，不额外补一个空白的占位。
const verifiedAt = computed(() => String(userStore.info?.verified_at || '').trim());
const showVerifiedAt = computed(() => isVerified.value && Boolean(verifiedAt.value));

onMounted(async () => {
  await loadProfile();
  await handleCallbackQuery();
});
</script>
<style scoped lang="less">
.client-verification {
  display: flex;
  flex-direction: column;
  gap: 16px;
  // padding 由 Starter 布局层统一提供
}

.verification-status-card__main {
  display: flex;
  gap: 16px;
  align-items: flex-start;
  justify-content: space-between;

  h1 {
    margin: 8px 0 0;
    color: var(--color-text-1);
    font-size: 28px;
    line-height: 1.5;
  }

  p {
    margin: 12px 0 0;
    color: var(--color-text-2);
    font-size: 14px;
    line-height: 1.5;
    line-height: 22px;
  }
}

.verification-status-card__label {
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.verification-status-card__actions {
  display: flex;
  flex-shrink: 0;
  gap: 12px;
  align-items: center;
}

.verification-meta-grid,
.verification-guide-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}

.verification-meta-grid {
  margin-top: 24px;
}

.verification-meta-item {
  padding: 16px 16px;
  background: var(--color-fill-1);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);

  span {
    display: block;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
  }

  strong {
    display: block;
    margin-top: 8px;
    overflow-wrap: anywhere;
    color: var(--color-text-1);
    font-size: 16px;
    line-height: 1.5;
    font-weight: 600;
  }
}

.verification-guide-card {
  h2 {
    margin: 0 0 16px;
    color: var(--color-text-1);
    font-size: 20px;
    line-height: 1.5;
  }

  ol,
  ul {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin: 0;
    padding-left: 24px;
    color: var(--color-text-2);
    font-size: 14px;
    line-height: 1.5;
    line-height: 22px;
  }
}

.verification-form {
  display: grid;
  gap: 12px;
}

.verification-qrcode-panel,
.verified-info-dialog {
  display: grid;
  gap: 16px;
  justify-items: center;
  text-align: center;

  p,
  h2 {
    margin: 0;
  }
}

.verification-qrcode-panel {
  color: var(--color-text-2);
  font-size: 14px;
  line-height: 1.5;
}

.verification-message {
  color: rgb(var(--warning-6));
}

.verification-countdown {
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;

  &.expired {
    color: rgb(var(--danger-6));
  }
}

.verification-link-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  justify-content: center;
}

.verified-info-dialog h2 {
  color: var(--color-text-1);
  font-size: 24px;
  line-height: 1.5;
}

.verified-info-dialog p {
  color: var(--color-text-2);
  font-size: 14px;
  line-height: 1.5;
}

@media (width < @screen-sm-rem) {
  .verification-status-card__main,
  .verification-meta-grid,
  .verification-guide-grid {
    grid-template-columns: 1fr;
    display: grid;
  }

  .verification-status-card__actions,
  .verification-link-actions {
    align-items: stretch;
    flex-direction: column;
  }

  .verification-status-card__actions :deep(.arco-btn),
  .verification-link-actions :deep(.arco-btn) {
    width: 100%;
    margin-left: 0;
  }
}
</style>
