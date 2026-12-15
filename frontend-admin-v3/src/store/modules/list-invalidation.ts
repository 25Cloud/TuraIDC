import { defineStore } from 'pinia';

import { store } from '@/store';

/**
 * 缓存列表页的「脏标记」登记表。
 *
 * 管理端列表页带 keepAliveName 被 keep-alive 缓存，从编辑/创建页返回时组件
 * 不会重新 mounted（只触发 onActivated），列表停在老数据——「新建完公告
 * 返回列表还是老状态」就是这一类。各编辑页保存/删除成功后在这里登记
 * 对应列表的路由名，列表页 onActivated 时 take() 决定是否重拉。
 *
 * 用数组而不是 Set：pinia state 需要可序列化（devtools / persistedstate）。
 * 生命周期只覆盖一次返回：take 即清除，连续进出不会重复请求。
 */
export const useListInvalidationStore = defineStore('list-invalidation', {
  state: () => ({
    invalidated: [] as string[],
  }),
  getters: {},
  actions: {
    /** 编辑页保存/删除成功后登记：下次该列表被激活时需要重拉 */
    invalidate(name: string) {
      const trimmed = String(name || '').trim();
      if (!trimmed || this.invalidated.includes(trimmed)) return;
      this.invalidated.push(trimmed);
    },
    /** 列表页 onActivated 检查：命中即清除并返回 true（调用方据此重拉数据） */
    take(name: string): boolean {
      const trimmed = String(name || '').trim();
      if (!trimmed) return false;
      const index = this.invalidated.indexOf(trimmed);
      if (index < 0) return false;
      this.invalidated.splice(index, 1);
      return true;
    },
    /** 测试与极端场景兜底：清空全部标记 */
    clearAll() {
      this.invalidated = [];
    },
  },
});

export function useListInvalidation() {
  return useListInvalidationStore(store);
}
