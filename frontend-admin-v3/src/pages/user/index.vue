<template>
  <div class="user-center">
    <section class="user-center__hero">
      <div class="user-center__greeting">
        <h2>{{ t('user.profile.greeting', { name: displayName }) }}</h2>
        <p>{{ greetingSub }}</p>
      </div>
      <t-tag theme="primary" variant="light" size="large">{{ formData.role || '-' }}</t-tag>
    </section>

    <div class="user-center__grid">
      <div class="user-center__main">
        <t-card :bordered="false" :title="t('user.profile.title')" class="profile-card">
          <t-loading :loading="loading" show-overlay size="small">
            <t-descriptions :column="2" :items="profileItems" size="medium" />
          </t-loading>
          <template #actions>
            <t-button theme="primary" variant="outline" size="small" @click="openEdit">
              {{ t('user.profile.editProfile') }}
            </t-button>
          </template>
        </t-card>

        <account-security-card />
      </div>

      <aside class="user-center__side">
        <t-card :bordered="false" class="account-card">
          <div class="account-card__banner">
            <t-avatar size="56px" class="account-card__avatar">{{ avatarText }}</t-avatar>
            <div class="account-card__identity">
              <div class="account-card__name">{{ displayName }}</div>
              <div class="account-card__role">{{ formData.role || '-' }}</div>
            </div>
          </div>
          <ul class="account-card__meta">
            <li v-for="item in accountMeta" :key="item.label">
              <span class="account-card__label">{{ item.label }}</span>
              <span class="account-card__value">{{ item.value }}</span>
            </li>
          </ul>
        </t-card>
      </aside>
    </div>

    <t-dialog
      v-model:visible="editVisible"
      :header="t('user.profile.editTitle')"
      :confirm-btn="{ content: t('user.profile.save'), loading: saving }"
      :cancel-btn="t('user.profile.cancel')"
      width="420px"
      @confirm="handleSave"
    >
      <t-form ref="formRef" :data="editForm" :rules="formRules" label-align="top">
        <t-form-item :label="t('user.profile.nickname')" name="nickname">
          <t-input v-model="editForm.nickname" :placeholder="t('user.profile.nicknamePlaceholder')" :maxlength="30" />
        </t-form-item>
      </t-form>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import type { FormInstanceFunctions, FormRule } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';

import { adminAuthApi } from '@/api/auth';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import { errorMessage } from '@/utils/userMessage';

import AccountSecurityCard from './components/AccountSecurityCard.vue';

const userStore = useUserStore();

const formRef = ref<FormInstanceFunctions>();
const loading = ref(false);
const saving = ref(false);
const editVisible = ref(false);

const formData = reactive({
  id: 0,
  username: '',
  nickname: '',
  email: '',
  role: '',
  createdAt: '',
  lastLoginAt: '',
  lastLoginIp: '',
});

const editForm = reactive({ nickname: '' });

const formRules: Record<string, FormRule[]> = {
  nickname: [
    { required: true, message: t('user.profile.nicknameRequired'), type: 'error' },
    { max: 30, message: t('user.profile.nicknameMaxLength'), type: 'warning' },
  ],
};

const displayName = computed(() => formData.nickname || formData.username || '-');
const avatarText = computed(() => (displayName.value === '-' ? 'A' : displayName.value.slice(0, 1)));
const placeholder = computed(() => t('user.profile.emptyValue'));

const joinedDays = computed(() => {
  if (!formData.createdAt) return 0;
  const started = new Date(formData.createdAt).getTime();
  if (Number.isNaN(started)) return 0;
  return Math.max(1, Math.floor((Date.now() - started) / 86_400_000) + 1);
});

const greetingSub = computed(() =>
  joinedDays.value > 0 ? t('user.profile.greetingSub', { days: joinedDays.value }) : t('user.profile.greetingFallback'),
);

