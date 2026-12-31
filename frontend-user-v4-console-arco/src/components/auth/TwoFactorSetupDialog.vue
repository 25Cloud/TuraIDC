<template>
  <a-modal
    v-model:visible="visible"
    :title="t('twoFactor.title')"
    width="min(34rem, calc(100vw - 2rem))"
    :footer="false"
    :mask-closable="false"
    @cancel="handleClosed"
  >
    <div v-if="loading" class="two-factor-loading">
      <a-spin :size="20" />
    </div>

    <template v-else>
      <!-- 概览 -->
      <div v-if="mode === 'overview'" class="two-factor-panel">
        <div class="two-factor-status">
          <span class="two-factor-status__label">{{ t('twoFactor.statusLabel') }}</span>
          <a-tag :color="enabled ? 'green' : 'gray'">
            {{ enabled ? t('twoFactor.statusEnabled') : t('twoFactor.statusDisabled') }}
          </a-tag>
        </div>

        <p class="two-factor-desc">{{ t('twoFactor.description') }}</p>

        <div v-if="enabled" class="two-factor-meta">
          <div class="two-factor-meta__row">
            <span>{{ t('twoFactor.enabledAt') }}</span>
            <span>{{ status?.enabled_at || '--' }}</span>
          </div>
          <div class="two-factor-meta__row">
            <span>{{ t('twoFactor.lastUsedAt') }}</span>
            <span>{{ status?.last_used_at || '--' }}</span>
          </div>
          <div class="two-factor-meta__row">
            <span>{{ t('twoFactor.remaining') }}</span>
            <span>{{ status?.recovery_codes_remaining ?? 0 }}</span>
          </div>
        </div>

        <div class="two-factor-actions">
          <a-button v-if="!enabled" type="primary" @click="startSetup">
            {{ t('twoFactor.startSetup') }}
          </a-button>
          <template v-else>
            <a-button type="outline" @click="mode = 'regenerate'">
              {{ t('twoFactor.regenerateTitle') }}
            </a-button>
            <a-button type="outline" status="danger" @click="mode = 'disable'">
              {{ t('twoFactor.disableTitle') }}
            </a-button>
          </template>
        </div>
      </div>

      <!-- 绑定 -->
      <div v-else-if="mode === 'setup'" class="two-factor-panel">
        <p class="two-factor-desc">{{ t('twoFactor.scanHint') }}</p>

        <div class="two-factor-qrcode">
          <qrcode-vue v-if="setupResult" :value="setupResult.otpauth_uri" :size="176" level="M" render-as="svg" />
        </div>

        <div class="two-factor-secret">
          <span class="two-factor-secret__label">{{ t('twoFactor.secretLabel') }}</span>
          <code class="two-factor-secret__value">{{ setupResult?.secret }}</code>
          <a-button size="small" type="text" @click="copySecret">
            {{ t('twoFactor.copySecret') }}
          </a-button>
        </div>

        <div class="two-factor-recovery">
          <div class="two-factor-recovery__head">
            <strong>{{ t('twoFactor.recoveryTitle') }}</strong>
            <span class="two-factor-hint">{{ t('twoFactor.recoveryHint') }}</span>
          </div>
          <div class="two-factor-recovery__codes">
            <code v-for="code in setupResult?.recovery_codes || []" :key="code">{{ code }}</code>
          </div>
          <div class="two-factor-recovery__ops">
            <a-button size="small" type="text" @click="copyRecoveryCodes">
              {{ t('twoFactor.copyRecovery') }}
            </a-button>
            <a-button size="small" type="text" @click="downloadRecoveryCodes">
              {{ t('twoFactor.downloadRecovery') }}
            </a-button>
          </div>
        </div>

        <div class="two-factor-stepup">
          <a-form :model="{ enableCode }" layout="vertical">
            <a-form-item field="enableCode" :label="t('twoFactor.codeLabel')">
              <a-input v-model="enableCode" :max-length="6" :placeholder="t('twoFactor.codePlaceholder')" />
            </a-form-item>
          </a-form>
          <a-checkbox v-model="savedConfirmed">{{ t('twoFactor.savedConfirm') }}</a-checkbox>
        </div>

        <div class="two-factor-actions">
          <a-button type="primary" :loading="saving" :disabled="!savedConfirmed" @click="submitEnable">
            {{ t('twoFactor.enableSubmit') }}
          </a-button>
          <a-button type="text" @click="mode = 'overview'">{{ t('common.cancel') }}</a-button>
        </div>
      </div>

      <!-- 关闭 -->
      <div v-else-if="mode === 'disable'" class="two-factor-panel">
        <p class="two-factor-desc">{{ t('twoFactor.disableHint') }}</p>
        <two-factor-step-up v-model="stepUp" />
        <div class="two-factor-actions">
          <a-button type="primary" status="danger" :loading="saving" @click="submitDisable">
            {{ t('twoFactor.disableSubmit') }}
          </a-button>
          <a-button type="text" @click="mode = 'overview'">{{ t('common.cancel') }}</a-button>
        </div>
      </div>

      <!-- 重新生成恢复码 -->
      <div v-else-if="mode === 'regenerate'" class="two-factor-panel">
        <p class="two-factor-desc">{{ t('twoFactor.regenerateHint') }}</p>
        <two-factor-step-up v-model="stepUp" />
        <div class="two-factor-actions">
          <a-button type="primary" :loading="saving" @click="submitRegenerate">
            {{ t('twoFactor.regenerateSubmit') }}
          </a-button>
          <a-button type="text" @click="mode = 'overview'">{{ t('common.cancel') }}</a-button>
        </div>
      </div>

      <!-- 新恢复码（只显示一次） -->
      <div v-else-if="mode === 'codes'" class="two-factor-panel">
        <p class="two-factor-desc">{{ t('twoFactor.regenerateSuccess') }}</p>
        <div class="two-factor-recovery">
          <div class="two-factor-recovery__codes">
            <code v-for="code in newRecoveryCodes" :key="code">{{ code }}</code>
          </div>
          <div class="two-factor-recovery__ops">
            <a-button size="small" type="text" @click="copyNewCodes">
              {{ t('twoFactor.copyRecovery') }}
            </a-button>
            <a-button size="small" type="text" @click="downloadNewCodes">
              {{ t('twoFactor.downloadRecovery') }}
            </a-button>
          </div>
        </div>
        <div class="two-factor-actions">
          <a-button type="primary" @click="mode = 'overview'">{{ t('twoFactor.savedDone') }}</a-button>
        </div>
      </div>
    </template>
  </a-modal>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import QrcodeVue from 'qrcode.vue';
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';

