<template>
  <div class="agent-discounts-page">
    <t-tabs v-model="activeTab">
      <!-- 代理组 -->
      <t-tab-panel value="agent-groups" :label="$t('agentDiscounts.index.agentGroups')">
        <t-card :bordered="false" :loading="loadingAgentGroups">
          <template #title>{{ $t('agentDiscounts.index.agentGroups') }}</template>
          <template #subtitle
            >{{ $t('agentDiscounts.index.totalGroupsPrefix') }} {{ agentGroups.length }}
            {{ $t('agentDiscounts.index.groupUnit') }}</template
          >
          <template #actions>
            <t-button v-if="canManage" theme="primary" @click="openAgentGroupDialog()">
              <template #icon><add-icon /></template>
              {{ $t('agentDiscounts.index.addAgentGroup') }}
            </t-button>
          </template>

          <div v-if="!isMobile" class="admin-list-toolbar">
            <admin-view-mode-switch inline :mode="viewMode" @change="setViewMode" />
          </div>

          <!-- 横滑提示只在表格真正可见时出现：窄屏改卡片后表格不再渲染，提示会变成误导 -->
          <p v-if="!isMobile && !isCardView" class="table-scroll-hint">{{ $t('common.scrollHint') }}</p>
          <div v-if="!isMobile && !isCardView" class="table-scroll">
            <t-table
              row-key="id"
              :data="agentGroups"
              :columns="agentGroupColumns"
              hover
              table-layout="fixed"
              :pagination="null"
            >
              <template #group="{ row }">
                <div class="stack-cell">
                  <strong>{{ fieldValue(row.name) }}</strong>
                  <span>{{ fieldValue(row.code) }}</span>
                </div>
              </template>
              <template #status="{ row }">
                <t-tag :theme="Number(row.status) === 1 ? 'success' : 'default'" variant="light">
                  {{
                    Number(row.status) === 1 ? $t('agentDiscounts.index.enabled') : $t('agentDiscounts.index.disabled')
                  }}
                </t-tag>
              </template>
              <template #remark="{ row }">{{ fieldValue(row.remark) }}</template>
              <template #updatedAt="{ row }">{{ formatDateTime(row.updated_at) }}</template>
              <template #actions="{ row }">
                <t-space v-if="canManage" size="small">
                  <t-button theme="primary" variant="text" @click="openAgentGroupDialog(row)">{{
                    $t('agentDiscounts.index.edit')
                  }}</t-button>
                  <t-button theme="danger" variant="text" @click="removeAgentGroup(row)">{{
                    $t('agentDiscounts.index.delete')
                  }}</t-button>
                </t-space>
                <span v-else>-</span>
              </template>
            </t-table>
          </div>

          <!-- 卡片视图：这一页原本没有卡片形态，按表格列新建。窄屏走卡片、桌面可切换，与全站一致 -->
          <div v-if="isMobile || isCardView" class="agent-group-card-list">
            <div
              v-if="agentGroups.length"
              class="agent-group-card-stack"
              :style="isCardView && !isMobile ? ADMIN_CARD_GRID_STYLE : undefined"
            >
              <mobile-record-card
                v-for="row in agentGroups"
                :key="row.id"
                :title="fieldValue(row.name)"
                :subtitle="fieldValue(row.code)"
                :status-label="
                  Number(row.status) === 1 ? $t('agentDiscounts.index.enabled') : $t('agentDiscounts.index.disabled')
                "
                :status-theme="Number(row.status) === 1 ? 'success' : 'default'"
                :rows="agentGroupCardRows(row)"
                :action-options="agentGroupCardActions()"
                @action="(value: unknown) => handleAgentGroupCardAction(value, row)"
              />
            </div>
            <t-empty v-else />
          </div>
        </t-card>
      </t-tab-panel>

      <!-- 客户组：无代理组用户与未登录访客的普惠折扣层 -->
      <t-tab-panel value="customer-groups" :label="$t('agentDiscounts.index.customerGroups')">
        <t-card :bordered="false" :loading="loadingCustomerGroups">
          <template #title>{{ $t('agentDiscounts.index.customerGroups') }}</template>
          <template #subtitle>{{ $t('agentDiscounts.index.customerGroupsSubtitle') }}</template>
          <template #actions>
            <t-button v-if="canManage" theme="primary" @click="openCustomerGroupDialog()">
              <template #icon><add-icon /></template>
              {{ $t('agentDiscounts.index.addCustomerGroup') }}
            </t-button>
          </template>

          <p class="table-scroll-hint">{{ $t('agentDiscounts.index.customerGroupsHint') }}</p>
          <p v-if="customerGroups.length" class="table-scroll-hint">{{ $t('common.scrollHint') }}</p>
          <div v-if="customerGroups.length" class="table-scroll">
            <t-table
              row-key="id"
              :data="customerGroups"
              :columns="customerGroupColumns"
              hover
              table-layout="fixed"
              :pagination="null"
            >
              <template #group="{ row }">
                <div class="stack-cell">
                  <strong>{{ fieldValue(row.name) }}</strong>
                  <span>{{ fieldValue(row.code) }}</span>
                </div>
              </template>
              <template #defaultGroup="{ row }">
                <t-tag v-if="row.is_default" theme="primary" variant="light">{{
                  $t('agentDiscounts.index.defaultGroup')
                }}</t-tag>
                <span v-else>-</span>
              </template>
              <template #status="{ row }">
                <t-tag :theme="Number(row.status) === 1 ? 'success' : 'default'" variant="light">
                  {{
                    Number(row.status) === 1 ? $t('agentDiscounts.index.enabled') : $t('agentDiscounts.index.disabled')
                  }}
                </t-tag>
              </template>
              <template #remark="{ row }">{{ fieldValue(row.remark) }}</template>
              <template #updatedAt="{ row }">{{ formatDateTime(row.updated_at) }}</template>
              <template #actions="{ row }">
                <t-space v-if="canManage" size="small">
                  <t-button theme="primary" variant="text" @click="openCustomerGroupDialog(row)">{{
                    $t('agentDiscounts.index.edit')
                  }}</t-button>
                  <t-button theme="danger" variant="text" @click="removeCustomerGroup(row)">{{
                    $t('agentDiscounts.index.delete')
                  }}</t-button>
                </t-space>
                <span v-else>-</span>
              </template>
            </t-table>
          </div>
          <div v-else class="agent-matrix__empty">{{ $t('agentDiscounts.index.customerGroupsEmpty') }}</div>
        </t-card>
      </t-tab-panel>

      <!-- 商品折扣组 -->
      <t-tab-panel value="product-groups" :label="$t('agentDiscounts.index.productDiscountGroups')">
        <t-card :bordered="false" :loading="loadingProductGroups">
          <template #title>{{ $t('agentDiscounts.index.productDiscountGroups') }}</template>
          <template #subtitle
            >{{ $t('agentDiscounts.index.totalGroupsPrefix') }} {{ productGroups.length }}
            {{ $t('agentDiscounts.index.groupUnit') }}</template
          >
          <template #actions>
            <t-button v-if="canManage" theme="primary" @click="openProductGroupDialog()">
              <template #icon><add-icon /></template>
              {{ $t('agentDiscounts.index.addDiscountGroup') }}
            </t-button>
          </template>

          <div v-if="!isMobile" class="admin-list-toolbar">
            <admin-view-mode-switch inline :mode="viewMode" @change="setViewMode" />
          </div>

          <!-- 同上：提示只在表格可见时渲染 -->
          <p v-if="!isMobile && !isCardView" class="table-scroll-hint">{{ $t('common.scrollHint') }}</p>
          <div v-if="!isMobile && !isCardView" class="table-scroll">
            <t-table
              row-key="id"
              :data="productGroups"
              :columns="productGroupColumns"
              hover
              table-layout="fixed"
              :pagination="null"
            >
              <template #group="{ row }">
                <div class="stack-cell">
                  <strong>{{ fieldValue(row.name) }}</strong>
                  <span>{{ fieldValue(row.code) }}</span>
                </div>
              </template>
              <template #minRate="{ row }">
                <t-tag theme="primary" variant="light">{{ formatPercent(row.min_discount_rate) }}</t-tag>
              </template>
              <template #costRate="{ row }">
                <t-tag theme="warning" variant="light">{{ formatPercent(row.cost_rate) }}</t-tag>
              </template>
              <template #status="{ row }">
                <t-tag :theme="Number(row.status) === 1 ? 'success' : 'default'" variant="light">
                  {{
                    Number(row.status) === 1 ? $t('agentDiscounts.index.enabled') : $t('agentDiscounts.index.disabled')
                  }}
                </t-tag>
              </template>
              <template #remark="{ row }">{{ fieldValue(row.remark) }}</template>
              <template #actions="{ row }">
                <t-space v-if="canManage" size="small">
                  <t-button theme="primary" variant="text" @click="openProductGroupDialog(row)">{{
                    $t('agentDiscounts.index.edit')
                  }}</t-button>
                  <t-button theme="danger" variant="text" @click="removeProductGroup(row)">{{
                    $t('agentDiscounts.index.delete')
                  }}</t-button>
                </t-space>
                <span v-else>-</span>
              </template>
            </t-table>
          </div>

          <!-- 卡片视图：最低折扣率做主数值，成本占比/排序/备注/更新时间进明细行 -->
          <div v-if="isMobile || isCardView" class="product-group-card-list">
            <div
              v-if="productGroups.length"
              class="product-group-card-stack"
              :style="isCardView && !isMobile ? ADMIN_CARD_GRID_STYLE : undefined"
            >
              <mobile-record-card
                v-for="row in productGroups"
                :key="row.id"
                :title="fieldValue(row.name)"
                :subtitle="fieldValue(row.code)"
                :highlight-label="$t('agentDiscounts.index.minRate')"
                :highlight-value="formatPercent(row.min_discount_rate)"
                :status-label="
                  Number(row.status) === 1 ? $t('agentDiscounts.index.enabled') : $t('agentDiscounts.index.disabled')
                "
                :status-theme="Number(row.status) === 1 ? 'success' : 'default'"
                :rows="productGroupCardRows(row)"
                :action-options="productGroupCardActions()"
                @action="(value: unknown) => handleProductGroupCardAction(value, row)"
              />
            </div>
            <t-empty v-else />
          </div>
        </t-card>
      </t-tab-panel>

      <!-- 折扣矩阵 -->
      <t-tab-panel value="matrix" :label="$t('agentDiscounts.index.discountMatrix')">
        <t-card :bordered="false" :loading="loadingMatrix">
          <template #title>{{ $t('agentDiscounts.index.discountMatrix') }}</template>
          <template #subtitle>{{ $t('agentDiscounts.index.discountMatrixSubtitle') }}</template>
          <template #actions>
            <t-space size="small">
              <t-button variant="outline" @click="loadMatrix">{{ $t('agentDiscounts.index.reload') }}</t-button>
              <t-button v-if="canManage" theme="primary" :loading="savingMatrix" @click="saveMatrix">{{
                $t('agentDiscounts.index.saveMatrix')
              }}</t-button>
            </t-space>
          </template>

          <p class="agent-matrix__hint">{{ $t('agentDiscounts.index.matrixHint') }}</p>

          <p v-if="matrixRows.length && agentGroups.length" class="table-scroll-hint">{{ $t('common.scrollHint') }}</p>
          <div v-if="matrixRows.length && agentGroups.length" class="agent-matrix">
            <table>
              <thead>
                <tr>
                  <th>{{ $t('agentDiscounts.index.productDiscountGroups') }}</th>
                  <th v-for="group in agentGroups" :key="group.id">{{ fieldValue(group.name) }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in matrixRows" :key="row.id">
                  <th>
                    <div class="stack-cell">
                      <strong>{{ fieldValue(row.name) }}</strong>
                      <span>{{ $t('agentDiscounts.index.minimum') }} {{ formatPercent(row.min_discount_rate) }}</span>
                    </div>
                  </th>
                  <td v-for="group in agentGroups" :key="`${row.id}-${group.id}`">
                    <t-input-number
                      v-model="matrixModel[cellKey(row.id, group.id)]"
                      theme="normal"
                      :min="0"
                      :max="100"
                      :step="1"
                      :decimal-places="2"
                      :disabled="!canManage"
                      :placeholder="$t('agentDiscounts.index.noDiscount')"
                    />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-else class="agent-matrix__empty">{{ $t('agentDiscounts.index.matrixEmpty') }}</div>
        </t-card>
      </t-tab-panel>

      <!-- 客户折扣矩阵：行同为商品折扣组，列为客户组 -->
      <t-tab-panel value="customer-matrix" :label="$t('agentDiscounts.index.customerDiscountMatrix')">
        <t-card :bordered="false" :loading="loadingCustomerMatrix">
          <template #title>{{ $t('agentDiscounts.index.customerDiscountMatrix') }}</template>
          <template #subtitle>{{ $t('agentDiscounts.index.customerMatrixSubtitle') }}</template>
          <template #actions>
            <t-space size="small">
              <t-button variant="outline" @click="loadCustomerMatrix">{{ $t('agentDiscounts.index.reload') }}</t-button>
              <t-button v-if="canManage" theme="primary" :loading="savingCustomerMatrix" @click="saveCustomerMatrix">{{
                $t('agentDiscounts.index.saveMatrix')
              }}</t-button>
            </t-space>
          </template>

          <p class="agent-matrix__hint">{{ $t('agentDiscounts.index.customerMatrixHint') }}</p>

          <p v-if="customerMatrixRows.length && customerGroups.length" class="table-scroll-hint">
            {{ $t('common.scrollHint') }}
          </p>
          <div v-if="customerMatrixRows.length && customerGroups.length" class="agent-matrix">
            <table>
              <thead>
                <tr>
                  <th>{{ $t('agentDiscounts.index.productDiscountGroups') }}</th>
                  <th v-for="group in customerGroups" :key="group.id">
                    {{ fieldValue(group.name) }}
                    <t-tag v-if="group.is_default" size="small" theme="primary" variant="light">{{
                      $t('agentDiscounts.index.defaultGroup')
                    }}</t-tag>
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in customerMatrixRows" :key="row.id">
                  <th>
                    <div class="stack-cell">
                      <strong>{{ fieldValue(row.name) }}</strong>
                      <span>{{ $t('agentDiscounts.index.minimum') }} {{ formatPercent(row.min_discount_rate) }}</span>
                    </div>
                  </th>
                  <td v-for="group in customerGroups" :key="`c-${row.id}-${group.id}`">
                    <t-input-number
                      v-model="customerMatrixModel[customerCellKey(row.id, group.id)]"
                      theme="normal"
                      :min="0"
                      :max="100"
                      :step="1"
                      :decimal-places="2"
                      :disabled="!canManage"
                      :placeholder="$t('agentDiscounts.index.noDiscount')"
                    />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-else class="agent-matrix__empty">{{ $t('agentDiscounts.index.matrixEmpty') }}</div>
        </t-card>
      </t-tab-panel>
    </t-tabs>

    <!-- 代理组表单 -->
    <t-dialog
      v-model:visible="agentGroupDialogVisible"
      :header="agentGroupForm.id ? $t('agentDiscounts.index.editAgentGroup') : $t('agentDiscounts.index.addAgentGroup')"
      :confirm-btn="{ content: $t('agentDiscounts.index.save'), loading: savingAgentGroup }"
      width="560px"
      @confirm="submitAgentGroup"
    >
      <t-form ref="agentGroupFormRef" :data="agentGroupForm" :rules="agentGroupRules" label-width="110px">
        <div class="agent-form-grid">
          <t-form-item :label="$t('agentDiscounts.index.name')" name="name">
            <t-input
              v-model="agentGroupForm.name"
              :maxlength="50"
              :placeholder="$t('agentDiscounts.index.namePlaceholderAgent')"
            />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.code')" name="code">
            <t-input
              v-model="agentGroupForm.code"
              :maxlength="50"
              :placeholder="$t('agentDiscounts.index.codePlaceholderGold')"
            />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.sortOrder')" name="sort_order">
            <t-input-number v-model="agentGroupForm.sort_order" theme="normal" :min="0" />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.status')" name="status">
            <t-radio-group v-model="agentGroupForm.status">
              <t-radio :value="1">{{ $t('agentDiscounts.index.enabled') }}</t-radio>
              <t-radio :value="0">{{ $t('agentDiscounts.index.disabled') }}</t-radio>
            </t-radio-group>
          </t-form-item>
          <t-form-item
            class="agent-form-span"
            :label="$t('agentDiscounts.index.globalDiscountRate')"
            name="default_discount_rate"
          >
            <t-input-number
              v-model="agentGroupForm.default_discount_rate"
              theme="normal"
              :min="0"
              :max="100"
              :decimal-places="2"
              :step="1"
              :placeholder="$t('agentDiscounts.index.globalRatePlaceholder')"
            />
            <template #help>
              <span>{{ $t('agentDiscounts.index.globalRateHelp') }}</span>
            </template>
          </t-form-item>
          <t-form-item class="agent-form-span" :label="$t('agentDiscounts.index.remark')" name="remark">
            <t-textarea v-model="agentGroupForm.remark" :autosize="{ minRows: 3, maxRows: 5 }" :maxlength="255" />
          </t-form-item>
        </div>
      </t-form>
    </t-dialog>

    <!-- 客户组表单 -->
    <t-dialog
      v-model:visible="customerGroupDialogVisible"
      :header="
        customerGroupForm.id
          ? $t('agentDiscounts.index.editCustomerGroup')
          : $t('agentDiscounts.index.addCustomerGroup')
      "
      :confirm-btn="{ content: $t('agentDiscounts.index.save'), loading: savingCustomerGroup }"
      width="560px"
      @confirm="submitCustomerGroup"
    >
      <t-form ref="customerGroupFormRef" :data="customerGroupForm" :rules="customerGroupRules" label-width="110px">
        <div class="agent-form-grid">
          <t-form-item :label="$t('agentDiscounts.index.name')" name="name">
            <t-input
              v-model="customerGroupForm.name"
              :maxlength="50"
              :placeholder="$t('agentDiscounts.index.namePlaceholderCustomer')"
            />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.code')" name="code">
            <t-input
              v-model="customerGroupForm.code"
              :maxlength="50"
              :placeholder="$t('agentDiscounts.index.codePlaceholderCustomer')"
            />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.sortOrder')" name="sort_order">
            <t-input-number v-model="customerGroupForm.sort_order" theme="normal" :min="0" />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.status')" name="status">
            <t-radio-group v-model="customerGroupForm.status">
              <t-radio :value="1">{{ $t('agentDiscounts.index.enabled') }}</t-radio>
              <t-radio :value="0">{{ $t('agentDiscounts.index.disabled') }}</t-radio>
            </t-radio-group>
          </t-form-item>
          <t-form-item class="agent-form-span" :label="$t('agentDiscounts.index.defaultGroup')" name="is_default">
            <t-switch v-model="customerGroupForm.is_default" />
            <template #help>
              <span>{{ $t('agentDiscounts.index.defaultGroupHelp') }}</span>
            </template>
          </t-form-item>
          <t-form-item
            class="agent-form-span"
            :label="$t('agentDiscounts.index.globalDiscountRate')"
            name="default_discount_rate"
          >
            <t-input-number
              v-model="customerGroupForm.default_discount_rate"
              theme="normal"
              :min="0"
              :max="100"
              :decimal-places="2"
              :step="1"
              :placeholder="$t('agentDiscounts.index.globalRatePlaceholder')"
            />
            <template #help>
              <span>{{ $t('agentDiscounts.index.globalRateHelp') }}</span>
            </template>
          </t-form-item>
          <t-form-item class="agent-form-span" :label="$t('agentDiscounts.index.remark')" name="remark">
            <t-textarea v-model="customerGroupForm.remark" :autosize="{ minRows: 3, maxRows: 5 }" :maxlength="255" />
          </t-form-item>
        </div>
      </t-form>
    </t-dialog>

    <!-- 商品折扣组表单 -->
    <t-dialog
      v-model:visible="productGroupDialogVisible"
      :header="
        productGroupForm.id ? $t('agentDiscounts.index.editDiscountGroup') : $t('agentDiscounts.index.addDiscountGroup')
      "
      :confirm-btn="{ content: $t('agentDiscounts.index.save'), loading: savingProductGroup }"
      width="560px"
      @confirm="submitProductGroup"
    >
      <t-form ref="productGroupFormRef" :data="productGroupForm" :rules="productGroupRules" label-width="130px">
        <div class="agent-form-grid">
          <t-form-item :label="$t('agentDiscounts.index.name')" name="name">
            <t-input
              v-model="productGroupForm.name"
              :maxlength="50"
              :placeholder="$t('agentDiscounts.index.namePlaceholderCloud')"
            />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.code')" name="code">
            <t-input
              v-model="productGroupForm.code"
              :maxlength="50"
              :placeholder="$t('agentDiscounts.index.codePlaceholderCloud')"
            />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.minDiscountRate')" name="min_discount_rate">
            <t-input-number
              v-model="productGroupForm.min_discount_rate"
              theme="normal"
              :min="0"
              :max="100"
              :decimal-places="2"
            />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.costRate')" name="cost_rate">
            <t-input-number
              v-model="productGroupForm.cost_rate"
              theme="normal"
              :min="0"
              :max="100"
              :decimal-places="2"
            />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.sortOrder')" name="sort_order">
            <t-input-number v-model="productGroupForm.sort_order" theme="normal" :min="0" />
          </t-form-item>
          <t-form-item :label="$t('agentDiscounts.index.status')" name="status">
            <t-radio-group v-model="productGroupForm.status">
              <t-radio :value="1">{{ $t('agentDiscounts.index.enabled') }}</t-radio>
              <t-radio :value="0">{{ $t('agentDiscounts.index.disabled') }}</t-radio>
            </t-radio-group>
          </t-form-item>
          <t-form-item class="agent-form-span" :label="$t('agentDiscounts.index.remark')" name="remark">
            <t-textarea v-model="productGroupForm.remark" :autosize="{ minRows: 3, maxRows: 5 }" :maxlength="255" />
          </t-form-item>
        </div>
      </t-form>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import { AddIcon } from 'tdesign-icons-vue-next';
import type { FormInstanceFunctions, FormRule, PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';

import AdminViewModeSwitch from '@/components/admin-view-mode-switch/index.vue';
import { ADMIN_CARD_GRID_STYLE, useAdminViewMode } from '@/composables/useAdminViewMode';

defineOptions({
  name: 'AdminAgentDiscounts',
});

const { mode: viewMode, isCard: isCardView, setMode: setViewMode } = useAdminViewMode('admin-agent-discounts', 'list');

import type {
  AgentGroupDiscountMatrixRow,
  AgentGroupDiscountMatrixSavePayload,
  AgentGroupPayload,
  AgentGroupRecord,
  CustomerGroupDiscountMatrixRow,
  CustomerGroupDiscountMatrixSavePayload,
  CustomerGroupPayload,
  CustomerGroupRecord,
  ProductDiscountGroupPayload,
  ProductDiscountGroupRecord,
} from '@/api/admin';
import { adminApi } from '@/api/admin';
import { AdminPermissions } from '@/constants/permissions';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';
import { fieldValue, formatDateTime } from '@/utils/format';
import { required } from '@/utils/formRules';
import { hasAdminPermission } from '@/utils/permission';
import { errorMessage } from '@/utils/userMessage';

interface AgentGroupForm {
  id: number | string | null;
  name: string;
  code: string;
  status: number;
  default_discount_rate: number | null;
  sort_order: number;
  remark: string;
}

interface ProductGroupForm {
  id: number | string | null;
  name: string;
  code: string;
  min_discount_rate: number;
  cost_rate: number;
  status: number;
  sort_order: number;
  remark: string;
}

interface CustomerGroupForm {
  id: number | string | null;
  name: string;
  code: string;
  status: number;
  is_default: boolean;
  default_discount_rate: number | null;
  sort_order: number;
  remark: string;
}

const activeTab = ref('agent-groups');

const loadingAgentGroups = ref(false);
const loadingProductGroups = ref(false);
const loadingMatrix = ref(false);
const loadingCustomerGroups = ref(false);
const loadingCustomerMatrix = ref(false);
const savingAgentGroup = ref(false);
const savingProductGroup = ref(false);
const savingMatrix = ref(false);
const savingCustomerGroup = ref(false);
const savingCustomerMatrix = ref(false);

const agentGroups = ref<AgentGroupRecord[]>([]);
const productGroups = ref<ProductDiscountGroupRecord[]>([]);
const matrixRows = ref<AgentGroupDiscountMatrixRow[]>([]);
const matrixModel = reactive<Record<string, number | undefined>>({});
const customerGroups = ref<CustomerGroupRecord[]>([]);
const customerMatrixRows = ref<CustomerGroupDiscountMatrixRow[]>([]);
const customerMatrixModel = reactive<Record<string, number | undefined>>({});

const agentGroupDialogVisible = ref(false);
const productGroupDialogVisible = ref(false);
const customerGroupDialogVisible = ref(false);
const agentGroupFormRef = ref<FormInstanceFunctions>();
const productGroupFormRef = ref<FormInstanceFunctions>();
const customerGroupFormRef = ref<FormInstanceFunctions>();

const canManage = computed(() => hasAdminPermission(AdminPermissions.AGENT_DISCOUNT_MANAGE));
const isMobile = useMediaQuery('(max-width: 768px)');

const agentGroupForm = reactive<AgentGroupForm>(createAgentGroupForm());
const productGroupForm = reactive<ProductGroupForm>(createProductGroupForm());
const customerGroupForm = reactive<CustomerGroupForm>(createCustomerGroupForm());

const customerGroupRules: Record<string, FormRule[]> = {
  name: [required(t('agentDiscounts.customerNameRequired'))],
  code: [required(t('agentDiscounts.customerCodeRequired'))],
};

const customerGroupColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'sort_order', title: t('agentDiscounts.index.sortOrder'), width: 90 },
  { colKey: 'group', title: t('agentDiscounts.index.customerGroups'), minWidth: 200 },
  { colKey: 'defaultGroup', title: t('agentDiscounts.index.defaultGroup'), width: 110 },
  { colKey: 'status', title: t('common.status'), width: 110 },
  { colKey: 'remark', title: t('agentDiscounts.index.remark'), minWidth: 180 },
  { colKey: 'updatedAt', title: t('agentDiscounts.index.updatedAt'), width: 170 },
  { colKey: 'actions', title: t('common.action'), fixed: 'right', width: 130 },
];

