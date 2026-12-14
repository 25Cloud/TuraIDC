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

    <div class="two-factor-stepup__switch">
      <t-link theme="primary" @click="toggle">
        {{ modelValue.useRecoveryCode ? t('twoFactor.useCode') : t('twoFactor.useRecovery') }}
      </t-link>
    </div>
  </div>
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
.two-factor-stepup__switch {
  display: flex;
  justify-content: flex-start;
  margin-bottom: 8px;
}
</style>
