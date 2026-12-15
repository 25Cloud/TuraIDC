<template>
  <section class="ticket-detail-page">
    <div class="ticket-detail-toolbar">
      <t-button variant="text" @click="goBack">{{ $t('client.ticketDetail.backToList') }}</t-button>
      <h1>{{ $t('client.ticketDetail.title') }}</h1>
      <t-button v-if="detail && !isClosed" theme="danger" variant="outline" :loading="closing" @click="closeTicket">
        {{ $t('client.ticketDetail.closeTicket') }}
      </t-button>
    </div>

    <loading-state :loading="loading" :text="$t('client.ticketDetail.loading')">
      <template v-if="detail">
        <div class="ticket-detail-shell">
          <aside class="ticket-meta-card">
            <div class="ticket-meta-card__head">
              <strong>{{ titleText }}</strong>
              <t-tag :theme="resolveTicketTagTheme(detail.status)" variant="light">
                {{ resolveTicketStatusLabel(detail.status) }}
              </t-tag>
            </div>
            <t-descriptions :column="1" bordered>
              <t-descriptions-item :label="$t('client.ticketDetail.user')">
                {{ userName }}
                <span class="meta-id">id: {{ detail.user?.id || detail.user_id || '--' }}</span>
              </t-descriptions-item>
              <t-descriptions-item :label="$t('client.ticketDetail.category')">{{
                resolveDepartmentLabel(detail.department)
              }}</t-descriptions-item>
              <t-descriptions-item :label="$t('client.ticketDetail.priority')">
                <t-tag :theme="resolvePriorityTheme(detail.priority)" variant="light">
                  {{ resolvePriorityLabel(detail.priority) }}
                </t-tag>
              </t-descriptions-item>
              <t-descriptions-item :label="$t('client.ticketDetail.assignee')">{{ assigneeName }}</t-descriptions-item>
              <t-descriptions-item :label="$t('client.ticketDetail.relatedService')">
                {{ detail.service?.id || detail.service_id || '--' }}
                <template v-if="detail.service?.display_name || detail.service?.product_name">
                  （{{ detail.service?.display_name || detail.service?.product_name }}）
                </template>
              </t-descriptions-item>
              <t-descriptions-item :label="$t('client.ticketDetail.createdAt')">{{
                formatTicketTime(detail.created_at)
              }}</t-descriptions-item>
              <t-descriptions-item :label="$t('client.ticketDetail.updatedAt')">{{
                formatTicketTime(detail.updated_at)
              }}</t-descriptions-item>
              <t-descriptions-item v-if="detail.close_reason_label" :label="$t('client.ticketDetail.closeReason')">
                {{ detail.close_reason_label }}
              </t-descriptions-item>
            </t-descriptions>
          </aside>

          <section class="ticket-conversation-card">
            <t-tabs v-model="activeMobileTab" class="mobile-ticket-tabs">
              <t-tab-panel value="chat" :label="$t('client.ticketDetail.chatTab')" />
              <t-tab-panel value="detail" :label="$t('client.ticketDetail.detailTab')" />
            </t-tabs>

            <div class="mobile-detail-card">
              <t-descriptions :column="1" bordered>
                <t-descriptions-item :label="$t('client.ticketDetail.category')">{{
                  resolveDepartmentLabel(detail.department)
                }}</t-descriptions-item>
                <t-descriptions-item :label="$t('client.ticketDetail.priority')">{{
                  resolvePriorityLabel(detail.priority)
                }}</t-descriptions-item>
                <t-descriptions-item :label="$t('client.ticketDetail.status')">{{
                  resolveTicketStatusLabel(detail.status)
                }}</t-descriptions-item>
                <t-descriptions-item :label="$t('client.ticketDetail.assignee')">{{
                  assigneeName
                }}</t-descriptions-item>
                <t-descriptions-item :label="$t('client.ticketDetail.relatedService')">
                  <template v-if="detail.service?.id || detail.service_id">
                    {{ detail.service?.id || detail.service_id }}
                    <template v-if="detail.service?.display_name || detail.service?.name">
                      （{{ detail.service?.display_name || detail.service?.name }}）
                    </template>
                  </template>
                  <template v-else>--</template>
                </t-descriptions-item>
                <t-descriptions-item v-if="detail.close_reason_label" :label="$t('client.ticketDetail.closeReason')">
                  {{ detail.close_reason_label }}
                </t-descriptions-item>
              </t-descriptions>
              <t-button v-if="!isClosed" theme="danger" variant="outline" block :loading="closing" @click="closeTicket">
                {{ $t('client.ticketDetail.closeTicket') }}
              </t-button>
            </div>

            <div class="ticket-chat-panel">
              <div class="message-list">
                <article v-if="detail.content" class="message-item message-item--user">
                  <div class="message-meta">
                    <span>{{ detail.user?.display_name || $t('client.ticketDetail.me') }}</span>
                    <span>{{ formatTicketTime(detail.created_at) }}</span>
                  </div>
                  <div class="message-bubble">
                    <!-- eslint-disable-next-line vue/no-v-html -- 内容已过 sanitizeRenderedHtml 白名单净化 -->
                    <div v-if="initialRich.isHtml" class="message-rich" v-html="initialRich.html"></div>
                    <p v-else>{{ initialRich.text }}</p>
                    <div v-if="parseAttachments(detail).length" class="message-attachments">
                      <button
                        v-for="attachment in parseAttachments(detail)"
                        :key="attachment.id"
                        type="button"
                        class="message-attachment"
                        @click="previewAttachment(attachment)"
                      >
                        <img :src="attachment.url" :alt="$t('client.ticketDetail.attachmentAlt')" />
                      </button>
                    </div>
                  </div>
                </article>

                <article
                  v-for="reply in detail.replies || []"
                  :key="reply.id"
                  class="message-item"
                  :class="reply.is_staff ? 'message-item--staff' : 'message-item--user'"
                >
                  <div class="message-meta">
                    <span>{{
                      reply.sender_name ||
                      (reply.is_staff ? $t('client.ticketDetail.supportAgent') : $t('client.ticketDetail.me'))
                    }}</span>
                    <t-tag size="small" :theme="reply.is_staff ? 'primary' : 'success'" variant="light">
                      {{ reply.is_staff ? $t('client.ticketDetail.adminRole') : $t('client.ticketDetail.userRole') }}
                      #{{ reply.user_id }}
                    </t-tag>
                    <span>{{ formatTicketTime(reply.created_at) }}</span>
                  </div>
                  <div class="message-bubble">
                    <p v-if="reply.recalled" class="message-recalled">{{ $t('client.ticketDetail.recalled') }}</p>
                    <template v-else>
                      <blockquote v-if="reply.quote">
                        {{ reply.quote.sender_name }}：{{
                          reply.quote.recalled ? $t('client.ticketDetail.recalled') : reply.quote.content
                        }}
                      </blockquote>
                      <!-- eslint-disable-next-line vue/no-v-html -- 内容已过 sanitizeRenderedHtml 白名单净化 -->
                      <div v-if="replyRich(reply).isHtml" class="message-rich" v-html="replyRich(reply).html"></div>
                      <p v-else>{{ replyRich(reply).text || $t('client.ticketDetail.noContent') }}</p>
                      <div v-if="parseAttachments(reply).length" class="message-attachments">
                        <button
                          v-for="attachment in parseAttachments(reply)"
                          :key="attachment.id"
                          type="button"
                          class="message-attachment"
                          @click="previewAttachment(attachment)"
                        >
                          <img :src="attachment.url" :alt="$t('client.ticketDetail.attachmentAlt')" />
                        </button>
                      </div>
                    </template>
                  </div>
                  <div class="message-actions">
                    <t-button
                      v-if="canRecall(reply)"
                      size="small"
                      theme="danger"
                      variant="text"
                      :loading="recalling"
                      @click="recallReply(reply)"
                    >
                      {{ $t('client.ticketDetail.recall') }}
                    </t-button>
                  </div>
                </article>
              </div>

              <section v-if="!isClosed" class="reply-composer">
                <div v-if="replyAttachments.length" class="reply-attachments">
                  <button
                    v-for="(file, index) in replyAttachments"
                    :key="file.id || file.path || index"
                    type="button"
                    class="reply-attachment"
                    @click="previewAttachment(file)"
                  >
                    <img :src="file.url || file.path" :alt="$t('client.ticketDetail.attachmentAlt')" />
                    <span @click.stop="removeReplyAttachment(index)">{{ $t('client.ticketDetail.remove') }}</span>
                  </button>
                </div>
                <div class="reply-composer__bar">
                  <label class="composer-upload-trigger">
                    <input type="file" accept=".jpg,.jpeg,.png,.webp" multiple @change="handleReplyUpload" />
                    <span><add-icon /></span>
                  </label>
                  <t-textarea
                    v-model="replyContent"
                    class="reply-textarea"
                    :autosize="{ minRows: 1, maxRows: 4 }"
                    maxlength="5000"
                    :placeholder="$t('client.ticketDetail.replyPlaceholder')"
                    @enter="submitReply"
                  />
                  <t-button
                    theme="primary"
                    :loading="replying"
                    :disabled="!canSubmitReply || replyUploading"
                    @click="submitReply"
                  >
                    {{ $t('client.ticketDetail.send') }}
                  </t-button>
                </div>
              </section>

              <div v-else class="ticket-closed-notice">{{ $t('client.ticketDetail.closedNotice') }}</div>

              <!-- 工单已关闭：邀请评价（每单一次，已评价则展示结果） -->
              <div v-if="detail.status === 3" class="ticket-rating">
                <template v-if="detail.satisfaction_rating">
                  <p class="ticket-rating__done">
                    {{ $t('client.ticketDetail.ratedTip', { rating: detail.satisfaction_rating }) }}
                  </p>
                  <p v-if="detail.satisfaction_comment" class="ticket-rating__comment">
                    {{ detail.satisfaction_comment }}
                  </p>
                </template>

                <template v-else-if="detail.rating_invited_at">
                  <p class="ticket-rating__invite">{{ $t('client.ticketDetail.rateInvite') }}</p>
                  <t-rate v-model="ratingForm.rating" :max="5" />
                  <t-textarea
                    v-model="ratingForm.comment"
                    class="ticket-rating__input"
                    :placeholder="$t('client.ticketDetail.ratePlaceholder')"
                    :autosize="{ minRows: 2, maxRows: 4 }"
                  />
                  <t-button theme="primary" :loading="ratingSubmitting" @click="submitRating">
                    {{ $t('client.ticketDetail.rateSubmit') }}
                  </t-button>
                </template>
              </div>
            </div>
          </section>
        </div>
      </template>
      <t-empty v-else :description="$t('client.ticketDetail.notFound')" />
    </loading-state>

    <t-dialog
      v-model:visible="previewVisible"
      :header="$t('client.ticketDetail.previewTitle')"
      width="min(45rem, calc(100vw - var(--td-comp-margin-xl)))"
    >
      <img v-if="previewUrl" :src="previewUrl" class="preview-image" :alt="$t('client.ticketDetail.previewAlt')" />
    </t-dialog>
  </section>