function createCustomerGroupForm(): CustomerGroupForm {
  return {
    id: null,
    name: '',
    code: '',
    status: 1,
    is_default: false,
    default_discount_rate: null,
    sort_order: 0,
    remark: '',
  };
}

const agentGroupRules: Record<string, FormRule[]> = {
  name: [required(t('agentDiscounts.agentNameRequired'))],
  code: [required(t('agentDiscounts.agentCodeRequired'))],
};

const productGroupRules: Record<string, FormRule[]> = {
  name: [required(t('agentDiscounts.groupNameRequired'))],
  code: [required(t('agentDiscounts.groupCodeRequired'))],
  min_discount_rate: [required(t('agentDiscounts.minRateRequired'))],
  cost_rate: [required(t('agentDiscounts.costRateRequired'))],
};

const agentGroupColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'sort_order', title: t('agentDiscounts.index.sortOrder'), width: 90 },
  { colKey: 'group', title: t('agentDiscounts.index.agentGroups'), minWidth: 220 },
  { colKey: 'status', title: t('common.status'), width: 110 },
  { colKey: 'remark', title: t('agentDiscounts.index.remark'), minWidth: 200 },
  { colKey: 'updatedAt', title: t('agentDiscounts.index.updatedAt'), width: 170 },
  { colKey: 'actions', title: t('common.action'), fixed: 'right', width: 130 },
];

const productGroupColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'sort_order', title: t('agentDiscounts.index.sortOrder'), width: 90 },
  { colKey: 'group', title: t('agentDiscounts.index.productDiscountGroups'), minWidth: 220 },
  { colKey: 'minRate', title: t('agentDiscounts.index.minRate'), width: 130 },
  { colKey: 'costRate', title: t('agentDiscounts.index.costRatio'), width: 130 },
  { colKey: 'status', title: t('common.status'), width: 110 },
  { colKey: 'remark', title: t('agentDiscounts.index.remark'), minWidth: 180 },
  { colKey: 'actions', title: t('common.action'), fixed: 'right', width: 130 },
];

function createAgentGroupForm(): AgentGroupForm {
  return { id: null, name: '', code: '', status: 1, default_discount_rate: null, sort_order: 0, remark: '' };
}

function createProductGroupForm(): ProductGroupForm {
  return { id: null, name: '', code: '', min_discount_rate: 100, cost_rate: 0, status: 1, sort_order: 0, remark: '' };
}

function formatPercent(value: unknown) {
  return `${Number(value || 0).toFixed(2)}%`;
}

// 代理组表格的列：排序、组名/标识、状态、备注、更新时间。
// 卡片沿用同一批字段；全局折扣率虽不在表格列里，但它是这张表最关键的配置值，一并列出。
// 留空表示「不启用全局折扣」，此时不能格式化成 0.00%（那会读成打零折）。
function agentGroupCardRows(row: AgentGroupRecord) {
  const rate = row.default_discount_rate;
  const hasRate = rate !== null && rate !== undefined && rate !== '';
  return [
    { label: 'ID', value: fieldValue(row.id) },
    { label: t('agentDiscounts.index.sortOrder'), value: fieldValue(row.sort_order) },
    { label: t('agentDiscounts.index.globalDiscountRate'), value: hasRate ? formatPercent(rate) : '-' },
    { label: t('agentDiscounts.index.remark'), value: fieldValue(row.remark) },
    { label: t('agentDiscounts.index.updatedAt'), value: formatDateTime(row.updated_at) },
  ];
}

