<template>
  <section class="record-page client-team">
    <t-tabs v-model="activeTab" class="team-tabs">
      <t-tab-panel value="members" :label="$t('client.team.tabMembers')" />
      <t-tab-panel value="join" :label="$t('client.team.tabJoin')" />
    </t-tabs>

    <!-- 我管理的成员 -->
    <template v-if="activeTab === 'members'">
      <t-card class="record-card" :bordered="false" :loading="loading">
        <div class="team-head">
          <div>
            <h2 class="team-head__title">{{ $t('client.team.membersTitle') }}</h2>
            <p class="team-head__desc">{{ $t('client.team.membersDesc') }}</p>
          </div>
          <t-button theme="primary" variant="outline" @click="inviteDialogVisible = true">
            {{ $t('client.team.inviteAction') }}
          </t-button>
        </div>

        <t-alert v-if="!members.length" theme="info" :message="$t('client.team.noMembers')" />

        <t-table v-else row-key="id" :data="members" :columns="memberColumns">
          <template #role="{ row }">
            <t-select
              :value="row.role"
              size="small"
              class="team-role-select"
              @change="(value: unknown) => changeRole(row, String(value))"
            >
              <t-option value="admin" :label="$t('client.team.roleAdmin')" />
              <t-option value="operator" :label="$t('client.team.roleOperator')" />
              <t-option value="viewer" :label="$t('client.team.roleViewer')" />
            </t-select>
          </template>
          <template #status="{ row }">
            <t-tag :theme="row.status === 'active' ? 'success' : 'warning'" variant="light">
              {{ row.status_label }}
            </t-tag>
          </template>
          <template #op="{ row }">
            <t-link theme="danger" hover="color" @click="removeMember(row)">
              {{ $t('client.team.removeAction') }}
            </t-link>
          </template>
        </t-table>
      </t-card>
    </template>

    <!-- 我加入的团队 -->
    <template v-if="activeTab === 'join'">
      <t-card class="record-card" :bordered="false" :loading="ownersLoading">
        <h2 class="team-head__title">{{ $t('client.team.ownersTitle') }}</h2>
        <p class="team-head__desc">{{ $t('client.team.ownersDesc') }}</p>

        <t-alert v-if="!owners.length" theme="info" :message="$t('client.team.noOwners')" />

        <t-table v-else row-key="owner_user_id" :data="owners" :columns="ownerColumns" />

        <div class="team-accept">
          <h3 class="team-accept__title">{{ $t('client.team.acceptTitle') }}</h3>
          <div class="team-accept__row">
            <t-input v-model="inviteToken" :placeholder="$t('client.team.acceptPlaceholder')" />
            <t-button theme="primary" :loading="accepting" @click="acceptInvite">
              {{ $t('client.team.acceptAction') }}
            </t-button>
          </div>
        </div>
      </t-card>
    </template>

    <!-- 邀请对话框 -->
    <t-dialog
      v-model:visible="inviteDialogVisible"
      :header="$t('client.team.inviteAction')"
      :confirm-btn="{ content: $t('client.team.inviteAction'), loading: inviting }"
      @confirm="invite"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('client.team.fieldEmail')" required>
          <t-input v-model="inviteForm.email" :placeholder="$t('client.team.fieldEmailPlaceholder')" />
        </t-form-item>
        <t-form-item :label="$t('client.team.fieldRole')">
          <t-select v-model="inviteForm.role">
            <t-option value="admin" :label="$t('client.team.roleAdmin')" />
            <t-option value="operator" :label="$t('client.team.roleOperator')" />
            <t-option value="viewer" :label="$t('client.team.roleViewer')" />
          </t-select>
        </t-form-item>
      </t-form>

      <!-- 邀请令牌只显示一次：明文只在创建时返回 -->
      <t-alert v-if="issuedToken" theme="success" class="team-token-alert">
        <template #message>
          <div>
            <p>{{ $t('client.team.tokenOnceTip') }}</p>
            <code class="team-token">{{ issuedToken }}</code>
          </div>
        </template>
      </t-alert>
    </t-dialog>
  </section>