</template>
<script setup lang="ts">
import type { RichTextContent } from '@shared/content';
import { resolveRichTextContent } from '@shared/content';
import LoadingState from '@shared/user-v3/components/LoadingState.vue';
import { AddIcon } from 'tdesign-icons-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';

import clientApi from '@/api/client';
import {
  formatTicketTime,
  parseAttachments,
  resolveDepartmentLabel,
  resolvePriorityLabel,
  resolvePriorityTheme,
  resolveTicketStatusLabel,
  resolveTicketTagTheme,
  useTicketDetail,
} from '@/domains/support/useTickets';
import type { TicketReplyRecord } from '@/types/client';

const {
  loading,
  replying,
  closing,
  recalling,
  replyUploading,
  detail,
  replyContent,
  replyAttachments,
  previewVisible,
  previewUrl,
  activeMobileTab,
  userName,
  assigneeName,
  isClosed,
  canSubmitReply,
  titleText,
  canRecall,
  loadDetail,
  uploadReplyImage,
  removeReplyAttachment,
  previewAttachment,
  submitReply,
  recallReply,
  closeTicket,
  goBack,
} = useTicketDetail();

const { t } = useI18n();

// ── 满意度评价 ──
const ratingForm = reactive({ rating: 0, comment: '' });
const ratingSubmitting = ref(false);