function agentGroupCardActions() {
  if (!canManage.value) return [];
  return [
    { content: t('agentDiscounts.index.edit'), value: 'edit' },
    { content: t('agentDiscounts.index.delete'), value: 'delete', theme: 'error' as const },
  ];
}

function handleAgentGroupCardAction(value: unknown, row: AgentGroupRecord) {
  if (value === 'edit') openAgentGroupDialog(row);
  else if (value === 'delete') removeAgentGroup(row);
}

// 商品折扣组表格的列：排序、组名/标识、最低折扣率、成本占比、状态、备注。
// 最低折扣率作为卡片主数值，其余字段进明细行。
function productGroupCardRows(row: ProductDiscountGroupRecord) {
  return [
    { label: 'ID', value: fieldValue(row.id) },
    { label: t('agentDiscounts.index.costRatio'), value: formatPercent(row.cost_rate) },
    { label: t('agentDiscounts.index.sortOrder'), value: fieldValue(row.sort_order) },
    { label: t('agentDiscounts.index.remark'), value: fieldValue(row.remark) },
  ];
}

function productGroupCardActions() {
  if (!canManage.value) return [];
  return [
    { content: t('agentDiscounts.index.edit'), value: 'edit' },
    { content: t('agentDiscounts.index.delete'), value: 'delete', theme: 'error' as const },
  ];
}

