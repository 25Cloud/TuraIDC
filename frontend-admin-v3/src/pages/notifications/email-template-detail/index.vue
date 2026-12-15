<template>
  <div class="email-template-detail-page">
    <div class="template-toolbar">
      <div class="template-toolbar__left">
        <!-- 文字按钮直接压在页面底色 #ebeef2 上只有 4.46:1（品牌色 #165dff 对白底 5.19），
             改成 outline：白底描边按钮，与右侧两个操作按钮同款，也顺手修掉对比度。 -->
        <t-button theme="primary" variant="outline" @click="goBack">
          <template #icon><chevron-left-icon /></template>
          {{ $t('notifications.emailTemplate.backToList') }}
        </t-button>
        <div v-if="templateDefinition" class="template-title">
          <h2>{{ templateDefinition.name }}</h2>
          <span
            >{{
              templateDefinition.channel === 'sms' ? $t('notifications.templateSms') : $t('notifications.templateEmail')
            }}
            · {{ templateDefinition.code }} ·
            {{ templateDefinition.isEnabled ? $t('notifications.enabled') : $t('notifications.disabled') }}</span
          >
        </div>
      </div>
      <t-space>
        <t-button variant="outline" :disabled="!templateDefinition" @click="openTestSendDialog">{{
          $t('notifications.testSend')
        }}</t-button>
        <t-button variant="outline" :disabled="!templateDefinition" @click="resetCurrentTemplate">{{
          $t('notifications.emailTemplate.resetDefault')
        }}</t-button>
        <t-button theme="primary" :loading="saving" :disabled="!templateDefinition" @click="saveCurrentTemplate">{{
          $t('notifications.emailTemplate.saveTemplate')
        }}</t-button>
      </t-space>
    </div>

    <template v-if="templateDefinition">
      <t-card :bordered="false" :loading="loading">
        <template #title>{{ $t('notifications.emailTemplate.availableVariables') }}</template>
        <div class="token-list">
          <t-tag v-for="variable in templateDefinition.variables" :key="variable" variant="light">{{ variable }}</t-tag>
        </div>
        <div class="preview-params">
          <article v-for="variable in templateDefinition.variables" :key="`${variable}-sample`">
            <span>{{ variable }}</span>
            <strong>{{ getPreviewValue(variable) }}</strong>
          </article>
        </div>
      </t-card>

      <t-card :bordered="false" :loading="loading">
        <!-- 标签一行、说明一行、控件一行：主题与正文预览各自独占整行，不与开关挤在一起 -->
        <div class="template-form">
          <div class="admin-field admin-field--switch">
            <span class="admin-field__label">{{ $t('notifications.emailTemplate.sendStatus') }}</span>
            <div class="admin-field__control">
              <t-switch
                v-model="templateDefinition.isEnabled"
                :custom-value="[true, false]"
                :label="[$t('notifications.enabled'), $t('notifications.disabled')]"
              />
            </div>
          </div>
          <div v-if="templateDefinition.channel === 'email'" class="admin-field">
            <span class="admin-field__label">{{ $t('notifications.emailTemplate.emailSubject') }}</span>
            <div class="admin-field__control">
              <t-input
                v-model="templateDefinition.subject"
                :placeholder="$t('notifications.emailTemplate.emailSubjectPlaceholder')"
              />
            </div>
          </div>
          <div v-if="templateDefinition.channel === 'sms'" class="admin-field">
            <span class="admin-field__label">{{ $t('notifications.emailTemplate.providerTemplateId') }}</span>
            <div class="admin-field__control admin-field__control--medium">
              <t-input
                v-model="templateDefinition.providerTemplateId"
                :placeholder="$t('notifications.emailTemplate.providerTemplatePlaceholder')"
              />
            </div>
          </div>
          <!-- 主题预览紧跟主题字段：改一个变量就能当场看到渲染结果 -->
          <div v-if="templateDefinition.channel === 'email'" class="subject-preview admin-field--full">
            <span>{{ $t('notifications.emailTemplate.subjectPreview') }}</span>
            <strong>{{ renderPreviewSubject(templateDefinition) }}</strong>
          </div>

          <div class="editor-grid admin-field--full">
            <div class="editor-stack">
              <section class="editor-pane">
                <div class="pane-header">
                  <strong>{{
                    templateDefinition.channel === 'sms'
                      ? $t('notifications.emailTemplate.smsBody')
                      : $t('notifications.emailTemplate.htmlBody')
                  }}</strong>
                  <span>{{
                    templateDefinition.channel === 'sms'
                      ? $t('notifications.emailTemplate.smsBodyHint')
                      : $t('notifications.emailTemplate.htmlBodyHint')
                  }}</span>
                </div>
                <t-textarea
                  v-model="templateDefinition.content"
                  class="template-code-input"
                  :placeholder="
                    templateDefinition.channel === 'sms'
                      ? $t('notifications.emailTemplate.smsBodyPlaceholder')
                      : $t('notifications.emailTemplate.htmlBodyPlaceholder')
                  "
                  :autosize="{ minRows: templateDefinition.channel === 'sms' ? 18 : 14, maxRows: 26 }"
                />
              </section>
            </div>

            <section class="preview-pane">
              <div class="pane-header">
                <strong>{{ $t('notifications.emailTemplate.livePreview') }}</strong>
                <span>{{
                  templateDefinition.channel === 'sms'
                    ? $t('notifications.emailTemplate.smsContent')
                    : $t('notifications.emailTemplate.renderAsSent')
                }}</span>
              </div>
              <iframe
                v-if="templateDefinition.channel === 'email'"
                class="preview-frame"
                :srcdoc="buildPreviewDocument(templateDefinition)"
                sandbox="allow-same-origin"
                :title="$t('notifications.emailTemplate.emailPreviewTitle')"
              />
              <div v-else class="sms-preview">
                <p>{{ renderPreviewSmsContent(templateDefinition) }}</p>
              </div>
            </section>
          </div>
        </div>
      </t-card>
    </template>

    <t-card v-else :bordered="false">
      <t-empty
        :title="$t('notifications.emailTemplate.templateNotFound')"
        :description="$t('notifications.emailTemplate.templateNotFoundHint')"
      >
        <t-button theme="primary" @click="goBack">{{ $t('notifications.emailTemplate.backToTemplateList') }}</t-button>
      </t-empty>
    </t-card>

    <t-dialog
      v-model:visible="testSendVisible"
      :header="testSendDialogTitle"
      width="560px"
      :confirm-btn="{ content: $t('notifications.confirmSend'), loading: testSending }"
      @confirm="submitTestSend"
    >
      <div class="template-test-dialog">
        <div v-if="templateDefinition" class="template-test-target">
          <strong>{{ templateDefinition.name }}</strong>
          <span
            >{{
              templateDefinition.channel === 'sms' ? $t('notifications.templateSms') : $t('notifications.templateEmail')
            }}
            · {{ templateDefinition.code }}</span
          >
        </div>
        <div class="admin-field">
          <span class="admin-field__label">{{
            templateChannel === 'sms' ? $t('notifications.recipientPhone') : $t('notifications.recipientEmail')
          }}</span>
          <div class="admin-field__control">
            <t-input
              v-model="testSendRecipient"
              :placeholder="testSendPlaceholder"
              clearable
              :type="templateChannel === 'sms' ? 'tel' : 'text'"
              @input="testSendResult = null"
            />
          </div>
        </div>

        <div
          v-if="testSendResult"
          class="template-test-feedback"
          :class="`template-test-feedback--${testSendResult.status}`"
        >
          <strong>{{ testSendSummaryText }}</strong>
          <span>{{
            $t('notifications.successFailed', {
              success: testSendResult.success_count,
              failed: testSendResult.failed_count,
            })
          }}</span>
        </div>
        <div v-if="testSendResult?.results?.length" class="template-test-results">
          <div
            v-for="item in testSendResult.results"
            :key="`${item.recipient}:${item.status}`"
            class="template-test-result-row"
          >
            <span>{{ item.recipient }}</span>
            <t-tag :theme="item.status === 'success' ? 'success' : 'danger'" variant="light">
              {{ item.status === 'success' ? $t('notifications.success') : $t('notifications.failed') }}
            </t-tag>
            <small v-if="item.error">{{ item.error }}</small>
          </div>
        </div>
      </div>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import { ChevronLeftIcon } from 'tdesign-icons-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, ref } from 'vue';

