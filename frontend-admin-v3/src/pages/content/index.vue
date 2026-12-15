<template>
  <div class="content-page">
    <t-card :bordered="false">
      <div class="content-filter">
        <t-input
          v-model="filters.keyword"
          clearable
          :placeholder="$t('content.index.searchPlaceholder', { label: articleLabel })"
          @enter="handleSearch"
          @clear="handleSearch"
        >
          <template #suffix-icon><search-icon /></template>
        </t-input>
        <t-select
          v-model="filters.category_id"
          clearable
          filterable
          :placeholder="$t('content.index.allCategories')"
          @change="handleSearch"
        >
          <t-option v-for="item in categories" :key="item.id" :label="fieldValue(item.name)" :value="item.id" />
        </t-select>
        <t-select
          v-model="filters.status"
          clearable
          :placeholder="$t('content.index.allStatus')"
          @change="handleSearch"
        >
          <t-option v-for="item in statusOptions" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-select
          v-model="filters.is_pinned"
          clearable
          :placeholder="$t('content.index.pinnedStatus')"
          @change="handleSearch"
        >
          <t-option :label="$t('content.index.pinnedOnly')" :value="1" />
          <t-option :label="$t('content.index.normalOnly')" :value="0" />
        </t-select>
        <t-button variant="outline" @click="openCategoryDialog">
          <template #icon><folder-icon /></template>
          {{ $t('content.index.categoryManagement') }}
        </t-button>
        <t-button theme="primary" @click="goCreateArticle">
          <template #icon><add-icon /></template>
          {{ $t('content.index.addArticle', { label: articleLabel }) }}
        </t-button>
      </div>
    </t-card>

    <t-card :bordered="false" :loading="loading">
      <template #title>{{ $t('content.index.listTitle', { title: pageTitle }) }}</template>
      <template #subtitle>{{ $t('content.index.totalCount', { count: total }) }}</template>

      <div v-if="!isMobile" class="admin-list-toolbar">
        <admin-view-mode-switch inline :mode="viewMode" @change="setViewMode" />
      </div>

      <div v-if="!isMobile && !isCardView" class="table-scroll">
        <t-table row-key="id" :data="articles" :columns="columns" hover table-layout="fixed">
          <template #id="{ row }">
            <button type="button" class="user-link" :disabled="!isEntityId(row.id)" @click="goEditArticle(row.id)">
              <strong>{{ fieldValue(row.id) }}</strong>
            </button>
          </template>
          <template #title="{ row }">
            <button class="title-button" type="button" @click="goEditArticle(row.id)">
              {{ fieldValue(row.title) }}
            </button>
            <p>{{ fieldValue(row.summary || row.excerpt) }}</p>
          </template>
          <template #category="{ row }">
            <div class="stack-cell">
              <strong>{{ fieldValue(row.category_name || row.content_category?.name) }}</strong>
              <span>{{ fieldValue(row.slug) }}</span>
            </div>
          </template>
          <template #status="{ row }">
            <t-tag :theme="contentStatusTheme(row.status)" variant="light">{{
              row.status_label || contentStatusLabel(row.status)
            }}</t-tag>
          </template>
          <template #flags="{ row }">
            <t-space size="small">
              <t-tag v-if="Number(row.is_pinned) === 1" theme="danger" variant="light">{{
                $t('content.index.flagPinned')
              }}</t-tag>
              <t-tag v-if="Number(row.is_recommended) === 1" theme="success" variant="light">{{
                $t('content.index.flagRecommended')
              }}</t-tag>
              <span v-if="Number(row.is_pinned) !== 1 && Number(row.is_recommended) !== 1" class="muted-text">{{
                $t('content.index.flagNormal')
              }}</span>
            </t-space>
          </template>
          <template #publish="{ row }">
            <div class="stack-cell">
              <strong>{{ formatDateTime(row.publish_at || row.created_at) }}</strong>
              <span>{{ $t('content.index.views', { count: row.view_count || 0 }) }}</span>
            </div>
          </template>
          <template #updated="{ row }">
            <div class="stack-cell">
              <strong>{{ formatDateTime(row.updated_at) }}</strong>
              <span>{{ fieldValue(row.operator) }}</span>
            </div>
          </template>
          <template #actions="{ row }">
            <t-space size="small">
              <t-button theme="primary" variant="text" @click="goEditArticle(row.id)">{{
                $t('content.index.actionEdit')
              }}</t-button>
              <t-button theme="danger" variant="text" @click="handleDeleteArticle(row)">{{
                $t('content.index.actionDelete')
              }}</t-button>
            </t-space>
          </template>
        </t-table>
      </div>

      <div
        v-if="isMobile || isCardView"
        class="mobile-list"
        :style="isCardView && !isMobile ? ADMIN_CARD_GRID_STYLE : undefined"
      >
        <article v-for="row in articles" :key="row.id" class="content-mobile-card">
          <div class="content-mobile-card__head">
            <button class="content-mobile-card__title" type="button" @click="goEditArticle(row.id)">
              {{ fieldValue(row.title) }}
            </button>
            <div class="content-mobile-card__tools">
              <t-tag :theme="contentStatusTheme(row.status)" variant="light">{{
                row.status_label || contentStatusLabel(row.status)
              }}</t-tag>
              <t-dropdown
                trigger="click"
                placement="bottom-right"
                :options="mobileActionOptions()"
                @click="handleMobileActionHandler(row)"
              >
                <t-button class="content-mobile-card__more" variant="text" shape="square">...</t-button>
              </t-dropdown>
            </div>
          </div>
          <dl class="content-mobile-card__meta">
            <div>
              <dt>{{ $t('content.index.categoryLabel') }}</dt>
              <dd>{{ fieldValue(row.category_name || row.content_category?.name) }}</dd>
            </div>
            <div>
              <dt>{{ $t('content.index.flagsLabel') }}</dt>
              <dd>
                {{
                  Number(row.is_pinned) === 1
                    ? $t('content.index.flagPinned')
                    : Number(row.is_recommended) === 1
                      ? $t('content.index.flagRecommended')
                      : $t('content.index.flagNormal')
                }}
              </dd>
            </div>
            <div>
              <dt>{{ $t('content.index.publishLabel') }}</dt>
              <dd>{{ formatDateTime(row.publish_at || row.created_at) }}</dd>
            </div>
            <div>
              <dt>{{ $t('content.index.viewsLabel') }}</dt>
              <dd>{{ row.view_count || 0 }}</dd>
            </div>
          </dl>
        </article>
      </div>

      <div v-if="total > 0" class="pagination-row">
        <t-pagination
          :current="pagination.page"
          :page-size="pagination.page_size"
          :total="total"
          :page-size-options="[20, 50, 100]"
          show-jumper
          @change="handlePageChange"
        />
      </div>
    </t-card>

    <!-- 分类管理：与系统其他管理弹窗保持一致 —— 裸 t-form + 默认 footer，不做左右分栏卡片 -->
    <t-dialog
      v-model:visible="categoryDialogVisible"
      :header="categoryForm.id ? $t('content.index.editCategory') : $t('content.index.addCategory')"
      width="520px"
      :confirm-btn="{
        content: categoryForm.id ? $t('content.index.save') : $t('content.index.add'),
        loading: categorySaving,
      }"
      :cancel-btn="{ content: $t('content.index.close') }"
      @confirm="submitCategory"
      @close="resetCategoryForm"
    >
      <t-form ref="categoryFormRef" :data="categoryForm" :rules="categoryRules" label-align="top">
        <t-form-item :label="$t('content.index.categoryName')" name="name">
          <t-input v-model="categoryForm.name" :placeholder="$t('content.index.categoryNamePlaceholder')" />
        </t-form-item>
        <t-form-item :label="$t('content.index.categorySlug')" name="slug">
          <t-input v-model="categoryForm.slug" :placeholder="$t('content.index.slugPlaceholder')" />
        </t-form-item>
        <t-form-item :label="$t('content.index.sortOrder')" name="sort_order">
          <t-input-number v-model="categoryForm.sort_order" :min="0" :max="999999" style="width: 100%" />
        </t-form-item>
        <t-form-item :label="$t('content.index.status')" name="status">
          <t-switch
            v-model="categoryForm.status"
            :custom-value="[1, 0]"
            :label="[$t('content.index.enabled'), $t('content.index.disabled')]"
          />
        </t-form-item>
        <t-form-item :label="$t('content.index.categoryDescription')" name="description">
          <t-textarea v-model="categoryForm.description" :autosize="{ minRows: 3, maxRows: 5 }" :maxlength="255" />
        </t-form-item>
      </t-form>
    </t-dialog>

    <!-- 分类列表：独立弹窗，表格列宽收敛避免横向滚动 -->
    <t-dialog v-model:visible="categoryListDialogVisible" width="720px" :footer="false" @close="resetCategoryForm">
      <!-- 只用 #header 插槽：若同时写 header 属性，TDesign 以属性为准，插槽不渲染 -->
      <template #header>
        <div class="category-list-head">
          <span>{{ $t('content.index.categoryList') }}</span>
          <t-button v-if="canManageCategories" theme="primary" size="small" @click="openCategoryCreator">
            <template #icon><add-icon /></template>
            {{ $t('content.index.addCategory') }}
          </t-button>
        </div>
      </template>

      <t-table
        row-key="id"
        :data="categories"
        :columns="categoryColumns"
        :loading="categoryLoading"
        hover
        table-layout="fixed"
      >
        <template #status="{ row }">
          <t-tag :theme="Number(row.status) === 1 ? 'success' : 'default'" variant="light">
            {{ Number(row.status) === 1 ? $t('content.index.enabled') : $t('content.index.disabled') }}
          </t-tag>
        </template>
        <template #actions="{ row }">
          <t-space size="small">
            <t-button v-if="canManageCategories" theme="primary" variant="text" @click="openCategoryEditor(row)">
              {{ $t('content.index.actionEdit') }}
            </t-button>
            <t-button v-if="canManageCategories" theme="danger" variant="text" @click="handleDeleteCategory(row)">
              {{ $t('content.index.actionDelete') }}
            </t-button>
          </t-space>
        </template>
      </t-table>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import { AddIcon, FolderIcon, SearchIcon } from 'tdesign-icons-vue-next';
