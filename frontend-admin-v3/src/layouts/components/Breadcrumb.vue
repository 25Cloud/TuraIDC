<template>
  <t-breadcrumb max-item-width="150" class="tdesign-breadcrumb">
    <t-breadcrumbItem v-for="item in crumbs" :key="item.to" :to="item.to">
      {{ item.title }}
    </t-breadcrumbItem>
  </t-breadcrumb>
</template>
<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';

import type { LocalizedTitle } from '@/locales';
import { t } from '@/locales';
import { useLocale } from '@/locales/useLocale';

const { locale } = useLocale();
const route = useRoute();

/**
 * 管理端父级路由 `/admin` 是布局壳，它自己的 meta.title 是「仪表盘」——
 * 那个标题是给侧栏菜单项用的，放进面包屑就会让「用户列表」显示成
 * 「仪表盘 / 用户列表」，读起来像用户列表挂在仪表盘下面。
 *
 * 因此面包屑不再取父路由标题，首项固定为「管理后台」并指向仪表盘；
 * 仪表盘自己作为首项时不再重复加一条。
 */
const ADMIN_ROOT_PATH = '/admin';
const DASHBOARD_PATH = '/admin/dashboard';

const renderTitle = (title?: LocalizedTitle, fallback?: string) => {
  if (!title) return fallback || '';
  return title[locale.value as keyof LocalizedTitle] || title.zh_CN || fallback || '';
};

const adminConsoleLabel = computed(() => t('layout.header.adminConsole', {}, { locale: locale.value as string }));

const crumbs = computed(() => {
  const items = route.matched
    .filter((r) => r.meta?.title && !r.meta.hiddenBreadcrumb && !r.path.includes('/menu/'))
    .filter((r) => r.path !== ADMIN_ROOT_PATH)
    .map((r) => ({
      to: r.path,
      title: renderTitle(r.meta.title as LocalizedTitle),
    }));

  if (!items.some((item) => item.to === DASHBOARD_PATH)) {
    items.unshift({ to: DASHBOARD_PATH, title: adminConsoleLabel.value });
  }

  return items;
});
</script>
<style scoped>
.tdesign-breadcrumb {
  margin-bottom: 24px;
}
</style>