async function submitRating() {
  if (ratingForm.rating < 1) {
    MessagePlugin.warning(t('client.ticketDetail.rateRequired'));
    return;
  }

  ratingSubmitting.value = true;
  try {
    await clientApi.rateTicket(Number(detail.value?.id), {
      rating: ratingForm.rating,
      comment: ratingForm.comment,
    });
    MessagePlugin.success(t('client.ticketDetail.rateThanks'));
    await loadDetail();
  } catch {
    // 拦截器已提示
  } finally {
    ratingSubmitting.value = false;
  }
}

async function handleReplyUpload(event: Event) {
  const input = event.target as HTMLInputElement;
  const files = Array.from(input.files || []);
  for (const file of files) {
    await uploadReplyImage(file);
  }
  input.value = '';
}

/** 工单正文（非回复列表）在富文本缓存里的键，避免与数字回复 id 撞键 */
const INITIAL_MESSAGE_KEY = 'initial';

/**
 * 历史工单里有一部分正文被整段 HTML 转义过（库里是 `&lt;!DOCTYPE html&gt;…`），
 * 直接插值会让客户看到满屏实体字符。这里按消息逐条解析一次，模板只读缓存结果，
 * 避免每次渲染都重新解析 + 净化。
 */
const richContents = computed(() => {
  const map = new Map<string, RichTextContent>();
  const current = detail.value;
  if (!current) return map;
  map.set(INITIAL_MESSAGE_KEY, resolveRichTextContent(current.content));
  (current.replies || []).forEach((reply) => {
    map.set(String(reply.id), resolveRichTextContent(reply.content));
  });
  return map;
});

