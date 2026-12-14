<template>
  <t-drawer
    :visible="visible"
    :size="isMobile ? '100%' : '760px'"
    :header="$t('plugins.methods.title')"
    :footer="false"
    @update:visible="(value: boolean) => emit('update:visible', value)"
    @close="emit('close')"
  >
    <div class="payment-methods">
      <t-alert theme="info" :message="$t('plugins.methods.intro')" />

      <div class="method-toolbar">
        <span class="method-count">{{ $t('plugins.methods.count', { count: methods.length }) }}</span>
        <t-space size="small">
          <t-button v-if="canManage" variant="outline" size="small" :loading="initializing" @click="handleInitDefaults">
            {{ $t('plugins.methods.initDefaults') }}
          </t-button>
          <t-button v-if="canManage" theme="primary" size="small" @click="openEditor(null)">
            {{ $t('plugins.methods.add') }}
          </t-button>
        </t-space>
      </div>

      <t-table
        row-key="id"
        :data="methods"
        :columns="columns"
        :loading="loading"
        :pagination="null"
        :empty="$t('plugins.methods.empty')"
        hover
        table-layout="fixed"
      >
        <template #icon="{ row }">
          <span class="method-icon" :class="iconTone(row.icon)">
            <!-- 图标地址是注入面：只允许 http(s)，并且只走 <img>，绝不 v-html -->
            <img v-if="isHttpIcon(row.icon)" :src="row.icon" :alt="row.display_name" />
            <component :is="iconComponent(row.icon)" v-else />
          </span>
        </template>
        <template #display_name="{ row }">
          <div class="method-name-cell">
            <strong>{{ row.display_name }}</strong>
            <span>{{ row.description || $t('plugins.methods.noDescription') }}</span>
          </div>
        </template>
        <template #method_key="{ row }">
          <code class="method-key">{{ row.method_key }}</code>
        </template>
        <template #enabled="{ row }">
          <t-switch
            :value="Boolean(row.enabled)"
            :disabled="!canManage || savingRow === row.id"
            @change="(value) => toggleEnabled(row, Boolean(value))"
          />
        </template>
        <template #actions="{ row }">
          <t-space size="small">
            <t-button v-if="canManage" variant="text" theme="primary" size="small" @click="openEditor(row)">
              {{ $t('plugins.index.edit') }}
            </t-button>
            <t-popconfirm
              v-if="canManage"
              :content="$t('plugins.methods.deleteConfirm', { name: row.display_name })"
              :confirm-btn="$t('plugins.methods.confirmDelete')"
              @confirm="handleDelete(row)"
            >
              <t-button variant="text" theme="danger" size="small">
                {{ $t('plugins.index.delete') }}
              </t-button>
            </t-popconfirm>
          </t-space>
        </template>
      </t-table>
    </div>

    <t-dialog
      v-model:visible="editor.visible"
      :header="editor.id ? $t('plugins.methods.edit') : $t('plugins.methods.add')"
      width="560px"
      :confirm-btn="$t('plugins.methods.save')"
      :confirm-loading="editor.saving"
      @confirm="handleSave"
    >
      <t-form label-align="top" class="method-form">
        <t-form-item :label="$t('plugins.methods.methodKey')" :help="$t('plugins.methods.methodKeyHelp')">
          <t-input v-model="editor.methodKey" :disabled="Boolean(editor.id)" placeholder="alipay / wxpay" />
        </t-form-item>
        <t-form-item :label="$t('plugins.methods.displayName')">
          <t-input v-model="editor.displayName" :placeholder="$t('plugins.methods.displayNamePlaceholder')" />
        </t-form-item>
        <t-form-item :label="$t('plugins.methods.description')" :help="$t('plugins.methods.descriptionHelp')">
          <t-input v-model="editor.description" :placeholder="$t('plugins.methods.descriptionPlaceholder')" />
        </t-form-item>
        <t-form-item :label="$t('plugins.methods.icon')" :help="$t('plugins.methods.iconHelp')">
          <t-input v-model="editor.icon" placeholder="alipay / unionpay / card / https://…" />
        </t-form-item>
        <t-form-item :label="$t('common.status')">
          <t-switch v-model="editor.enabled" />
        </t-form-item>
        <t-form-item :label="$t('plugins.methods.sortOrder')" :help="$t('plugins.methods.sortOrderHelp')">
          <t-input-number v-model="editor.sortOrder" :min="0" :max="65535" />
        </t-form-item>
      </t-form>
    </t-dialog>
  </t-drawer>
</template>
<script setup lang="ts">
import './payment-methods.less';

import { CreditcardIcon, LogoAlipayFilledIcon, LogoWechatpayFilledIcon } from 'tdesign-icons-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, reactive, ref, watch } from 'vue';

import type { PaymentMethodRecord } from '@/api/admin/plugins';
import { paymentMethodsApi } from '@/api/admin/plugins';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';

defineOptions({ name: 'PaymentMethodsDrawer' });

const props = defineProps<{
  visible: boolean;
  canManage?: boolean;
}>();

const emit = defineEmits<{
  (_event: 'update:visible', _value: boolean): void;
  (_event: 'close'): void;
  (_event: 'saved'): void;
}>();

