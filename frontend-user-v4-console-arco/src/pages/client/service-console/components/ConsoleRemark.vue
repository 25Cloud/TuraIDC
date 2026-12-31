<template>
  <div class="console-remark-line">
    <span>{{ $t('serviceConsole.remarkLabel') }}</span>
    <strong :class="{ 'is-empty': !detail.remark }">{{ detail.remark || $t('serviceConsole.addRemarkHint') }}</strong>
    <a-button
      shape="square"
      size="small"
      :aria-label="detail.remark ? $t('serviceConsole.editRemark') : $t('serviceConsole.addRemark')"
      type="text"
      @click="openRemarkDialog"
    >
      <template #icon><edit-icon /></template>
    </a-button>
  </div>
</template>
<script setup lang="ts">
import { IconEdit as EditIcon } from '@arco-design/web-vue/es/icon';

import { useServiceConsoleContext } from './context';

const { detail, openRemarkDialog } = useServiceConsoleContext();
</script>
