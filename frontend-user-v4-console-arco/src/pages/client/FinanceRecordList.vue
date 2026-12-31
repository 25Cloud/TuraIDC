<template>
  <section class="record-page">
    <header class="client-page-heading">
      <h1>{{ title }}</h1>
    </header>

    <div class="quick-filter-tags">
      <button
        v-for="item in quickFilters"
        :key="item.key"
        class="quick-filter-tag"
        type="button"
        :aria-pressed="quickFilter === item.key"
        @click="applyQuickFilter(item.key)"
      >
        {{ item.label }}
      </button>
    </div>

    <section class="record-card record-list-card">
      <div class="record-toolbar">
        <template v-if="isMobile">
          <label class="mobile-date">
            {{ $t('finance.startDate') }}
            <input type="date" :value="filters.start_date" :max="filters.end_date" @change="changeStart" />
          </label>
          <label class="mobile-date">
            {{ $t('finance.endDate') }}
            <input type="date" :value="filters.end_date" :min="filters.start_date" @change="changeEnd" />
          </label>
        </template>
        <a-range-picker
          v-else
          class="date-range"
          :model-value="[filters.start_date, filters.end_date]"
          :placeholder="[$t('finance.startDate'), $t('finance.endDate')]"
          :input-props="[{ 'aria-label': $t('finance.startDate') }, { 'aria-label': $t('finance.endDate') }]"
          format="YYYY-MM-DD"
          value-format="YYYY-MM-DD"
          allow-clear
          @change="(_, __, dates) => changeDates(dates?.[0], dates?.[1])"
        />
        <a-select
          v-model="filters.status"
          role="combobox"
          :aria-label="statusPlaceholder"
          :placeholder="statusPlaceholder"
          :options="statuses"
          allow-clear
          @change="search"
        />
        <a-select
          v-model="filters.type"
          role="combobox"
          :aria-label="typePlaceholder"
          :placeholder="typePlaceholder"
          :options="types"
          allow-clear
          @change="search"
        />
        <a-input
          v-model="filters.keyword"
          class="record-search"
          :input-attrs="{ 'aria-label': searchPlaceholder, maxlength: 80 }"
          :placeholder="searchPlaceholder"
          allow-clear
          @press-enter="search"
          @clear="search"
        >
          <template #prefix>
            <button type="button" class="search-icon" :aria-label="$t('components.commonTable.query')" @click="search">
              <service-icon name="filter-search" />
            </button>
          </template>
        </a-input>
        <div class="toolbar-actions">
          <a-button @click="reset">{{ $t('components.commonTable.reset') }}</a-button>
          <a-button
            :aria-label="$t('serviceConsole.refresh')"
            :title="$t('serviceConsole.refresh')"
            :loading="loading"
            @click="loadList"
          >
            <template #icon><service-icon name="refresh" /></template>
          </a-button>
        </div>
      </div>

      <div v-if="invalidDates" class="record-error" role="alert">{{ $t('finance.invalidDateRange') }}</div>
      <div v-else-if="listError" class="record-error" role="alert">
        <span>{{ listError }}</span>
        <a-button @click="loadList">{{ $t('serviceConsole.panelState.retry') }}</a-button>
      </div>
      <data-state
        v-else
        :loading="loading"
        :loading-text="$t('shared.state.loading')"
        :empty="!list.length"
        :description="emptyText"
      >
        <slot :mobile="isMobile" />
      </data-state>

      <div v-if="total && !invalidDates" class="record-pagination">
        <a-pagination
          v-model:current="filters.page"
          v-model:page-size="filters.page_size"
          :page-size-options="[10, 20, 50]"
          :total="total"
          :simple="isMobile"
          show-total
          show-page-size
          @change="loadList"
          @page-size-change="search"
        />
      </div>
    </section>
  </section>
</template>
<script setup lang="ts">
import DataState from '@/components/state/DataState.vue';
import { useDeviceLayout } from '@/composables/useDeviceLayout';
import type { QuickFilter, useFinanceList } from '@/domains/finance/useFinanceList';

import ServiceIcon from './services/ServiceIcon.vue';

interface Option {
  label: string;
  value: string | number;
}
const props = defineProps<{
  records: ReturnType<typeof useFinanceList>;
  title: string;
  quickFilters: readonly { key: QuickFilter; label: string }[];
  searchPlaceholder: string;
  statusPlaceholder: string;
  typePlaceholder: string;
  statuses: Option[];
  types: Option[];
  emptyText: string;
}>();

const { isMobile } = useDeviceLayout();
const {
  list,
  total,
  loading,
  listError,
  filters,
  quickFilter,
  invalidDates,
  search,
  changeDates,
  applyQuickFilter,
  reset,
  loadList,
} = props.records;

function changeStart(event: Event) {
  changeDates((event.target as HTMLInputElement).value, filters.end_date);
}

function changeEnd(event: Event) {
  changeDates(filters.start_date, (event.target as HTMLInputElement).value);
}
</script>
<style scoped lang="less">
.record-page {
  min-width: 0;
}