function formatTime(value: string): string {
  if (!value) return placeholder.value;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

const profileItems = computed(() => [
  { label: t('user.profile.username'), span: 1, content: formData.username || placeholder.value },
  { label: t('user.profile.email'), span: 1, content: formData.email || placeholder.value },
  { label: t('user.profile.nickname'), span: 1, content: formData.nickname || placeholder.value },
  { label: t('user.profile.role'), span: 1, content: formData.role || placeholder.value },
]);

const accountMeta = computed(() => [
  { label: t('user.profile.accountId'), value: formData.id > 0 ? `#${formData.id}` : placeholder.value },
  { label: t('user.profile.joinedAt'), value: formatTime(formData.createdAt) },
  { label: t('user.profile.lastLogin'), value: formatTime(formData.lastLoginAt) },
  { label: t('user.profile.lastLoginIp'), value: formData.lastLoginIp || placeholder.value },
]);

const fetchProfile = async () => {
  loading.value = true;
  try {
    const info = await userStore.getUserInfo();
    const data = info as Record<string, unknown>;
    formData.id = Number(data.id) || 0;
    formData.username = (data.username as string) || '';
    formData.nickname = (data.nickname as string) || '';
    formData.email = (data.email as string) || '';
    formData.role = (data.role as string) || '';
    formData.createdAt = (data.created_at as string) || '';
    formData.lastLoginAt = (data.last_login_at as string) || '';
    formData.lastLoginIp = (data.last_login_ip as string) || '';
  } catch {
    // getUserInfo 内部已处理错误
  } finally {
    loading.value = false;
  }
};

onMounted(() => {
  void fetchProfile();
});

const openEdit = () => {
  editForm.nickname = formData.nickname;
  editVisible.value = true;
};

const handleSave = async () => {
  const valid = await formRef.value?.validate?.();
  if (valid !== true) return;

  saving.value = true;
  try {
    await adminAuthApi.updateProfile({ nickname: editForm.nickname });
    MessagePlugin.success(t('user.profile.updated'));
    formData.nickname = editForm.nickname;
    editVisible.value = false;
    userStore.userInfo = {
      ...userStore.userInfo,
      name: editForm.nickname || userStore.userInfo.name,
      nickname: editForm.nickname,
    };
  } catch (error) {
    MessagePlugin.error(errorMessage(error, '保存失败'));
  } finally {
    saving.value = false;
  }
};
</script>
<style lang="less" scoped>
.user-center {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

/* 顶部问候条：参照 TDesign 个人中心的「问候 + 身份」两段式，不占大面积 */
.user-center__hero {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 20px 24px;
  border-radius: 8px;
  background: var(--td-bg-color-container);
}

.user-center__greeting {
  min-width: 0;

  h2 {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
    color: var(--td-text-color-primary);
  }

  p {
    margin: 6px 0 0;
    font-size: 13px;
    color: var(--td-text-color-secondary);
  }
}

.user-center__grid {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(280px, 1fr);
  gap: 16px;
  align-items: start;
}

.user-center__main {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}

.user-center__side {
  position: sticky;
  top: 16px;
}

.account-card {
  :deep(.t-card__body) {
    padding: 0;
  }
}

.account-card__banner {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 20px;
  border-radius: 8px 8px 0 0;
  color: #fff;
  background: linear-gradient(135deg, var(--td-brand-color) 0%, var(--td-brand-color-active) 100%);
}

.account-card__avatar {
  flex: none;
  font-size: 22px;
  font-weight: 600;
  background: rgb(255 255 255 / 22%);
  color: #fff;
}

.account-card__identity {
  min-width: 0;
}

.account-card__name {
  font-size: 16px;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.account-card__role {
  margin-top: 4px;
  font-size: 12px;
  opacity: 0.85;
}

.account-card__meta {
  margin: 0;
  padding: 8px 20px 16px;
  list-style: none;

  li {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 0;

    & + li {
      border-top: 1px solid var(--td-component-stroke);
    }
  }
}

.account-card__label {
  flex: none;
  font-size: 13px;
  color: var(--td-text-color-secondary);
}

.account-card__value {
  font-size: 13px;
  color: var(--td-text-color-primary);
  text-align: right;
  word-break: break-all;
}

/* 窄屏：右侧账号卡落到主栏下方，避免两列各占一半挤成一条 */
@media (max-width: 1100px) {
  .user-center__grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .user-center__side {
    position: static;
  }
}
</style>
