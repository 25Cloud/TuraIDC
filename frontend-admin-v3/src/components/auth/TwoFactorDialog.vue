<template>
  <t-dialog
    v-model:visible="visible"
    :header="t('twoFactor.title')"
    width="min(560px, calc(100vw - 2rem))"
    :footer="false"
    :close-on-overlay-click="false"
    @closed="handleClosed"
  >
    <div v-if="loading" class="two-factor-loading">
      <t-loading size="20px" />
    </div>

    <template v-else>
      <!-- 概览：状态 + 入口 -->
      <div v-if="mode === 'overview'" class="two-factor-panel">
        <div class="two-factor-status">
          <span class="two-factor-status__label">{{ t('twoFactor.statusLabel') }}</span>
          <t-tag :theme="enabled ? 'success' : 'default'" variant="light">
            {{ enabled ? t('twoFactor.statusEnabled') : t('twoFactor.statusDisabled') }}
          </t-tag>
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
          <t-button v-if="!enabled" theme="primary" @click="startSetup">
            {{ t('twoFactor.startSetup') }}
          </t-button>
          <template v-else>
            <t-button variant="outline" @click="mode = 'regenerate'">
              {{ t('twoFactor.regenerateTitle') }}
            </t-button>
            <t-button theme="danger" variant="outline" @click="mode = 'disable'">
              {{ t('twoFactor.disableTitle') }}
            </t-button>
          </template>
        </div>
      </div>

      <!-- 绑定：二维码 + 密钥 + 恢复码 + 确认码 -->
      <div v-else-if="mode === 'setup'" class="two-factor-panel">
        <p class="two-factor-desc">{{ t('twoFactor.scanHint') }}</p>

        <div class="two-factor-qrcode">
          <t-qrcode v-if="setupResult" :value="setupResult.otpauth_uri" :size="168" />
        </div>

        <div class="two-factor-secret">
          <span class="two-factor-secret__label">{{ t('twoFactor.secretLabel') }}</span>
          <code class="two-factor-secret__value">{{ setupResult?.secret }}</code>
          <t-button size="small" variant="text" theme="primary" @click="copySecret">
            {{ t('twoFactor.copySecret') }}
          </t-button>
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
            <t-button size="small" variant="text" theme="primary" @click="copyRecoveryCodes">
              {{ t('twoFactor.copyRecovery') }}
            </t-button>
            <t-button size="small" variant="text" theme="primary" @click="downloadRecoveryCodes">
              {{ t('twoFactor.downloadRecovery') }}
            </t-button>
          </div>
        </div>

        <div class="two-factor-stepup">
          <t-form-item :label="t('twoFactor.codeLabel')">
            <t-input v-model="enableCode" maxlength="6" :placeholder="t('twoFactor.codePlaceholder')" />
          </t-form-item>
          <t-checkbox v-model="savedConfirmed">{{ t('twoFactor.savedConfirm') }}</t-checkbox>
        </div>

        <div class="two-factor-actions">
          <t-button theme="primary" :loading="saving" :disabled="!savedConfirmed" @click="submitEnable">
            {{ t('twoFactor.enableSubmit') }}
          </t-button>
          <t-button variant="text" @click="mode = 'overview'">{{ t('common.cancel') }}</t-button>
        </div>
      </div>

      <!-- 关闭 -->
      <div v-else-if="mode === 'disable'" class="two-factor-panel">
        <p class="two-factor-desc">{{ t('twoFactor.disableHint') }}</p>
        <step-up-fields v-model="stepUp" :show-toggle="true" />
        <div class="two-factor-actions">
          <t-button theme="danger" :loading="saving" @click="submitDisable">
            {{ t('twoFactor.disableSubmit') }}
          </t-button>
          <t-button variant="text" @click="mode = 'overview'">{{ t('common.cancel') }}</t-button>
        </div>
      </div>

      <!-- 重新生成恢复码 -->
      <div v-else-if="mode === 'regenerate'" class="two-factor-panel">
        <p class="two-factor-desc">{{ t('twoFactor.regenerateHint') }}</p>
        <step-up-fields v-model="stepUp" :show-toggle="true" />
        <div class="two-factor-actions">
          <t-button theme="primary" :loading="saving" @click="submitRegenerate">
            {{ t('twoFactor.regenerateSubmit') }}
          </t-button>
          <t-button variant="text" @click="mode = 'overview'">{{ t('common.cancel') }}</t-button>
        </div>
      </div>

      <!-- 新生成的恢复码（只显示一次） -->
      <div v-else-if="mode === 'codes'" class="two-factor-panel">
        <p class="two-factor-desc">{{ t('twoFactor.regenerateSuccess') }}</p>
        <div class="two-factor-recovery">
          <div class="two-factor-recovery__codes">
            <code v-for="code in newRecoveryCodes" :key="code">{{ code }}</code>
          </div>
          <div class="two-factor-recovery__ops">
            <t-button size="small" variant="text" theme="primary" @click="copyNewCodes">
              {{ t('twoFactor.copyRecovery') }}
            </t-button>
            <t-button size="small" variant="text" theme="primary" @click="downloadNewCodes">
              {{ t('twoFactor.downloadRecovery') }}
            </t-button>
          </div>
        </div>
        <div class="two-factor-actions">
          <t-button theme="primary" @click="mode = 'overview'">{{ t('twoFactor.savedDone') }}</t-button>
        </div>
      </div>
    </template>
  </t-dialog>
