import { createSharedComposable, useLocalStorage } from '@vueuse/core';
import { computed } from 'vue';

import { useUserStore } from '@/store';

export const useBalanceVisibility = createSharedComposable(() => {
  const user = useUserStore();
  const accountId = computed(() => String(user.info.id || ''));
  const hiddenByAccount = useLocalStorage<Record<string, boolean>>(
    'turaidc-console-arco:dashboard:balance-hidden',
    {},
    {
      writeDefaults: false,
    },
  );
  const balanceHidden = computed(() => !accountId.value || hiddenByAccount.value?.[accountId.value] === true);

  function toggleBalance() {
    if (!accountId.value) return;
    hiddenByAccount.value = { ...hiddenByAccount.value, [accountId.value]: !balanceHidden.value };
  }

  return { accountId, balanceHidden, toggleBalance };
});
