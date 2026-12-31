<template>
  <a-modal
    v-model:visible="visible"
    :title="t('profile.passkeyName')"
    width="min(34rem, calc(100vw - 2rem))"
    :footer="false"
    @cancel="handleClose"
  >
    <p class="passkey-dialog__intro">{{ t('profile.passkeyDialogIntro') }}</p>

    <a-alert v-if="!supported" type="warning" :content="t('profile.passkeyUnsupported')" />
    <a-alert v-else-if="!platformAvailable" type="info" :content="t('profile.passkeySecurityKeyHint')" />

    <a-spin :loading="loading" style="display: block">
      <div v-if="items.length" class="passkey-dialog__list">
        <div v-for="item in items" :key="item.id" class="passkey-dialog__item">
          <div class="passkey-dialog__info">
            <div class="passkey-dialog__label">{{ item.label || t('profile.passkeyUnnamed') }}</div>
            <div class="passkey-dialog__meta">
              {{ t('profile.passkeyCreatedAt') }} {{ formatTime(item.created_at) }}
              <template v-if="item.last_used_at">
                · {{ t('profile.passkeyLastUsedAt') }} {{ formatTime(item.last_used_at) }}
              </template>
            </div>
          </div>
          <a-popconfirm :content="t('profile.passkeyDeleteConfirm')" @ok="remove(item.id)">
            <a-button type="text" status="danger" size="small" :loading="deletingId === item.id">
              {{ t('profile.passkeyDelete') }}
            </a-button>
          </a-popconfirm>
        </div>
      </div>
      <div v-else class="passkey-dialog__empty">{{ t('profile.passkeyEmpty') }}</div>
    </a-spin>

    <div class="passkey-dialog__actions">
      <a-button type="primary" :loading="registering" :disabled="!supported" @click="add">
        {{ t('profile.passkeyAdd') }}
      </a-button>
      <a-button type="outline" @click="handleClose">{{ t('common.cancel') }}</a-button>
    </div>
  </a-modal>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import { computed, onMounted, ref, watch } from 'vue';

import type { ClientPasskeyCredential } from '@/api/auth';
import { clientPasskeyApi } from '@/api/auth';
import { t } from '@/locales';
import { toUserMessage } from '@/utils/userMessage';
import {
  bufferToBase64Url,
  classifyWebAuthnFailure,
  hasPlatformAuthenticator,
  isWebAuthnSupported,
  prepareCreationOptions,
} from '@/utils/webauthn';

const props = defineProps<{ visible: boolean }>();
const emit = defineEmits<{ (event: 'update:visible', value: boolean): void; (event: 'changed'): void }>();

const visible = computed({
  get: () => props.visible,
  set: (value: boolean) => emit('update:visible', value),
});

const items = ref<ClientPasskeyCredential[]>([]);
const loading = ref(false);
const registering = ref(false);
const deletingId = ref<number | null>(null);
const supported = isWebAuthnSupported();
const platformAvailable = ref(false);

function formatTime(value: string | null): string {
  if (!value) return '-';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

async function load() {
  loading.value = true;
  try {
    const response = await clientPasskeyApi.list();
    items.value = Array.isArray(response?.data?.items) ? response.data.items : [];
  } catch (error) {
    Message.error(toUserMessage(error, t('profile.passkeyLoadFailed')));
  } finally {
    loading.value = false;
  }
}

async function add() {
  if (!supported) return;

  registering.value = true;
  try {
    const response = await clientPasskeyApi.registerOptions();
    const challenge = response?.data;
    if (!challenge?.publicKey) {
      Message.error(t('profile.passkeyAddFailed'));
      return;
    }

    const credential = (await navigator.credentials.create({
      publicKey: prepareCreationOptions(challenge.publicKey as never),
    })) as PublicKeyCredential | null;

    if (!credential) {
      Message.warning(t('profile.passkeyCancelled'));
      return;
    }

    const attestation = credential.response as AuthenticatorAttestationResponse;
    const transports = typeof attestation.getTransports === 'function' ? attestation.getTransports() : [];

    await clientPasskeyApi.register({
      challenge_token: challenge.challenge_token,
      client_data_json: bufferToBase64Url(attestation.clientDataJSON),
      attestation_object: bufferToBase64Url(attestation.attestationObject),
      transports,
    });

    Message.success(t('profile.passkeyAddSuccess'));
    await load();
    emit('changed');
  } catch (error: unknown) {
    const failure = classifyWebAuthnFailure(error);
    Message.error(
      failure === 'unknown'
        ? toUserMessage(error, t('profile.passkeyAddFailed'))
        : t(`profile.passkeyError.${failure}`),
    );
  } finally {
    registering.value = false;
  }
}

async function remove(id: number) {
  deletingId.value = id;
  try {
    await clientPasskeyApi.remove(id);
    Message.success(t('profile.passkeyDeleteSuccess'));
    await load();
    emit('changed');
  } catch (error) {
    Message.error(toUserMessage(error, t('profile.passkeyDeleteFailed')));
  } finally {
    deletingId.value = null;
  }
}

function resetState() {
  items.value = [];
}

function handleClose() {
  visible.value = false;
  resetState();
}

watch(
  () => props.visible,
  (next) => {
    if (next) {
      void load();
    } else {
      resetState();
    }
  },
  { immediate: true },
);

onMounted(() => {
  if (supported) {
    void hasPlatformAuthenticator().then((available) => {
      platformAvailable.value = available;
    });
  }
});
</script>
<style scoped lang="less">
.passkey-dialog__intro {
  margin: 0 0 0.75rem;
  font-size: 0.8125rem;
  line-height: 1.7;
  color: var(--color-text-2);
}

.passkey-dialog__list {
  margin-top: 0.75rem;
  border: 1px solid var(--color-border-2);
  border-radius: 0.5rem;
  overflow: hidden;
}

.passkey-dialog__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.75rem 1rem;

  & + & {
    border-top: 1px solid var(--color-border-2);
  }
}

.passkey-dialog__label {
  font-size: 0.875rem;
  color: var(--color-text-1);
}

.passkey-dialog__meta {
  margin-top: 0.25rem;
  font-size: 0.75rem;
  color: var(--color-text-2);
}

.passkey-dialog__empty {
  margin-top: 0.75rem;
  padding: 1.25rem;
  border: 1px dashed var(--color-border-2);
  border-radius: 0.5rem;
  text-align: center;
  font-size: 0.8125rem;
  color: var(--color-text-2);
}

.passkey-dialog__actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
  margin-top: 1rem;
}
</style>
