<template>
  <section class="record-page client-refunds">
    <!-- 开关还没拿到：只给加载态，避免先闪一片空表 -->
    <a-card v-if="bootstrapLoading" class="record-card" :bordered="false">
      <data-state :loading="true" :loading-text="$t('shared.state.loading')" />
    </a-card>

    <!-- enabled=false / configured=false：整页空状态，不再发后续请求 -->
    <a-card v-else-if="!available" class="record-card" :bordered="false">
      <div class="refund-unavailable">
        <h1>{{ $t('client.refunds.unavailableTitle') }}</h1>
        <a-empty :description="$t('client.refunds.unavailableHint')" />
      </div>
    </a-card>

    <template v-else>
      <header class="client-page-heading">
        <h1>{{ $t('client.refunds.title') }}</h1>
      </header>
      <!-- 说明卡：通用说明来自 /bootstrap 的 notice / policy.text，可退规则在每台机器上标注 -->
      <a-card class="record-card" :bordered="false">
        <div class="refund-intro">
          <p class="refund-intro__notice">{{ noticeText || $t('client.refunds.noticeFallback') }}</p>
          <ul v-if="policyLines.length" class="refund-intro__policy">
            <li v-for="line in policyLines" :key="line">{{ line }}</li>
          </ul>
          <p class="refund-intro__hint">{{ $t('client.refunds.policyPerMachineHint') }}</p>
          <a-alert type="warning" :title="$t('client.refunds.disclaimer')" />
        </div>
      </a-card>

      <!-- 可申请退款 -->
      <a-card class="record-card" :bordered="false">
        <div class="refund-section-head">
          <h2>{{ $t('client.refunds.candidatesTitle') }}</h2>
          <span>{{ $t('client.refunds.candidatesHint') }}</span>
        </div>

        <a-alert
          v-if="upstreamUnavailable"
          class="refund-block-alert"
          type="warning"
          :title="$t('client.refunds.upstreamUnavailable')"
        />

        <data-state
          :loading-text="$t('shared.state.loading')"
          :empty-text="$t('shared.state.empty')"
          :loading="candidatesLoading"
          :empty="!candidates.length"
          :description="$t('client.refunds.candidatesEmpty')"
          :error="!!candidatesError"
          :error-text="$t('common.loadFailed')"
          :error-detail="candidatesError"
          :retry-text="$t('common.retry')"
          @retry="loadCandidates"
        >
          <a-table
            class="record-table"
            row-key="service_id"
            :data="candidates"
            :columns="candidateColumns"
            :pagination="false"
            hoverable
          >
            <template #instance="{ record: row }">
              <div class="stack-cell">
                <strong>{{ resolveAutoRefundServiceTitle(row) }}</strong>
                <span>{{ row.product_name || '--' }}</span>
              </div>
            </template>
            <template #address="{ record: row }">{{ resolveAutoRefundAddress(row) }}</template>
            <template #policy="{ record: row }">
              <span class="refund-policy">{{ resolveAutoRefundPolicyText(row) }}</span>
            </template>
            <template #regdate="{ record: row }">{{ row.regdate || '--' }}</template>
            <template #nextduedate="{ record: row }">{{ row.nextduedate || '--' }}</template>
            <template #estimate="{ record: row }">
              <div class="stack-cell">
                <strong class="refund-money">{{ resolveAutoRefundAmountText(row.estimated_amount) }}</strong>
                <span>{{ row.estimate_hint || '--' }}</span>
              </div>
            </template>
            <template #operation="{ record: row }">
              <div class="refund-action">
                <template v-if="row.application">
                  <span class="refund-action__label">{{ $t('client.refunds.currentApplication') }}</span>
                  <a-tag :color="autoRefundStatusTheme(row.application.status)">
                    {{ autoRefundStatusLabel(row.application.status) }}
                  </a-tag>
                  <span v-if="isUncertainStatus(row.application.status)" class="refund-uncertain-tip">
                    {{ $t('client.refunds.uncertainShortTip') }}
                  </span>
                </template>
                <template v-else>
                  <a-button
                    size="small"
                    type="primary"
                    :disabled="isAutoRefundCandidateBlocked(row) || upstreamUnavailable || submitting"
                    @click="openSubmitDialog(row)"
                  >
                    {{ $t('client.refunds.apply') }}
                  </a-button>
                  <ul v-if="resolveBlockedReasonLabels(row).length" class="refund-reasons">
                    <li v-for="reason in resolveBlockedReasonLabels(row)" :key="reason">{{ reason }}</li>
                  </ul>
                </template>
              </div>
            </template>
          </a-table>

          <div class="record-mobile-list">
            <article v-for="row in candidates" :key="row.service_id" class="record-mobile-card">
              <div class="record-mobile-card__head">
                <strong>{{ resolveAutoRefundServiceTitle(row) }}</strong>
                <a-tag v-if="row.application" :color="autoRefundStatusTheme(row.application.status)">
                  {{ autoRefundStatusLabel(row.application.status) }}
                </a-tag>
              </div>

              <div class="stack-cell">
                <span>{{ row.product_name || '--' }}</span>
                <span>{{ resolveAutoRefundAddress(row) }}</span>
                <span>{{
                  $t('common.labelValue', {
                    label: $t('client.refunds.columnPolicy'),
                    value: resolveAutoRefundPolicyText(row),
                  })
                }}</span>
                <span>{{
                  $t('common.labelValue', { label: $t('client.refunds.regdateLabel'), value: row.regdate || '--' })
                }}</span>
                <span>{{
                  $t('common.labelValue', {
                    label: $t('client.refunds.nextduedateLabel'),
                    value: row.nextduedate || '--',
                  })
                }}</span>
                <span>{{
                  $t('common.labelValue', {
                    label: $t('client.refunds.estimateLabel'),
                    value: resolveAutoRefundAmountText(row.estimated_amount),
                  })
                }}</span>
                <span v-if="row.estimate_hint">{{ row.estimate_hint }}</span>
              </div>

              <div class="record-mobile-card__actions">
                <template v-if="row.application">
                  <span class="refund-action__label">{{ $t('client.refunds.currentApplication') }}</span>
                  <span v-if="isUncertainStatus(row.application.status)" class="refund-uncertain-tip">
                    {{ $t('client.refunds.uncertainShortTip') }}
                  </span>
                </template>
                <template v-else>
                  <a-button
                    size="small"
                    type="primary"
                    :disabled="isAutoRefundCandidateBlocked(row) || upstreamUnavailable || submitting"
                    @click="openSubmitDialog(row)"
                  >
                    {{ $t('client.refunds.apply') }}
                  </a-button>
                  <ul v-if="resolveBlockedReasonLabels(row).length" class="refund-reasons">
                    <li v-for="reason in resolveBlockedReasonLabels(row)" :key="reason">{{ reason }}</li>
                  </ul>
                </template>
              </div>
            </article>
          </div>
        </data-state>
      </a-card>

      <!-- 我的申请 -->
      <a-card class="record-card" :bordered="false">
        <div class="refund-section-head">
          <h2>{{ $t('client.refunds.applicationsTitle') }}</h2>
          <span>{{ $t('client.refunds.applicationsHint') }}</span>
        </div>

        <a-alert
          v-if="hasUncertainApplication"
          class="refund-block-alert"
          type="warning"
          :title="$t('client.refunds.uncertainTip')"
        />

        <data-state
          :loading-text="$t('shared.state.loading')"
          :empty-text="$t('shared.state.empty')"
          :loading="applicationsLoading"
          :empty="!applications.length"
          :description="$t('client.refunds.applicationsEmpty')"
          :error="!!applicationsError"
          :error-text="$t('common.loadFailed')"
          :error-detail="applicationsError"
          :retry-text="$t('common.retry')"
          @retry="loadApplications"
        >
          <a-table
            class="record-table"
            row-key="id"
            :data="applications"
            :columns="applicationColumns"
            :pagination="false"
            hoverable
          >
            <template #application_no="{ record: row }">{{ resolveAutoRefundApplicationNo(row) }}</template>
            <template #instance="{ record: row }">
              <div class="stack-cell">
                <strong>{{ resolveAutoRefundServiceTitle(row) }}</strong>
                <span>{{ row.product_name || '--' }}</span>
              </div>
            </template>
            <template #reason="{ record: row }">{{ row.reason || '--' }}</template>
            <template #estimated_amount="{ record: row }">
              <span class="refund-money">{{ resolveAutoRefundAmountText(row.estimated_amount) }}</span>
            </template>
            <template #settled_amount="{ record: row }">
              <span class="refund-money">{{ resolveAutoRefundAmountText(row.settled_amount) }}</span>
            </template>
            <template #channel="{ record: row }">
              <div class="refund-channel-cell">
                <span class="refund-channel-cell__type">{{
                  autoRefundTypeLabel(row.refund_type, row.refund_type_label)
                }}</span>
                <span v-if="row.channel" class="refund-channel-cell__route">{{
                  autoRefundChannelLabel(row.channel, row.channel_label)
                }}</span>
              </div>
            </template>
            <template #ticket="{ record: row }">
              <div class="refund-ticket-cell">
                <span class="refund-ticket-cell__no">{{ resolveAutoRefundUpstreamTicketText(row) }}</span>
                <a-button
                  v-if="resolveAutoRefundTicketId(row)"
                  size="small"
                  type="text"
                  @click="openApplicationTicket(row)"
                >
                  {{ $t('client.refunds.ticketOpenAction') }}
                </a-button>
              </div>
            </template>
            <template #status="{ record: row }">
              <div class="refund-status-cell">
                <a-tag :color="autoRefundStatusTheme(row.status)">
                  {{ autoRefundStatusLabel(row.status) }}
                </a-tag>
                <span v-if="isUncertainStatus(row.status)" class="refund-uncertain-tip">
                  {{ $t('client.refunds.uncertainShortTip') }}
                </span>
              </div>
            </template>
            <template #submitted_at="{ record: row }">{{ resolveAutoRefundSubmittedAt(row) }}</template>
            <template #operation="{ record: row }">
              <a-button
                v-if="canCancelApplication(row)"
                size="small"
                status="danger"
                type="text"
                :loading="cancelingId === Number(row.id)"
                @click="handleCancel(row)"
              >
                {{ $t('client.refunds.cancelAction') }}
              </a-button>
              <span v-else>--</span>
            </template>
          </a-table>

          <div class="record-mobile-list">
            <article v-for="row in applications" :key="row.id" class="record-mobile-card">
              <div class="record-mobile-card__head">
                <strong>{{ resolveAutoRefundApplicationNo(row) }}</strong>
                <a-tag :color="autoRefundStatusTheme(row.status)">
                  {{ autoRefundStatusLabel(row.status) }}
                </a-tag>
              </div>

              <div class="stack-cell">
                <strong>{{ resolveAutoRefundServiceTitle(row) }}</strong>
                <span>{{ row.reason || '--' }}</span>
                <span>{{
                  $t('common.labelValue', {
                    label: $t('client.refunds.columnEstimatedAmount'),
                    value: resolveAutoRefundAmountText(row.estimated_amount),
                  })
                }}</span>
                <span>{{
                  $t('common.labelValue', {
                    label: $t('client.refunds.columnSettledAmount'),
                    value: resolveAutoRefundAmountText(row.settled_amount),
                  })
                }}</span>
                <span>{{ resolveAutoRefundSubmittedAt(row) }}</span>
                <span>{{
                  $t('common.labelValue', {
                    label: $t('client.refunds.columnChannel'),
                    value: autoRefundTypeLabel(row.refund_type, row.refund_type_label),
                  })
                }}</span>
                <span v-if="row.channel">{{
                  $t('common.labelValue', {
                    label: $t('client.refunds.columnChannelRoute'),
                    value: autoRefundChannelLabel(row.channel, row.channel_label),
                  })
                }}</span>
                <span>{{
                  $t('common.labelValue', {
                    label: $t('client.refunds.columnTicket'),
                    value: resolveAutoRefundUpstreamTicketText(row),
                  })
                }}</span>
                <span v-if="isUncertainStatus(row.status)" class="refund-uncertain-tip">
                  {{ $t('client.refunds.uncertainShortTip') }}
                </span>
              </div>

              <div class="record-mobile-card__actions">
                <a-button
                  v-if="resolveAutoRefundTicketId(row)"
                  size="small"
                  type="outline"
                  @click="openApplicationTicket(row)"
                >
                  {{ $t('client.refunds.ticketOpenAction') }}
                </a-button>
                <a-button
                  v-if="canCancelApplication(row)"
                  size="small"
                  status="danger"
                  type="outline"
                  :loading="cancelingId === Number(row.id)"
                  @click="handleCancel(row)"
                >
                  {{ $t('client.refunds.cancelAction') }}
                </a-button>
              </div>
            </article>
          </div>
        </data-state>

        <div v-if="total > 0" class="record-pagination">
          <a-pagination
            v-model:current="filters.page"
            v-model:page-size="filters.page_size"
            :page-size-options="[10, 20, 50]"
            :total="total"
            show-total
            show-page-size
            @change="handlePageChange"
            @page-size-change="handlePageSizeChange"
          />
        </div>
      </a-card>
    </template>

    <!-- 提交申请：填原因 → 二次确认 → 上游 submit -->
    <a-modal
      v-model:visible="submitVisible"
      :title="$t('client.refunds.submitTitle')"
      width="min(34rem, calc(100vw - 32px))"
      unmount-on-close
      role="dialog"
      aria-modal="true"
      :aria-label="$t('client.refunds.submitTitle')"
      :cancel-text="$t('common.cancel')"
      :ok-text="$t('client.refunds.submitAction')"
      :ok-loading="submitting"
      :ok-button-props="{ disabled: !canSubmit }"
      :on-before-ok="
        () => {
          handleSubmit();
          return false;
        }
      "
      @cancel="closeSubmitDialog"
    >
      <a-form :model="submitForm" layout="vertical">
        <p class="refund-submit-tip">{{ $t('client.refunds.submitIntro') }}</p>
        <p class="refund-submit-service">
          {{
            $t('common.labelValue', {
              label: $t('client.refunds.columnInstance'),
              value: submitTargetTitle,
            })
          }}
        </p>
        <a-form-item :label="$t('client.refunds.reasonLabel')" required>
          <a-textarea
            v-model="submitForm.reason"
            :textarea-attrs="{ 'aria-label': $t('client.refunds.reasonLabel') }"
            :auto-size="{ minRows: 4, maxRows: 8 }"
            :max-length="reasonMaxLength"
            show-word-limit
            :placeholder="$t('client.refunds.reasonPlaceholder')"
          />
        </a-form-item>
        <p class="refund-submit-tip">{{ $t('client.refunds.submitAmountHint') }}</p>
      </a-form>
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';

