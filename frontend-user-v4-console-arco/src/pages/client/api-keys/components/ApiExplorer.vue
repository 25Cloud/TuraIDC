<template>
  <div v-if="!data" class="loading">
    <a-spin v-if="loading" />
    <a-button v-else @click="load">{{ $t('developer.retry') }}</a-button>
  </div>
  <section v-else class="explorer">
    <aside>
      <a-input-search v-model="search" :placeholder="$t('developer.search')" allow-clear />
      <a-select v-model="group" :aria-label="$t('developer.category')">
        <a-option value="*">{{ $t('developer.all') }} ({{ data.catalog.detail.length }})</a-option>
        <a-option v-for="g in data.catalog.groups" :key="g.id" :value="g.id">{{ g.title }}</a-option>
      </a-select>
      <a-checkbox v-if="liveCount" v-model="liveOnly" class="filter-live">
        {{ $t('developer.liveFilter') }} ({{ liveCount }})
      </a-checkbox>
      <div class="op-list">
        <button
          v-for="op in results"
          :key="op.id"
          type="button"
          :aria-pressed="op.id === selected?.id"
          @click="choose(op)"
        >
          <b :class="{ write: op.method === 'POST' }">{{ op.method }}</b
          >{{ op.title }}
        </button>
        <a-empty v-if="!results.length" />
      </div>
    </aside>
    <template v-if="selected && parts && results.length">
      <div class="form-pane">
        <div class="bar">
          <h3>{{ selected.title }}</h3>
          <a-link :href="docLink" target="_blank" rel="noopener noreferrer">{{ $t('developer.doc') }}</a-link>
        </div>
        <code class="path">{{ selected.method }} {{ selected.path }}</code>
        <p>{{ selected.description }}</p>
        <a-alert v-if="selected.method === 'POST'" type="warning"
          >{{ $t('developer.write') }} {{ selected.effect }}</a-alert
        >
        <div class="bar">
          <strong>{{ $t('developer.chooseKey') }}</strong>
          <a-button type="text" size="small" @click="$emit('manage')">{{ $t('developer.manage') }}</a-button>
        </div>
        <key-picker v-model:key-id="keyId" :keys="keys" />
        <div class="status">
          <a-tag :color="issue ? 'orange' : 'green'">{{ selected.scope || $t('developer.auth') }}</a-tag>
          {{ issue || $t('developer.permitted') }}
          <a-button v-if="activeKey && issue" size="mini" type="text" @click="$emit('grant', [selected.scope])">{{
            $t('tools.resolve')
          }}</a-button>
        </div>
        <div class="bar">
          <strong>{{ $t('developer.parameters') }}</strong>
          <a-button size="small" type="text" @click="choose(selected)">{{ $t('developer.reset') }}</a-button>
        </div>
        <debug-library
          v-if="keyId"
          ref="library"
          :key-id="keyId"
          :data="data"
          :op="selected"
          :values="values"
          :busy="busy"
          :can-replay="canReplay"
          @restore="restore"
        />
        <batch-options
          v-if="
            resource &&
            data.live.includes(`/api/v2/open/${resource.domain}`) &&
            (!issue || resource.domain !== selected.scope.split(':')[0] || key?.scopes?.[resource.domain])
          "
          :key="formVersion"
          v-model="values"
          :key-id="keyId"
          :release="data.release"
          :domain="resource.domain"
          :id-field="resource.field"
          :live="data.live"
          :active-key="activeKey"
          :allowed="activeKey && !!key?.scopes?.[resource.domain]"
          @grant="$emit('grant', $event)"
        />
        <div v-for="field in selected.parameters" :key="fieldKey(field)" class="field">
          <label :for="fieldKey(field)">
            <em v-if="field.required">*</em>{{ field.name }} <small>{{ field.location }} · {{ field.type }}</small>
          </label>
          <a-input-password
            v-if="isSecret(field.name)"
            v-model="values[fieldKey(field)]"
            :input-attrs="{ id: fieldKey(field), 'aria-label': field.name, autocomplete: 'new-password' }"
            :placeholder="$t('developer.secretInput')"
          />
          <a-select
            v-else-if="field.enum || field.type === 'boolean'"
            v-model="values[fieldKey(field)]"
            :aria-label="field.name"
            allow-clear
          >
            <a-option v-for="option in field.enum || ['true', 'false']" :key="String(option)" :value="String(option)">{{
              option
            }}</a-option>
          </a-select>
          <a-textarea
            v-else-if="['object', 'array'].includes(field.type)"
            v-model="values[fieldKey(field)]"
            :input-attrs="{ id: fieldKey(field), 'aria-label': field.name }"
            placeholder="JSON"
            auto-size
          />
          <a-input
            v-else
            v-model="values[fieldKey(field)]"
            :input-attrs="{ id: fieldKey(field), 'aria-label': field.name, autocomplete: 'off' }"
            :placeholder="field.format || field.type"
            allow-clear
          />
          <a-button v-if="isNonce(field)" size="small" type="text" @click="values[fieldKey(field)] = newNonce()">{{
            $t('developer.regenerate')
          }}</a-button>
          <small>{{ field.description }}</small>
          <em v-if="parts.errors.includes(fieldKey(field))">{{ $t('developer.invalid') }}</em>
        </div>
        <small v-if="!selected.parameters.length">{{ $t('developer.noParams') }}</small>
        <a-select v-model="sampleStatus" :aria-label="$t('developer.sample')" @change="simulate">
          <a-option value="200">{{ $t('developer.sample') }} · HTTP 200</a-option>
          <a-option v-for="err in selected.errors" :key="err.status" :value="err.status"
            >{{ $t('developer.sample') }} · HTTP {{ err.status }}</a-option
          >
        </a-select>
        <div class="actions">
          <a-button type="primary" :disabled="!!parts.errors.length || busy" @click="simulate">{{
            $t('developer.simulate')
          }}</a-button>
          <a-button
            v-if="live"
            type="outline"
            :loading="busy"
            :disabled="!!issue || !!parts.errors.length"
            @click="send"
            >{{ $t('developer.send') }}</a-button
          >
        </div>
        <small>{{ $t(live ? 'developer.liveHelp' : 'developer.mockHelp') }}</small>
      </div>
      <div class="output">
        <div class="bar">
          <strong>{{ $t('developer.code') }}</strong>
          <a-button v-if="language !== 'curl'" type="text" size="small" @click="$emit('sdk', language)">{{
            $t('developer.sdk')
          }}</a-button>
          <a-select v-model="language" style="width: 118px" :aria-label="$t('developer.code')">
            <a-option v-for="(label, value) in languages" :key="value" :value="value">{{ label }}</a-option>
          </a-select>
        </div>
        <code-box v-if="!parts.errors.length" :text="code"
          ><span>{{ selected.id }} · OPEN_API_KEY</span></code-box
        >
        <a-alert v-else type="warning">{{ $t('developer.invalid') }} · {{ parts.errors.join(', ') }}</a-alert>
        <div class="bar">
          <strong>{{ $t('developer.response') }}</strong>
          <a-button type="text" size="small" @click="$emit('logs')">{{ $t('developer.logs') }}</a-button>
        </div>
        <div aria-live="polite">
          <a-spin v-if="busy" />
          <a-alert v-else-if="failure" type="error">{{ failure }}</a-alert>
          <code-box v-else :text="result?.text ?? JSON.stringify(selected.example, null, 2)">
            <a-tag :color="result?.status ? (result.status < 400 ? 'green' : 'red') : 'gray'">
              {{
                result?.status
                  ? `HTTP ${result.status} · ${result.ms} ms`
                  : $t(result ? 'developer.mock' : 'developer.sample')
              }}
            </a-tag>
          </code-box>
          <small v-if="result?.requestId">{{ $t('developer.requestId') }} · {{ result.requestId }}</small>
          <a-alert v-if="result?.hint" type="warning">{{ result.hint }}</a-alert>
        </div>
        <response-fields :id="selected.id" :key="selected.id + prefix" :release="data.release" :prefix="prefix" />
      </div>
    </template>
  </section>