function handleProductGroupCardAction(value: unknown, row: ProductDiscountGroupRecord) {
  if (value === 'edit') openProductGroupDialog(row);
  else if (value === 'delete') removeProductGroup(row);
}

function cellKey(productGroupId: number | string, agentGroupId: number | string) {
  return `${productGroupId}:${agentGroupId}`;
}

function customerCellKey(productGroupId: number | string, customerGroupId: number | string) {
  return `${productGroupId}:${customerGroupId}`;
}

function assertManage() {
  if (canManage.value) return true;
  MessagePlugin.warning(t('agentDiscounts.index.noManagePermission'));
  return false;
}

async function loadAgentGroups() {
  loadingAgentGroups.value = true;
  try {
    agentGroups.value = (await adminApi.agentDiscount.agentGroups.list()) || [];
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.loadAgentsFailed')));
  } finally {
    loadingAgentGroups.value = false;
  }
}

async function loadProductGroups() {
  loadingProductGroups.value = true;
  try {
    productGroups.value = (await adminApi.agentDiscount.productDiscountGroups.list()) || [];
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.loadProductGroupsFailed')));
  } finally {
    loadingProductGroups.value = false;
  }
}

// 保存后会立刻重新加载，而「重新加载」按钮可随时点击，两次 GET 可能交叠返回。
// 用自增序号丢弃过期响应，避免旧折扣值覆盖刚保存的结果、下次保存又把旧值提交回去。
let matrixLoadSeq = 0;