import { useListInvalidation } from '@/store';

const listInvalidation = useListInvalidation();
import { useRoute, useRouter } from 'vue-router';

import { adminApi } from '@/api/admin';
import { t } from '@/locales';
import { resolveApiAssetUrl } from '@/utils/apiAssetUrl';

interface NotificationTemplateSource {
  code: string;
  name: string;
  channel: 'email' | 'sms';
  audience?: string;
  variables: string[];
  subject?: string;
  content?: string;
  provider_template_id?: string;
  is_enabled?: unknown;
  setting_keys?: Record<string, string>;
}

interface NotificationTemplate extends NotificationTemplateSource {
  subject: string;
  content: string;
  providerTemplateId: string;
  isEnabled: boolean;
  defaultSubject: string;
  defaultContent: string;
  defaultProviderTemplateId: string;
  defaultIsEnabled: boolean;
}

interface TestSendResult {
  status: string;
  success_count: number;
  failed_count: number;
  results?: Array<{ recipient: string; status: string; error?: string }>;
}

type PreviewParams = Record<string, string>;
type SettingsMap = Record<string, unknown>;

const route = useRoute();
const router = useRouter();
const loading = ref(false);
const saving = ref(false);
const testSendVisible = ref(false);
const testSending = ref(false);
const testSendRecipient = ref('');
const testSendResult = ref<TestSendResult | null>(null);
const DEFAULT_SITE_NAME = '图拉云';
const DEFAULT_SITE_LOGO = '/branding/logo.png';
const siteName = ref(DEFAULT_SITE_NAME);
const siteLogo = ref(DEFAULT_SITE_LOGO);
const templateDefinitions = ref<NotificationTemplate[]>([]);

