<template>
  <section class="console-panel-section">
    <a-card :title="$t('serviceConsole.financeLog')" :bordered="false">
      <template #extra>
        <a-button :loading="financeState.loading" @click="loadFinanceLogs()">{{
          $t('serviceConsole.refresh')
        }}</a-button>
      </template>
      <div class="log-summary finance-summary">
        <span>{{
          $t('serviceConsole.finance.totalCount', {
            count: financeState.summary.total_count || financeState.total || 0,
          })
        }}</span>
        <span>{{ $t('serviceConsole.finance.totalIn') }} ¥{{ formatMoney(financeState.summary.total_in || 0) }}</span>
        <span>{{ $t('serviceConsole.finance.totalOut') }} ¥{{ formatMoney(financeState.summary.total_out || 0) }}</span>
        <span>{{ $t('serviceConsole.finance.refundIn') }} ¥{{ formatMoney(financeState.summary.refund_in || 0) }}</span>
      </div>
      <!-- 原来把错误文案直接塞进空态描述，失败和「没有记录」长得一模一样；
           这里改成三态容器：加载遮罩 / 错误块 + 重试 / 空态引导 -->
      <panel-state
        :loading="financeState.loading"
        :loaded="financeState.loaded"
        :error="financeState.error"
        :empty="financeState.list.length === 0"
        :empty-text="$t('serviceConsole.finance.empty')"
        @retry="loadFinanceLogs"
      >
        <a-table
          row-key="id"
          :data="financeState.list"
          :columns="financeColumns"
          :loading="financeState.loading"
          :pagination="false"
          size="small"
        >
          <template #event_type="{ record }">
            <div class="finance-type-cell">
              <a-tag size="small" :color="resolveFinanceTagColor(record)">
                {{ resolveFinanceBusinessLabel(record) }}
              </a-tag>
              <span>{{ resolveFinanceEventLabel(record.event_type) || record.display?.badge || '--' }}</span>
            </div>
          </template>
          <template #amount="{ record }">
            <span
              class="finance-amount"
              :class="{
                'is-income': Number(record.change_amount || 0) > 0,
                'is-outcome': Number(record.change_amount || 0) < 0,
              }"
            >
              {{ Number(record.change_amount || 0) > 0 ? '+' : '' }}¥{{ formatMoney(record.change_amount || 0) }}
            </span>
          </template>
          <template #summary="{ record }">
            <div class="finance-summary-cell">
              <strong>{{ resolveFinanceBusinessLabel(record) }}</strong>
              <span>{{ record.remark || record.display?.subtitle || '--' }}</span>
            </div>
          </template>
          <template #invoice_no="{ record }">
            {{ record.invoice?.invoice_no || '--' }}
          </template>
        </a-table>
        <div v-if="financeState.total > 0" class="console-pagination">
          <a-pagination
            v-model:current="financeState.page"
            v-model:page-size="financeState.page_size"
            :total="financeState.total"
            :page-size-options="[10, 20, 50]"
            show-total
            show-page-size
            @change="loadFinanceLogs()"
            @page-size-change="handleFinancePageSizeChange"
          />
        </div>
      </panel-state>
    </a-card>
  </section>
</template>
<script setup lang="ts">
import {
  financeColumns,
  resolveFinanceBusinessLabel,
  resolveFinanceEventLabel,
  resolveFinanceTagColor,
} from '../../composables/useConsoleTables';
import { useServiceConsoleContext } from '../context';
import PanelState from '../PanelState.vue';

const { financeState, formatMoney, loadFinanceLogs } = useServiceConsoleContext();

function handleFinancePageSizeChange() {
  financeState.page = 1;
  void loadFinanceLogs();
}
</script>
