<template>
  <section class="oauth-providers-page">
    <t-card class="oauth-providers-page__head" :bordered="false">
      <div class="oauth-providers-head">
        <div>
          <h3>{{ t('oauthProviders.title') }}</h3>
          <p>{{ t('oauthProviders.intro') }}</p>
        </div>
        <div class="oauth-providers-head__actions">
          <t-button variant="outline" @click="loadRows">{{ t('oauthProviders.refresh') }}</t-button>
          <t-button theme="primary" @click="openCreate">{{ t('oauthProviders.create') }}</t-button>
        </div>
      </div>
      <t-alert theme="info" class="oauth-providers-callback">
        <template #message>
          {{ t('oauthProviders.callbackLabel') }}
          <code class="oauth-providers-callback__url">{{ callbackUrl }}</code>
        </template>
      </t-alert>
    </t-card>

    <t-card :bordered="false" class="oauth-providers-page__table">
      <t-table row-key="id" :data="rows" :columns="columns" :loading="loading" :hover="true">
        <template #enabled="{ row }">
          <t-switch :value="row.enabled" @change="(value: unknown) => toggleEnabled(row, value === true)" />
        </template>
        <template #secret="{ row }">
          <t-tag :theme="row.has_client_secret ? 'success' : 'warning'" variant="light">
            {{ row.has_client_secret ? t('oauthProviders.secretSet') : t('oauthProviders.secretMissing') }}
          </t-tag>
        </template>
        <template #actions="{ row }">
          <t-button variant="text" theme="primary" @click="openEdit(row)">
            {{ t('oauthProviders.edit') }}
          </t-button>
          <t-popconfirm :content="t('oauthProviders.deleteConfirm')" @confirm="removeRow(row)">
            <t-button variant="text" theme="danger">{{ t('oauthProviders.delete') }}</t-button>
          </t-popconfirm>
        </template>
      </t-table>
    </t-card>

    <t-drawer
      v-model:visible="drawerVisible"
      :header="editing ? t('oauthProviders.editTitle') : t('oauthProviders.createTitle')"
      size="560px"
      :confirm-btn="{ content: t('oauthProviders.save'), loading: saving, onClick: submitForm }"
      :close-btn="true"
    >
      <t-form label-align="top" :data="form">
        <t-form-item :label="t('oauthProviders.fieldCode')" help="">
          <t-input
            v-model="form.code"
            :disabled="editing !== null"
            :placeholder="t('oauthProviders.fieldCodePlaceholder')"
            maxlength="50"
          />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldName')">
          <t-input v-model="form.name" maxlength="100" />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldDriver')">
          <t-select v-model="form.driver">
            <t-option value="github" label="GitHub" />
            <t-option value="oidc" label="OIDC" />
            <t-option value="oauth2" label="OAuth2" />
          </t-select>
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldClientId')">
          <t-input v-model="form.client_id" maxlength="255" />
        </t-form-item>
        <t-form-item
          :label="t('oauthProviders.fieldClientSecret')"
          :help="editing ? t('oauthProviders.fieldSecretHelp') : ''"
        >
          <t-input v-model="form.client_secret" type="password" maxlength="255" />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldAuthUrl')">
          <t-input v-model="form.auth_url" maxlength="500" />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldTokenUrl')">
          <t-input v-model="form.token_url" maxlength="500" />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldUserinfoUrl')">
          <t-input v-model="form.userinfo_url" maxlength="500" />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldScopes')">
          <t-input v-model="form.scopes" maxlength="255" />
        </t-form-item>
        <t-form-item v-if="form.driver === 'oidc'" :label="t('oauthProviders.fieldIssuer')">
          <t-input v-model="form.issuer" maxlength="500" />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldAutoRegister')">
          <t-switch v-model="form.auto_register" />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldEmailClaim')" :help="t('oauthProviders.fieldEmailClaimHelp')">
          <t-switch v-model="form.email_claim_enabled" />
        </t-form-item>
        <t-form-item :label="t('oauthProviders.fieldSortOrder')">
          <t-input-number v-model="form.sort_order" :min="0" :max="65535" />
        </t-form-item>
      </t-form>
    </t-drawer>
  </section>
</template>
<script setup lang="ts">
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, ref } from 'vue';

import type { OAuthProviderRecord } from '@/api/admin/oauth';
import { oauthProvidersApi } from '@/api/admin/oauth';
import { t } from '@/locales';