const templateCode = computed(() => String(route.params.code || '').trim());
const templateChannel = computed(() => (route.path.includes('/sms-templates/') ? 'sms' : 'email'));
const templateDefinition = computed(() => templateDefinitions.value.find((item) => item.code === templateCode.value));
const currentTab = computed(() => {
  if (route.query.tab === 'admin' || route.query.tab === 'user') return route.query.tab;
  return templateDefinition.value?.audience === 'admin' ? 'admin' : 'user';
});
const testSendDialogTitle = computed(() =>
  templateChannel.value === 'sms' ? t('notifications.testSendSms') : t('notifications.testSendEmail'),
);
const testSendPlaceholder = computed(() =>
  templateChannel.value === 'sms'
    ? t('notifications.smsRecipientPlaceholder')
    : t('notifications.emailRecipientPlaceholder'),
);
const testSendSummaryText = computed(() => {
  if (!testSendResult.value) return '';
  if (testSendResult.value.status === 'success') return t('notifications.testSendSuccess');
  if (testSendResult.value.status === 'partial_failed') return t('notifications.testSendPartialFailed');
  return t('notifications.testSendFailed');
});

const previewBaseParams = computed(() => ({
  site_name: siteName.value,
  site_logo: siteLogo.value,
  display_name: t('notifications.emailTemplate.preview.displayName'),
  username: 'zhangsan',
  recipient_name: t('notifications.emailTemplate.preview.recipientName'),
  email: 'demo@example.com',
  client_email: 'client@example.com',
  client_name: t('notifications.emailTemplate.preview.clientName'),
  login_at: '2026-04-01 14:30:00',
  ip: '203.0.113.25',
  device: 'Windows / Chrome',
  code: '482915',
  expire_minutes: '10',
  min: '5',
  service_name: t('notifications.emailTemplate.preview.serviceName'),
  days_left: '3',
  expires_at: '2026-04-10 23:59:59',
  billing_cycle_label: t('notifications.emailTemplate.preview.billingCycleLabel'),
  urgency_message: t('notifications.emailTemplate.preview.urgencyMessage'),
  invoice_no: 'INV202604011430004821',
  order_no: 'ORD202604011430004821',
  order_id: 'ORD202604011430004821',
  product_name: 'ecs.g9i.2c2g 2 vCPU 2G',
  product_main_ip: '203.0.113.18',
  product_username: 'administrator',
  operating_system: 'Ubuntu 22.04',
  addon_ip: '203.0.113.19',
  activated_at: '2026-04-01 14:36:00',
  hostname: 'hk-node-01',
  amount: '199.00',
  due_date: '2026-04-05',
  due_at: '2026-04-05 23:59:59',
  paid_at: '2026-04-01 10:12:33',
  refunded_at: '2026-04-02 09:10:00',
  payment_method: t('notifications.emailTemplate.preview.paymentMethod'),
  trade_no: '2026040100001001',
  notice_title: t('notifications.emailTemplate.preview.noticeTitle'),
  notice_message: t('notifications.emailTemplate.preview.noticeMessage'),
  status_label: t('notifications.emailTemplate.preview.statusLabel'),
  paid_amount: '199.00',
  order_total_fee: '199.00',
  remark: t('notifications.emailTemplate.preview.remark'),
  ticket_id: '1024',
  ticket_subject: t('notifications.emailTemplate.preview.ticketSubject'),
  ticket_created_at: '2026-04-01 14:40:00',
  ticket_closed_at: '2026-04-04 14:40:00',
  department: t('notifications.emailTemplate.preview.department'),
  priority: t('notifications.emailTemplate.preview.priority'),
  status: t('notifications.emailTemplate.preview.status'),
  message_preview: t('notifications.emailTemplate.preview.messagePreview'),
  staff_name: t('notifications.emailTemplate.preview.staffName'),
  tickets_url: '/client/tickets',
  login_tip: t('notifications.emailTemplate.preview.loginTip'),
  bind_type: t('notifications.emailTemplate.preview.bindType'),
  bind_account: '138****8000',
  registered_at: '2026-04-01 09:00:00',
  terminated_at: '2026-05-10 03:00:00',
  resumed_at: '2026-04-02 12:00:00',
  approved_at: '2026-04-03 16:00:00',
  bound_at: '2026-04-01 09:30:00',
}));