</template>
<script setup lang="ts">
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';

import type { AdminTwoFactorSetupPayload, AdminTwoFactorStatusPayload, TwoFactorStepUpValue } from '@/api/auth';
import { adminTwoFactorApi } from '@/api/auth';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import { copyText } from '@/utils/format';
import { errorMessage as resolveErrorMessage } from '@/utils/userMessage';

import StepUpFields from './TwoFactorStepUpFields.vue';

/**
 * 两步验证管理弹窗（管理端个人安全设置）。
 *
 * 三个状态互斥渲染：概览 / 绑定 / 关闭或重生成。绑定流程强制「先勾选已保存恢复码」
 * 才能提交——恢复码只回显这一次，没存就等于丢号。
 */
const visible = defineModel<boolean>('visible', { default: false });

const router = useRouter();
const userStore = useUserStore();

type Mode = 'overview' | 'setup' | 'disable' | 'regenerate' | 'codes';

const loading = ref(false);
const saving = ref(false);
const mode = ref<Mode>('overview');
const status = ref<AdminTwoFactorStatusPayload | null>(null);
const setupResult = ref<AdminTwoFactorSetupPayload | null>(null);
const enableCode = ref('');
const savedConfirmed = ref(false);
const newRecoveryCodes = ref<string[]>([]);
const stepUp = ref<TwoFactorStepUpValue>({
  password: '',
  code: '',
  recoveryCode: '',
  useRecoveryCode: false,
});

const enabled = computed(() => status.value?.enabled === true);

async function loadStatus() {
  loading.value = true;
  try {
    status.value = (await adminTwoFactorApi.status()) as AdminTwoFactorStatusPayload;
  } catch (error) {
    MessagePlugin.error(resolveErrorMessage(error, t('twoFactor.loadFailed')));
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
    setupResult.value = (await adminTwoFactorApi.setup()) as AdminTwoFactorSetupPayload;
    enableCode.value = '';
    savedConfirmed.value = false;
    mode.value = 'setup';
  } catch (error) {
    MessagePlugin.error(resolveErrorMessage(error, t('twoFactor.loadFailed')));
  } finally {
    saving.value = false;
  }
}

async function submitEnable() {
  if (!setupResult.value) return;
  if (!/^\d{6}$/.test(enableCode.value.trim())) {
    MessagePlugin.warning(t('twoFactor.codeRequired'));
    return;
  }
  if (!savedConfirmed.value) {
    MessagePlugin.warning(t('twoFactor.savedRequired'));
    return;
  }

  saving.value = true;
  try {
    await adminTwoFactorApi.enable({
      setup_token: setupResult.value.setup_token,
      code: enableCode.value.trim(),
    });
    MessagePlugin.success(t('twoFactor.enableSuccess'));
    setupResult.value = null;
    await loadStatus();
    mode.value = 'overview';
  } catch (error) {
    MessagePlugin.error(resolveErrorMessage(error, t('twoFactor.enableFailed')));
  } finally {
    saving.value = false;
  }
}