</template>
<script setup lang="ts">
import './index.less';
import '../record-page.less';

import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';

import clientApi from '@/api/client';

defineOptions({ name: 'ClientTeam' });

const { t } = useI18n();

const activeTab = ref<'members' | 'join'>('members');
const loading = ref(false);
const ownersLoading = ref(false);
const members = ref<Array<Record<string, unknown>>>([]);
const owners = ref<Array<Record<string, unknown>>>([]);

const inviteDialogVisible = ref(false);
const inviting = ref(false);
const issuedToken = ref('');
const inviteForm = reactive({ email: '', role: 'viewer' });

const inviteToken = ref('');
const accepting = ref(false);

const memberColumns = computed(() => [
  { colKey: 'member_email', title: t('client.team.colEmail') },
  { colKey: 'member_nickname', title: t('client.team.colNickname'), width: 140 },
  { colKey: 'role', title: t('client.team.fieldRole'), width: 160 },
  { colKey: 'status', title: t('client.team.colStatus'), width: 110 },
  { colKey: 'accepted_at', title: t('client.team.colAcceptedAt'), width: 170 },
  { colKey: 'op', title: t('client.team.colOp'), width: 90 },
]);

const ownerColumns = computed(() => [
  { colKey: 'owner_email', title: t('client.team.colOwnerEmail') },
  { colKey: 'owner_nickname', title: t('client.team.colNickname'), width: 140 },
  { colKey: 'role_label', title: t('client.team.fieldRole'), width: 120 },
]);

async function loadMembers(): Promise<void> {
  loading.value = true;
  try {
    const response = await clientApi.teamMembers();
    members.value = response.data?.list ?? [];
  } catch {
    members.value = [];
  } finally {
    loading.value = false;
  }
}

async function loadOwners(): Promise<void> {
  ownersLoading.value = true;
  try {
    const response = await clientApi.teamOwners();
    owners.value = response.data?.list ?? [];
  } catch {
    owners.value = [];
  } finally {
    ownersLoading.value = false;
  }
}

async function invite(): Promise<void> {
  if (!inviteForm.email.trim()) {
    MessagePlugin.warning(t('client.team.fieldEmailPlaceholder'));
    return;
  }

  inviting.value = true;
  try {
    const response = await clientApi.inviteTeamMember({ ...inviteForm });
    issuedToken.value = String(response.data?.invite_token ?? '');
    MessagePlugin.success(t('client.team.inviteSuccess'));
    await loadMembers();
  } catch {
    // 拦截器已提示
  } finally {
    inviting.value = false;
  }
}

async function changeRole(row: Record<string, unknown>, role: string): Promise<void> {
  try {
    await clientApi.updateTeamMember(Number(row.id), { role });
    MessagePlugin.success(t('client.team.roleUpdated'));
    await loadMembers();
  } catch {
    // 拦截器已提示
  }
}

async function removeMember(row: Record<string, unknown>): Promise<void> {
  try {
    await clientApi.removeTeamMember(Number(row.id));
    MessagePlugin.success(t('client.team.removeSuccess'));
    await loadMembers();
  } catch {
    // 拦截器已提示
  }
}

async function acceptInvite(): Promise<void> {
  if (!inviteToken.value.trim()) {
    MessagePlugin.warning(t('client.team.acceptPlaceholder'));
    return;
  }

  accepting.value = true;
  try {
    await clientApi.acceptTeamInvite({ token: inviteToken.value.trim() });
    MessagePlugin.success(t('client.team.acceptSuccess'));
    inviteToken.value = '';
    await Promise.all([loadOwners(), loadMembers()]);
  } catch {
    // 拦截器已提示
  } finally {
    accepting.value = false;
  }
}

onMounted(async () => {
  await Promise.all([loadMembers(), loadOwners()]);
});
</script>
