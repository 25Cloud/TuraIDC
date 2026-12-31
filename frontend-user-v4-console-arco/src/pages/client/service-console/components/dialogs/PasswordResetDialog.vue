<template>
  <a-modal
    v-model:visible="passwordVisible"
    :title="$t('serviceConsole.passwordReset.title')"
    width="min(480px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.passwordReset.submit')"
    :cancel-text="$t('serviceConsole.passwordReset.cancel')"
    :ok-loading="actionLoading"
    :on-before-ok="submitResetPassword"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.passwordReset.title')"
  >
    <div class="dialog-form">
      <label>
        <span>{{ $t('serviceConsole.passwordReset.newPassword') }}</span>
        <div class="password-generate-row">
          <a-input-password
            v-model="passwordForm.password"
            :placeholder="$t('serviceConsole.passwordReset.passwordPlaceholder')"
          />
          <a-tooltip :content="$t('serviceConsole.passwordReset.generateTip')">
            <button
              type="button"
              class="dice-icon-button"
              :aria-label="$t('serviceConsole.passwordReset.generateAriaLabel')"
              @click="generateStrongPassword"
            >
              <dice-icon />
            </button>
          </a-tooltip>
        </div>
      </label>
      <label>
        <span>{{ $t('serviceConsole.passwordReset.confirmPassword') }}</span>
        <a-input-password
          v-model="passwordForm.password_confirmation"
          :placeholder="$t('serviceConsole.passwordReset.confirmPasswordPlaceholder')"
        />
      </label>
    </div>
  </a-modal>
</template>
<script setup lang="ts">
import { IconDice as DiceIcon } from '@arco-design/web-vue/es/icon';

import { useServiceConsoleContext } from '../context';

const { passwordVisible, passwordForm, actionLoading, generateStrongPassword, submitResetPassword } =
  useServiceConsoleContext();
</script>
