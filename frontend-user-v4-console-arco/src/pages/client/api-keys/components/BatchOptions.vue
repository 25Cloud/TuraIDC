<template>
  <div class="options">
    <small v-if="!allowed">
      {{ $t('developer.requireScope', { scope: `${domain}:read` }) }}
      <a-button v-if="activeKey" size="mini" type="text" @click="$emit('grant', [`${domain}:read`])">{{
        $t('tools.resolve')
      }}</a-button>
    </small>
    <template v-else>
      <div class="tools">
        <a-button size="small" :loading="busy" @click="load('list', 1)">{{ label }}</a-button>
        <a-button v-if="optionPath" size="small" :disabled="!valid || busy" @click="load('options')">{{
          $t(reinstall ? 'tools.images' : 'developer.pickOptions')
        }}</a-button>
      </div>
      <template v-if="products.length">
        <a-select
          :model-value="multi ? ids : ids[0]"
          :multiple="multi"
          allow-search
          allow-clear
          :limit="10"
          :placeholder="label"
          @change="pick"
        >
          <a-option v-for="product in products" :key="product.id" :value="String(product.id)"
            >{{ product.id }} · {{ product.invoice_no || product.name || product.product_name }}</a-option
          >
        </a-select>
        <a-pagination
          :current="page"
          :total="total"
          :page-size="100"
          simple
          :disabled="busy"
          @change="load('list', $event)"
        />
      </template>
      <small v-else-if="empty">{{ $t('shared.state.empty') }}</small>
      <a-alert v-if="failed" type="warning">{{ failed }}</a-alert>
      <div v-for="item in options" :key="item.product_id" class="product">
        <strong>#{{ item.product_id }}</strong>
        <small v-if="item.available === false">{{ $t('developer.unavailable') }}</small>
        <label v-if="!multi && item.billing_cycles?.length && cycleKey in values">
          {{ $t('tools.cycle') }}
          <a-select v-model="values[cycleKey]">
            <a-option v-for="cycle in item.billing_cycles" :key="cycle.code" :value="cycle.code">{{
              cycle.label
            }}</a-option>
          </a-select>
        </label>
        <label v-for="field in item.config_options" :key="field.key">
          {{ field.name }} {{ field.required ? '*' : '' }}
          <a-select
            v-if="field.type === 'select'"
            allow-search
            allow-clear
            :model-value="value(item, field)"
            @change="change(item, field, $event)"
          >
            <a-option v-for="choice in field.choices" :key="choice.value" :value="choice.value">{{
              choice.label
            }}</a-option>
          </a-select>
          <a-input-number
            v-else
            :min="field.min"
            :max="field.max"
            :step="field.step"
            :suffix="field.unit"
            :model-value="value(item, field) ? Number(value(item, field)) : undefined"
            @change="change(item, field, $event)"
          />
        </label>
      </div>
    </template>
  </div>
</template>
<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

import { advice, debugQuery } from '@/domains/developer/debugQuery';