import DataState from '@/components/state/DataState.vue';
import {
  AUTO_REFUND_REASON_MAX_LENGTH,
  autoRefundChannelLabel,
  autoRefundStatusLabel,
  autoRefundStatusTheme,
  autoRefundTypeLabel,
  canCancelApplication,
  isAutoRefundCandidateBlocked,
  isUncertainStatus,
  resolveAutoRefundAddress,
  resolveAutoRefundAmountText,
  resolveAutoRefundApplicationNo,
  resolveAutoRefundPolicyText,
  resolveAutoRefundServiceTitle,
  resolveAutoRefundSubmittedAt,
  resolveAutoRefundTicketId,
  resolveAutoRefundUpstreamTicketText,
  resolveBlockedReasonLabels,
  useAutoRefundCenter,
} from '@/domains/finance/useAutoRefund';
import { t } from '@/locales';

const reasonMaxLength = AUTO_REFUND_REASON_MAX_LENGTH;

const {
  bootstrapLoading,
  available,
  noticeText,
  policyLines,
  candidatesLoading,
  candidates,
  candidatesError,
  upstreamUnavailable,
  applicationsLoading,
  applications,
  applicationsError,
  hasUncertainApplication,
  total,
  filters,
  submitting,
  cancelingId,
  submitVisible,
  submitTargetTitle,
  submitForm,
  canSubmit,
  handlePageChange,
  handlePageSizeChange,
  openSubmitDialog,
  closeSubmitDialog,
  handleSubmit,
  handleCancel,
  openApplicationTicket,
  loadCandidates,
  loadApplications,
} = useAutoRefundCenter();

