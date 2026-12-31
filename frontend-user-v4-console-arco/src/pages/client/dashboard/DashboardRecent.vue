<template>
  <nav v-if="shownLinks.length" class="dashboard-recent" aria-labelledby="dashboard-recent-links">
    <h2 id="dashboard-recent-links">
      {{ t(recentLinks.length ? 'layout.navigation.recent' : 'client.dashboard.frequentTitle') }}
    </h2>
    <div class="dashboard-recent__links">
      <div v-for="item in shownLinks" :key="item.path" class="dashboard-recent__pill">
        <RouterLink :to="item.path" class="recent-link" :title="item.label">
          <span>{{ item.label }}</span>
        </RouterLink>
        <a-tooltip :content="favoriteLabel(item.path, item.label)" position="top">
          <button
            type="button"
            class="dashboard-recent__star"
            :aria-label="favoriteLabel(item.path, item.label)"
            :aria-pressed="isFavorite(item.path)"
            @click="toggleFavorite(item.path)"
          >
            <icon-star-fill v-if="isFavorite(item.path)" aria-hidden="true" />
            <icon-star v-else aria-hidden="true" />
          </button>
        </a-tooltip>
      </div>
    </div>
  </nav>
</template>
<script setup lang="ts">
import { IconStar, IconStarFill } from '@arco-design/web-vue/es/icon';
import { computed } from 'vue';

import { useConsoleMenu } from '@/layouts/components/useConsoleMenu';
import { t } from '@/locales';

const props = defineProps<{ links: { path: string; label: string }[] }>();

const { destinations, label, recentItems, isFavorite, favoriteLabel, toggleFavorite } = useConsoleMenu();
const recentLinks = computed(() =>
  recentItems.value
    .filter((item) => item.path !== '/client/dashboard')
    .slice(0, 10)
    .map((item) => ({ path: String(item.path), label: label(item) })),
);
const shownLinks = computed(() =>
  recentLinks.value.length
    ? recentLinks.value
    : props.links.filter(({ path }) => path !== '/client/dashboard' && destinations.value.has(path)).slice(0, 4),
);
</script>
<style scoped lang="less">
.dashboard-recent {
  display: flex;
  align-items: center;
  gap: 24px;
  min-width: 0;
  min-height: 44px;
  margin-bottom: 8px;
  padding-inline: 8px;

  h2 {
    flex: none;
    margin: 0;
    color: var(--fs-nav-ink);
    font: 500 14px / 22px var(--fs-nav-font);
  }
}

.dashboard-recent__links {
  display: flex;
  flex: 1;
  gap: 8px;
  min-width: 0;
  overflow-x: auto;
  overflow-y: hidden;
  scrollbar-width: thin;
}

.dashboard-recent__pill {
  position: relative;
  display: flex;
  flex: none;
  max-width: 100%;

  // 胶囊视觉高 36px，链接和收藏按钮保留 44px 的操作高度。
  &::before {
    position: absolute;
    inset: 4px 0;
    border: 1px solid var(--dashboard-pill-border);
    border-radius: 18px;
    background: var(--dashboard-pill);
    pointer-events: none;
    content: '';
  }

  &:hover::before,
  &:focus-within::before {
    background: var(--fs-nav-hover);
  }
}

.recent-link,
.dashboard-recent__star {
  position: relative;
  display: flex;
  align-items: center;
  height: 44px;

  &:focus-visible {
    outline: 2px solid var(--fs-nav-accent);
    outline-offset: -4px;
  }
}

.recent-link {
  min-width: 0;
  padding-inline: 12px 4px;
  color: var(--fs-nav-ink);
  font: 500 12px / 20px var(--fs-nav-font);
  text-decoration: none;

  span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &:hover {
    color: var(--fs-nav-accent);
  }
}

.dashboard-recent__star {
  flex: 0 0 26px;
  justify-content: flex-start;
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--fs-nav-secondary);
  font-size: 14px;
  cursor: pointer;

  &:hover {
    color: var(--fs-nav-accent);
  }

  &[aria-pressed='true'] {
    color: rgb(var(--warning-6));
  }
}

@media (width <= 768px), (pointer: coarse) {
  .dashboard-recent {
    gap: 10px;
  }
  .dashboard-recent__star {
    flex-basis: 44px;
    justify-content: center;
  }
}
</style>
