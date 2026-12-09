<template>
  <t-drawer
    :visible="visible"
    :size="isMobile ? '100%' : '760px'"
    :header="$t('plugins.channels.title')"
    :footer="false"
    @update:visible="(value: boolean) => emit('update:visible', value)"
    @close="emit('close')"
  >
    <div class="payment-channels">
      <t-alert theme="info" :message="$t('plugins.channels.intro')" />

      <div class="channel-toolbar">
        <span class="channel-count">{{ $t('plugins.channels.count', { count: channels.length }) }}</span>
        <t-space size="small">
          <t-button v-if="showBackfill" variant="outline" size="small" :loading="backfilling" @click="handleBackfill">
            {{ $t('plugins.channels.backfill') }}
          </t-button>
          <t-button theme="primary" size="small" @click="openEditor(null)">
            {{ $t('plugins.channels.add') }}
          </t-button>
        </t-space>
      </div>

      <t-loading :loading="loading" size="small">
        <div v-if="channels.length" class="channel-list">
          <t-card v-for="item in channels" :key="item.channel_key" :bordered="true" class="channel-card">
            <div class="channel-card__head">
              <div class="channel-card__title">
                <strong>{{ fieldValue(item.name || item.channel_key) }}</strong>
                <t-tag v-if="isDefault(item)" theme="success" variant="light">
                  {{ $t('plugins.channels.defaultTag') }}
                </t-tag>
                <t-tag v-if="item.is_default_config" theme="warning" variant="light">
                  {{ $t('plugins.channels.fromPluginConfig') }}
                </t-tag>
                <t-tag v-if="Number(item.status ?? 1) !== 1" theme="default" variant="light">
                  {{ $t('plugins.channels.disabledTag') }}
                </t-tag>
              </div>
              <t-space size="small">
                <t-button variant="text" theme="primary" size="small" @click="openEditor(item)">
                  {{ $t('plugins.index.edit') }}
                </t-button>
                <t-popconfirm
                  v-if="!item.is_default_config"
                  :content="$t('plugins.channels.deleteConfirm', { name: item.name || item.channel_key })"
                  @confirm="handleDelete(item)"
                >
                  <t-button variant="text" theme="danger" size="small">{{ $t('plugins.index.delete') }}</t-button>
                </t-popconfirm>
              </t-space>
            </div>

            <dl class="channel-card__meta">
              <div>
                <dt>{{ $t('plugins.channels.channelKey') }}</dt>
                <dd>{{ fieldValue(item.channel_key) }}</dd>
              </div>
              <div>
                <dt>{{ $t('plugins.channels.apiEndpoint') }}</dt>
                <dd>{{ fieldValue(item.config?.api_endpoint) }}</dd>
              </div>
              <div>
                <dt>{{ $t('plugins.channels.merchantId') }}</dt>
                <dd>{{ fieldValue(item.config?.merchant_id) }}</dd>
              </div>
              <div>
                <dt>{{ $t('plugins.channels.signType') }}</dt>
                <dd>{{ fieldValue(item.config?.sign_type) }}</dd>
              </div>
              <div>
                <dt>{{ $t('plugins.channels.secretsConfigured') }}</dt>
                <dd>{{ secretSummary(item) }}</dd>
              </div>
            </dl>
          </t-card>
        </div>
        <t-empty v-else-if="!loading" :description="$t('plugins.channels.empty')" />
      </t-loading>
    </div>

    <!-- 编辑抽屉 -->
    <t-dialog
      v-model:visible="editor.visible"
      :header="editor.isNew ? $t('plugins.channels.add') : $t('plugins.channels.edit')"
      width="640px"
      :confirm-btn="$t('plugins.channels.save')"
      :confirm-loading="editor.saving"
      @confirm="handleSave"
    >
      <t-form label-align="top" class="channel-form">
        <t-form-item :label="$t('plugins.channels.channelKey')" :help="$t('plugins.channels.channelKeyHelp')">
          <t-input v-model="editor.channelKey" :disabled="!editor.isNew" placeholder="epay-main / gorix" />
        </t-form-item>
        <t-form-item :label="$t('plugins.channels.name')">
          <t-input v-model="editor.name" :placeholder="$t('plugins.channels.namePlaceholder')" />
        </t-form-item>
        <t-form-item :label="$t('common.status')">
          <t-switch v-model="editor.enabled" />
        </t-form-item>
        <t-form-item :label="$t('plugins.channels.priority')" :help="$t('plugins.channels.priorityHelp')">
          <t-input-number v-model="editor.priority" :min="0" :max="65535" />
        </t-form-item>

        <t-divider>{{ $t('plugins.channels.configSection') }}</t-divider>

        <t-form-item v-for="item in configFields" :key="item.key" :label="item.label">
          <t-input v-model="editor.config[item.key] as string" :placeholder="item.placeholder" />
        </t-form-item>

        <t-divider>{{ $t('plugins.channels.secretSection') }}</t-divider>

        <t-form-item v-for="item in secretFields" :key="item.key" :label="item.label" :help="secretFieldHelp(item)">
          <t-input
            v-model="editor.secrets[item.key] as string"
            type="password"
            :placeholder="secretPlaceholder(item)"
          />
        </t-form-item>
      </t-form>
    </t-dialog>
  </t-drawer>
</template>
<script setup lang="ts">
import './payment-channels.less';

import { MessagePlugin } from 'tdesign-vue-next';
import { computed, reactive, ref, watch } from 'vue';