const candidateColumns: TableColumnData[] = [
  { dataIndex: 'instance', slotName: 'instance', title: t('client.refunds.columnInstance'), minWidth: 192 },
  { dataIndex: 'address', slotName: 'address', title: t('client.refunds.columnAddress'), minWidth: 160 },
  // 每台机器自己的退款策略（类型 · 规则 · 要求），列宽给足，允许折行
  { dataIndex: 'policy', slotName: 'policy', title: t('client.refunds.columnPolicy'), minWidth: 208 },
  { dataIndex: 'regdate', slotName: 'regdate', title: t('client.refunds.columnRegdate'), minWidth: 160 },
  { dataIndex: 'nextduedate', slotName: 'nextduedate', title: t('client.refunds.columnNextduedate'), minWidth: 160 },
  { dataIndex: 'estimate', slotName: 'estimate', title: t('client.refunds.columnEstimate'), minWidth: 176 },
  {
    dataIndex: 'operation',
    slotName: 'operation',
    title: t('common.action'),
    minWidth: 128,
    fixed: 'right',
    align: 'right',
  },
];

const applicationColumns: TableColumnData[] = [
  {
    dataIndex: 'application_no',
    slotName: 'application_no',
    title: t('client.refunds.columnApplicationNo'),
    minWidth: 160,
  },
  { dataIndex: 'instance', slotName: 'instance', title: t('client.refunds.columnInstance'), minWidth: 160 },
  { dataIndex: 'reason', slotName: 'reason', title: t('client.refunds.columnReason'), minWidth: 160 },
  {
    dataIndex: 'estimated_amount',
    slotName: 'estimated_amount',
    title: t('client.refunds.columnEstimatedAmount'),
    minWidth: 96,
  },
  {
    dataIndex: 'settled_amount',
    slotName: 'settled_amount',
    title: t('client.refunds.columnSettledAmount'),
    minWidth: 96,
  },
  { dataIndex: 'channel', slotName: 'channel', title: t('client.refunds.columnChannel'), minWidth: 112 },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), minWidth: 112 },
  { dataIndex: 'ticket', slotName: 'ticket', title: t('client.refunds.columnTicket'), minWidth: 112 },
  { dataIndex: 'submitted_at', slotName: 'submitted_at', title: t('client.refunds.columnSubmittedAt'), minWidth: 144 },
  {
    dataIndex: 'operation',
    slotName: 'operation',
    title: t('common.action'),
    width: 96,
    fixed: 'right',
    align: 'right',
  },
];
</script>
<style scoped lang="less">
@import '../record-page.less';

