<template>
  <section class="client-tickets">
    <t-card class="ticket-filter-card" :bordered="false">
      <div class="ticket-filter-bar">
        <t-input
          v-model="filters.keyword"
          class="ticket-filter-bar__search"
          clearable
          :placeholder="$t('tickets.searchPlaceholder')"
          @enter="handleSearch"
          @clear="handleSearch"
        />
        <t-select v-model="filters.status" clearable :placeholder="$t('tickets.allStatus')" @change="handleSearch">
          <t-option v-for="item in TICKET_STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <div class="ticket-filter-actions">
          <t-button theme="primary" @click="openCreateDialog">
            <template #icon><add-icon /></template>
            {{ $t('tickets.createTitle') }}
          </t-button>
        </div>
      </div>
    </t-card>

    <section class="ticket-list-card">
      <data-state
        :loading-text="$t('shared.state.loading')"
        :empty-text="$t('shared.state.empty')"
        :loading="loading"
        :empty="!list.length"
        :description="$t('tickets.empty')"
        :error="!!listError"
        :error-text="$t('common.loadFailed')"
        :error-detail="listError"
        :retry-text="$t('common.retry')"
        @retry="loadTickets"
      >
        <div class="ticket-table-shell">
          <t-table row-key="id" :data="list" :columns="columns" :pagination="null" hover>
            <template #subject="{ row }">
              <button type="button" class="ticket-link" @click="openDetail(row)">
                #{{ row.id }} {{ row.subject || '--' }}
              </button>
            </template>
            <template #status="{ row }">
              <t-tag :theme="resolveTicketTagTheme(row.status)" variant="light">
                {{ resolveTicketStatusLabel(row.status) }}
              </t-tag>
            </template>
            <template #priority="{ row }">
              <t-tag :theme="resolvePriorityTheme(row.priority)" variant="light">
                {{ resolvePriorityLabel(row.priority) }}
              </t-tag>
            </template>
            <template #updated_at="{ row }">{{ formatTicketTime(row.updated_at) }}</template>
            <template #operation="{ row }">
              <t-button size="small" theme="primary" variant="text" @click="openDetail(row)">{{
                t('tickets.viewThread')
              }}</t-button>
            </template>
          </t-table>
        </div>

        <div class="mobile-ticket-list">
          <button v-for="row in list" :key="row.id" type="button" class="mobile-ticket-card" @click="openDetail(row)">
            <span class="mobile-ticket-card__top">
              <strong>#{{ row.id }}</strong>
              <t-tag :theme="resolveTicketTagTheme(row.status)" variant="light">{{
                resolveTicketStatusLabel(row.status)
              }}</t-tag>
            </span>
            <span class="mobile-ticket-card__title">{{ row.subject || '--' }}</span>
            <span class="mobile-ticket-card__meta">
              <span>{{ $t('tickets.priorityPrefix', { value: resolvePriorityLabel(row.priority) }) }}</span>
              <span>{{ formatTicketTime(row.updated_at) }}</span>
            </span>
          </button>
        </div>
      </data-state>
    </section>

    <div v-if="total > 0" class="ticket-pagination">
      <t-pagination
        v-model="filters.page"
        v-model:page-size="filters.page_size"
        :total="total"
        :page-size-options="[10, 20, 50]"
        show-total
        @change="loadTickets"
        @page-size-change="handlePageSizeChange"
      />
    </div>

    <t-dialog
      v-model:visible="createVisible"
      dialog-class-name="ticket-create-dialog"
      :header="$t('tickets.createTitle')"
      width="min(44rem, calc(100vw - var(--td-comp-margin-xl)))"
      destroy-on-close
      :confirm-btn="{
        content: $t('tickets.createTitle'),
        loading: creating,
        disabled: !createForm.subject.trim() || uploading,
      }"
      :cancel-btn="$t('common.cancel')"
      @confirm="submitTicket"
      @close="closeCreateDialog"
    >
      <t-form label-align="top" class="ticket-create-form">
        <t-form-item :label="$t('tickets.categoryLabel')" required-mark>
          <t-select v-model="createForm.department">
            <t-option
              v-for="item in TICKET_DEPARTMENT_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </t-select>
        </t-form-item>
        <t-form-item :label="$t('tickets.subjectLabel')" required-mark>
          <t-input v-model="createForm.subject" maxlength="200" :placeholder="$t('tickets.subjectPlaceholder')" />
        </t-form-item>
        <t-form-item :label="$t('tickets.relatedServiceLabel')">
          <t-select
            v-model="createForm.service_id"
            clearable
            filterable
            :loading="serviceLoading"
            :placeholder="$t('tickets.relatedServicePlaceholder')"
          >
            <t-option v-for="item in serviceSelectOptions" :key="item.value" :label="item.label" :value="item.value" />
          </t-select>
        </t-form-item>
        <t-form-item :label="$t('tickets.columnPriority')">
          <t-select v-model="createForm.priority">
            <t-option
              v-for="item in TICKET_PRIORITY_OPTIONS"
              :key="item.value"
              :label="item.label"
              :value="item.value"
            />
          </t-select>
        </t-form-item>
        <t-form-item :label="$t('tickets.descriptionLabel')">
          <t-textarea
            v-model="createForm.content"
            :autosize="{ minRows: 5, maxRows: 8 }"
            maxlength="10000"
            :placeholder="$t('tickets.descriptionPlaceholder')"
          />
        </t-form-item>
        <t-form-item :label="$t('tickets.attachmentLabel')">
          <div class="ticket-attachment-box">
            <label class="upload-trigger">
              <input type="file" accept=".jpg,.jpeg,.png,.webp" multiple @change="handleCreateUpload" />
              <span><add-icon /> {{ $t('tickets.uploadImage') }}</span>
            </label>
            <span class="upload-tip">{{ $t('tickets.uploadTip') }}</span>
            <div v-if="uploadFiles.length" class="attachment-list">
              <button
                v-for="(file, index) in uploadFiles"
                :key="file.id || file.path || index"
                type="button"
                class="attachment-thumb"
                @click="previewUploadFile(file)"
              >
                <img :src="file.url || file.path" :alt="$t('tickets.attachmentAlt')" />
                <span @click.stop="removeUploadFile(index)">{{ $t('tickets.remove') }}</span>
              </button>
            </div>
          </div>
        </t-form-item>
      </t-form>
    </t-dialog>

    <t-dialog
      v-model:visible="previewVisible"
      :header="$t('tickets.attachmentPreview')"
      width="min(45rem, calc(100vw - var(--td-comp-margin-xl)))"
    >
      <img v-if="previewUrl" :src="previewUrl" class="preview-image" :alt="$t('tickets.attachmentPreview')" />
    </t-dialog>
  </section>