import type { DropdownOption, FormInstanceFunctions, FormRule, PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import { computed, onActivated, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import type { ContentArticleRecord, ContentCategoryPayload, ContentCategoryRecord } from '@/api/admin';
import { adminApi } from '@/api/admin';
import AdminViewModeSwitch from '@/components/admin-view-mode-switch/index.vue';
import { ADMIN_CARD_GRID_STYLE, useAdminViewMode } from '@/composables/useAdminViewMode';
import { AdminPermissions, hasPermissionInList } from '@/constants/permissions';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';
import { useListInvalidation, useUserStore } from '@/store';
import { fieldValue, formatDateTime } from '@/utils/format';
import { required } from '@/utils/formRules';
import { isEntityId } from '@/utils/route/adminEntityLink';
import { errorMessage } from '@/utils/userMessage';

defineOptions({ name: 'AdminContentNotices' });

type ContentType = 'notice' | 'help';

const route = useRoute();
const router = useRouter();
const loading = ref(false);
const categoryLoading = ref(false);
const categorySaving = ref(false);
// 分类的新增/编辑/删除均由 content.manage 约束（本项目未拆分独立删除权限码），
// 无权限用户不显示对应入口；后端仍会独立校验。
const userStore = useUserStore();
const canManageCategories = computed(() =>
  hasPermissionInList(userStore.userInfo?.permissions || [], AdminPermissions.CONTENT_MANAGE),
);

const categoryDialogVisible = ref(false);
const categoryListDialogVisible = ref(false);
const categoryFormRef = ref<FormInstanceFunctions>();
const articles = ref<ContentArticleRecord[]>([]);
const categories = ref<ContentCategoryRecord[]>([]);
const total = ref(0);

const filters = reactive({
  keyword: '',
  category_id: '' as string | number,
  status: '' as string | number,
  is_pinned: '' as string | number,
});
const pagination = reactive({
  page: 1,
  page_size: 20,
});
const categoryForm = reactive({
  id: null as number | string | null,
  name: '',
  slug: '',
  description: '',
  status: 1,
  sort_order: 0,
});

const statusOptions = [
  { label: t('content.index.statusDraft'), value: 0 },
  { label: t('content.index.statusPublished'), value: 1 },
  { label: t('content.index.statusOffline'), value: 2 },
];
const categoryRules: Record<string, FormRule[]> = {
  name: [required(t('content.index.categoryNameRequired'))],
};

const contentType = computed<ContentType>(() => (route.meta.contentType === 'help' ? 'help' : 'notice'));
const pageTitle = computed(() =>
  contentType.value === 'help' ? t('content.index.pageTitleHelp') : t('content.index.pageTitleNotice'),
);
const articleLabel = computed(() =>
  contentType.value === 'help' ? t('content.index.articleLabelHelp') : t('content.index.articleLabelNotice'),
);
const isMobile = useMediaQuery('(max-width: 768px)');
const { mode: viewMode, isCard: isCardView, setMode: setViewMode } = useAdminViewMode('admin-content', 'list');

const columns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'id', title: 'ID', width: 80 },
  { colKey: 'title', title: t('content.index.title'), minWidth: 300 },
  { colKey: 'category', title: t('content.index.category'), minWidth: 160 },
  { colKey: 'status', title: t('common.status'), width: 110 },
  { colKey: 'flags', title: t('content.index.flags'), width: 150 },
  { colKey: 'publish', title: t('content.index.publishAndViews'), minWidth: 180 },
  { colKey: 'updated', title: t('content.index.updatedInfo'), minWidth: 180 },
  { colKey: 'actions', title: t('common.action'), fixed: 'right', width: 130 },
];
const categoryColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'name', title: t('content.index.categoryName'), minWidth: 130 },
  { colKey: 'slug', title: t('content.index.categorySlug'), minWidth: 120 },
  { colKey: 'status', title: t('common.status'), width: 80 },
  { colKey: 'sort_order', title: t('content.index.categorySort'), width: 70 },
  { colKey: 'articles_count', title: t('content.index.articleCount'), width: 80 },
  { colKey: 'actions', title: t('common.action'), width: 120 },
];

