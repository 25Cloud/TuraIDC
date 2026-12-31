<template>
  <section class="automation">
    <div class="line">
      <div class="picker"><key-picker v-model:key-id="keyId" :keys="keys" /></div>
      <a-button :loading="loading" :disabled="!available" @click="refresh">{{ t('developer.refresh') }}</a-button>
      <a-button v-if="hooks" type="primary" :disabled="!manage" @click="creating = true">{{
        t('developer.subscribe')
      }}</a-button>
    </div>
    <a-alert v-if="!available" type="warning">{{ t('developer.requireScope', { scope: `${mode}:read` }) }}</a-alert>
    <template v-else>
      <div class="note">{{ t(hooks ? 'developer.hookHint' : 'developer.batchHint') }}</div>
      <div v-if="hooks && !manage" class="note">{{ t('developer.denied') }} · webhook_manage:write</div>
      <div v-if="!hooks && !canCancel" class="note">{{ t('developer.denied') }} · batch_cancel:write</div>
      <a-alert v-if="error" type="error">{{ error }}</a-alert>
      <a-empty v-else-if="!rows.length && !loading" />
      <article v-for="row in rows" :key="row.id">
        <div class="line">
          <strong>#{{ row.id }} · {{ row.title }}</strong>
          <a-tag :color="tone(row.status)">{{ state(row.status) }}</a-tag>
          <small>{{ row.created_at }}</small>
        </div>
        <template v-if="row.kind === 'webhooks'">
          <div class="line">
            <code v-for="event in row.events" :key="event">{{ event }}</code>
          </div>
          <div class="line">
            <a-button size="small" :disabled="!canReadDeliveries" @click="open(row)">{{
              t('developer.deliveries')
            }}</a-button>
            <small v-if="!canReadDeliveries">deliveries:read</small>
            <template v-if="manage && row.status !== 'revoked'">
              <a-button v-if="['pending', 'paused'].includes(row.status)" size="small" @click="ask('verify', row)">{{
                t('developer.verify')
              }}</a-button>
              <template v-if="row.status === 'active'">
                <a-button size="small" @click="ask('test', row)">{{ t('developer.test') }}</a-button>
                <a-button size="small" @click="ask('pause', row)">{{ t('developer.pause') }}</a-button>
              </template>
              <a-button size="small" status="danger" @click="ask('revoke', row)">{{ t('developer.revoke') }}</a-button>
            </template>
          </div>
        </template>
        <template v-else>
          <a-progress :percent="(row.total - row.counts.pending - row.counts.running) / row.total" />
          <div class="line">
            <span v-for="(count, status) in row.counts" :key="status">{{ state(String(status)) }} {{ count }}</span>
          </div>
          <div class="line">
            <a-button size="small" @click="open(row)">{{ t('developer.items') }}</a-button>
            <a-button v-if="canCancel && row.counts.pending" size="small" status="danger" @click="ask('cancel', row)">{{
              t('developer.cancel')
            }}</a-button>
          </div>
        </template>
      </article>
      <a-pagination v-if="total > 10" simple :total="total" :current="page" :page-size="10" @change="load" />
    </template>
    <a-modal
      v-model:visible="creating"
      :title="t('developer.subscribe')"
      :footer="false"
      width="min(520px,94vw)"
      @close="resetForm"
    >
      <a-form :model="{ endpoint, selectedEvents }" layout="vertical">
        <a-form-item :label="t('developer.endpoint')"
          ><a-input v-model="endpoint" placeholder="https://example.com/events" :max-length="512"
        /></a-form-item>
        <a-form-item :label="t('developer.events')">
          <a-checkbox-group v-model="selectedEvents" direction="vertical">
            <a-checkbox v-for="event in events" :key="event.event" :disabled="!event.allowed" :value="event.event"
              >{{ event.event }} · {{ event.scope }}</a-checkbox
            >
          </a-checkbox-group>
        </a-form-item>
        <a-button type="primary" :disabled="!endpoint.trim() || !selectedEvents.length" @click="ask('create')">{{
          t('developer.subscribe')
        }}</a-button>
      </a-form>
    </a-modal>
    <a-drawer :visible="!!detail" width="min(560px,96vw)" :footer="false" @cancel="closeDetail">
      <template #title>{{ t(hooks ? 'developer.deliveries' : 'developer.items') }} #{{ detail?.id }}</template>
      <div class="automation">
        <a-button :loading="detailLoading" @click="readDetail(detailPage)">{{ t('developer.refresh') }}</a-button>
        <a-alert v-if="detailError" type="error">{{ detailError }}</a-alert>
        <a-empty v-else-if="!items.length && !detailLoading" />
        <article v-for="item in items" :key="item.id">
          <div class="line">
            <strong>{{ item.title }}</strong
            ><a-tag :color="tone(item.status)">{{ state(item.status) }}</a-tag>
          </div>
          <template v-if="item.kind === 'webhooks'">
            <code>{{ item.event_id }}</code>
            <span
              >{{ item.occurred_at }} · HTTP {{ item.http_status ?? '—' }} · {{ t('developer.attempts') }}
              {{ item.attempts }}</span
            >
            <span v-if="item.resource_id">{{ t('developer.resource') }} #{{ item.resource_id }}</span>
            <span v-if="item.next_attempt_at">{{ t('developer.nextAttempt') }} {{ item.next_attempt_at }}</span>
            <template
              v-if="
                item.status === 'failed' &&
                detail?.status === 'active' &&
                item.attempts < 5 &&
                !item.event.startsWith('webhook.')
              "
            >
              <a-button v-if="canRetry" size="small" @click="ask('redeliver', detail, item.id)">{{
                t('developer.redeliver')
              }}</a-button>
              <small v-else>{{ t('developer.denied') }} · webhook_retry:write</small>
            </template>
          </template>
          <span v-else-if="item.invoice_id">{{ t('developer.invoice') }} #{{ item.invoice_id }}</span>
        </article>
        <a-pagination
          v-if="detailTotal > 10"
          simple
          :total="detailTotal"
          :current="detailPage"
          :page-size="10"
          @change="readDetail"
        />
      </div>
    </a-drawer>
    <a-modal
      :visible="!!pending"
      :title="t('developer.confirmAction')"
      :footer="false"
      width="min(460px,94vw)"
      :mask-closable="!saving"
      :closable="!saving"
      @cancel="dismiss"
    >
      <div v-if="pending" class="automation">
        <strong>{{ t(`developer.${pending.action}`) }} · {{ pending.target }}</strong>
        <a-alert type="warning">{{ t(`developer.${pending.action}Warning`) }}</a-alert>
        <a-button type="primary" :loading="saving" @click="submit">{{ t('developer.execute') }}</a-button>
      </div>
    </a-modal>
    <a-modal
      :visible="!!secret"
      :title="t('developer.signingKey')"
      :footer="false"
      :mask-closable="false"
      :closable="false"
      :esc-to-close="false"
      width="min(500px,94vw)"
    >
      <div class="automation">
        <a-alert type="warning">{{ t('developer.saveKey') }}</a-alert>
        <code-box :text="secret"
          ><span>Webhook #{{ createdId }}</span></code-box
        >
        <a-button type="primary" @click="secret = ''">{{ t('developer.saved') }}</a-button>
      </div>
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

