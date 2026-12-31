import { IconDesktop as ServerIcon } from '@arco-design/web-vue/es/icon';
import type { Ref } from 'vue';
import { computed, ref, shallowRef, watch } from 'vue';

import clientApi from '@/api/client';
import { resolveServiceName } from '@/domains/services/serviceName';
import type { MenuRoute } from '@/types/interface';

import { useConsoleMenu } from './useConsoleMenu';

interface ConsoleSearchMatch {
  key: string;
  label: string;
  to: string;
  icon: MenuRoute['icon'];
}

type SearchState = 'ready' | 'loading' | 'error';

export function useConsoleSearch(query: Ref<string>, enabled: Ref<boolean>) {
  const { groups, destinations, label: menuLabel } = useConsoleMenu();
  const keyword = computed(() => (enabled.value ? query.value.trim() : ''));
  const menuMatches = computed<ConsoleSearchMatch[]>(() => {
    const searchKey = keyword.value.toLocaleLowerCase();
    if (!searchKey) return [];
    return groups.value.flatMap((group) =>
      group.items.flatMap((item) => {
        const path = String(item.path);
        const label = menuLabel(item);
        if (!`${label} ${group.title} ${path}`.toLocaleLowerCase().includes(searchKey)) return [];
        return [{ key: path, label, to: path, icon: item.icon }];
      }),
    );
  });

  const instanceMatches = shallowRef<ConsoleSearchMatch[]>([]);
  const searchState = ref<SearchState>('ready');
  const instanceQuery = computed(() => (destinations.value.has('/client/services') ? keyword.value : ''));

  watch(
    instanceQuery,
    (value, _, onCleanup) => {
      instanceMatches.value = [];
      if (value.length < 2 || value.length > 100) {
        searchState.value = 'ready';
        return;
      }
      searchState.value = 'loading';
      let current = true;
      const timer = window.setTimeout(async () => {
        try {
          const { data } = await clientApi.services({ keyword: value, page: 1, page_size: 5 });
          if (!current) return;
          instanceMatches.value = data.list.map((item) => ({
            key: `instance:${item.id}`,
            label: `${resolveServiceName(item)} · ID ${item.id}`,
            to: `/client/services/${item.id}`,
            icon: ServerIcon,
          }));
          searchState.value = 'ready';
        } catch {
          if (current) searchState.value = 'error';
        }
      }, 300);
      // 换词、禁用、失去权限或卸载时立即让旧请求失效。
      onCleanup(() => {
        window.clearTimeout(timer);
        current = false;
      });
    },
    { immediate: true, flush: 'sync' },
  );

  return { menuMatches, instanceMatches, searchState };
}