const initialRich = computed<RichTextContent>(
  () => richContents.value.get(INITIAL_MESSAGE_KEY) ?? { isHtml: false, html: '', text: '' },
);

function replyRich(reply: TicketReplyRecord): RichTextContent {
  return richContents.value.get(String(reply.id)) ?? { isHtml: false, html: '', text: '' };
}

onMounted(() => {
  void loadDetail();
});
</script>
<style scoped lang="less">
.ticket-detail-page {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
  min-height: calc(100vh - var(--td-comp-size-xxxxxl));
  // padding 由 Starter 布局层统一提供
}

.ticket-detail-toolbar {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: var(--td-comp-margin-s);
  align-items: center;

  h1 {
    margin: 0;
    color: var(--td-text-color-primary);
    font: var(--td-font-title-large);
  }
}

.ticket-detail-shell {
  display: grid;
  grid-template-columns: minmax(17rem, 0.38fr) minmax(0, 1fr);
  gap: var(--td-comp-margin-m);
  min-height: 35rem;
}

.ticket-meta-card,
.ticket-conversation-card {
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
}

.ticket-meta-card {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
  padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
}

.ticket-meta-card__head {
  display: flex;
  gap: var(--td-comp-margin-s);
  align-items: flex-start;
  justify-content: space-between;

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-title-medium);
  }
}

.meta-id {
  margin-left: var(--td-comp-margin-xs);
  color: var(--td-text-color-secondary);
}

.ticket-conversation-card {
  display: flex;
  flex-direction: column;
  min-width: 0;
  overflow: hidden;
}

.mobile-ticket-tabs,
.mobile-detail-card {
  display: none;
}

.ticket-chat-panel {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
}

.message-list {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
  min-height: 26rem;
  max-height: calc(100vh - 20rem);
  padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
  overflow-y: auto;
}

.message-item {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-xs);
  max-width: min(72%, 40rem);
}

.message-item--user {
  align-self: flex-end;
  align-items: flex-end;

  .message-bubble {
    background: var(--td-brand-color-light);
    border-color: var(--td-brand-color-light);
  }
}

.message-item--staff {
  align-self: flex-start;
}

.message-meta,
.message-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-xs);
  align-items: center;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

.message-bubble {
  display: grid;
  gap: var(--td-comp-margin-s);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  color: var(--td-text-color-primary);
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  p {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }

  blockquote {
    margin: 0;
    padding-left: var(--td-comp-paddingLR-s);
    color: var(--td-text-color-secondary);
    border-left: var(--td-comp-margin-xxs) solid var(--td-border-color);
  }
}

