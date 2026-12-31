<template>
  <div :class="`${prefix}-footer`">Copyright © 2021-{{ new Date().getFullYear() }} Tencent. All Rights Reserved</div>
</template>
<script setup lang="ts">
import { prefix } from '@/config/global';
</script>
<style lang="less" scoped>
.@{starter-prefix}-footer {
  color: var(--color-text-3);
  line-height: 20px;
  text-align: center;
}
</style>