interface Option {
  type: 'select' | 'range';
  name: string;
  key: string;
  required: boolean;
  choices?: { label: string; value: string }[];
  min?: number;
  max?: number;
  step?: number;
  unit?: string;
}
interface ProductOptions {
  product_id: number;
  available?: boolean;
  billing_cycles?: { code: string; label: string }[];
  config_options?: Option[];
}
const props = defineProps<{
  keyId?: number;
  release: number;
  allowed: boolean;
  activeKey: boolean;
  domain: string;
  idField: string;
  live: string[];
}>();
defineEmits<{ grant: [scopes: string[]] }>();
const { t, locale } = useI18n();
const values = defineModel<Record<string, string>>({ required: true });
const products = ref<{ id: number; name?: string; invoice_no?: string; product_name?: string }[]>([]);
const label = computed(() =>
  t(
    props.domain === 'products'
      ? 'developer.pickProducts'
      : props.domain === 'orders'
        ? 'tools.orders'
        : 'tools.services',
  ),
);
const multi = computed(() => props.idField === 'query.product_ids');
const reinstall = computed(() => 'body.os_id' in values.value);
const configKey = computed(() =>
  multi.value ? 'query.config_by_product' : props.idField === 'body.product_id' ? 'body.config' : 'query.config',
);
const cycleKey = computed(() => (props.idField === 'body.product_id' ? 'body.billing_cycle' : 'query.billing_cycle'));
const optionPath = computed(() => {
  const path = reinstall.value
    ? '/api/v2/open/services/{service}/reinstall-options'
    : multi.value
      ? '/api/v2/open/products/batch-purchase-options'
      : '/api/v2/open/products/{product}/purchase-options';
  return (reinstall.value || configKey.value in values.value) && props.live.includes(path) ? path : '';
});
const options = ref<ProductOptions[]>([]);
const total = ref(0);
const page = ref(1);
const busy = ref(false);
const empty = ref(false);
const failed = ref('');
const ids = computed(() => (values.value[props.idField] || '').split(',').filter(Boolean));
const valid = computed(() =>
  multi.value
    ? /^[1-9]\d{0,17}(?:,[1-9]\d{0,17}){0,9}$/.test(values.value[props.idField] || '')
    : /^[1-9]\d{0,17}$/.test(values.value[props.idField] || ''),
);
async function pick(input: unknown) {
  const id = Array.isArray(input) ? input.join(',') : String(input ?? '');
  values.value = { ...values.value, [props.idField]: id };
  await nextTick();
  if (!multi.value && id && values.value[props.idField] === id && optionPath.value) void load('options');
}
const config = computed(() => {
  try {
    const raw = JSON.parse(values.value[configKey.value] || '{}');
    return raw && typeof raw === 'object' && !Array.isArray(raw) ? raw : null;
  } catch {
    return null;
  }
});
function value(item: ProductOptions, field: Option) {
  if (reinstall.value) return values.value['body.os_id'];
  return (multi.value ? config.value?.[item.product_id] : config.value)?.[field.key];
}
function change(item: ProductOptions, field: Option, input: unknown) {
  if (reinstall.value) {
    values.value['body.os_id'] = String(input ?? '');
    return;
  }
  if (!config.value) {
    failed.value = t('tools.parameters');
    return;
  }
  const next = { ...config.value };
  const row = { ...(multi.value ? next[item.product_id] : next) };
  if (input == null || input === '') delete row[field.key];
  else row[field.key] = String(input);
  if (Object.keys(row).length) next[item.product_id] = row;
  else delete next[item.product_id];
  const result = multi.value ? next : row;
  values.value = { ...values.value, [configKey.value]: Object.keys(result).length ? JSON.stringify(result) : '' };
}
let active: AbortController | undefined;
function reset() {
  active?.abort();
  active = undefined;
  busy.value = false;
  failed.value = '';
  options.value = [];
}
watch(
  () => values.value[props.idField],
  () => {
    reset();
    const field = reinstall.value ? 'body.os_id' : configKey.value;
    if (field in values.value) values.value[field] = '';
    if ('body.quote_token' in values.value) values.value['body.quote_token'] = '';
  },
);
watch(
  () => [props.keyId, props.release, props.allowed],
  () => {
    reset();
    products.value = [];
    empty.value = false;
  },
);
onBeforeUnmount(reset);
async function load(kind: 'list' | 'options', number = 1) {
  const list = kind === 'list';
  if (!props.keyId || !props.allowed || busy.value || (!list && (!optionPath.value || !valid.value))) return;
  const path = list
    ? `/api/v2/open/${props.domain}?page_size=100&page=${number}`
    : multi.value
      ? `${optionPath.value}?product_ids=${encodeURIComponent(ids.value.join(','))}`
      : optionPath.value.replace(/\{\w+\}/, ids.value[0]);
  const controller = new AbortController();
  active = controller;
  busy.value = true;
  failed.value = '';
  if (!list) options.value = [];
  const timer = setTimeout(() => controller.abort(), 30000);
  try {
    const { body, status } = await debugQuery(props.keyId, props.release, path, controller.signal, locale.value);
    if (active !== controller) return;
    const data = body?.data;
    if (status >= 400 || body?.code !== 0 || !data) {
      failed.value = advice(status, body) || t('developer.failed');
      return;
    }
    if (list) {
      if (!Array.isArray(data.list)) throw new Error();
      products.value = data.list;
      empty.value = !products.value.length;
      page.value = number;
      total.value = data.total;
    } else if (reinstall.value) {
      if (!data.os?.length) throw new Error();
      options.value = [
        {
          product_id: Number(ids.value[0]),
          config_options: [
            {
              key: 'os_id',
              name: t('tools.images'),
              required: true,
              type: 'select',
              choices: data.os.map((os: { name: string; os_id: string }) => ({
                label: os.name,
                value: String(os.os_id),
              })),
            },
          ],
        },
      ];
    } else if (multi.value) {
      if (!Array.isArray(data.list)) throw new Error();
      options.value = data.list.filter((item: ProductOptions) => ids.value.includes(String(item.product_id)));
    } else {
      if (String(data.product_id) !== ids.value[0]) throw new Error();
      options.value = [data];
      const cycles: ProductOptions['billing_cycles'] = data.billing_cycles;
      if (
        cycles?.length &&
        cycleKey.value in values.value &&
        !cycles.some((c) => c.code === values.value[cycleKey.value])
      ) {
        values.value[cycleKey.value] = '';
      }
    }
  } catch {
    if (active === controller) failed.value = t('developer.failed');
  } finally {
    clearTimeout(timer);
    if (active === controller) busy.value = false;
  }
}
</script>
<style scoped>
.options,
.product,
label {
  display: grid;
  gap: 8px;
  min-width: 0;
}
.tools {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}
.product {
  padding: 12px;
  background: var(--color-fill-1);
}
</style>