.message-recalled {
  color: var(--td-text-color-secondary);
  font-style: italic;
}

/*
 * 富文本正文：历史工单里被整段 HTML 转义过的内容解码净化后在这里渲染。
 * v-html 注入的子节点不带 scoped 属性，子元素样式必须走 :deep()。
 */
.message-rich {
  white-space: normal;
  overflow-wrap: anywhere;

  :deep(p),
  :deep(div),
  :deep(ul),
  :deep(ol),
  :deep(table),
  :deep(pre) {
    margin: 0 0 var(--td-comp-margin-s);
  }

  :deep(ul),
  :deep(ol) {
    padding-left: var(--td-comp-paddingLR-l);
  }

  :deep(h1),
  :deep(h2),
  :deep(h3),
  :deep(h4),
  :deep(h5),
  :deep(h6) {
    margin: 0 0 var(--td-comp-margin-s);
    font: var(--td-font-title-small);
  }

  :deep(img) {
    max-width: 100%;
    height: auto;
  }

  :deep(table) {
    max-width: 100%;
    border-collapse: collapse;
  }

  :deep(th),
  :deep(td) {
    padding: var(--td-comp-paddingTB-xs) var(--td-comp-paddingLR-s);
    border: thin solid var(--td-border-color);
  }

  :deep(a) {
    color: var(--td-brand-color);
  }

  :deep(pre) {
    overflow-x: auto;
    padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-s);
    border-radius: var(--td-radius-default);
    background: var(--td-bg-color-secondarycontainer);
  }
}

.message-attachments,
.reply-attachments {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
}

.message-attachment,
.reply-attachment {
  position: relative;
  width: var(--td-comp-size-xxxxl);
  height: var(--td-comp-size-xxxxl);
  padding: 0;
  overflow: hidden;
  cursor: pointer;
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
}

.reply-composer {
  display: grid;
  gap: var(--td-comp-margin-s);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-l);
  border-top: thin solid var(--td-border-color);
}

.reply-attachment span {
  position: absolute;
  right: 0;
  bottom: 0;
  left: 0;
  color: var(--td-text-color-anti);
  font: var(--td-font-body-small);
  text-align: center;
  background: var(--td-mask-active);
}

.reply-composer__bar {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: var(--td-comp-margin-s);
  align-items: center;
}

.composer-upload-trigger {
  display: inline-flex;
  cursor: pointer;

  input {
    display: none;
  }

  span {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: var(--td-comp-size-xl);
    height: var(--td-comp-size-xl);
    color: var(--td-brand-color);
    background: var(--td-brand-color-light);
    border-radius: var(--td-radius-round);
  }
}

.reply-textarea :deep(.t-textarea__inner) {
  resize: none;
  min-height: 2rem;
  max-height: 7.5rem;
}

.reply-textarea {
  align-self: center;
}

.reply-textarea :deep(.t-textarea__info_wrapper) {
  display: none;
}

.preview-image {
  display: block;
  width: 100%;
}

@media (width < @screen-sm-rem) {
  .ticket-detail-page {
    min-height: calc(100vh - var(--td-comp-size-xxxl));
  }

  .ticket-detail-toolbar {
    grid-template-columns: 1fr auto;

    h1 {
      display: none;
    }
  }

  .ticket-detail-shell {
    grid-template-columns: 1fr;
    min-height: 0;
  }

  .ticket-meta-card {
    display: none;
  }

  .mobile-ticket-tabs {
    display: block;
  }

  .mobile-detail-card {
    display: none;
    gap: var(--td-comp-margin-m);
    padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  }

  .ticket-chat-panel {
    display: flex;
  }

  .ticket-conversation-card:has(.t-tabs__nav-item:nth-child(3).t-is-active) {
    .mobile-detail-card {
      display: grid;
    }

    .ticket-chat-panel {
      display: none;
    }
  }

  .message-list {
    min-height: 24rem;
    max-height: none;
    padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  }

  .message-item {
    max-width: 88%;
  }

  .reply-composer {
    padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  }

  .reply-composer__bar {
    grid-template-columns: auto minmax(0, 1fr) auto;
  }
}
</style>
