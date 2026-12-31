<template>
  <div class="result-500">
    <a-result status="500" :title="$t('result.serverError.title')" :subtitle="$t('result.serverError.description')">
      <template #extra>
        <a-space size="small">
          <a-button type="primary" @click="goHome">{{ $t('result.serverError.backHome') }}</a-button>
          <a-button type="outline" @click="reload">{{ $t('result.serverError.reload') }}</a-button>
        </a-space>
      </template>
    </a-result>
  </div>
</template>
<script setup lang="ts">
import { useRouter } from 'vue-router';

defineOptions({
  name: 'Result500',
});

const router = useRouter();

function goHome() {
  router.push('/');
}

function reload() {
  window.location.reload();
}
</script>
<style lang="less" scoped>
.result-500 {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 60vh;
  padding: 24px;
}
</style>
