<template>
  <div class="scope-matrix">
    <div class="scope-presets">
      <a-button
        v-for="preset in presets"
        :key="preset.label"
        size="small"
        type="outline"
        :disabled="!additions(preset.scopes).length"
        @click="applyPreset(preset)"
      >
        {{ $t(`apiKeys.${preset.label}`) }}
      </a-button>
    </div>
    <a-alert v-if="requested.length && additions(requiredScopes).length" type="warning">
      {{ $t('developer.denied') }} · {{ requested.join(', ') }}
      <a-button size="mini" type="text" @click="applyScopes(requiredScopes)">{{ $t('tools.resolve') }}</a-button>
    </a-alert>
    <div class="scope-filters">
      <a-input-search v-model="search" :placeholder="$t('apiKeys.scopeSearch')" allow-clear />
      <a-radio-group v-model="view" type="button">
        <a-radio value="all">{{ $t('apiKeys.scopeAll') }}</a-radio>
        <a-radio value="selected">{{ $t('apiKeys.scopeSelected', { count: selected.length }) }}</a-radio>
      </a-radio-group>
    </div>
    <details class="reuse">
      <summary>{{ $t('tools.reuse') }}</summary>
      <small>{{ $t('tools.local') }}</small>
      <div v-if="others.length" class="reuse-row">
        <a-select v-model="source" allow-search :placeholder="$t('tools.source')">
          <a-option v-for="row in others" :key="row.id" :value="row.id">{{ row.name }} · #{{ row.id }}</a-option>
        </a-select>
        <a-button
          size="small"
          :disabled="!source"
          @click="applyScopes(others.find((k) => k.id === source)?.scopes || {})"
          >{{ $t('tools.copy') }}</a-button
        >
      </div>
      <div class="reuse-row">
        <a-input v-model="title" :max-length="32" :placeholder="$t('tools.templateName')" />
        <a-button size="small" :disabled="!title.trim() || !selected.length" @click="saveTemplate">{{
          $t('tools.saveTemplate')
        }}</a-button>
      </div>
      <div v-for="item in templates" :key="item.name" class="reuse-row">
        <strong>{{ item.name }} · {{ Object.keys(item.scopes).length }}</strong>
        <a-button size="mini" @click="applyScopes(item.scopes)">{{ $t('tools.apply') }}</a-button>
        <a-button size="mini" type="text" status="danger" @click="removeTemplate(item.name)">{{
          $t('components.delete')
        }}</a-button>
      </div>
    </details>
    <div class="scope-tools">
      <span>{{ $t('tools.readCount', { n: selected.length - writes }) }}</span
      ><span aria-live="polite">{{ $t('apiKeys.scopeWrites', { count: writes }) }}</span>
      <a-button size="mini" type="text" :disabled="!readable.length" @click="setVisible(readable, 'read')">
        {{ $t('apiKeys.scopeAddReads', { count: readable.length }) }}
      </a-button>
      <a-button size="mini" type="text" :disabled="!checked.length" @click="setVisible(checked, 'none')">
        {{ $t(query ? 'apiKeys.scopeClearMatches' : 'apiKeys.scopeClear') }}
      </a-button>
      <a-button size="mini" type="text" :disabled="!history.length" @click="undo">{{
        $t('apiKeys.scopeUndo')
      }}</a-button>
    </div>
    <div class="scope-info">
      <span v-if="coverage" :title="$t('tools.coverHelp')">{{ $t('tools.coverage', coverage) }}</span>
      <span v-else>{{ $t('tools.noCatalog') }}</span>
      <details v-if="changes.length" class="changes">
        <summary>{{ $t('tools.changes', { n: changes.length }) }}</summary>
        <div v-for="row in changes" :key="row.label">{{ row.label }} · {{ row.from }} → {{ row.to }}</div>
      </details>
    </div>
    <div ref="list" class="scope-list">
      <a-empty v-if="!groups.length" />
      <div v-for="group in groups" :key="group.key" class="scope-group">
        <div class="group-head">
          <button type="button" :aria-expanded="!closed.has(group.key)" @click="toggle(group.key)">
            {{ closed.has(group.key) ? '▸' : '▾' }} {{ $t(`tools.${group.key}`) }} · {{ group.enabled }}/{{
              group.domains.length
            }}
          </button>
          <a-button v-if="group.read.length" size="mini" type="text" @click="setVisible(group.read, 'read')">{{
            $t('tools.groupRead')
          }}</a-button>
          <a-button v-if="group.enabled" size="mini" type="text" @click="setVisible(group.domains, 'none')">{{
            $t('tools.groupClear')
          }}</a-button>
        </div>
        <div v-if="!closed.has(group.key)">
          <p
            v-for="warning in group.warnings"
            :key="warning"
            class="scope-matrix__warning"
            :class="{ 'scope-matrix__warning--restore': warning === 'scopeRestoreWarning' }"
          >
            {{ $t(`apiKeys.${warning}`) }}
          </p>
          <div v-for="domain in group.domains" :key="domain.key" class="scope-matrix__row">
            <span class="scope-matrix__label" :title="domain.key"
              >{{ domain.label
              }}<small v-if="legacy(domain.key) && scopes[domain.key] === 'write'">
                · {{ $t('tools.legacy') }}</small
              ></span
            >
            <a-radio-group
              :model-value="scopes[domain.key]"
              type="button"
              size="small"
              :aria-label="domain.label"
              @change="selectOne(domain, String($event))"
            >
              <a-radio value="none">{{ $t('apiKeys.scopeNone') }}</a-radio>
              <a-radio v-if="!domain.writeOnly" value="read">{{ $t('apiKeys.scopeRead') }}</a-radio>
              <a-radio
                v-if="!domain.readOnly && (!legacy(domain.key) || current?.scopes?.[domain.key] === 'write')"
                value="write"
                >{{ domain.writeOnly ? $t('apiKeys.scopeAllow') : $t('apiKeys.scopeWrite') }}</a-radio
              >
            </a-radio-group>
          </div>
        </div>
      </div>
    </div>
    <p class="scope-matrix__tip">{{ $t('apiKeys.scopeHint') }}</p>
  </div>
