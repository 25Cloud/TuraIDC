<template>
  <a-alert v-if="visible" class="account-policy-banner" type="warning" :title="message" closable @close="handleClose">
    <template #action>
      <div class="account-policy-banner__actions">
        <a-button
          v-if="showVerificationAction"
          type="outline"
          class="account-policy-banner__action"
          size="small"
          @click="goVerification"
        >
          {{ $t('accountPolicy.goVerification') }}
        </a-button>
        <a-button
          v-if="showBindAction"
          type="outline"
          class="account-policy-banner__action"
          size="small"
          @click="goBind"
        >
          {{ $t('accountPolicy.goBind') }}
        </a-button>
      </div>
    </template>
  </a-alert>
</template>
<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import { currentMissingItems, currentPolicyMessage, policyItemRoute } from '@/utils/accountPolicy';

/**
 * 账户策略提示条。
 *
 * 只在后端下发了 `account_policy.missing_items` 且非空时出现，文案直接用后端 `message`，
 * 前端不拼「请实名/请绑定手机」这类判断——判据只有一份，在后端 AccountPolicyService。
 * 用户补齐后下一次 `auth/info` 刷新把 missing_items 变成空数组，提示条自动消失。
 */
const route = useRoute();
const router = useRouter();

const closed = ref(false);
const scene = computed(() => (route.name === 'ClientRecharge' ? 'recharge' : 'console'));
const missingItems = computed(() => currentMissingItems(scene.value));
const message = computed(() => currentPolicyMessage(scene.value));

const visible = computed(() => !closed.value && missingItems.value.length > 0 && message.value !== '');
const showVerificationAction = computed(() => missingItems.value.includes('verification'));
const showBindAction = computed(() => missingItems.value.includes('phone') || missingItems.value.includes('email'));

// 缺失项发生变化（用户补齐了一项）就重新展开：关闭只是「这次先不看」，不该盖住新的要求
watch(missingItems, () => {
  closed.value = false;
});

function handleClose() {
  closed.value = true;
}

function goVerification() {
  void router.push(policyItemRoute('verification'));
}

function goBind() {
  const target = missingItems.value.includes('phone') ? 'phone' : 'email';
  void router.push(policyItemRoute(target));
}
</script>
<style scoped lang="less">
.account-policy-banner {
  margin: 8px var(--fs-content-inset);
}

.account-policy-banner__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

@media (max-width: @screen-sm-rem) {
  .account-policy-banner__actions :deep(.arco-btn) {
    width: auto;
  }
}
</style>