</template>
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';

import clientApi from '@/api/client';
import type { Entry } from '@/domains/developer/debugParameters';
import { safeParameters } from '@/domains/developer/debugParameters';
import { advice, debugQuery } from '@/domains/developer/debugQuery';
import type { Catalog, Client, Language, Operation } from '@/domains/developer/explorer';
import {
  examples,
  fieldKey,
  isNonce,
  isSecret,
  languages,
  newNonce,
  requestParts,
  snippet,
} from '@/domains/developer/explorer';
import type { ApiKeyRecord } from '@/types/client';
import { buildPublicSiteUrl } from '@/utils/publicSite';
import { apiBaseUrl } from '@/utils/request';

import BatchOptions from './BatchOptions.vue';
import CodeBox from './CodeBox.vue';
import DebugLibrary from './DebugLibrary.vue';
import KeyPicker from './KeyPicker.vue';
import ResponseFields from './ResponseFields.vue';

const props = defineProps<{ keys: ApiKeyRecord[] }>();
defineEmits<{ grant: [scopes: string[]]; logs: []; manage: []; sdk: [language: Client] }>();
const route = useRoute();
const keyId = defineModel<number>('keyId');
const { t, locale } = useI18n();
const search = ref('');
const group = ref('*');
const liveOnly = ref(false);
const liveCount = computed(() => data.value?.catalog.detail.filter(canQuery).length ?? 0);
function canQuery(op: Operation) {
  return op.method === 'GET' && data.value?.live.includes(op.path);
}
const language = ref<Language>('curl');
const data = shallowRef<Catalog>();
const loading = ref(true);
const selected = shallowRef<Operation>();
const values = ref<Record<string, string>>({});
const busy = ref(false);
const sampleStatus = ref('200');
const failure = ref('');
const result = ref<{ text: string; status?: number; ms?: number; requestId?: string | null; hint?: string }>();
const formVersion = ref(0);
const library = ref<InstanceType<typeof DebugLibrary>>();
const resource = computed(() => {
  const fields = selected.value?.parameters.map(fieldKey) || [];
  for (const [field, domain] of [
    ['path.service', 'services'],
    ['body.service_id', 'services'],
    ['path.invoice', 'orders'],
    ['path.product', 'products'],
    ['body.product_id', 'products'],
    ['query.product_ids', 'products'],
  ]) {
    if (fields.includes(field)) return { field, domain };
  }
  return null;
});
let controller: AbortController | undefined;