import clientApi from '@/api/client';
import { newNonce } from '@/domains/developer/explorer';
import type { ApiKeyRecord } from '@/types/client';

import CodeBox from './CodeBox.vue';
import KeyPicker from './KeyPicker.vue';

interface Hook {
  webhook_id: number;
  host: string;
  events: string[];
  status: string;
  created_at: string;
}
interface Batch {
  batch_id: number;
  action: string;
  argument: string;
  status: string;
  created_at: string;
  total: number;
  counts: Record<string, number>;
}
interface Delivery {
  delivery_id: number;
  event_id: string;
  event: string;
  status: string;
  resource_id: number | null;
  occurred_at: string;
  http_status: number | null;
  next_attempt_at: string | null;
  attempts: number;
}
interface Instance {
  service_id: number;
  status: string;
  invoice_id: number | null;
}
interface SubscriptionEvent {
  event: string;
  scope: string;
  allowed: boolean;
}
type Row = (({ kind: 'webhooks' } & Hook) | ({ kind: 'batches' } & Batch)) & { id: number; title: string };
type Item = (({ kind: 'webhooks' } & Delivery) | ({ kind: 'batches' } & Instance)) & { id: number; title: string };
type Action = 'create' | 'verify' | 'test' | 'pause' | 'revoke' | 'redeliver' | 'cancel';
const props = defineProps<{ keys: ApiKeyRecord[]; mode: 'webhooks' | 'batches' }>();
const { t, te } = useI18n();
const keyId = defineModel<number>('keyId');
const key = computed(() => props.keys.find((k) => k.id === keyId.value));
const hooks = computed(() => props.mode === 'webhooks');
const available = computed(
  () => key.value?.status === 'enabled' && !key.value.is_expired && key.value.scopes?.[props.mode] === 'read',
);
const manage = computed(() => available.value && key.value?.scopes?.webhook_manage === 'write');
const canReadDeliveries = computed(() => key.value?.scopes?.deliveries === 'read');
const canRetry = computed(() => key.value?.scopes?.webhook_retry === 'write');
const canCancel = computed(() => key.value?.scopes?.batch_cancel === 'write');
const rows = ref<Row[]>([]);
const events = ref<SubscriptionEvent[]>([]);
const page = ref(1);
const total = ref(0);
const loading = ref(false);
const error = ref('');
const detail = ref<Row>();
const items = ref<Item[]>([]);
const detailPage = ref(1);
const detailTotal = ref(0);
const detailLoading = ref(false);
const detailError = ref('');
const creating = ref(false);
const selectedEvents = ref<string[]>([]);
const endpoint = ref('');
const secret = ref('');
const createdId = ref<number>();
const saving = ref(false);
const pending = ref<{ action: Action; target: string; path: string; body: Record<string, unknown>; keyId: number }>();
let seq = 0;
let detailSeq = 0;
let session = 0;
function state(status: string) {
  const name = `developer.states.${status}`;
  return te(name) ? t(name) : status;
}
function tone(status: string) {
  if (['active', 'accepted', 'delivered', 'finished'].includes(status)) return 'green';
  return ['failed', 'unknown'].includes(status) ? 'red' : 'arcoblue';
}
function reason(e: unknown) {
  return e instanceof Error ? e.message : t('developer.failed');
}
async function load(n = 1) {
  const id = keyId.value;
  const ticket = ++seq;
  if (!available.value || !id) return;
  loading.value = true;
  error.value = '';
  try {
    const { data } = await clientApi.automationList<Hook | Batch>(id, props.mode, n);
    if (ticket !== seq) return;
    rows.value = data.list.map((r) =>
      'webhook_id' in r
        ? { ...r, id: r.webhook_id, title: r.host, kind: 'webhooks' }
        : { ...r, id: r.batch_id, title: `${state(r.action)} · ${r.argument}`, kind: 'batches' },
    );
    page.value = n;
    total.value = data.total;
    if (hooks.value) {
      const catalog = await clientApi.automationList<SubscriptionEvent>(id, 'webhooks/events');
      if (ticket === seq) events.value = catalog.data.list;
    }
  } catch (e) {
    if (ticket === seq) error.value = reason(e);
  } finally {
    if (ticket === seq) loading.value = false;
  }
}
function refresh() {
  void load(page.value);
}
function closeDetail() {
  detailSeq++;
  detail.value = undefined;
  items.value = [];
  detailTotal.value = 0;
  detailLoading.value = false;
}
function open(row: Row) {
  closeDetail();
  detail.value = row;
  void readDetail(1);
}
async function readDetail(n: number) {
  const id = keyId.value;
  const row = detail.value;
  const ticket = ++detailSeq;
  if (!row || !id) return;
  detailLoading.value = true;
  detailError.value = '';
  try {
    const { data } = await clientApi.automationList<Delivery | Instance>(
      id,
      hooks.value ? `webhooks/${row.id}/deliveries` : `batches/${row.id}/items`,
      n,
    );
    if (ticket !== detailSeq) return;
    items.value = data.list.map((r) =>
      'delivery_id' in r
        ? { ...r, id: r.delivery_id, title: `#${r.delivery_id} · ${r.event}`, kind: 'webhooks' }
        : { ...r, id: r.service_id, title: `${t('developer.instance')} #${r.service_id}`, kind: 'batches' },
    );
    detailPage.value = n;
    detailTotal.value = data.total || 0;
  } catch (e) {
    if (ticket === detailSeq) detailError.value = reason(e);
  } finally {
    if (ticket === detailSeq) detailLoading.value = false;
  }
}
function resetForm() {
  selectedEvents.value = [];
  endpoint.value = '';
}
function ask(action: Action, row?: Row, delivery?: number) {
  if (saving.value || !keyId.value || !available.value) return;
  const body: Record<string, unknown> = { confirm: true, idempotency_key: newNonce() };
  let target = `${endpoint.value.trim()} · ${selectedEvents.value.join(', ')}`;
  let path = 'webhooks/create';
  if (action === 'create') {
    body.endpoint = endpoint.value.trim();
    body.events = [...selectedEvents.value];
  } else if (row) {
    target = `#${row.id} · ${row.title}`;
    path = `${props.mode}/${row.id}/${action}`;
    if (action === 'cancel') body.confirm_batch_id = row.id;
    else body.confirm_webhook_id = row.id;
    if (delivery) {
      body.confirm_delivery_id = delivery;
      target += ` · #${delivery}`;
      path = `webhooks/${row.id}/deliveries/${delivery}/retry`;
    }
  } else {
    return;
  }
  pending.value = { action, path, body, target, keyId: keyId.value };
}
function dismiss() {
  if (!saving.value) pending.value = undefined;
}
async function submit() {
  const op = pending.value;
  const current = session;
  if (!op || saving.value || op.keyId !== keyId.value) return;
  saving.value = true;
  try {
    const { data } = await clientApi.automationAction(op.keyId, op.path, op.body);
    if (session !== current) return;
    if (data.signing_key) {
      secret.value = data.signing_key;
      createdId.value = data.webhook_id;
      creating.value = false;
    } else {
      Message.success(t('developer.submitted') + (data.delivery_id ? ` #${data.delivery_id}` : ''));
    }
    if (detail.value) void readDetail(detailPage.value);
    void load(op.action === 'create' ? 1 : page.value);
  } catch (e) {
    if (session === current) Message.error(reason(e));
  } finally {
    if (session === current) {
      saving.value = false;
      pending.value = undefined;
    }
  }
}
function reset() {
  session++;
  seq++;
  closeDetail();
  resetForm();
  secret.value = '';
  pending.value = undefined;
  creating.value = false;
  saving.value = false;
  loading.value = false;
  error.value = '';
  rows.value = [];
  total.value = 0;
  page.value = 1;
  events.value = [];
}
watch(
  [keyId, available],
  () => {
    reset();
    void load();
  },
  { immediate: true },
);
onBeforeUnmount(reset);
</script>
<style scoped>
.automation,
article {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  font-size: 13px;
  color: var(--color-text-1);
  overflow-wrap: anywhere;
}
section.automation {
  padding-top: 20px;
}
article {
  border: 1px solid var(--color-border-2);
  padding: 16px;
  border-radius: var(--border-radius-medium);
}
.line {
  display: flex;
  gap: 10px;
  align-items: center;
  flex-wrap: wrap;
}
.picker {
  width: min(100%, 300px);
}
code,
small,
.note {
  color: var(--color-text-2);
  line-height: 1.7;
}
</style>
