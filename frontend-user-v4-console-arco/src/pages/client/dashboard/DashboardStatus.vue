<template>
  <section class="dashboard-panel instance-summary" aria-labelledby="instance-summary-title">
    <header>
      <h2 id="instance-summary-title">{{ t('client.dashboard.instanceOverview') }}</h2>
      <router-link to="/client/services">{{ t('client.dashboard.quickMyServices') }} <icon-right /></router-link>
    </header>
    <div class="instance-summary__total">
      <icon-desktop aria-hidden="true" />
      <strong>{{ ready ? overview.total : '--' }}</strong>
      {{ t('client.dashboard.totalInstances') }}
    </div>
    <div class="instance-summary__counts">
      <span v-for="item in states" :key="item.label" :style="{ '--dot': item.color }">
        {{ item.label }} <b>{{ ready ? item.count : '--' }}</b>
      </span>
    </div>
    <div class="instance-summary__bar" aria-hidden="true">
      <i
        v-for="item in states.filter((state) => ready && state.count > 0)"
        :key="item.label"
        :style="{ flex: item.count, background: item.color }"
      ></i>
    </div>
    <div class="instance-summary__expiry">
      <span>{{ t('client.dashboard.expiryWeek') }}</span>
      <a-button v-if="expiryFailed" type="text" size="small" @click="emit('retry')">
        {{ t('result.serverError.reload') }}
      </a-button>
      <router-link v-else :to="expiringPath" :aria-label="`${t('client.dashboard.expiryWeek')} ${expiring ?? '--'}`">
        {{ expiring ?? '--' }} <icon-right />
      </router-link>
    </div>
  </section>
</template>
<script setup lang="ts">
import { IconDesktop, IconRight } from '@arco-design/web-vue/es/icon';
import { computed } from 'vue';
import type { RouteLocationRaw } from 'vue-router';

import { t } from '@/locales';
import type { ServiceOverviewPayload } from '@/types/client';

const props = defineProps<{
  overview: ServiceOverviewPayload;
  ready: boolean;
  expiring: number | null;
  expiringPath: RouteLocationRaw;
  expiryFailed: boolean;
}>();
const emit = defineEmits<{ retry: [] }>();

// 到期时间与开通状态有交集，单列续费入口，避免在构成条里重复计数。
const states = computed(() => {
  const { list, total } = props.overview;
  const active = list.reduce((sum, item) => sum + Number(item.active_count || 0), 0);
  const pending = list.reduce((sum, item) => sum + Number(item.pending_count || 0), 0);
  return [
    { label: t('client.dashboard.activeInstances'), count: active, color: 'rgb(var(--success-6))' },
    { label: t('client.dashboard.pendingInstances'), count: pending, color: 'rgb(var(--warning-6))' },
    {
      label: t('client.dashboard.otherInstances'),
      count: Math.max(0, total - active - pending),
      color: 'var(--color-text-3)',
    },
  ];
});
</script>
<style scoped lang="less">
.instance-summary {
  display: flex;
  flex-direction: column;
  gap: 12px;
  font-variant-numeric: tabular-nums;

  header,
  &__expiry,
  &__counts,
  &__total {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 12px;
  }

  header,
  &__expiry {
    justify-content: space-between;
  }

  h2 {
    margin: 0;
    font: 500 14px / 24px var(--fs-nav-font);
  }

  a {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    color: var(--fs-nav-accent);
    text-decoration: none;
    &:hover {
      text-decoration: underline;
    }
    &:focus-visible {
      outline: 2px solid var(--fs-nav-accent);
    }
  }

  &__total {
    margin-block: 8px;
    color: var(--fs-nav-secondary);
    font-size: 14px;
    svg {
      font-size: 20px;
    }
    strong {
      color: var(--fs-nav-ink);
      font: 500 22px / 32px var(--fs-nav-font);
    }
  }

  &__counts {
    gap: 4px 20px;
    color: var(--fs-nav-secondary);
    span::before {
      display: inline-block;
      width: 6px;
      height: 6px;
      margin: 0 4px 2px 0;
      background: var(--dot);
      border-radius: 50%;
      content: '';
    }
    b {
      margin-left: 4px;
      color: var(--fs-nav-ink);
      font-weight: 500;
    }
  }

  &__bar {
    display: flex;
    gap: 3px;
    min-height: 6px;
    &:empty {
      background: var(--fs-nav-rule);
    }
  }

  &__expiry {
    margin-top: auto;
    border-top: 1px solid var(--fs-nav-rule);
    padding-top: 12px;
    a {
      min-width: 44px;
      justify-content: end;
    }
  }
}

@media (width <= 768px) {
  .instance-summary :is(a, button) {
    min-height: 44px;
  }
}
</style>