</template>
<script setup lang="ts">
import { Message, Modal } from '@arco-design/web-vue';
import { computed, onMounted, ref, shallowRef, watch } from 'vue';

import clientApi from '@/api/client';
import { useConsoleList } from '@/domains/developer/consolePreferences';
import type { Operation } from '@/domains/developer/explorer';
import type { ScopeLevel } from '@/domains/developer/useApiKeys';
import { resolveScopeLevelLabel, SCOPE_DOMAINS } from '@/domains/developer/useApiKeys';
import { t } from '@/locales';
import type { ApiKeyRecord } from '@/types/client';

interface Domain {
  key: string;
  label: string;
  writeOnly?: boolean;
  readOnly?: boolean;
}
interface Preset {
  label: string;
  scopes: Partial<Record<Domain['key'], ScopeLevel>>;
}
const props = defineProps<{ keys: ApiKeyRecord[]; current: ApiKeyRecord | null; requested: string[] }>();
const presets: Preset[] = [
  { label: 'scopeQuotePreset', scopes: { products: 'read', catalog: 'read', batch_quotes: 'read' } },
  {
    label: 'scopeMonitorPreset',
    scopes: {
      services: 'read',
      runtime: 'read',
      disks: 'read',
      network: 'read',
      traffic: 'read',
      batch_status: 'read',
    },
  },
  {
    label: 'scopeFinancePreset',
    scopes: {
      finance: 'read',
      ledger: 'read',
      ledger_reports: 'read',
      payments: 'read',
      orders: 'read',
      order_summary: 'read',
      fulfillment: 'read',
    },
  },
  {
    label: 'scopeTuraPreset',
    scopes: { products: 'read', orders: 'write', services: 'write', finance: 'read', batch_quotes: 'read' },
  },
];
const scopes = defineModel<Record<string, string>>({ required: true });
const search = ref('');
const query = computed(() => search.value.trim().toLowerCase());
const view = ref<'all' | 'selected'>('all');
const list = ref<HTMLElement>();
const selected = computed(() => SCOPE_DOMAINS.filter(({ key }) => scopes.value[key] !== 'none'));
const writes = computed(() => selected.value.filter(({ key }) => scopes.value[key] === 'write').length);
const legacy = (key: string) => key === 'products' || key === 'finance';
const source = ref<number>();
const title = ref('');
const others = computed(() => props.keys.filter((row) => row.id !== props.current?.id));
const requiredScopes = computed(() => Object.fromEntries(props.requested.map((value) => value.split(':'))));
const changes = computed(() =>
  SCOPE_DOMAINS.flatMap(({ key, label }) => {
    const old = props.current?.scopes?.[key] || 'none';
    const level = scopes.value[key];
    return old === level ? [] : [{ label, from: resolveScopeLevelLabel(old), to: resolveScopeLevelLabel(level) }];
  }),
);
const operations = shallowRef<Operation[]>();
onMounted(async () => {
  try {
    const payload = (await clientApi.developerCatalog()).data;
    if (payload?.catalog?.detail?.length) operations.value = payload.catalog.detail;
  } catch {
    /* 文档暂不可用时仍可编辑密钥 */
  }
});
const coverage = computed(() => {
  if (!operations.value) return null;
  const matches = operations.value.filter((op) => {
    if (!op.scope) return false;
    const [key, level] = op.scope.split(':');
    return scopes.value[key] === level || (level === 'read' && scopes.value[key] === 'write');
  });
  const get = matches.filter((op) => op.method === 'GET').length;
  return { total: matches.length, get, post: matches.length - get };
});
const categories: Record<string, Domain['key'][]> = {
  goods: ['products', 'catalog', 'batch_quotes', 'coupons'],
  instances: [
    'services',
    'service_insights',
    'runtime',
    'disks',
    'network',
    'traffic',
    'instance_profile',
    'auto_renew',
    'boot',
    'operation_receipts',
  ],
  billing: ['orders', 'order_summary', 'fulfillment', 'renew_order', 'order_cancel'],
  funds: ['finance', 'payments', 'ledger', 'ledger_reports'],
  snapshots: [
    'snapshot_create',
    'snapshot_delete',
    'snapshot_restore',
    'snapshot_policies',
    'policy_create',
    'policy_update',
    'policy_attach',
    'policy_detach',
    'policy_delete',
  ],
  security: [
    'security_options',
    'nat_create',
    'nat_delete',
    'group_create',
    'group_apply',
    'group_delete',
    'rule_create',
    'rule_delete',
    'password_reset',
    'rescue_enter',
    'rescue_exit',
    'vnc',
  ],
  support: ['tickets', 'ticket_services', 'ticket_create', 'ticket_reply', 'ticket_close', 'ticket_reopen'],
  automation: [
    'batch_status',
    'batches',
    'batch_power',
    'batch_auto_renew',
    'batch_renew_order',
    'batch_cancel',
    'webhooks',
    'deliveries',
    'webhook_manage',
    'webhook_retry',
  ],
  account: ['profile', 'notifications', 'key_usage'],
};
const warnings: Record<string, string[]> = {
  scopeWarning: ['auto_renew', 'boot', 'snapshot_delete', 'nat_create', 'nat_delete'],
  scopeRestoreWarning: ['snapshot_restore'],
  scopePolicyWarning: ['policy_'],
  scopeSecurityWarning: ['group_', 'rule_'],
  scopeAccessWarning: ['password_reset', 'rescue_', 'vnc'],
  scopeAccountWarning: ['ticket', 'order_cancel', 'ledger', 'payments'],
  scopeAutomationWarning: ['batch_power', 'batch_auto_renew', 'webhook_manage'],
};
const closed = ref(new Set<string>());
function toggle(key: string) {
  if (closed.value.has(key)) closed.value.delete(key);
  else closed.value.add(key);
}
const groups = computed(() =>
  Object.entries(categories).flatMap(([key, keys]) => {
    const domains = SCOPE_DOMAINS.filter(
      (d) =>
        keys.includes(d.key) &&
        (view.value !== 'selected' || scopes.value[d.key] !== 'none') &&
        [d.key, d.label, t(`tools.${key}`)].join(' ').toLowerCase().includes(query.value),
    );
    if (!domains.length) return [];
    const read = domains.filter((d) => !d.writeOnly && scopes.value[d.key] === 'none');
    const enabled = domains.filter((d) => scopes.value[d.key] !== 'none').length;
    const notes = Object.keys(warnings).filter((w) =>
      domains.some((d) => warnings[w].some((prefix) => d.key.startsWith(prefix))),
    );
    return [{ key, domains, read, enabled, warnings: notes }];
  }),
);
watch([query, view], () => closed.value.clear());
interface Template {
  name: string;
  scopes: Record<string, string>;
}
function validTemplate(value: unknown): value is Template {
  const row = value as Template;
  return (
    typeof row?.name === 'string' &&
    !!row.name.trim() &&
    row.name.length <= 32 &&
    !!row.scopes &&
    typeof row.scopes === 'object' &&
    Object.entries(row.scopes).every(([key, level]) =>
      SCOPE_DOMAINS.some(
        (d) => d.key === key && ((level === 'read' && !d.writeOnly) || (level === 'write' && !d.readOnly)),
      ),
    )
  );
}
const { items: templates, save } = useConsoleList(() => 'scopes', validTemplate, 20);
function saveTemplate() {
  const name = title.value.trim();
  if (templates.value.length >= 20 || templates.value.some((row) => row.name === name))
    return Message.warning(t('tools.duplicate'));
  const picked = Object.fromEntries(selected.value.map((d) => [d.key, scopes.value[d.key]]));
  if (save([{ name, scopes: picked }, ...templates.value])) title.value = '';
  else Message.warning(t('tools.storage'));
}
function removeTemplate(name: string) {
  if (!save(templates.value.filter((row) => row.name !== name))) Message.warning(t('tools.storage'));
}
const visible = computed(() => groups.value.flatMap((group) => group.domains));
const readable = computed(() => visible.value.filter((d) => !d.writeOnly && scopes.value[d.key] === 'none'));
const checked = computed(() => visible.value.filter((d) => scopes.value[d.key] !== 'none'));
watch([query, view], () => list.value?.scrollTo(0, 0));