import type { ClientTwoFactorSetupResult, ClientTwoFactorStatus } from '@/api/auth';
import { clientTwoFactorApi } from '@/api/auth';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import { copyText } from '@/utils/format';

import TwoFactorStepUp from './TwoFactorStepUp.vue';

/**
 * 两步验证管理弹窗（客户端控制台「账号安全」）。
 *
 * 与登录页的 2FA 步骤共用同一套后端接口，但这里负责**管理**：
 * 绑定新验证器、关闭、重新生成恢复码。
 *
 * 错误提示统一交给请求拦截器（这些接口都不带 silentError），
 * 本组件只负责在成功后刷新状态，避免一次失败弹两个 toast。
 */
const props = defineProps<{
  visible: boolean;
}>();

const emit = defineEmits<{
  'update:visible': [boolean];
  changed: [];
}>();

type Mode = 'overview' | 'setup' | 'disable' | 'regenerate' | 'codes';

const visible = computed({
  get: () => props.visible,
  set: (value: boolean) => emit('update:visible', value),
});

const router = useRouter();
const userStore = useUserStore();

const loading = ref(false);
const saving = ref(false);
const mode = ref<Mode>('overview');
const status = ref<ClientTwoFactorStatus | null>(null);
const setupResult = ref<ClientTwoFactorSetupResult | null>(null);
const enableCode = ref('');
const savedConfirmed = ref(false);
const newRecoveryCodes = ref<string[]>([]);
const stepUp = ref({ password: '', code: '', recoveryCode: '', useRecoveryCode: false });

const enabled = computed(() => status.value?.enabled === true);

async function loadStatus() {
  loading.value = true;
  try {
    const response = await clientTwoFactorApi.status();
    status.value = response?.data ?? null;
  } catch {
    // 状态加载失败时保持「未知」：不展示已开启，也不强制引导绑定
  } finally {
    loading.value = false;
  }
}

function resetPanel() {
  mode.value = 'overview';
  setupResult.value = null;
  enableCode.value = '';
  savedConfirmed.value = false;
  newRecoveryCodes.value = [];
  stepUp.value = { password: '', code: '', recoveryCode: '', useRecoveryCode: false };
}

function handleClosed() {
  resetPanel();
  status.value = null;
}

async function startSetup() {
  saving.value = true;
  try {
    const response = await clientTwoFactorApi.setup();
    setupResult.value = response?.data ?? null;
    enableCode.value = '';
    savedConfirmed.value = false;
    mode.value = 'setup';
  } catch {
    // 同 loadStatus：错误提示由拦截器负责
  } finally {
    saving.value = false;
  }
}

async function submitEnable() {
  if (!setupResult.value) return;
  if (!/^\d{6}$/.test(enableCode.value.trim())) {
    Message.warning(t('twoFactor.codeRequired'));
    return;
  }
  if (!savedConfirmed.value) {
    Message.warning(t('twoFactor.savedRequired'));
    return;
  }

  saving.value = true;
  try {
    await clientTwoFactorApi.enable({
      setup_token: setupResult.value.setup_token,
      code: enableCode.value.trim(),
    });
    Message.success(t('twoFactor.enableSuccess'));
    setupResult.value = null;
    await loadStatus();
    mode.value = 'overview';
    emit('changed');
  } catch {
    // 错误提示由拦截器负责
  } finally {
    saving.value = false;
  }
}