.refund-unavailable {
  display: grid;
  gap: 16px;
  padding: 16px 0;

  h1 {
    margin: 0;
    color: var(--color-text-1);
    font-size: 24px;
    line-height: 1.5;
  }
}

.refund-intro {
  display: grid;
  gap: 12px;
}

.refund-intro__notice {
  margin: 0;
  color: var(--color-text-2);
  font-size: 14px;
  line-height: 1.5;
  overflow-wrap: anywhere;
  white-space: pre-line;
}

.refund-intro__policy {
  margin: 0;
  padding-left: 1.25rem;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;

  li {
    overflow-wrap: anywhere;
  }
}

.refund-intro__hint {
  margin: 0;
  color: var(--color-text-1);
  font-size: 12px;
  line-height: 1.5;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.refund-section-head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 12px;
  align-items: baseline;
  margin-bottom: 16px;

  h2 {
    margin: 0;
    color: var(--color-text-1);
    font-size: 20px;
    line-height: 1.5;
  }

  span {
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
  }
}

.refund-block-alert {
  margin-bottom: 16px;
}

.refund-money {
  color: var(--color-text-1);
  font-size: 14px;
  line-height: 1.5;
  font-weight: 600;
}

/* 每台机器自己的退款策略：类型 · 规则 · 要求，允许折行，不做省略号截断 */
.refund-policy {
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
  overflow-wrap: anywhere;
  white-space: normal;
}

