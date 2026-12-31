<template>
  <l-header
    :theme="settingStore.displayMode"
    :layout="settingStore.layout"
    :is-fixed="settingStore.isHeaderFixed"
    :menu="headerMenu"
    :nav-open="navOpen"
    :nav-view="navView"
    @open-navigation="(view, toggle) => emit('openNavigation', view, toggle)"
    @dismiss-navigation="emit('dismissNavigation')"
  />
</template>
<script setup lang="ts">
import { storeToRefs } from 'pinia';
import { computed } from 'vue';

import { usePermissionStore, useSettingStore } from '@/store';
import type { MenuRoute } from '@/types/interface';

import LHeader from './Header.vue';
import type { ConsoleNavigationView } from './menuRoutes';

defineProps<{ navOpen: boolean; navView: ConsoleNavigationView }>();
const emit = defineEmits<{
  openNavigation: [view: ConsoleNavigationView, toggle: boolean];
  dismissNavigation: [];
}>();

const permissionStore = usePermissionStore();
const settingStore = useSettingStore();
const { routers: menuRouters } = storeToRefs(permissionStore);
const headerMenu = computed<MenuRoute[]>(() => {
  if (settingStore.layout === 'mix') {
    if (settingStore.splitMenu) {
      return menuRouters.value.map((menu) => ({
        ...menu,
        children: [] as MenuRoute[],
      }));
    }
    return [];
  }
  return menuRouters.value;
});
</script>