interface SettingEntry {
  key: string;
  value: unknown;
}

function normalizeSettings(response: unknown): SettingsMap {
  if (Array.isArray(response)) {
    return Object.fromEntries((response as SettingEntry[]).map((item) => [item.key, item.value]));
  }
  const list = (response as { list?: unknown })?.list;
  if (Array.isArray(list)) {
    return Object.fromEntries((list as SettingEntry[]).map((item) => [item.key, item.value]));
  }
  return response && typeof response === 'object' ? (response as SettingsMap) : {};
}

function applySettings(template: NotificationTemplateSource, settings: SettingsMap): NotificationTemplate {
  const settingKeys = template.setting_keys || {};
  const subjectKey = settingKeys.subject || `email_template_subject_${template.code}`;
  const contentKey = settingKeys.content || `${template.channel}_template_content_${template.code}`;
  const providerTemplateIdKey =
    settingKeys.provider_template_id || `sms_template_provider_template_id_${template.code}`;
  const enabledKey = settingKeys.enabled || `${template.channel}_template_enabled_${template.code}`;
  const defaultSubject = template.subject || '';
  const defaultContent = template.content || '';
  const defaultProviderTemplateId = template.provider_template_id || '';
  const defaultIsEnabled = toBooleanValue(template.is_enabled ?? true);

  return {
    ...template,
    defaultSubject,
    defaultContent,
    defaultProviderTemplateId,
    subject: settingValue(settings, subjectKey, defaultSubject),
    content: settingValue(settings, contentKey, defaultContent),
    providerTemplateId: settingValue(settings, providerTemplateIdKey, defaultProviderTemplateId),
    defaultIsEnabled,
    isEnabled: toBooleanValue(settingValue(settings, enabledKey, defaultIsEnabled)),
  };
}