async function loadMatrix() {
  const seq = ++matrixLoadSeq;
  loadingMatrix.value = true;
  try {
    const rows = (await adminApi.agentDiscount.matrix.get()) || [];
    if (seq !== matrixLoadSeq) return;

    matrixRows.value = rows;
    Object.keys(matrixModel).forEach((key) => delete matrixModel[key]);
    rows.forEach((row) => {
      (row.discounts || []).forEach((item) => {
        const key = cellKey(row.id, item.agent_group_id);
        matrixModel[key] = item.discount_rate === null ? undefined : Number(item.discount_rate);
      });
    });
  } catch (error) {
    if (seq !== matrixLoadSeq) return;
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.loadMatrixFailed')));
  } finally {
    if (seq === matrixLoadSeq) {
      loadingMatrix.value = false;
    }
  }
}

function openAgentGroupDialog(row?: AgentGroupRecord) {
  if (!assertManage()) return;
  Object.assign(agentGroupForm, createAgentGroupForm());
  if (row) {
    Object.assign(agentGroupForm, {
      id: row.id,
      name: String(row.name || ''),
      code: String(row.code || ''),
      status: Number(row.status ?? 1),
      default_discount_rate:
        row.default_discount_rate === null ||
        row.default_discount_rate === undefined ||
        row.default_discount_rate === ''
          ? null
          : Number(row.default_discount_rate),
      sort_order: Number(row.sort_order || 0),
      remark: String(row.remark || ''),
    });
  }
  agentGroupDialogVisible.value = true;
}

async function submitAgentGroup() {
  if (!assertManage()) return;
  const valid = await agentGroupFormRef.value?.validate?.();
  if (valid !== true) return;

  const payload: AgentGroupPayload = {
    name: agentGroupForm.name.trim(),
    code: agentGroupForm.code.trim(),
    status: Number(agentGroupForm.status ?? 1),
    default_discount_rate:
      agentGroupForm.default_discount_rate === null || agentGroupForm.default_discount_rate === undefined
        ? null
        : Number(agentGroupForm.default_discount_rate),
    sort_order: Number(agentGroupForm.sort_order || 0),
    remark: agentGroupForm.remark.trim() || null,
  };

  savingAgentGroup.value = true;
  try {
    if (agentGroupForm.id) {
      await adminApi.agentDiscount.agentGroups.update(agentGroupForm.id, payload);
      MessagePlugin.success(t('agentDiscounts.messages.agentGroupUpdated'));
    } else {
      await adminApi.agentDiscount.agentGroups.create(payload);
      MessagePlugin.success(t('agentDiscounts.messages.agentGroupCreated'));
    }
    agentGroupDialogVisible.value = false;
    await loadAgentGroups();
    await loadMatrix();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.saveAgentFailed')));
  } finally {
    savingAgentGroup.value = false;
  }
}