</template>
<script setup lang="ts">
import DataState from '@shared/user-v3/components/DataState.vue';
import { AddIcon } from 'tdesign-icons-vue-next';
import type { PrimaryTableCol } from 'tdesign-vue-next';
import { onMounted } from 'vue';

import {
  formatTicketTime,
  resolvePriorityLabel,
  resolvePriorityTheme,
  resolveTicketStatusLabel,
  resolveTicketTagTheme,
  TICKET_DEPARTMENT_OPTIONS,
  TICKET_PRIORITY_OPTIONS,
  TICKET_STATUS_OPTIONS,
  useTicketList,
} from '@/domains/support/useTickets';
import { t } from '@/locales';

const {
  loading,
  creating,
  serviceLoading,
  createVisible,
  uploading,
  list,
  total,
  listError,
  filters,
  createForm,
  serviceSelectOptions,
  uploadFiles,
  previewVisible,
  previewUrl,
  loadTickets,
  handleSearch,
  handlePageSizeChange,
  openCreateDialog,
  closeCreateDialog,
  uploadTicketImage,
  removeUploadFile,
  previewUploadFile,
  submitTicket,
  openDetail,
} = useTicketList();

const columns: PrimaryTableCol[] = [
  // 主题可能是不含空格的超长串：加 ellipsis 让单元格单行省略，不撑行高
  { colKey: 'subject', title: t('tickets.columnSubject'), minWidth: '18rem', ellipsis: true },
  { colKey: 'status', title: t('common.status'), width: '8rem' },
  { colKey: 'priority', title: t('tickets.columnPriority'), width: '8rem' },
  { colKey: 'updated_at', title: t('tickets.columnUpdatedAt'), minWidth: '12rem' },
  { colKey: 'operation', title: t('common.action'), width: '8rem', align: 'right' },
];