async function loadSettings() {
  loading.value = true;
  try {
    const [templateResponse, response, basicResponse] = await Promise.all([
      adminApi.settings.notificationTemplates({ channel: templateChannel.value }),
      adminApi.settings.list({ group: 'notification' }),
      adminApi.settings.list({ group: 'basic' }),
    ]);
    const settings = normalizeSettings(response);
    const basicSettings = normalizeSettings(basicResponse);
    siteName.value = String(basicSettings.site_name || DEFAULT_SITE_NAME);
    siteLogo.value = resolvePreviewLogo(String(basicSettings.site_logo || DEFAULT_SITE_LOGO));
    templateDefinitions.value = (templateResponse.list || []).map((template) => applySettings(template, settings));
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('notifications.emailTemplate.loadFailed')));
  } finally {
    loading.value = false;
  }
}

async function saveCurrentTemplate() {
  if (!templateDefinition.value) return;
  saving.value = true;
  try {
    const settingKeys = templateDefinition.value.setting_keys || {};
    const settings = {
      [settingKeys.content || `${templateDefinition.value.channel}_template_content_${templateDefinition.value.code}`]:
        templateDefinition.value.content,
      [settingKeys.enabled || `${templateDefinition.value.channel}_template_enabled_${templateDefinition.value.code}`]:
        templateDefinition.value.isEnabled ? 1 : 0,
    };

    if (templateDefinition.value.channel === 'email') {
      settings[settingKeys.subject || `email_template_subject_${templateDefinition.value.code}`] =
        templateDefinition.value.subject;
    }
    if (templateDefinition.value.channel === 'sms') {
      settings[
        settingKeys.provider_template_id || `sms_template_provider_template_id_${templateDefinition.value.code}`
      ] = templateDefinition.value.providerTemplateId || '';
    }

    await adminApi.settings.save({
      group: 'notification',
      settings,
    });
    listInvalidation.invalidate('AdminNotifications');
    MessagePlugin.success(t('notifications.emailTemplate.saved'));
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('notifications.emailTemplate.saveFailed')));
  } finally {
    saving.value = false;
  }
}

function resetCurrentTemplate() {
  if (templateDefinition.value) resetTemplate(templateDefinition.value);
}

function openTestSendDialog() {
  if (!templateDefinition.value) return;

  testSendRecipient.value = '';
  testSendResult.value = null;
  testSendVisible.value = true;
}

async function submitTestSend() {
  if (!templateDefinition.value) return;

  const recipient = normalizeRecipient(testSendRecipient.value);
  if (!recipient) {
    MessagePlugin.warning(
      templateChannel.value === 'sms'
        ? t('notifications.recipientPhoneRequired')
        : t('notifications.recipientEmailRequired'),
    );
    return;
  }

  testSending.value = true;
  try {
    const result = await adminApi.settings.testNotificationTemplateSend({
      channel: templateChannel.value,
      code: templateDefinition.value.code,
      recipient,
    });
    testSendResult.value = result;

    if (result.failed_count > 0) {
      MessagePlugin.warning(
        result.status === 'partial_failed'
          ? t('notifications.testSendPartialFailed')
          : t('notifications.testSendFailed'),
      );
    } else {
      MessagePlugin.success(t('notifications.emailTemplate.testSent'));
    }
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('notifications.testSendFailed')));
  } finally {
    testSending.value = false;
  }
}

function resetTemplate(template: NotificationTemplate) {
  template.subject = template.defaultSubject || '';
  template.content = template.defaultContent;
  template.providerTemplateId = template.defaultProviderTemplateId || '';
  template.isEnabled = template.defaultIsEnabled;
}

function goBack() {
  router.push({
    path: '/admin/notifications',
    query: templateChannel.value === 'sms' ? { tab: 'sms-templates' } : { tab: currentTab.value },
  });
}