const canManage = computed(() => props.canManage !== false);
const isMobile = useMediaQuery('(max-width: 768px)');
const loading = ref(false);
const initializing = ref(false);
const savingRow = ref<number | null>(null);
const methods = ref<PaymentMethodRecord[]>([]);

const editor = reactive({
  visible: false,
  saving: false,
  id: null as number | null,
  methodKey: '',
  displayName: '',
  description: '',
  icon: '',
  enabled: true,
  sortOrder: 0,
});

const columns = computed(() => [
  { colKey: 'icon', title: t('plugins.methods.icon'), width: 76 },
  { colKey: 'display_name', title: t('plugins.methods.displayName'), minWidth: 180 },
  { colKey: 'method_key', title: t('plugins.methods.methodKey'), minWidth: 120 },
  { colKey: 'enabled', title: t('plugins.methods.enabled'), width: 96 },
  { colKey: 'sort_order', title: t('plugins.methods.sortOrder'), width: 88 },
  { colKey: 'actions', title: t('plugins.methods.actions'), width: 140 },
]);

function isHttpIcon(icon?: string) {
  return /^https?:\/\//i.test(String(icon || '').trim());
}

function iconComponent(icon?: string) {
  switch (String(icon || '').trim()) {
    case 'alipay':
      return LogoAlipayFilledIcon;
    case 'wxpay':
      return LogoWechatpayFilledIcon;
    default:
      return CreditcardIcon;
  }
}

/** 支付宝/微信品牌图标用官方品牌色，其余令牌与图片地址保持默认色 */
function iconTone(icon?: string) {
  const token = String(icon || '').trim();
  if (token === 'alipay') return 'method-icon--alipay';
  if (token === 'wxpay') return 'method-icon--wxpay';
  return '';
}

async function loadMethods() {
  loading.value = true;
  try {
    const response = await paymentMethodsApi.list();
    methods.value = response.list || [];
  } catch (error) {
    MessagePlugin.error(t('plugins.methods.loadFailed'));
    console.error('[payment-methods] 支付方式加载失败:', error);
  } finally {
    loading.value = false;
  }
}

function openEditor(item: PaymentMethodRecord | null) {
  editor.id = item ? Number(item.id) : null;
  editor.methodKey = item?.method_key || '';
  editor.displayName = item?.display_name || '';
  editor.description = item?.description || '';
  editor.icon = item?.icon || '';
  editor.enabled = item ? Boolean(item.enabled) : true;
  editor.sortOrder = Number(item?.sort_order ?? 0);
  editor.visible = true;
}

async function handleSave() {
  if (!editor.methodKey.trim()) {
    MessagePlugin.warning(t('plugins.methods.methodKeyRequired'));
    return;
  }
  if (!editor.displayName.trim()) {
    MessagePlugin.warning(t('plugins.methods.displayNameRequired'));
    return;
  }

  editor.saving = true;
  try {
    await paymentMethodsApi.save(
      {
        method_key: editor.methodKey.trim(),
        display_name: editor.displayName.trim(),
        icon: editor.icon.trim(),
        description: editor.description.trim(),
        enabled: editor.enabled,
        sort_order: editor.sortOrder,
      },
      editor.id,
    );
    MessagePlugin.success(t('plugins.methods.saved'));
    editor.visible = false;
    await loadMethods();
    emit('saved');
  } catch (error) {
    MessagePlugin.error(t('plugins.methods.saveFailed'));
    console.error('[payment-methods] 支付方式保存失败:', error);
  } finally {
    editor.saving = false;
  }
}

async function toggleEnabled(item: PaymentMethodRecord, value: boolean) {
  savingRow.value = Number(item.id);
  try {
    await paymentMethodsApi.save(
      {
        method_key: item.method_key,
        display_name: item.display_name,
        icon: item.icon || '',
        description: item.description || '',
        enabled: value,
        sort_order: Number(item.sort_order ?? 0),
      },
      item.id,
    );
    item.enabled = value;
    MessagePlugin.success(t('plugins.methods.saved'));
    emit('saved');
  } catch (error) {
    MessagePlugin.error(t('plugins.methods.saveFailed'));
    console.error('[payment-methods] 支付方式启停失败:', error);
  } finally {
    savingRow.value = null;
  }
}

async function handleDelete(item: PaymentMethodRecord) {
  try {
    await paymentMethodsApi.remove(item.id);
    MessagePlugin.success(t('plugins.methods.deleted'));
    await loadMethods();
    emit('saved');
  } catch (error) {
    MessagePlugin.error(t('plugins.methods.deleteFailed'));
    console.error('[payment-methods] 支付方式删除失败:', error);
  }
}

async function handleInitDefaults() {
  initializing.value = true;
  try {
    const response = await paymentMethodsApi.initDefaults();
    methods.value = response.list || [];
    MessagePlugin.success(t('plugins.methods.initDone'));
    emit('saved');
  } catch (error) {
    MessagePlugin.error(t('plugins.methods.initFailed'));
    console.error('[payment-methods] 初始化默认支付方式失败:', error);
  } finally {
    initializing.value = false;
  }
}

watch(
  () => props.visible,
  (value) => {
    if (value) loadMethods();
  },
);
</script>