function removeAgentGroup(row: AgentGroupRecord) {
  if (!assertManage()) return;
  const dialog = DialogPlugin.confirm({
    header: t('agentDiscounts.deleteAgentTitle'),
    body: t('agentDiscounts.deleteAgentConfirm', { name: fieldValue(row.name) }),
    confirmBtn: { content: t('agentDiscounts.confirmDelete'), theme: 'danger' },
    async onConfirm() {
      try {
        await adminApi.agentDiscount.agentGroups.delete(row.id);
        MessagePlugin.success(t('agentDiscounts.messages.agentGroupDeleted'));
        dialog.destroy();
        await loadAgentGroups();
        await loadMatrix();
      } catch (error) {
        MessagePlugin.error(errorMessage(error, t('agentDiscounts.deleteAgentFailed')));
      }
    },
  });
}

function openProductGroupDialog(row?: ProductDiscountGroupRecord) {
  if (!assertManage()) return;
  Object.assign(productGroupForm, createProductGroupForm());
  if (row) {
    Object.assign(productGroupForm, {
      id: row.id,
      name: String(row.name || ''),
      code: String(row.code || ''),
      min_discount_rate: Number(row.min_discount_rate ?? 100),
      cost_rate: Number(row.cost_rate ?? 0),
      status: Number(row.status ?? 1),
      sort_order: Number(row.sort_order || 0),
      remark: String(row.remark || ''),
    });
  }
  productGroupDialogVisible.value = true;
}

async function submitProductGroup() {
  if (!assertManage()) return;
  const valid = await productGroupFormRef.value?.validate?.();
  if (valid !== true) return;

  const payload: ProductDiscountGroupPayload = {
    name: productGroupForm.name.trim(),
    code: productGroupForm.code.trim(),
    min_discount_rate: Number(productGroupForm.min_discount_rate ?? 0),
    cost_rate: Number(productGroupForm.cost_rate ?? 0),
    status: Number(productGroupForm.status ?? 1),
    sort_order: Number(productGroupForm.sort_order || 0),
    remark: productGroupForm.remark.trim() || null,
  };

  savingProductGroup.value = true;
  try {
    if (productGroupForm.id) {
      await adminApi.agentDiscount.productDiscountGroups.update(productGroupForm.id, payload);
      MessagePlugin.success(t('agentDiscounts.messages.productGroupUpdated'));
    } else {
      await adminApi.agentDiscount.productDiscountGroups.create(payload);
      MessagePlugin.success(t('agentDiscounts.messages.productGroupCreated'));
    }
    productGroupDialogVisible.value = false;
    await loadProductGroups();
    await loadMatrix();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.saveProductGroupFailed')));
  } finally {
    savingProductGroup.value = false;
  }
}

function removeProductGroup(row: ProductDiscountGroupRecord) {
  if (!assertManage()) return;
  const dialog = DialogPlugin.confirm({
    header: t('agentDiscounts.deleteProductGroupTitle'),
    body: t('agentDiscounts.deleteProductGroupConfirm', { name: fieldValue(row.name) }),
    confirmBtn: { content: t('agentDiscounts.confirmDelete'), theme: 'danger' },
    async onConfirm() {
      try {
        await adminApi.agentDiscount.productDiscountGroups.delete(row.id);
        MessagePlugin.success(t('agentDiscounts.messages.productGroupDeleted'));
        dialog.destroy();
        await loadProductGroups();
        await loadMatrix();
      } catch (error) {
        MessagePlugin.error(errorMessage(error, t('agentDiscounts.deleteProductGroupFailed')));
      }
    },
  });
}

async function saveMatrix() {
  if (!assertManage()) return;

  // 后端 items.*.discount_rate 是 required|numeric，空格子不能带 null 提交，
  // 否则整批 422、连填好的格子一起保存不进去；空格子直接不提交。
  const items: AgentGroupDiscountMatrixSavePayload['items'] = [];
  const belowMinimum: string[] = [];

  matrixRows.value.forEach((row) => {
    const minimum = Number(row.min_discount_rate ?? 0);
    agentGroups.value.forEach((group) => {
      const value = matrixModel[cellKey(row.id, group.id)];
      if (value === undefined || value === null || Number.isNaN(Number(value))) return;

      const rate = Number(value);
      // 后端保存时同样按库里的最低折扣率拦截，这里先拦一道是为了能指出具体是哪个格子——
      // 后端返回的报错只说“折扣率不能低于最低折扣率”，不带行列信息。
      if (rate < minimum) {
        belowMinimum.push(`${fieldValue(row.name)} × ${fieldValue(group.name)}`);
      }
      items.push({ agent_group_id: group.id, product_discount_group_id: row.id, discount_rate: rate });
    });
  });

  if (belowMinimum.length) {
    MessagePlugin.error(t('agentDiscounts.belowMinimum', { groups: belowMinimum.join('、') }));
    return;
  }

  if (!items.length) {
    MessagePlugin.warning(t('agentDiscounts.messages.noDiscountToSave'));
    return;
  }

  savingMatrix.value = true;
  try {
    await adminApi.agentDiscount.matrix.save({ items });
    MessagePlugin.success(t('agentDiscounts.messages.matrixSaved'));
    await loadMatrix();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.saveMatrixFailed')));
  } finally {
    savingMatrix.value = false;
  }
}

// 客户组加载与矩阵：与代理层同一套「自增序号丢弃过期响应」模式，
// 客户矩阵同样存在「保存后立刻重载」与「手动重载」交叠的可能。
let customerMatrixLoadSeq = 0;

