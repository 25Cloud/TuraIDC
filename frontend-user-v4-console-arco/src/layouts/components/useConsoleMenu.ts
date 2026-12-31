import { createSharedComposable, useLocalStorage } from '@vueuse/core';
import { computed } from 'vue';

import type { SupportedLocale } from '@/locales';
import { t } from '@/locales';
import { useLocale } from '@/locales/useLocale';
import { usePermissionStore, useUserStore } from '@/store';
import type { MenuRoute } from '@/types/interface';

import { visibleMenuRoutes } from './menuRoutes';

function leaves(items: MenuRoute[]): MenuRoute[] {
  return items.flatMap((item) => (item.children.length ? leaves(item.children) : item.name ? [item] : []));
}

export const useConsoleMenu = createSharedComposable(() => {
  const permission = usePermissionStore();
  const user = useUserStore();
  const { locale } = useLocale();

  function label(item: MenuRoute) {
    return item.title?.[locale.value as SupportedLocale] || item.title?.zh_CN || '';
  }

  const groups = computed(() =>
    visibleMenuRoutes(permission.routers, user.features).flatMap((item) => {
      const items = leaves([item]);
      return items.length ? [{ path: String(item.path), title: label(item), items }] : [];
    }),
  );
  const destinations = computed(
    () => new Map(groups.value.flatMap((group) => group.items.map((item) => [String(item.path), item]))),
  );

  function storedItems(paths: string[]) {
    return (Array.isArray(paths) ? paths : []).flatMap((path) => {
      const item = destinations.value.get(path);
      return item ? [item] : [];
    });
  }

  const storagePrefix = computed(() => `turaidc-console-arco:nav:${user.userInfo.id}`);
  const recent = useLocalStorage(
    computed(() => `${storagePrefix.value}:recent`),
    [] as string[],
  );
  const favorites = useLocalStorage(
    computed(() => `${storagePrefix.value}:favorites`),
    [] as string[],
  );
  const recentItems = computed(() => storedItems(recent.value));
  const favoritePaths = computed(() => (Array.isArray(favorites.value) ? favorites.value : []));
  const favoriteItems = computed(() => storedItems(favoritePaths.value));

  function isFavorite(path: string) {
    return favoritePaths.value.includes(path);
  }

  function favoriteLabel(path: string, name: string) {
    return t(isFavorite(path) ? 'layout.navigation.removeFavorite' : 'layout.navigation.addFavorite', { name });
  }

  function toggleFavorite(path: string) {
    if (!destinations.value.has(path)) return;
    favorites.value = isFavorite(path)
      ? favoritePaths.value.filter((item) => item !== path)
      : [...favoritePaths.value, path];
  }

  return { groups, destinations, label, recent, recentItems, favoriteItems, isFavorite, favoriteLabel, toggleFavorite };
});
