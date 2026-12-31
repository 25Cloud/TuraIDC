import { computed, shallowRef, watch } from 'vue';

import { useUserStore } from '@/store';

// 仅用于非敏感偏好。账号、密钥或文档版本发生变化时切换存储空间。
export function useConsoleList<T>(
  slot: () => string,
  valid: (item: unknown) => item is T,
  limit: number,
  session = false,
) {
  const user = useUserStore();
  const name = computed(() => (user.info?.id && slot() ? `open-api:v1:${user.info.id}:${slot()}` : ''));
  const items = shallowRef<T[]>([]);
  const store = () => (session ? sessionStorage : localStorage);
  watch(
    name,
    (key) => {
      items.value = [];
      if (!key) return;
      try {
        const saved: unknown = JSON.parse(store().getItem(key) || '[]');
        if (Array.isArray(saved)) items.value = saved.filter(valid).slice(0, limit);
      } catch {
        /* 浏览器可禁用本地存储 */
      }
    },
    { immediate: true, flush: 'sync' },
  );
  function save(next: T[]) {
    if (!name.value) return false;
    try {
      const rows = next.filter(valid).slice(0, limit);
      if (rows.length) store().setItem(name.value, JSON.stringify(rows));
      else store().removeItem(name.value);
      items.value = rows;
      return true;
    } catch {
      return false;
    }
  }
  return { items, save };
}