async function submitDisable() {
  const payload = buildStepUpPayload();
  if (!payload) return;

  saving.value = true;
  try {
    await clientTwoFactorApi.disable(payload);
    Message.success(t('twoFactor.disableSuccess'));
    resetPanel();
    // 关闭 2FA 会吊销该账号全部 token（含当前会话），必须主动退出并回登录页，
    // 否则页面看起来还在，下一次请求就会被 401 踢出去。
    visible.value = false;
    await userStore.logout();
    await router.push('/client/login');
  } catch {
    // 错误提示由拦截器负责
  } finally {
    saving.value = false;
  }
}

async function submitRegenerate() {
  const payload = buildStepUpPayload();
  if (!payload) return;

  saving.value = true;
  try {
    const response = await clientTwoFactorApi.regenerateRecoveryCodes(payload);
    newRecoveryCodes.value = response?.data?.recovery_codes ?? [];
    await loadStatus();
    mode.value = 'codes';
    stepUp.value = { password: '', code: '', recoveryCode: '', useRecoveryCode: false };
    emit('changed');
  } catch {
    // 错误提示由拦截器负责
  } finally {
    saving.value = false;
  }
}

function buildStepUpPayload() {
  const password = stepUp.value.password.trim();
  if (!password) {
    Message.warning(t('twoFactor.passwordRequired'));
    return null;
  }

  if (stepUp.value.useRecoveryCode) {
    const recoveryCode = stepUp.value.recoveryCode.trim();
    if (!recoveryCode) {
      Message.warning(t('twoFactor.recoveryRequired'));
      return null;
    }

    return { password, recovery_code: recoveryCode };
  }

  const code = stepUp.value.code.trim();
  if (!/^\d{6}$/.test(code)) {
    Message.warning(t('twoFactor.codeRequired'));
    return null;
  }

  return { password, code };
}

async function copySecret() {
  if (!setupResult.value) return;
  await copyText(setupResult.value.secret, { successMsg: t('common.copiedToClipboard') });
}

async function copyRecoveryCodes() {
  const codes = setupResult.value?.recovery_codes ?? [];
  if (codes.length === 0) return;
  await copyText(codes.join('\n'), { successMsg: t('common.copiedToClipboard') });
}

async function copyNewCodes() {
  if (newRecoveryCodes.value.length === 0) return;
  await copyText(newRecoveryCodes.value.join('\n'), { successMsg: t('common.copiedToClipboard') });
}

function downloadCodes(codes: string[]) {
  if (codes.length === 0) return;

  const content = [t('twoFactor.recoveryTitle'), '', ...codes].join('\n');
  const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
  const url = window.URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = 'two-factor-recovery-codes.txt';
  anchor.click();
  window.URL.revokeObjectURL(url);
}

function downloadRecoveryCodes() {
  downloadCodes(setupResult.value?.recovery_codes ?? []);
}

function downloadNewCodes() {
  downloadCodes(newRecoveryCodes.value);
}

watch(
  () => props.visible,
  (next) => {
    if (next) {
      resetPanel();
      void loadStatus();
    }
  },
);
</script>
<style scoped lang="less">
.two-factor-loading {
  display: flex;
  justify-content: center;
  padding: 24px 0;
}

.two-factor-panel {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.two-factor-status {
  display: flex;
  align-items: center;
  gap: 8px;

  &__label {
    font-weight: 600;
  }
}

.two-factor-desc {
  margin: 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--color-text-2);
}

.two-factor-meta {
  border: 1px solid var(--color-border-2);
  border-radius: 6px;
  padding: 8px 12px;

  &__row {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    font-size: 13px;
    line-height: 2;
    color: var(--color-text-2);
  }
}

.two-factor-qrcode {
  display: flex;
  justify-content: center;
  padding: 8px 0;
}

.two-factor-secret {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;

  &__label {
    font-size: 13px;
    color: var(--color-text-2);
  }

  &__value {
    padding: 2px 8px;
    border-radius: 4px;
    background: var(--color-fill-2);
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    letter-spacing: 0.08em;
    word-break: break-all;
  }
}

.two-factor-recovery {
  border: 1px dashed var(--color-border-2);
  border-radius: 6px;
  padding: 10px 12px;

  &__head {
    display: flex;
    flex-direction: column;
    gap: 4px;
    margin-bottom: 8px;
  }

  &__codes {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 4px 12px;
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 13px;
    letter-spacing: 0.06em;
  }

  &__ops {
    display: flex;
    gap: 4px;
    margin-top: 8px;
  }
}

.two-factor-hint {
  font-size: 12px;
  color: var(--color-text-2);
}

.two-factor-stepup {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.two-factor-actions {
  display: flex;
  gap: 8px;
  margin-top: 4px;
}
</style>
