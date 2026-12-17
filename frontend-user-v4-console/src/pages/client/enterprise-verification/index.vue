<template>
  <section class="record-page client-enterprise-verification">
    <t-card class="record-card" :bordered="false" :loading="loading">
      <div class="enterprise-head">
        <h2 class="enterprise-head__title">{{ $t('client.enterprise.title') }}</h2>
        <p class="enterprise-head__desc">{{ $t('client.enterprise.desc') }}</p>
      </div>

      <!-- 已通过 -->
      <t-alert v-if="isEnterprise" theme="success" :message="$t('client.enterprise.approvedTip')" />

      <!-- 审核中 -->
      <t-alert v-else-if="status === 'pending'" theme="warning" :message="$t('client.enterprise.pendingTip')" />

      <!-- 被驳回 -->
      <t-alert
        v-else-if="status === 'rejected'"
        theme="error"
        :message="$t('client.enterprise.rejectedTip', { reason: rejectReason })"
      />

      <!-- 表单：未认证 / 被驳回可重新提交 -->
      <t-form v-if="!isEnterprise && status !== 'pending'" label-align="top" class="enterprise-form">
        <t-form-item :label="$t('client.enterprise.fieldCompanyName')" required>
          <t-input v-model="form.company_name" :placeholder="$t('client.enterprise.fieldCompanyNamePlaceholder')" />
        </t-form-item>

        <t-form-item :label="$t('client.enterprise.fieldCreditCode')" required>
          <t-input
            v-model="form.credit_code"
            :placeholder="$t('client.enterprise.fieldCreditCodePlaceholder')"
            :maxlength="18"
          />
        </t-form-item>

        <t-form-item :label="$t('client.enterprise.fieldLegalPerson')" required>
          <t-input v-model="form.legal_person" :placeholder="$t('client.enterprise.fieldLegalPersonPlaceholder')" />
        </t-form-item>

        <t-form-item :label="$t('client.enterprise.fieldLegalPersonId')" required>
          <t-input
            v-model="form.legal_person_id"
            :placeholder="$t('client.enterprise.fieldLegalPersonIdPlaceholder')"
            :maxlength="18"
          />
        </t-form-item>

        <t-form-item :label="$t('client.enterprise.fieldContactName')">
          <t-input v-model="form.contact_name" />
        </t-form-item>

        <t-form-item :label="$t('client.enterprise.fieldContactPhone')">
          <t-input v-model="form.contact_phone" />
        </t-form-item>

        <t-form-item>
          <t-button theme="primary" :loading="submitting" @click="submit">
            {{ $t('client.enterprise.submitAction') }}
          </t-button>
        </t-form-item>
      </t-form>
    </t-card>
  </section>
</template>
<script setup lang="ts">
import './index.less';
import '../record-page.less';

import { MessagePlugin } from 'tdesign-vue-next';
import { onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';

import clientApi from '@/api/client';

defineOptions({ name: 'ClientEnterpriseVerification' });

const { t } = useI18n();

const loading = ref(false);
const submitting = ref(false);
const isEnterprise = ref(false);
const status = ref('');
const rejectReason = ref('');

const form = reactive({
  company_name: '',
  credit_code: '',
  legal_person: '',
  legal_person_id: '',
  contact_name: '',
  contact_phone: '',
});

async function load(): Promise<void> {
  loading.value = true;
  try {
    const response = await clientApi.enterpriseVerificationCurrent();
    isEnterprise.value = Boolean(response.data?.is_enterprise);

    const record = response.data?.record as Record<string, unknown> | null | undefined;
    status.value = String(record?.status ?? '');
    rejectReason.value = String(record?.reject_reason ?? '');

    // 回填已提交的资料，用户不用重填一遍
    if (record) {
      form.company_name = String(record.company_name ?? '');
      form.credit_code = String(record.credit_code ?? '');
      form.legal_person = String(record.legal_person ?? '');
      form.contact_name = String(record.contact_name ?? '');
      form.contact_phone = String(record.contact_phone ?? '');
    }
  } catch {
    // 拦截器已提示
  } finally {
    loading.value = false;
  }
}

async function submit(): Promise<void> {
  if (!form.company_name.trim()) {
    MessagePlugin.warning(t('client.enterprise.fieldCompanyNamePlaceholder'));
    return;
  }
  if (!/^[0-9A-HJ-NPQRTUWXY]{18}$/i.test(form.credit_code.trim())) {
    MessagePlugin.warning(t('client.enterprise.fieldCreditCodePlaceholder'));
    return;
  }
  if (!form.legal_person.trim()) {
    MessagePlugin.warning(t('client.enterprise.fieldLegalPersonPlaceholder'));
    return;
  }
  if (!/^(?:\d{15}|\d{17}[\dX])$/i.test(form.legal_person_id.trim())) {
    MessagePlugin.warning(t('client.enterprise.fieldLegalPersonIdPlaceholder'));
    return;
  }

  submitting.value = true;
  try {
    await clientApi.submitEnterpriseVerification({ ...form });
    MessagePlugin.success(t('client.enterprise.submitSuccess'));
    await load();
  } catch {
    // 拦截器已提示
  } finally {
    submitting.value = false;
  }
}

onMounted(load);
</script>
