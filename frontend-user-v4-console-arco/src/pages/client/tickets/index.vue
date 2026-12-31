<template>
  <section class="client-tickets">
    <header class="client-page-heading">
      <h1>{{ $t('client.dashboard.quickTicketSupport') }}</h1>
    </header>

    <a-card class="ticket-filter-card" :bordered="false">
      <div class="ticket-filter-bar">
        <a-input
          v-model="filters.keyword"
          :input-attrs="{ 'aria-label': $t('tickets.searchPlaceholder') }"
          class="ticket-filter-bar__search"
          allow-clear
          :placeholder="$t('tickets.searchPlaceholder')"
          @press-enter="handleSearch"
          @clear="handleSearch"
        />
        <a-select
          v-model="filters.status"
          role="combobox"
          :aria-label="$t('tickets.allStatus')"
          allow-clear
          :placeholder="$t('tickets.allStatus')"
          @change="handleSearch"
        >
          <a-option
            v-for="item in TICKET_STATUS_OPTIONS"
            :key="item.value"
            role="option"
            :aria-selected="filters.status === item.value"
            :label="item.label"
            :value="item.value"
          />
        </a-select>
        <div class="ticket-filter-actions">
          <a-button type="primary" @click="openCreateDialog">
            <template #icon><add-icon /></template>
            {{ $t('tickets.createTitle') }}
          </a-button>
        </div>
      </div>
    </a-card>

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
          <a-table row-key="id" :data="list" :columns="columns" :pagination="false" hoverable>
            <template #subject="{ record: row }">
              <button type="button" class="ticket-link" @click="openDetail(row)">
                #{{ row.id }} {{ row.subject || '--' }}
              </button>
            </template>
            <template #status="{ record: row }">
              <a-tag :color="resolveTicketTagTheme(row.status)">
                {{ resolveTicketStatusLabel(row.status) }}
              </a-tag>
            </template>
            <template #priority="{ record: row }">
              <a-tag :color="resolvePriorityTheme(row.priority)">
                {{ resolvePriorityLabel(row.priority) }}
              </a-tag>
            </template>
            <template #updated_at="{ record: row }">{{ formatTicketTime(row.updated_at) }}</template>
            <template #operation="{ record: row }">
              <a-button size="small" type="text" @click="openDetail(row)">{{ t('tickets.viewThread') }}</a-button>
            </template>
          </a-table>
        </div>

        <div class="mobile-ticket-list">
          <button v-for="row in list" :key="row.id" type="button" class="mobile-ticket-card" @click="openDetail(row)">
            <span class="mobile-ticket-card__top">
              <strong>#{{ row.id }}</strong>
              <a-tag :color="resolveTicketTagTheme(row.status)">{{ resolveTicketStatusLabel(row.status) }}</a-tag>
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
      <a-pagination
        v-model:current="filters.page"
        v-model:page-size="filters.page_size"
        :total="total"
        :page-size-options="[10, 20, 50]"
        show-total
        show-page-size
        @change="loadTickets"
        @page-size-change="handlePageSizeChange"
      />
    </div>

    <a-modal
      v-model:visible="createVisible"
      modal-class="ticket-create-dialog"
      :title="$t('tickets.createTitle')"
      width="min(44rem, calc(100vw - 32px))"
      unmount-on-close
      role="dialog"
      aria-modal="true"
      :aria-label="$t('tickets.createTitle')"
      :cancel-text="$t('common.cancel')"
      :ok-text="$t('tickets.createTitle')"
      :ok-loading="creating"
      :ok-button-props="{ disabled: !createForm.subject.trim() || uploading }"
      :on-before-ok="submitTicket"
      @cancel="closeCreateDialog"
    >
      <a-form :model="createForm" layout="vertical" class="ticket-create-form">
        <a-form-item :label="$t('tickets.categoryLabel')" required>
          <a-select v-model="createForm.department" role="combobox" :aria-label="$t('tickets.categoryLabel')">
            <a-option
              v-for="item in TICKET_DEPARTMENT_OPTIONS"
              :key="item.value"
              role="option"
              :aria-selected="createForm.department === item.value"
              :label="item.label"
              :value="item.value"
            />
          </a-select>
        </a-form-item>
        <a-form-item :label="$t('tickets.subjectLabel')" required>
          <a-input
            v-model="createForm.subject"
            :input-attrs="{ 'aria-label': $t('tickets.subjectLabel') }"
            :max-length="200"
            :placeholder="$t('tickets.subjectPlaceholder')"
          />
        </a-form-item>
        <a-form-item :label="$t('tickets.relatedServiceLabel')">
          <a-select
            v-model="createForm.service_id"
            role="combobox"
            :aria-label="$t('tickets.relatedServiceLabel')"
            allow-clear
            allow-search
            :loading="serviceLoading"
            :placeholder="$t('tickets.relatedServicePlaceholder')"
          >
            <a-option
              v-for="item in serviceSelectOptions"
              :key="item.value"
              role="option"
              :aria-selected="createForm.service_id === item.value"
              :label="item.label"
              :value="item.value"
            />
          </a-select>
        </a-form-item>
        <a-form-item :label="$t('tickets.columnPriority')">
          <a-select v-model="createForm.priority" role="combobox" :aria-label="$t('tickets.columnPriority')">
            <a-option
              v-for="item in TICKET_PRIORITY_OPTIONS"
              :key="item.value"
              role="option"
              :aria-selected="createForm.priority === item.value"
              :label="item.label"
              :value="item.value"
            />
          </a-select>
        </a-form-item>
        <a-form-item :label="$t('tickets.descriptionLabel')">
          <a-textarea
            v-model="createForm.content"
            :textarea-attrs="{ 'aria-label': $t('tickets.descriptionLabel') }"
            :auto-size="{ minRows: 5, maxRows: 8 }"
            :max-length="10000"
            :placeholder="$t('tickets.descriptionPlaceholder')"
          />
        </a-form-item>
        <a-form-item :label="$t('tickets.attachmentLabel')">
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
        </a-form-item>
      </a-form>
    </a-modal>

    <a-modal
      v-model:visible="previewVisible"
      :title="$t('tickets.attachmentPreview')"
      width="min(45rem, calc(100vw - 32px))"
      role="dialog"
      aria-modal="true"
      :aria-label="$t('tickets.attachmentPreview')"
      :footer="false"
    >
      <img v-if="previewUrl" :src="previewUrl" class="preview-image" :alt="$t('tickets.attachmentPreview')" />
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';
import { IconPlus as AddIcon } from '@arco-design/web-vue/es/icon';
import { onMounted } from 'vue';