function getBasePath() {
  return contentType.value === 'help' ? '/admin/content/help' : '/admin/content/notices';
}

function goCreateArticle() {
  if (!categories.value.length) {
    MessagePlugin.warning(t('content.index.createCategoryFirst', { label: articleLabel.value }));
    openCategoryDialog();
    return;
  }
  router.push(`${getBasePath()}/create`);
}

function goEditArticle(id: number | string) {
  router.push(`${getBasePath()}/${id}`);
}

function resetCategoryForm() {
  categoryForm.id = null;
  categoryForm.name = '';
  categoryForm.slug = '';
  categoryForm.description = '';
  categoryForm.status = 1;
  categoryForm.sort_order = 0;
  categoryFormRef.value?.clearValidate?.();
}

function handleSearch() {
  pagination.page = 1;
  loadArticles();
}

function handlePageChange(data: { current: number; pageSize: number }) {
  pagination.page = data.current;
  pagination.page_size = data.pageSize;
  loadArticles();
}

function mobileActionOptions(): DropdownOption[] {
  return [
    { content: t('content.index.edit'), value: 'edit' },
    { content: t('content.index.delete'), value: 'delete', theme: 'error' },
  ] as DropdownOption[];
}

function handleMobileActionHandler(row: ContentArticleRecord) {
  return (data: DropdownOption) => handleMobileAction(data.value, row);
}

