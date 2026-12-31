<template>
  <div v-if="layout === 'side'" class="header-menu-search">
    <a-input
      class="header-search"
      :class="[{ 'hover-active': isSearchFocus }]"
      :placeholder="t('layout.searchPlaceholder')"
      allow-clear
      @blur="changeSearchFocus(false)"
      @focus="changeSearchFocus(true)"
    >
      <template #prefix>
        <icon-search class="icon" />
      </template>
    </a-input>
  </div>

  <div v-else class="header-menu-search-left">
    <a-button
      :class="{ 'search-icon-hide': isSearchFocus }"
      type="text"
      shape="square"
      :aria-label="t('layout.searchPlaceholder')"
      @click="changeSearchFocus(true)"
    >
      <template #icon><icon-search /></template>
    </a-button>
    <a-input
      v-model="searchData"
      class="header-search"
      :class="[{ 'width-zero': !isSearchFocus }]"
      :placeholder="t('layout.search.placeholder')"
      allow-clear
      @blur="changeSearchFocus(false)"
    >
      <template #prefix>
        <icon-search />
      </template>
    </a-input>
  </div>
</template>
<script setup lang="ts">
import { IconSearch } from '@arco-design/web-vue/es/icon';
import { ref } from 'vue';

import { t } from '@/locales';

defineProps({
  layout: {
    type: String,
    default: '',
  },
});

const isSearchFocus = ref(false);
const searchData = ref('');
const changeSearchFocus = (value: boolean) => {
  if (!value) {
    searchData.value = '';
  }
  isSearchFocus.value = value;
};
</script>
<style lang="less" scoped>
.header-menu-search {
  display: flex;
  margin-left: 16px;

  .hover-active {
    background: var(--color-fill-2);
  }

  .arco-icon {
    color: var(--color-text-1) !important;
  }

  .header-search {
    :deep(.arco-input-wrapper) {
      border: none;
      outline: none;
      box-shadow: none;
      transition: background 0.2s linear;
      background: transparent;

      .arco-input {
        transition: background 0.2s linear;
        background: none;
      }

      &:hover {
        background: var(--color-fill-2);

        .arco-input {
          background: var(--color-fill-2);
        }
      }
    }
  }
}

.arco-btn {
  margin: 0 8px;
  transition: opacity 0.2s ease;

  .arco-icon {
    font-size: 20px;

    &.general {
      margin-right: 16px;
    }
  }
}

.search-icon-hide {
  opacity: 0;
}

.header-menu-search-left {
  display: flex;
  align-items: center;

  .header-search {
    width: 200px;
    transition: width 0.2s ease;

    :deep(.arco-input-wrapper) {
      border: 0;
      box-shadow: none;

      &:focus {
        box-shadow: none;
      }
    }

    &.width-zero {
      width: 0;
      opacity: 0;
    }
  }
}
</style>