async function handleCreateUpload(event: Event) {
  const input = event.target as HTMLInputElement;
  const files = Array.from(input.files || []);
  for (const file of files) {
    await uploadTicketImage(file);
  }
  input.value = '';
}

onMounted(() => {
  void loadTickets();
});
</script>
<style scoped lang="less">
.client-tickets {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
  // padding 由 Starter 布局层统一提供
}

.ticket-filter-card {
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
}

.ticket-filter-bar {
  display: grid;
  grid-template-columns: minmax(16rem, 1fr) minmax(10rem, 0.45fr) auto;
  gap: var(--td-comp-margin-s);
  align-items: center;
}

.ticket-filter-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
  justify-content: flex-end;
}

.ticket-link {
  padding: 0;
  color: var(--td-brand-color);
  font: var(--td-font-body-medium);
  text-align: left;
  cursor: pointer;
  background: transparent;
  border: 0;
}

.mobile-ticket-list {
  display: none;
}

.mobile-ticket-card {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
  width: 100%;
  padding: 0.875rem 0.875rem 0.75rem;
  overflow: hidden;
  color: var(--td-text-color-primary);
  text-align: left;
  cursor: pointer;
  background: var(--td-bg-color-container);
  border: 0.0625rem solid var(--td-component-stroke);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
}

.mobile-ticket-card__top,
.mobile-ticket-card__meta {
  display: flex;
  gap: var(--td-comp-margin-s);
  align-items: center;
  justify-content: space-between;
}

.mobile-ticket-card__top {
  padding-bottom: 0.625rem;
  border-bottom: 0.0625rem solid var(--td-component-stroke);
}

.mobile-ticket-card__title {
  overflow-wrap: anywhere;
  color: var(--td-text-color-primary);
  font: var(--td-font-body-large);
  font-weight: 600;
}

.mobile-ticket-card__meta {
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

.ticket-pagination {
  display: flex;
  justify-content: flex-end;
}

/* 提交工单弹窗内容高：整窗不超出视口，表单在内部滚动，确认按钮常驻可见 */
:global(.ticket-create-dialog .t-dialog__body) {
  max-height: calc(90vh - 140px);
  overflow-y: auto;
}

.ticket-create-form {
  display: grid;
  gap: var(--td-comp-margin-s);
}

.ticket-attachment-box {
  display: grid;
  gap: var(--td-comp-margin-s);
}

.upload-trigger {
  display: inline-flex;
  width: fit-content;
  cursor: pointer;

  input {
    display: none;
  }

  span {
    display: inline-flex;
    gap: var(--td-comp-margin-xs);
    align-items: center;
    padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
    color: var(--td-brand-color);
    background: var(--td-brand-color-light);
    border: thin solid var(--td-brand-color-light);
    border-radius: var(--td-radius-medium);
  }
}

.upload-tip {
  color: var(--td-text-color-placeholder);
  font: var(--td-font-body-small);
}

.attachment-list {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
}

.attachment-thumb {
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

  span {
    position: absolute;
    right: 0;
    bottom: 0;
    left: 0;
    color: var(--td-text-color-anti);
    font: var(--td-font-body-small);
    text-align: center;
    background: var(--td-mask-active);
  }
}

.preview-image {
  display: block;
  width: 100%;
}

@media (width < @screen-sm-rem) {
  .client-tickets {
    padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
  }

  .ticket-filter-card :deep(.t-card__body) {
    padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
  }

  .ticket-filter-bar {
    grid-template-columns: repeat(2, minmax(0, 1fr));

    > :first-child {
      grid-column: 1 / -1;
    }
  }

  .ticket-filter-actions {
    justify-content: flex-start;
  }

  .ticket-filter-actions :deep(.t-button) {
    width: 100%;
    min-height: var(--td-comp-size-l);
  }

  .ticket-pagination {
    justify-content: flex-start;
    overflow-x: auto;
  }

  .ticket-table-shell {
    display: none;
  }

  .mobile-ticket-list {
    display: grid;
    gap: 0.75rem;
  }
}
</style>