async function submitDisable() {
  const payload = buildStepUpPayload();
  if (!payload) return;

  saving.value = true;
  try {
    await adminTwoFactorApi.disable(payload);
    MessagePlugin.success(t('twoFactor.disableSuccess'));
    resetPanel();
    // 关闭 2FA 会吊销该管理员**全部** token（含当前会话）。
    // 不主动退出的话，页面还挂着但下一个请求就会 401，用户会看到「已关闭成功」
    // 却在点任何东西时被踢出去——这里直接把人送回登录页。
    visible.value = false;
    await userStore.logout();
    await router.push('/admin/login');
  } catch (error) {
    MessagePlugin.error(resolveErrorMessage(error, t('twoFactor.disableFailed')));
  } finally {
    saving.value = false;
  }
}

async function submitRegenerate() {
  const payload = buildStepUpPayload();
  if (!payload) return;

  saving.value = true;
  try {
    const response = (await adminTwoFactorApi.regenerateRecoveryCodes(payload)) as {
      recovery_codes?: string[];
    };
    newRecoveryCodes.value = response?.recovery_codes ?? [];
    await loadStatus();
    mode.value = 'codes';
    stepUp.value = { password: '', code: '', recoveryCode: '', useRecoveryCode: false };
  } catch (error) {
    MessagePlugin.error(resolveErrorMessage(error, t('twoFactor.regenerateFailed')));
  } finally {
    saving.value = false;
  }
}

/** 校验并组装 step-up 载荷；缺项时给出提示并返回 null */
function buildStepUpPayload() {
  const password = stepUp.value.password.trim();
  if (!password) {
    MessagePlugin.warning(t('twoFactor.passwordRequired'));
    return null;
  }

  if (stepUp.value.useRecoveryCode) {
    const recoveryCode = stepUp.value.recoveryCode.trim();
    if (!recoveryCode) {
      MessagePlugin.warning(t('twoFactor.recoveryRequired'));
      return null;
    }
    return { password, recovery_code: recoveryCode };
  }

  const code = stepUp.value.code.trim();
  if (!/^\d{6}$/.test(code)) {
    MessagePlugin.warning(t('twoFactor.codeRequired'));
    return null;
  }

  return { password, code };
}

async function copySecret() {
  if (!setupResult.value) return;
  await copyText(setupResult.value.secret, { successMsg: t('common.copied') });
}

async function copyRecoveryCodes() {
  const codes = setupResult.value?.recovery_codes ?? [];
  if (codes.length === 0) return;
  await copyText(codes.join('\n'), { successMsg: t('common.copied') });
}

async function copyNewCodes() {
  if (newRecoveryCodes.value.length === 0) return;
  await copyText(newRecoveryCodes.value.join('\n'), { successMsg: t('common.copied') });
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

watch(visible, (next) => {
  if (next) {
    resetPanel();
    void loadStatus();
  }
});
</script>
<style lang="less" scoped>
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
  color: var(--td-text-color-secondary);
}

.two-factor-meta {
  border: 1px solid var(--td-component-stroke);
  border-radius: var(--td-radius-medium, 6px);
  padding: 8px 12px;

  &__row {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    font-size: 13px;
    line-height: 2;
    color: var(--td-text-color-secondary);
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
    color: var(--td-text-color-secondary);
  }

  &__value {
    padding: 2px 8px;
    border-radius: var(--td-radius-small, 4px);
    background: var(--td-bg-color-secondarycontainer, #f3f3f3);
    font-family: var(--td-font-family-mono, monospace);
    letter-spacing: 0.08em;
    word-break: break-all;
  }
}

.two-factor-recovery {
  border: 1px dashed var(--td-component-stroke);
  border-radius: var(--td-radius-medium, 6px);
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
    font-family: var(--td-font-family-mono, monospace);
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
  color: var(--td-text-color-secondary);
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