const results = computed(
  () =>
    data.value?.catalog.detail.filter(
      (op) =>
        (group.value === '*' || op.group === group.value) &&
        (!liveOnly.value || canQuery(op)) &&
        [op.title, op.path, op.method, op.id, op.scope]
          .join(' ')
          .toLowerCase()
          .includes(search.value.trim().toLowerCase()),
    ) || [],
);
const key = computed(() => props.keys.find((row) => row.id === keyId.value));
const activeKey = computed(() => key.value?.status === 'enabled' && !key.value.is_expired);
function permissionIssue(op?: Operation) {
  if (!key.value) return t('developer.needKey');
  if (key.value.status !== 'enabled') return t('apiKeys.disabledTag');
  if (key.value.is_expired) return t('developer.expired');
  const [domain, level] = op?.scope?.split(':') ?? [];
  const permission = key.value.scopes?.[domain];
  return domain && permission !== level && !(permission === 'write' && level === 'read') ? t('developer.denied') : '';
}
const issue = computed(() => permissionIssue(selected.value));
function canReplay(op: Operation) {
  return !!canQuery(op) && !permissionIssue(op);
}
const live = computed(() => selected.value && canQuery(selected.value));
const parts = computed(() => selected.value && requestParts(selected.value, values.value));
const base = apiBaseUrl.replace(/\/api\/?$/, '');
const code = computed(() =>
  selected.value && parts.value
    ? snippet(language.value, selected.value.method, base + parts.value.path, parts.value.body, parts.value.nonce)
    : '',
);
const prefix = computed(
  () => (({ en_US: 'en/', zh_HK: 'zh-hk/', zh_TW: 'zh-tw/' }) as Record<string, string>)[locale.value] || '',
);
const docLink = computed(() => {
  return buildPublicSiteUrl(`/document/${prefix.value}product/reference/${selected.value?.id}`);
});
function clear() {
  controller?.abort();
  controller = undefined;
  result.value = undefined;
  busy.value = false;
  failure.value = '';
}
watch([parts, keyId, key], clear, { flush: 'sync' });
watch(keyId, (_, previous) => {
  if (previous && selected.value) choose(selected.value);
});
onBeforeUnmount(clear);
function restore(item: Entry, execute: boolean) {
  const op = data.value?.catalog.detail.find((row) => row.id === item.id);
  if (!op || busy.value) return;
  const safe = safeParameters(op, item.params);
  group.value = '*';
  search.value = '';
  liveOnly.value = false;
  choose(op);
  for (const field of op.parameters) {
    const k = fieldKey(field);
    if (!isNonce(field)) values.value[k] = safe.params[k] ?? '';
  }
  if (execute && !item.partial && !safe.partial && canReplay(op)) void send();
}
function choose(op: Operation) {
  formVersion.value++;
  sampleStatus.value = '200';
  selected.value = op;
  values.value = examples(op);
}
async function load() {
  loading.value = true;
  try {
    const payload = (await clientApi.developerCatalog()).data;
    if (!payload?.catalog?.detail?.length) return;
    data.value = payload;
    const preferred = payload.catalog.detail.find(
      (op) => op.method === 'GET' && payload.live.includes(op.path) && key.value?.scopes?.[op.scope.split(':')[0]],
    );
    choose(
      payload.catalog.detail.find((op) => op.id === route.query.operation) ??
        preferred ??
        payload.catalog.detail.find((op) => op.id === 'list-products') ??
        payload.catalog.detail[0],
    );
  } catch {
    data.value = undefined;
  } finally {
    loading.value = false;
  }
}
watch([group, liveOnly, search], () => {
  if (!results.value.length) clear();
  else if (!results.value.some((op) => op.id === selected.value?.id)) choose(results.value[0]);
});
watch(
  () => route.query.operation,
  (id) => {
    const op = data.value?.catalog.detail.find((item) => item.id === id);
    if (op) {
      group.value = '*';
      search.value = '';
      liveOnly.value = false;
      choose(op);
    }
  },
);
onMounted(load);
function simulate() {
  clear();
  if (parts.value?.errors.length) return;
  const error = selected.value?.errors?.find((item) => item.status === sampleStatus.value);
  const payload = error ? { code: error.code, message: error.description, data: null } : selected.value?.example;
  result.value = { text: JSON.stringify(payload, null, 2), hint: error ? advice(Number(error.status)) : '' };
}
async function send() {
  const op = selected.value;
  const partsNow = parts.value;
  if (
    busy.value ||
    issue.value ||
    !op ||
    !keyId.value ||
    !live.value ||
    !partsNow ||
    partsNow.errors.length ||
    !data.value
  ) {
    return;
  }
  clear();
  const request = new AbortController();
  controller = request;
  busy.value = true;
  const timeout = window.setTimeout(() => request.abort(), 30000);
  try {
    const { body, status, ms, text, requestId } = await debugQuery(
      keyId.value,
      data.value.release,
      partsNow.path,
      request.signal,
      locale.value,
    );
    if (controller !== request) return;
    result.value = { status, ms, text, requestId, hint: advice(status, body) };
    library.value?.remember(status, ms);
  } catch (e) {
    if (controller === request)
      failure.value = e instanceof Error && !request.signal.aborted ? e.message : t('developer.failed');
  } finally {
    clearTimeout(timeout);
    if (controller === request) busy.value = false;
  }
}
</script>
<style scoped>
.loading {
  text-align: center;
  padding: 40px;
}
.explorer {
  display: grid;
  grid-template-columns: minmax(194px, 21%) minmax(260px, 1fr) minmax(300px, 1.15fr);
  gap: 22px;
  padding: 20px 0;
  color: var(--color-text-1);
  font-size: 13px;
  line-height: 1.6;
}
aside,
.form-pane,
.output {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.op-list {
  max-height: 650px;
  overflow: auto;
}
.op-list button {
  width: 100%;
  background: none;
  border: 0;
  display: flex;
  text-align: left;
  align-items: baseline;
  padding: 10px 6px;
  color: var(--color-text-2);
  cursor: pointer;
  font: inherit;
}
.op-list button:hover {
  background: var(--color-fill-2);
}
.op-list button[aria-pressed='true'] {
  background: var(--color-primary-light-1);
  color: rgb(var(--primary-6));
  font-weight: 500;
}
.op-list b {
  font: 600 11px/1.5 monospace;
  min-width: 39px;
  color: rgb(var(--success-6));
}
.op-list .write {
  color: rgb(var(--orange-6));
}
h3,
p {
  margin: 0;
}
h3 {
  font-size: 16px;
}
strong {
  font-size: 14px;
  font-weight: 500;
}
.bar,
.actions,
.status {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-wrap: wrap;
}
.bar {
  justify-content: space-between;
}
.field {
  display: grid;
  gap: 5px;
}
label,
.path,
p,
small {
  overflow-wrap: anywhere;
}
small {
  overflow-wrap: anywhere;
}
small,
.status,
p {
  color: var(--color-text-2);
  font-size: 12px;
}
.path {
  background: var(--color-fill-2);
  padding: 8px;
  color: rgb(var(--primary-6));
  font-size: 12px;
}
em {
  font-style: normal;
  color: rgb(var(--danger-6));
  font-size: 12px;
}
@media (max-width: 1200px) {
  .explorer {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  }
  aside {
    grid-column: 1/-1;
    display: grid;
    grid-template-columns: 1fr 1fr;
  }
  .filter-live {
    grid-column: 1 / -1;
  }
  .op-list {
    grid-column: 1/-1;
    max-height: 150px;
  }
}
@media (max-width: 780px) {
  .explorer,
  aside {
    grid-template-columns: minmax(0, 1fr);
  }
  .op-list {
    max-height: 126px;
  }
  .actions :deep(.arco-btn) {
    min-height: 38px;
  }
}
</style>