.refund-ticket-cell {
  display: flex;
  flex-direction: column;
  gap: 4px;
  align-items: flex-start;
  min-width: 0;
}

/* 退款方式 = 退款类型（主）+ 实际通道（副），通道只有 上游接口 / 上游工单 / 仅本站 三个值 */
.refund-channel-cell {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.refund-channel-cell__type {
  color: var(--color-text-1);
  font-size: 12px;
  line-height: 1.5;
}

.refund-channel-cell__route {
  color: var(--color-text-3);
  font-size: 12px;
  line-height: 1.5;
}

.refund-ticket-cell__no {
  color: var(--color-text-1);
  font-size: 12px;
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.refund-action {
  display: flex;
  flex-direction: column;
  gap: 8px;
  align-items: flex-end;
  min-width: 0;
}

.refund-action__label {
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.refund-reasons {
  margin: 0;
  padding: 0;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
  list-style: none;
  text-align: right;

  li {
    overflow-wrap: anywhere;
  }
}

.refund-status-cell {
  display: flex;
  flex-direction: column;
  gap: 4px;
  align-items: flex-start;
  min-width: 0;
}

.refund-uncertain-tip {
  color: rgb(var(--warning-6));
  font-size: 12px;
  line-height: 1.5;
  white-space: normal;
}

.refund-submit-tip {
  margin: 0 0 12px;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.refund-submit-service {
  margin: 0 0 16px;
  color: var(--color-text-1);
  font-size: 14px;
  line-height: 1.5;
  font-weight: 600;
  overflow-wrap: anywhere;
}

@media (width < @screen-sm-rem) {
  .refund-action {
    align-items: flex-start;
  }

  .refund-reasons {
    text-align: left;
  }
}
</style>