function handleMobileAction(value: unknown, row: ContentArticleRecord) {
  if (value === 'edit') goEditArticle(row.id);
  if (value === 'delete') handleDeleteArticle(row);
}

function buildArticleParams() {
  const params: Record<string, unknown> = {
    content_type: contentType.value,
    page: pagination.page,
    page_size: pagination.page_size,
  };
  if (filters.keyword.trim()) params.keyword = filters.keyword.trim();
  if (filters.category_id !== '') params.category_id = filters.category_id;
  if (filters.status !== '') params.status = filters.status;
  if (filters.is_pinned !== '') params.is_pinned = filters.is_pinned;
  return params;
}

async function loadCategories() {
  categoryLoading.value = true;
  try {
    categories.value = await adminApi.content.categories.list({ content_type: contentType.value });
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('content.index.loadCategoriesFailed')));
  } finally {
    categoryLoading.value = false;
  }
}

async function loadArticles() {
  loading.value = true;
  try {
    const response = await adminApi.content.articles.list(buildArticleParams());
    articles.value = response.list || [];
    total.value = Number(response.total || 0);
    pagination.page = Number(response.page || pagination.page);
    pagination.page_size = Number(response.page_size || pagination.page_size);
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('content.index.loadContentFailed')));
  } finally {
    loading.value = false;
  }
}

async function loadAll() {
  await Promise.allSettled([loadCategories(), loadArticles()]);
}