import DataState from '@/components/state/DataState.vue';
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

// 主题可能是不含空格的超长串：加 ellipsis 让单元格单行省略，不撑行高
const columns: TableColumnData[] = [
  { dataIndex: 'subject', slotName: 'subject', title: t('tickets.columnSubject'), minWidth: 288, ellipsis: true },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 128 },
  { dataIndex: 'priority', slotName: 'priority', title: t('tickets.columnPriority'), width: 128 },
  { dataIndex: 'updated_at', slotName: 'updated_at', title: t('tickets.columnUpdatedAt'), minWidth: 192 },
  { dataIndex: 'operation', slotName: 'operation', title: t('common.action'), width: 128, align: 'right' },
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
  gap: var(--fs-content-inset);
}

.ticket-filter-bar {
  display: grid;
  grid-template-columns: minmax(16rem, 1fr) minmax(10rem, 0.45fr) auto;
  gap: 12px;
  align-items: center;
}

.ticket-filter-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  justify-content: flex-end;
}

.ticket-link {
  max-width: 100%;
  padding: 0;
  overflow: hidden;
  color: rgb(var(--primary-6));
  font-size: var(--fs-body-size);
  line-height: 1.5;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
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
  gap: 12px;
  width: 100%;
  padding: 0.875rem 0.875rem 0.75rem;
  overflow: hidden;
  color: var(--color-text-1);
  text-align: left;
  cursor: pointer;
  background: var(--color-bg-2);
  border: 0.0625rem solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
  box-shadow: var(--fs-panel-shadow);
}

.mobile-ticket-card__top,
.mobile-ticket-card__meta {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
}

.mobile-ticket-card__top {
  padding-bottom: 0.625rem;
  border-bottom: 0.0625rem solid var(--color-border-2);
}

.mobile-ticket-card__title {
  overflow-wrap: anywhere;
  color: var(--color-text-1);
  font-size: 16px;
  line-height: 1.5;
  font-weight: 600;
}

.mobile-ticket-card__meta {
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.ticket-pagination {
  display: flex;
  justify-content: flex-end;
}

/* 提交工单弹窗内容高：整窗不超出视口，表单在内部滚动，确认按钮常驻可见 */
:global(.ticket-create-dialog .arco-modal-body) {
  max-height: calc(90vh - 140px);
  overflow-y: auto;
}

.ticket-create-form {
  display: grid;
  gap: 16px;

  :deep(.arco-form-item) {
    margin-bottom: 0;
  }
}

.ticket-attachment-box {
  display: grid;
  gap: 12px;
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
    gap: 8px;
    align-items: center;
    padding: 8px 16px;
    color: rgb(var(--primary-6));
    background: var(--color-primary-light-1);
    border: thin solid var(--color-primary-light-1);
    border-radius: var(--border-radius-medium);
  }
}

.upload-tip {
  color: var(--color-text-3);
  font-size: 12px;
  line-height: 1.5;
}

.attachment-list {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}

.attachment-thumb {
  position: relative;
  width: 72px;
  height: 72px;
  padding: 0;
  overflow: hidden;
  cursor: pointer;
  background: var(--color-bg-2);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);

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
    color: var(--color-white);
    font-size: 12px;
    line-height: 1.5;
    text-align: center;
    background: var(--color-mask-bg);
  }
}

.preview-image {
  display: block;
  width: 100%;
}

@media (width < @screen-sm-rem) {
  .ticket-filter-bar {
    grid-template-columns: repeat(2, minmax(0, 1fr));

    > :first-child {
      grid-column: 1 / -1;
    }
  }

  .ticket-filter-actions {
    justify-content: flex-start;
  }

  .ticket-filter-actions :deep(.arco-btn) {
    width: 100%;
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