import type { IntegrationPluginConfigSchema, PaymentChannelRecord } from '@/api/admin/plugins';
import { paymentChannelsApi } from '@/api/admin/plugins';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';
import { fieldValue } from '@/utils/format';

defineOptions({ name: 'PaymentChannelsDrawer' });

const props = defineProps<{
  visible: boolean;
  pluginId: number | string | null;
  schema?: IntegrationPluginConfigSchema[];
}>();

const emit = defineEmits<{
  (_event: 'update:visible', _value: boolean): void;
  (_event: 'close'): void;
  (_event: 'saved'): void;
}>();

const isMobile = useMediaQuery('(max-width: 768px)');
const loading = ref(false);
const backfilling = ref(false);
const channels = ref<PaymentChannelRecord[]>([]);

const editor = reactive({
  visible: false,
  isNew: true,
  saving: false,
  channelKey: '',
  name: '',
  enabled: true,
  priority: 0,
  config: {} as Record<string, unknown>,
  secrets: {} as Record<string, unknown>,
});

/** 可安全明文展示的配置项（notice/divider 不算，密钥单独走下方区域） */
const configFields = computed(() =>
  (props.schema ?? [])
    .filter((item) => {
      const type = String(item.type || '');
      if (type === 'notice' || type === 'divider') return false;
      if (item.secret) return false;
      // enabled / priority 已有独立控件
      return !['enabled', 'priority'].includes(String(item.key || ''));
    })
    .map((item) => ({
      key: String(item.key || ''),
      label: String(item.title || item.label || item.key || ''),
      placeholder: String(item.placeholder || ''),
    })),
);

const secretFields = computed(() =>
  (props.schema ?? [])
    .filter((item) => Boolean(item.secret) && String(item.type || '') !== 'notice')
    .map((item) => ({
      key: String(item.key || ''),
      label: String(item.title || item.label || item.key || ''),
      placeholder: String(item.placeholder || ''),
    })),
);

/** 只有「还没有任何渠道实例」时才提示可以回填，避免误操作覆盖 */
const showBackfill = computed(
  () => channels.value.length > 0 && channels.value.every((item) => item.is_default_config),
);

function isDefault(item: PaymentChannelRecord) {
  return item.channel_key === channels.value[0]?.channel_key;
}

function secretSummary(item: PaymentChannelRecord) {
  const map = item.has_secret_values || {};
  const configured = Object.entries(map)
    .filter(([, value]) => value)
    .map(([key]) => key);

  return configured.length ? configured.join(' / ') : t('plugins.channels.notConfigured');
}

function secretPlaceholder(_item: { key: string }) {
  // 留空表示不修改，避免编辑基本字段时把已存密钥清空
  return editor.isNew ? '' : t('plugins.channels.secretKeep');
}

function secretFieldHelp(_item: { key: string }) {
  return editor.isNew ? '' : t('plugins.channels.secretKeepHelp');
}

async function loadChannels() {
  if (!props.pluginId) return;
  loading.value = true;
  try {
    const response = await paymentChannelsApi.list(props.pluginId);
    channels.value = response.list || [];
  } catch (error) {
    MessagePlugin.error(t('plugins.channels.loadFailed'));
    console.error('[payment-channels] 渠道加载失败:', error);
  } finally {
    loading.value = false;
  }
}

function openEditor(item: PaymentChannelRecord | null) {
  editor.isNew = item === null || Boolean(item.is_default_config);
  editor.channelKey = item?.channel_key || '';
  editor.name = item?.name || '';
  editor.enabled = Number(item?.status ?? 1) === 1;
  editor.priority = Number(item?.priority ?? 0);
  editor.config = { ...(item?.config || {}) };
  editor.secrets = {};
  editor.visible = true;
}

async function handleSave() {
  if (!props.pluginId) return;
  if (!editor.channelKey.trim()) {
    MessagePlugin.warning(t('plugins.channels.channelKeyRequired'));
    return;
  }

  editor.saving = true;
  try {
    await paymentChannelsApi.save(props.pluginId, {
      channel_key: editor.channelKey.trim(),
      name: editor.name.trim() || undefined,
      status: editor.enabled ? 1 : 0,
      priority: editor.priority,
      config: { ...editor.config, enabled: editor.enabled },
      secrets: editor.secrets,
    });
    MessagePlugin.success(t('plugins.channels.saved'));
    editor.visible = false;
    await loadChannels();
    emit('saved');
  } catch (error) {
    MessagePlugin.error(t('plugins.channels.saveFailed'));
    console.error('[payment-channels] 渠道保存失败:', error);
  } finally {
    editor.saving = false;
  }
}

async function handleDelete(item: PaymentChannelRecord) {
  if (!props.pluginId) return;
  try {
    await paymentChannelsApi.remove(props.pluginId, item.channel_key);
    MessagePlugin.success(t('plugins.channels.deleted'));
    await loadChannels();
    emit('saved');
  } catch (error) {
    MessagePlugin.error(t('plugins.channels.deleteFailed'));
    console.error('[payment-channels] 渠道删除失败:', error);
  }
}

async function handleBackfill() {
  if (!props.pluginId) return;
  backfilling.value = true;
  try {
    await paymentChannelsApi.backfill(props.pluginId);
    MessagePlugin.success(t('plugins.channels.backfilled'));
    await loadChannels();
    emit('saved');
  } catch (error) {
    MessagePlugin.error(t('plugins.channels.backfillFailed'));
    console.error('[payment-channels] 回填失败:', error);
  } finally {
    backfilling.value = false;
  }
}

watch(
  () => props.visible,
  (value) => {
    if (value) loadChannels();
  },
);
</script>