function openCategoryDialog() {
  categoryListDialogVisible.value = true;
  loadCategories();
}

/** 从分类列表点「编辑」：关闭列表、打开表单并回填 */
/** 从分类列表点「新增分类」：关闭列表、打开空白表单 */
function openCategoryCreator() {
  resetCategoryForm();
  categoryListDialogVisible.value = false;
  categoryDialogVisible.value = true;
}

function openCategoryEditor(row: ContentCategoryRecord) {
  fillCategoryForm(row);
  categoryListDialogVisible.value = false;
  categoryDialogVisible.value = true;
}

function fillCategoryForm(row: ContentCategoryRecord) {
  categoryForm.id = row.id;
  categoryForm.name = String(row.name || '');
  categoryForm.slug = String(row.slug || '');
  categoryForm.description = String(row.description || '');
  categoryForm.status = Number(row.status ?? 1);
  categoryForm.sort_order = Number(row.sort_order || 0);
}

async function submitCategory() {
  const result = await categoryFormRef.value?.validate?.();
  if (result !== true) return;

  const payload: ContentCategoryPayload = {
    content_type: contentType.value,
    name: categoryForm.name.trim(),
    slug: categoryForm.slug.trim() || null,
    description: categoryForm.description.trim() || null,
    status: Number(categoryForm.status),
    sort_order: Number(categoryForm.sort_order || 0),
  };

  categorySaving.value = true;
  try {
    if (categoryForm.id) {
      await adminApi.content.categories.update(categoryForm.id, payload);
      MessagePlugin.success(t('content.index.categoryUpdated'));
    } else {
      await adminApi.content.categories.create(payload);
      MessagePlugin.success(t('content.index.categoryCreated'));
    }
    resetCategoryForm();
    categoryDialogVisible.value = false;
    await Promise.allSettled([loadCategories(), loadArticles()]);
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('content.index.saveCategoryFailed')));
  } finally {
    categorySaving.value = false;
  }
}

function handleDeleteCategory(row: ContentCategoryRecord) {
  const dialog = DialogPlugin.confirm({
    header: t('content.index.deleteCategoryTitle'),
    body: t('content.index.deleteCategoryConfirm', { name: fieldValue(row.name) }),
    confirmBtn: { content: t('content.index.confirmDelete'), theme: 'danger' },
    async onConfirm() {
      try {
        await adminApi.content.categories.delete(row.id);
        MessagePlugin.success(t('content.index.categoryDeleted'));
        dialog.destroy();
        if (String(filters.category_id) === String(row.id)) filters.category_id = '';
        await Promise.allSettled([loadCategories(), loadArticles()]);
      } catch (error) {
        MessagePlugin.error(errorMessage(error, t('content.index.deleteCategoryFailed')));
      }
    },
  });
}

function handleDeleteArticle(row: ContentArticleRecord) {
  const dialog = DialogPlugin.confirm({
    header: t('content.index.deleteContentTitle'),
    body: t('content.index.deleteContentConfirm', { title: fieldValue(row.title) }),
    confirmBtn: { content: t('content.index.confirmDelete'), theme: 'danger' },
    async onConfirm() {
      try {
        await adminApi.content.articles.delete(row.id);
        MessagePlugin.success(t('content.index.contentDeleted', { label: articleLabel.value }));
        dialog.destroy();
        await loadArticles();
      } catch (error) {
        MessagePlugin.error(errorMessage(error, t('content.index.deleteContentFailed')));
      }
    },
  });
}

function contentStatusLabel(status: unknown) {
  const labels: Record<string, string> = {
    0: t('content.index.statusDraft'),
    1: t('content.index.statusPublished'),
    2: t('content.index.statusOffline'),
  };
  return labels[String(status ?? '')] || fieldValue(status);
}

function contentStatusTheme(status: unknown) {
  const themes: Record<string, 'default' | 'success' | 'warning'> = { 0: 'default', 1: 'success', 2: 'warning' };
  return themes[String(status ?? '')] || 'default';
}

onMounted(() => {
  loadAll();
});

// keep-alive 缓存列表页：从编辑/创建页返回时组件不会重新 mounted，
// 编辑页保存后登记的脏标记在这里消费，命中才重拉（不是每次切 tab 都请求）
onActivated(() => {
  if (useListInvalidation().take('AdminContentNotices')) {
    void loadAll();
  }
});
</script>