function getPreviewParams(template: NotificationTemplate): PreviewParams {
  const params: PreviewParams = { ...previewBaseParams.value };
  template.variables.forEach((key: string) => {
    if (!(key in params)) params[key] = t('notifications.emailTemplate.samplePrefix', { key });
  });
  return params;
}

function getPreviewValue(key: string) {
  if (!templateDefinition.value) return '-';
  return String(getPreviewParams(templateDefinition.value)[key] ?? '-');
}

function renderPreviewSubject(template: NotificationTemplate) {
  return renderTemplateText(template.subject, getPreviewParams(template)) || t('notifications.emailTemplate.noSubject');
}

function renderPreviewSmsContent(template: NotificationTemplate) {
  return renderTemplateText(template.content, getPreviewParams(template)) || t('notifications.emailTemplate.noSmsBody');
}

function buildPreviewDocument(template: NotificationTemplate) {
  const params = getPreviewParams(template);
  const subject = renderPreviewSubject(template);
  const content = renderTemplateContent(template.content, params);
  if (looksLikeFullHtmlDocument(content)) return content;
  return `<!doctype html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>${escapeHtml(subject)}</title></head><body>${content}</body></html>`;
}

function renderTemplateContent(template: string, params: PreviewParams) {
  if (looksLikeHtml(template))
    return renderTemplateWithResolver(template, params, (key) => escapeHtml(params[key] ?? ''), true);
  return String(renderTemplateText(template, params) || '')
    .split(/\n{2,}/)
    .map((block) => `<p>${escapeHtml(block).replace(/\n/g, '<br>')}</p>`)
    .join('');
}

function renderTemplateText(template: string, params: PreviewParams) {
  return renderTemplateWithResolver(template, params, (key) => String(params[key] ?? ''));
}

function renderTemplateWithResolver(
  template: string,
  params: PreviewParams,
  resolver: (_key: string) => string,
  htmlMode = false,
) {
  let rendered = String(template || '').replace(/\{\{#(\w+)\}\}([\s\S]*?)\{\{\/\1\}\}/g, (_match, key, content) => {
    return hasValue(params[key]) ? content : '';
  });
  rendered = rendered.replace(/\{\{\s*(\w+)\s*\}\}/g, (_match, key) => resolver(key));
  return htmlMode
    ? rendered.trim()
    : rendered
        .replace(/[ \t]+\n/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

function looksLikeHtml(template: string) {
  return /<[a-z][a-z0-9]*(?:\s|>)/i.test(String(template || '').trim());
}

function looksLikeFullHtmlDocument(template: string) {
  return /^(?:<!doctype\s+html|<html\b)/i.test(String(template || '').trim());
}

function hasValue(value: unknown) {
  return ![null, undefined, '', false].includes(value as null | undefined | string | boolean);
}

function settingValue<T>(settings: SettingsMap, key: string, fallback: T): T {
  return Object.hasOwn(settings, key) ? ((settings[key] ?? '') as T) : fallback;
}

function normalizeRecipient(value: unknown) {
  const recipient = String(value || '').trim();
  if (templateChannel.value === 'sms') return recipient.replace(/[\s-]+/g, '');
  return recipient;
}

function toBooleanValue(value: unknown) {
  if (value === true || value === 1) return true;
  return ['1', 'true', 'on', 'yes'].includes(String(value).trim().toLowerCase());
}

function resolvePreviewLogo(value: unknown) {
  const logo = String(value || '').trim() || DEFAULT_SITE_LOGO;
  const resolved = resolveApiAssetUrl(logo, import.meta.env.VITE_API_BASE_URL);
  if (/^(?:https?:)?\/\//i.test(resolved) || resolved.startsWith('data:') || resolved.startsWith('/')) return resolved;
  return `/${resolved}`;
}

function escapeHtml(value: unknown) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function errorMessage(error: unknown, fallback: string) {
  const payload = error as { response?: { data?: { message?: string } }; message?: string } | null;
  return String(payload?.response?.data?.message || payload?.message || fallback);
}

onMounted(loadSettings);
</script>
