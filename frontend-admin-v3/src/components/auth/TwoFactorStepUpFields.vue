<template>
  <div class="two-factor-stepup">
    <t-form-item :label="t('twoFactor.passwordLabel')">
      <t-input
        :value="modelValue.password"
        type="password"
        autocomplete="current-password"
        :placeholder="t('twoFactor.passwordPlaceholder')"
        @change="(value: string | number) => patch({ password: String(value) })"
      />
    </t-form-item>

    <t-form-item v-if="!modelValue.useRecoveryCode" :label="t('twoFactor.codeLabel')">
      <t-input
        :value="modelValue.code"
        maxlength="6"
        autocomplete="one-time-code"
        :placeholder="t('twoFactor.codePlaceholder')"
        @change="(value: string | number) => patch({ code: String(value) })"
      />
    </t-form-item>

    <t-form-item v-else :label="t('twoFactor.recoveryLabel')">
      <t-input
        :value="modelValue.recoveryCode"
        :placeholder="t('twoFactor.recoveryPlaceholder')"
        @change="(value: string | number) => patch({ recoveryCode: String(value) })"
      />
    </t-form-item>

    <div v-if="showToggle" class="two-factor-stepup__switch">
      <t-link theme="primary" @click="toggle">
        {{ modelValue.useRecoveryCode ? t('twoFactor.useCode') : t('twoFactor.useRecovery') }}
      </t-link>
    </div>
  </div>
</template>
<script setup lang="ts">
import type { TwoFactorStepUpValue } from '@/api/auth';
import { t } from '@/locales';

/**
 * step-up 字段组：登录密码 + （当前 6 位验证码 或 一个恢复码）。
 *
 * 关闭两步验证与重新生成恢复码都用这一组：两处要求完全一致，
 * 复制两份一定会漂移成「一处要求密码、另一处忘了」。
 * 子组件不回显任何已有密钥，只负责收集输入。
 */
const props = defineProps<{
  modelValue: TwoFactorStepUpValue;
  showToggle?: boolean;
}>();

const emit = defineEmits<{
  'update:modelValue': [TwoFactorStepUpValue];
}>();

function patch(next: Partial<TwoFactorStepUpValue>) {
  emit('update:modelValue', { ...props.modelValue, ...next });
}

function toggle() {
  // 切换验证方式时清空另一侧的输入，避免把验证码误当恢复码提交
  emit('update:modelValue', {
    ...props.modelValue,
    useRecoveryCode: !props.modelValue.useRecoveryCode,
    code: '',
    recoveryCode: '',
  });
}
</script>
<style lang="less" scoped>
.two-factor-stepup__switch {
  display: flex;
  justify-content: flex-start;
  margin-bottom: 8px;
}
</style>