async function loadCustomerGroups() {
  loadingCustomerGroups.value = true;
  try {
    customerGroups.value = (await adminApi.agentDiscount.customerGroups.list()) || [];
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.loadAgentsFailed')));
  } finally {
    loadingCustomerGroups.value = false;
  }
}

async function loadCustomerMatrix() {
  const seq = ++customerMatrixLoadSeq;
  loadingCustomerMatrix.value = true;
  try {
    const rows = (await adminApi.agentDiscount.customerMatrix.get()) || [];
    if (seq !== customerMatrixLoadSeq) return;

    customerMatrixRows.value = rows;
    Object.keys(customerMatrixModel).forEach((key) => delete customerMatrixModel[key]);
    rows.forEach((row) => {
      (row.discounts || []).forEach((item) => {
        const key = customerCellKey(row.id, item.customer_group_id);
        customerMatrixModel[key] = item.discount_rate === null ? undefined : Number(item.discount_rate);
      });
    });
  } catch (error) {
    if (seq !== customerMatrixLoadSeq) return;
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.loadMatrixFailed')));
  } finally {
    if (seq === customerMatrixLoadSeq) {
      loadingCustomerMatrix.value = false;
    }
  }
}

function openCustomerGroupDialog(row?: CustomerGroupRecord) {
  if (!assertManage()) return;
  Object.assign(customerGroupForm, createCustomerGroupForm());
  if (row) {
    Object.assign(customerGroupForm, {
      id: row.id,
      name: String(row.name || ''),
      code: String(row.code || ''),
      status: Number(row.status ?? 1),
      is_default: Boolean(row.is_default),
      default_discount_rate:
        row.default_discount_rate === null ||
        row.default_discount_rate === undefined ||
        row.default_discount_rate === ''
          ? null
          : Number(row.default_discount_rate),
      sort_order: Number(row.sort_order || 0),
      remark: String(row.remark || ''),
    });
  }
  customerGroupDialogVisible.value = true;
}

async function submitCustomerGroup() {
  if (!assertManage()) return;
  const valid = await customerGroupFormRef.value?.validate?.();
  if (valid !== true) return;

  const payload: CustomerGroupPayload = {
    name: customerGroupForm.name.trim(),
    code: customerGroupForm.code.trim(),
    status: Number(customerGroupForm.status ?? 1),
    is_default: Boolean(customerGroupForm.is_default),
    default_discount_rate:
      customerGroupForm.default_discount_rate === null || customerGroupForm.default_discount_rate === undefined
        ? null
        : Number(customerGroupForm.default_discount_rate),
    sort_order: Number(customerGroupForm.sort_order || 0),
    remark: customerGroupForm.remark.trim() || null,
  };

  savingCustomerGroup.value = true;
  try {
    if (customerGroupForm.id) {
      await adminApi.agentDiscount.customerGroups.update(customerGroupForm.id, payload);
      MessagePlugin.success(t('agentDiscounts.messages.customerGroupUpdated'));
    } else {
      await adminApi.agentDiscount.customerGroups.create(payload);
      MessagePlugin.success(t('agentDiscounts.messages.customerGroupCreated'));
    }
    customerGroupDialogVisible.value = false;
    await loadCustomerGroups();
    await loadCustomerMatrix();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.saveAgentFailed')));
  } finally {
    savingCustomerGroup.value = false;
  }
}

function removeCustomerGroup(row: CustomerGroupRecord) {
  if (!assertManage()) return;
  const dialog = DialogPlugin.confirm({
    header: t('agentDiscounts.deleteCustomerTitle'),
    body: t('agentDiscounts.deleteCustomerConfirm', { name: fieldValue(row.name) }),
    confirmBtn: { content: t('agentDiscounts.confirmDelete'), theme: 'danger' },
    async onConfirm() {
      try {
        await adminApi.agentDiscount.customerGroups.delete(row.id);
        MessagePlugin.success(t('agentDiscounts.messages.customerGroupDeleted'));
        dialog.destroy();
        await loadCustomerGroups();
        await loadCustomerMatrix();
      } catch (error) {
        MessagePlugin.error(errorMessage(error, t('agentDiscounts.deleteAgentFailed')));
      }
    },
  });
}

async function saveCustomerMatrix() {
  if (!assertManage()) return;

  // 与代理矩阵同口径：空格子不提交（后端 discount_rate 是 required），先按行的
  // 最低折扣率拦一道，让报错能指出具体哪个格子，而不是后端笼统的一句拒绝。
  const items: CustomerGroupDiscountMatrixSavePayload['items'] = [];
  const belowMinimum: string[] = [];

  customerMatrixRows.value.forEach((row) => {
    const minimum = Number(row.min_discount_rate ?? 0);
    customerGroups.value.forEach((group) => {
      const value = customerMatrixModel[customerCellKey(row.id, group.id)];
      if (value === undefined || value === null || Number.isNaN(Number(value))) return;

      const rate = Number(value);
      if (rate < minimum) {
        belowMinimum.push(`${fieldValue(row.name)} × ${fieldValue(group.name)}`);
      }
      items.push({ customer_group_id: group.id, product_discount_group_id: row.id, discount_rate: rate });
    });
  });

  if (belowMinimum.length) {
    MessagePlugin.error(t('agentDiscounts.belowMinimum', { groups: belowMinimum.join('、') }));
    return;
  }

  if (!items.length) {
    MessagePlugin.warning(t('agentDiscounts.messages.noDiscountToSave'));
    return;
  }

  savingCustomerMatrix.value = true;
  try {
    await adminApi.agentDiscount.customerMatrix.save({ items });
    MessagePlugin.success(t('agentDiscounts.messages.matrixSaved'));
    await loadCustomerMatrix();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('agentDiscounts.saveMatrixFailed')));
  } finally {
    savingCustomerMatrix.value = false;
  }
}

onMounted(async () => {
  await Promise.all([loadAgentGroups(), loadProductGroups(), loadCustomerGroups()]);
  await Promise.all([loadMatrix(), loadCustomerMatrix()]);
});
</script>
