<template>
  <!-- main 地标：404 页没有其他 main 容器（axe landmark-one-main/region） -->
  <main class="not-found-page">
    <div class="not-found-card">
      <p class="not-found-code">404</p>
      <h1>{{ $t("common.notFound.title") }}</h1>
      <p>{{ $t("common.notFound.description") }}</p>
      <div class="not-found-actions">
        <!-- 走查 #13：404 页无顶栏无页脚，页内必须给出可去的导航出口——
             主入口回首页，次入口去商品目录（替换掉价值有限的「返回上一页」，
             直链输错来源时 back 往往无处可回）。 -->
        <el-button type="primary" @click="router.push('/')">{{
          $t("common.notFound.backHome")
        }}</el-button>
        <el-button @click="router.push('/products')">{{
          $t("common.notFound.browseProducts")
        }}</el-button>
      </div>
    </div>
  </main>
</template>

<script setup lang="ts">
import { useRouter } from "vue-router";

const router = useRouter();
</script>

<style scoped lang="scss">
.not-found-page {
  min-height: 60vh;
  display: grid;
  place-items: center;
  padding: 48px 20px;
}

.not-found-card {
  width: min(520px, 100%);
  padding: 40px 32px;
  border: 1px solid #e5eaf3;
  border-radius: 6px;
  background: #fff;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
  text-align: center;
}

.not-found-code {
  margin: 0 0 12px;
  color: $color-primary;
  font-size: 56px;
  font-weight: 700;
  line-height: 1;
}

h1 {
  margin: 0;
  color: #0f172a;
  font-size: 28px;
}

p {
  margin: 12px 0 0;
  color: #64748b;
  line-height: 1.8;
}

.not-found-actions {
  display: flex;
  justify-content: center;
  gap: 12px;
  margin-top: 24px;
}
</style>
