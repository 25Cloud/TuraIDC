<template>
  <a-form :model="modelValue" layout="vertical" class="two-factor-stepup">
    <a-form-item field="password" :label="t('twoFactor.passwordLabel')">
      <a-input
        :model-value="modelValue.password"
        type="password"
        allow-clear
        autocomplete="current-password"
        :placeholder="t('twoFactor.passwordPlaceholder')"
        @update:model-value="(value: string) => patch({ password: value })"
      />
    </a-form-item>

    <a-form-item v-if="!modelValue.useRecoveryCode" field="code" :label="t('twoFactor.codeLabel')">
      <a-input
        :model-value="modelValue.code"
        :max-length="6"
        autocomplete="one-time-code"
        :placeholder="t('twoFactor.codePlaceholder')"
        @update:model-value="(value: string) => patch({ code: value })"
      />
    </a-form-item>

    <a-form-item v-else field="recoveryCode" :label="t('twoFactor.recoveryLabel')">
      <a-input
        :model-value="modelValue.recoveryCode"
        :placeholder="t('twoFactor.recoveryPlaceholder')"
        @update:model-value="(value: string) => patch({ recoveryCode: value })"
      />
    </a-form-item>

    <div class="two-factor-stepup__switch">
      <a-link @click="toggle">
        {{ modelValue.useRecoveryCode ? t('twoFactor.useCode') : t('twoFactor.useRecovery') }}
      </a-link>
    </div>
  </a-form>
</template>
<script setup lang="ts">
import { t } from '@/locales';

/**
 * step-up 字段组：登录密码 + （当前 6 位验证码 或 一个恢复码）。
 *
 * 关闭两步验证与重新生成恢复码的要求完全一致，抽成一个组件避免两处漂移。
 */
interface TwoFactorStepUpValue {
  password: string;
  code: string;
  recoveryCode: string;
  useRecoveryCode: boolean;
}

const props = defineProps<{
  modelValue: TwoFactorStepUpValue;
}>();

const emit = defineEmits<{
  'update:modelValue': [TwoFactorStepUpValue];
}>();

function patch(next: Partial<TwoFactorStepUpValue>) {
  emit('update:modelValue', { ...props.modelValue, ...next });
}

function toggle() {
  // 切换验证方式时清空两侧输入，防止把 6 位验证码误当恢复码提交
  emit('update:modelValue', {
    ...props.modelValue,
    useRecoveryCode: !props.modelValue.useRecoveryCode,
    code: '',
    recoveryCode: '',
  });
}
</script>
<style scoped lang="less">
.two-factor-stepup {
  width: 100%;
}

.two-factor-stepup__switch {
  display: flex;
  justify-content: flex-start;
  margin-bottom: 8px;
}
</style>
