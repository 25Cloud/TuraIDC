<template>
  <section class="sdk">
    <div class="toolbar">
      <a-radio-group v-model="language" type="button">
        <a-radio v-for="(name, value) in clients" :key="value" :value="value">{{ name }}</a-radio>
      </a-radio-group>
      <a-button type="primary" :disabled="!sdk" @click="download">{{ $t('developer.download') }}</a-button>
    </div>
    <a-spin v-if="loading" />
    <a-button v-else-if="!sdk" @click="load">{{ $t('developer.retry') }}</a-button>
    <template v-else>
      <div class="toolbar">
        <strong>{{ sdk.name }}</strong>
        <a-tag color="arcoblue">{{ $t('developer.release') }} v{{ sdk.release }}</a-tag>
        <span>{{ guides[language].runtime }}</span>
      </div>
      <small>SHA-256 · {{ sdk.sha256 }}</small>
      <p>{{ $t('developer.install', { file: sdk.name }) }}</p>
      <code-box :text="guides[language].check">{{ $t('developer.check') }}</code-box>
      <p>{{ $t('developer.sdkGuide') }}</p>
      <code-box :text="guides[language].example">{{ guides[language].run }}</code-box>
      <small>{{ $t('developer.signature') }}</small>
      <p>{{ $t('developer.sdkNonce') }}</p>
    </template>
  </section>
</template>
<script setup lang="ts">
import { ref, watch } from 'vue';

import clientApi from '@/api/client';
import type { Client, Sdk } from '@/domains/developer/explorer';
import { clients } from '@/domains/developer/explorer';

import CodeBox from './CodeBox.vue';

const language = defineModel<Client>('language', { required: true });
const sdk = ref<Sdk>();
const loading = ref(true);
const guides = {
  python: {
    runtime: 'Python 3.9+',
    check: 'python3 -m py_compile open_api.py',
    run: 'python3 main.py',
    example: `from open_api import call
status, body = call("list-products", query="page_size=5")
print(status, body)`,
  },
  php: {
    runtime: 'PHP 8+ · cURL',
    check: 'php -l OpenApi.php',
    run: 'php main.php',
    example: `<?php
require __DIR__.'/OpenApi.php';
[$status, $body] = OpenApi::call('list-products', [], 'page_size=5');
echo $status, " ", $body;`,
  },
  node: {
    runtime: 'Node.js 18+',
    check: 'node --check open-api.mjs',
    run: 'node main.mjs',
    example: `import { call } from './open-api.mjs';
const [status, body] = await call('list-products', {}, 'page_size=5');
console.log(status, body);`,
  },
  go: {
    runtime: 'Go 1.18+ · package main',
    check: 'go test open_api.go',
    run: 'go run main.go open_api.go',
    example: `package main

import "fmt"

func main() {
    status, body, err := Call("list-products", nil, "page_size=5", "")
    if err != nil { panic(err) }
    fmt.Println(status, body)
}`,
  },
  java: {
    runtime: 'JDK 11+',
    check: 'javac OpenApi.java',
    run: 'javac Main.java && java Main',
    example: `import java.util.Map;

class Main {
    public static void main(String[] args) throws Exception {
        var res = OpenApi.call("list-products", Map.of(), "page_size=5", null);
        System.out.println(res.statusCode() + " " + res.body());
    }
}`,
  },
};
let sequence = 0;
async function load() {
  const current = ++sequence;
  loading.value = true;
  sdk.value = undefined;
  try {
    const { data } = await clientApi.developerSdk(language.value);
    if (current === sequence && data?.source) sdk.value = data;
  } catch {
    /* 请求层统一提示，保留重试入口 */
  } finally {
    if (current === sequence) loading.value = false;
  }
}
watch(language, load, { immediate: true });
function download() {
  if (!sdk.value) return;
  const link = document.createElement('a');
  link.download = sdk.value.name;
  link.href = URL.createObjectURL(new Blob([sdk.value.source], { type: 'text/plain;charset=utf-8' }));
  link.click();
  setTimeout(() => URL.revokeObjectURL(link.href), 30000);
}
</script>
<style scoped>
.sdk {
  padding: 20px 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 14px;
  line-height: 1.6;
  color: var(--color-text-1);
}
.toolbar {
  display: flex;
  gap: 12px;
  align-items: center;
  flex-wrap: wrap;
}
.toolbar :deep(.arco-radio-group) {
  display: flex;
  flex-wrap: wrap;
}
small {
  overflow-wrap: anywhere;
  color: var(--color-text-2);
  font-size: 12px;
}
p {
  margin: 0;
}
</style>