const rows = ref<OAuthProviderRecord[]>([]);
const callbackUrl = ref('');
const loading = ref(false);
const saving = ref(false);
const drawerVisible = ref(false);
const editing = ref<OAuthProviderRecord | null>(null);

const emptyForm = () => ({
  code: '',
  name: '',
  driver: 'oauth2',
  client_id: '',
  client_secret: '',
  auth_url: '',
  token_url: '',
  userinfo_url: '',
  scopes: 'openid profile email',
  issuer: '',
  auto_register: true,
  email_claim_enabled: false,
  sort_order: 0,
});

const form = ref(emptyForm());

const columns = computed(() => [
  { colKey: 'code', title: t('oauthProviders.columnCode'), width: 140 },
  { colKey: 'name', title: t('oauthProviders.columnName') },
  { colKey: 'driver', title: t('oauthProviders.columnDriver'), width: 110 },
  { colKey: 'enabled', title: t('oauthProviders.columnEnabled'), cell: 'enabled', width: 110 },
  { colKey: 'secret', title: t('oauthProviders.columnSecret'), cell: 'secret', width: 130 },
  { colKey: 'actions', title: t('oauthProviders.columnActions'), cell: 'actions', width: 150 },
]);

async function loadRows() {
  loading.value = true;
  try {
    const response = await oauthProvidersApi.list();
    rows.value = response.list ?? [];
    callbackUrl.value = response.callback_url ?? '';
  } finally {
    loading.value = false;
  }
}

function openCreate() {
  editing.value = null;
  form.value = emptyForm();
  drawerVisible.value = true;
}

function openEdit(row: OAuthProviderRecord) {
  editing.value = row;
  form.value = {
    code: row.code,
    name: row.name,
    driver: row.driver,
    client_id: row.client_id,
    // 编辑不回显密钥：留空表示保持原值
    client_secret: '',
    auth_url: row.auth_url,
    token_url: row.token_url,
    userinfo_url: row.userinfo_url,
    scopes: row.scopes,
    issuer: row.issuer,
    auto_register: row.auto_register,
    email_claim_enabled: row.email_claim_enabled,
    sort_order: row.sort_order,
  };
  drawerVisible.value = true;
}

async function submitForm() {
  if (saving.value) return;
  saving.value = true;

  try {
    await oauthProvidersApi.save({ ...form.value, enabled: editing.value?.enabled ?? true }, editing.value?.id ?? null);
    MessagePlugin.success(t('oauthProviders.saved'));
    drawerVisible.value = false;
    await loadRows();
  } finally {
    saving.value = false;
  }
}

async function toggleEnabled(row: OAuthProviderRecord, value: boolean) {
  await oauthProvidersApi.save(
    {
      code: row.code,
      name: row.name,
      driver: row.driver,
      client_id: row.client_id,
      auth_url: row.auth_url,
      token_url: row.token_url,
      userinfo_url: row.userinfo_url,
      scopes: row.scopes,
      issuer: row.issuer,
      auto_register: row.auto_register,
      sort_order: row.sort_order,
      enabled: value,
    },
    row.id,
  );
  row.enabled = value;
  MessagePlugin.success(t('oauthProviders.saved'));
}

async function removeRow(row: OAuthProviderRecord) {
  await oauthProvidersApi.remove(row.id);
  MessagePlugin.success(t('oauthProviders.deleted'));
  await loadRows();
}

onMounted(() => {
  void loadRows();
});
</script>
<style scoped lang="less">
.oauth-providers-page {
  padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
}

.oauth-providers-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-l);

  h3 {
    margin: 0 0 var(--td-comp-margin-xs);
    font: var(--td-font-title-medium);
  }

  p {
    margin: 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  &__actions {
    display: flex;
    gap: var(--td-comp-margin-s);
    flex-shrink: 0;
  }
}

.oauth-providers-callback {
  margin-top: var(--td-comp-margin-l);

  &__url {
    margin-left: var(--td-comp-margin-s);
    padding: 2px 6px;
    border-radius: 4px;
    background: var(--td-gray-color-1);
    font: var(--td-font-body-small);
    word-break: break-all;
  }
}

.oauth-providers-page__table {
  margin-top: var(--td-comp-margin-l);
}

.social-binding-empty {
  margin: 0;
  color: var(--td-text-color-placeholder);
  font: var(--td-font-body-small);
}
</style>