const history = ref<{ scopes: Record<string, string>; search: string; view: 'all' | 'selected' }[]>([]);
function change(patch: Record<string, string>) {
  history.value.push({ scopes: scopes.value, search: search.value, view: view.value });
  const next = { ...scopes.value, ...patch };
  scopes.value = next;
  if (!SCOPE_DOMAINS.some(({ key }) => next[key] !== 'none')) view.value = 'all';
}
function undo() {
  const previous = history.value.pop();
  if (!previous) return;
  scopes.value = previous.scopes;
  search.value = previous.search;
  view.value = previous.view;
}
function setVisible(domains: Domain[], level: 'read' | 'none') {
  change(Object.fromEntries(domains.map(({ key }) => [key, level])));
}

// 快捷选择只补充缺项。已有读写权限包含查询能力，不能因叠加查询组合被降级。
function additions(preset: Partial<Record<string, string>>) {
  return SCOPE_DOMAINS.flatMap((d) => {
    const incoming = preset[d.key];
    const level = legacy(d.key) && incoming === 'write' ? 'read' : incoming;
    if (
      !((level === 'read' && !d.writeOnly) || (level === 'write' && !d.readOnly)) ||
      scopes.value[d.key] === 'write' ||
      scopes.value[d.key] === level
    ) {
      return [];
    }
    return [[d.key, level] as const];
  });
}
function selectOne(domain: Domain, level: string) {
  if (level === 'write' && !legacy(domain.key) && props.current?.scopes?.[domain.key] !== 'write') {
    confirmWrites([domain.key], () => change({ [domain.key]: level }));
  } else {
    change({ [domain.key]: level });
  }
}
function confirmWrites(keys: string[], apply: () => void, tura = false) {
  if (!keys.length) return apply();
  const names = SCOPE_DOMAINS.filter((d) => keys.includes(d.key))
    .map((d) => d.label)
    .join(' / ');
  Modal.confirm({
    title: t(tura ? 'apiKeys.scopeTuraPreset' : 'tools.confirmWrite'),
    content: t(tura ? 'apiKeys.scopeTuraWarning' : 'tools.risk', { names }),
    okText: t('apiKeys.scopeConfirmPreset'),
    cancelText: t('common.cancel'),
    okButtonProps: { status: 'warning' },
    onOk: apply,
  });
}
function applyPreset(preset: Preset) {
  applyScopes(preset.scopes, preset.label === 'scopeTuraPreset');
}
function applyScopes(input: Partial<Record<string, string>>, tura = false) {
  const patch = additions(input);
  if (!patch.length) return Message.info(t('tools.already'));
  const writes = patch.filter(([, level]) => level === 'write').map(([key]) => key);
  confirmWrites(
    writes,
    () => {
      change(Object.fromEntries(patch));
      search.value = '';
      closed.value.clear();
      view.value = 'selected';
      list.value?.scrollTo(0, 0);
    },
    tura,
  );
}
</script>
<style scoped lang="less">
.scope-matrix {
  width: 100%;
  min-width: 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
}
.scope-presets,
.scope-filters,
.scope-tools,
.scope-matrix__row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 8px;
  align-items: center;
}
.scope-presets .arco-btn {
  flex: 1 0 auto;
}
.scope-filters .arco-input-wrapper {
  min-width: 100px;
  flex: 1 1 100px;
}
.scope-tools {
  color: var(--color-text-3);
  font-size: 12px;
  gap: 4px;
  > span {
    margin-right: auto;
  }
}
.scope-list {
  height: clamp(166px, 28vh, 272px);
  overflow-y: auto;
  padding: 0 12px;
  border: 1px solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
}
.scope-matrix__row {
  min-height: 44px;
  padding: 6px 0;
  justify-content: space-between;
  & + & {
    border-top: 1px solid var(--color-border-1);
  }
}
.scope-matrix__warning,
.scope-matrix__tip {
  margin: 0;
  color: var(--color-text-3);
  font-size: 12px;
  line-height: 1.5;
}
.scope-matrix__warning {
  color: var(--color-text-2);
  padding: 8px 0;
}
.scope-matrix__warning--restore {
  color: rgb(var(--danger-6));
}
.scope-matrix__label {
  color: var(--color-text-1);
  font-size: 14px;
  line-height: 1.5;
}
@media (max-width: 560px) {
  .scope-presets {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .scope-presets .arco-btn {
    padding: 0 4px;
  }
  .scope-list {
    padding: 0 8px;
  }
  .scope-matrix__label {
    font-size: 13px;
  }
}
.group-head,
.scope-info,
.reuse-row {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.group-head {
  position: sticky;
  top: 0;
  z-index: 2;
  min-height: 36px;
  background: var(--color-bg-2);
  border-bottom: 1px solid var(--color-border-2);
  padding: 0 6px;
  button:first-child {
    margin-right: auto;
    cursor: pointer;
    font: inherit;
    font-weight: 600;
    color: var(--color-text-1);
    border: 0;
    background: none;
    padding: 6px 0;
  }
}
.scope-info,
.reuse {
  font-size: 12px;
  color: var(--color-text-2);
}
.scope-info {
  justify-content: space-between;
}
summary {
  cursor: pointer;
  color: rgb(var(--primary-6));
  line-height: 22px;
}
.reuse-row {
  margin-top: 6px;
  > :first-child {
    min-width: 0;
    flex: 1;
    overflow-wrap: anywhere;
  }
}
.changes[open] {
  width: 100%;
  max-height: 118px;
  overflow: auto;
  line-height: 1.8;
}
.scope-matrix__label small {
  color: var(--color-text-3);
}
</style>