.quick-filter-tags {
  display: flex;
  gap: 40px;
  margin-inline: calc(-1 * var(--fs-content-inset));
  padding-inline: var(--fs-content-inset);
  overflow-x: auto;
  background: var(--color-bg-2);
  box-shadow: var(--fs-panel-shadow);
}

.quick-filter-tag {
  flex: none;
  min-height: max(40px, var(--fs-control-height));
  padding: 2px 0 0;
  border: 0;
  border-bottom: 2px solid transparent;
  background: var(--color-bg-2);
  color: var(--color-text-2);
  font: 400 14px / 22px var(--fs-font-family);
  cursor: pointer;
  transition:
    color 0.3s,
    border-color 0.3s;

  &:hover {
    color: rgb(var(--primary-6));
  }
  &:focus-visible {
    outline: 2px solid rgb(var(--primary-6));
    outline-offset: -2px;
  }

  &[aria-pressed='true'] {
    font-weight: 600;
    color: var(--color-text-1);
    border-color: rgb(var(--primary-6));
  }
}

.record-card {
  container-type: inline-size;
  margin-top: var(--fs-content-inset);
  padding: var(--fs-content-inset);
  background: var(--color-bg-2);
  box-shadow: var(--fs-panel-shadow);
  overflow-wrap: anywhere;
}

.record-toolbar,
.toolbar-actions {
  display: flex;
  align-items: center;
  gap: 10px;
}

.record-toolbar {
  flex-wrap: wrap;
  margin-bottom: 16px;

  :deep(.date-range) {
    flex: 0 0 220px;
  }
  :deep(.arco-select-view) {
    flex: 0 0 200px;
  }
  .record-search {
    flex: 1 1 260px;
    max-width: 400px;
  }
}

.toolbar-actions {
  margin-inline-start: auto;
}

.search-icon {
  display: grid;
  place-items: center;
  width: var(--fs-control-height);
  height: var(--fs-control-height);
  margin-block: -2px;
  margin-inline: -11px -4px;
  border: 0;
  background: transparent;
  color: var(--color-text-2);
  cursor: pointer;

  &:hover {
    color: rgb(var(--primary-6));
  }
}

.record-error {
  display: grid;
  justify-items: center;
  gap: 12px;
  padding: 40px 0;
  color: var(--color-text-2);
}

.record-pagination {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;

  :deep(.arco-pagination) {
    flex-wrap: wrap;
    justify-content: flex-end;
    row-gap: 8px;
  }
}

:deep(.record-table) {
  .arco-table-cell {
    overflow-wrap: anywhere;
    white-space: normal;
  }
  .arco-table-cell .arco-btn {
    padding-inline: 6px;
  }
}

:deep(.stack-cell) {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  min-width: 0;
  color: var(--color-text-2);

  strong {
    color: var(--color-text-1);
    font-weight: 400;
  }
}

:deep(.record-link) {
  color: rgb(var(--primary-6));
  text-decoration: none;
  overflow-wrap: anywhere;
  &:hover {
    text-decoration: underline;
  }
}

:deep(.record-money) {
  font-variant-numeric: tabular-nums;
  color: var(--color-text-1);
}

:deep(.record-mobile-card) {
  display: grid;
  gap: 8px;
  padding-block: 12px;
  border-block-start: 1px solid var(--color-border-2);
  color: var(--color-text-2);
  font: 14px / 22px var(--fs-font-family);

  .record-mobile-card__head,
  .record-mobile-card__actions {
    display: flex;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
  }

  .record-mobile-card__head .arco-tag {
    flex: none;
  }
  .record-mobile-card__meta {
    display: grid;
    gap: 4px;
    font-size: 12px;
  }
  .record-mobile-card__actions {
    justify-content: flex-end;
    flex-wrap: wrap;
  }
}

@media (width >= 768px) {
  @container (width < 1040px) {
    .record-toolbar {
      display: grid;
      grid-template-columns: 220px repeat(2, minmax(0, 1fr));
      .record-search {
        grid-column: span 2;
        max-width: none;
      }
    }
  }
}

@media (width < 768px) {
  .quick-filter-tags {
    gap: 20px;
    justify-content: space-between;
  }
  .quick-filter-tag {
    min-width: 44px;
  }
  .record-toolbar {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: end;
    gap: 8px;

    :deep(.arco-select-view) {
      width: 100%;
    }
    .record-search {
      max-width: none;
      grid-column: 1 / -1;
    }
  }

  .mobile-date {
    display: grid;
    gap: 4px;
    color: var(--color-text-2);
    font-size: 12px;

    input {
      width: 100%;
      min-width: 0;
      height: 44px;
      padding: 0 4px;
      background: var(--color-bg-2);
      color: var(--color-text-1);
      border: 1px solid var(--color-border-3);
      font: 14px var(--fs-font-family);

      body[arco-theme='dark'] & {
        color-scheme: dark;
      }
    }
  }

  .toolbar-actions {
    grid-column: 1 / -1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .quick-filter-tag {
    transition: none;
  }
}
</style>
