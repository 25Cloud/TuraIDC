<template>
  <section class="console-panel-section">
    <a-card :title="$t('serviceConsole.security.title')" :bordered="false">
      <template #extra>
        <a-space>
          <a-button :loading="securityState.loading" @click="loadSecurityGroups(true)">{{
            $t('serviceConsole.security.refresh')
          }}</a-button>
          <a-button
            v-if="securityState.canCreate"
            :disabled="securityState.supported === false"
            type="primary"
            @click="openSecurityGroupDialog"
            >{{ $t('serviceConsole.security.createGroup') }}</a-button
          >
        </a-space>
      </template>

      <!-- 加载中盖整块遮罩 + 骨架；「加载失败」与「真的没有安全组」是两个视觉完全不同的视图，
           前者是错误块 + 重试按钮，后者是引导文案，避免用户把失败误读成空。 -->
      <a-alert v-if="securityState.instanceScoped" type="info">{{
        $t('serviceConsole.security.instanceNotice')
      }}</a-alert>
      <panel-state
        :loading="securityState.loading"
        :loaded="securityState.loaded"
        :error="securityState.error"
        :unsupported="securityState.supported === false"
        :unsupported-text="securityState.message || $t('serviceConsole.security.unsupported')"
        :empty="securityState.groups.length === 0"
        :empty-text="
          securityState.canCreate
            ? $t('serviceConsole.security.emptyCanCreate')
            : $t('serviceConsole.security.emptyNotCreatable')
        "
        :skeleton="3"
        @retry="loadSecurityGroups(true)"
      >
        <div class="security-group-list">
          <article
            v-for="group in securityState.groups"
            :key="group.id"
            class="security-group-card"
            :class="{ 'is-active': activeSecurityGroup?.id === group.id }"
            @click="group.can_view !== false && selectSecurityGroup(group)"
          >
            <div class="security-group-card__main">
              <div class="security-row__name">
                <strong>{{ group.name || `${$t('serviceConsole.security.groupName')} #${group.id}` }}</strong>
                <a-tag size="small">ID {{ group.id }}</a-tag>
                <a-tag v-if="group.is_applied" size="small" color="green">{{
                  $t('serviceConsole.security.applied')
                }}</a-tag>
                <a-tag v-else size="small">{{ $t('serviceConsole.security.notApplied') }}</a-tag>
              </div>
              <p>{{ group.description || $t('serviceConsole.security.noDescription') }}</p>
            </div>
            <div class="security-group-card__actions">
              <a-button
                v-if="group.can_view !== false"
                size="small"
                :disabled="securityState.submitting"
                type="outline"
                @click.stop="selectSecurityGroup(group)"
                >{{ $t('serviceConsole.security.view') }}</a-button
              >
              <a-button
                v-if="!group.is_applied"
                size="small"
                :disabled="!group.can_apply || group.apply_disabled || securityState.submitting"
                type="outline"
                @click.stop="applySecurityGroup(group)"
              >
                {{ $t('serviceConsole.security.apply') }}
              </a-button>
              <a-button
                v-if="group.can_delete !== false"
                size="small"
                :disabled="!group.can_delete || group.delete_disabled || securityState.submitting"
                type="outline"
                status="danger"
                @click.stop="deleteSecurityGroup(group)"
              >
                {{ $t('serviceConsole.security.delete') }}
              </a-button>
            </div>
          </article>
        </div>

        <!-- 规则子面板同样分三态：切换安全组时是遮罩，失败时是错误块 + 重试，真的没有规则才是空态 -->
        <div v-if="activeSecurityGroup" class="security-rules-panel">
          <div class="security-rules-panel__head">
            <div>
              <strong
                >{{
                  activeSecurityGroup.name || `${$t('serviceConsole.security.groupName')} #${activeSecurityGroup.id}`
                }}
                {{ $t('serviceConsole.security.ruleLabel') }}</strong
              >
              <span>{{ $t('serviceConsole.security.ruleCount', { count: securityState.rules.length }) }}</span>
            </div>
            <a-button
              :disabled="!activeSecurityGroup.can_add_rule || securityState.submitting"
              type="primary"
              @click="openSecurityRuleDialog"
              >{{ $t('serviceConsole.security.addRule') }}</a-button
            >
          </div>

          <a-alert v-if="securityState.instanceScoped" type="info">{{
            $t('serviceConsole.security.instanceNotice')
          }}</a-alert>
          <panel-state
            class="security-rules-state"
            :loading="securityState.rulesLoading"
            :loaded="securityState.rulesLoaded"
            :error="securityState.rulesError"
            :empty="securityState.rules.length === 0"
            :empty-text="$t('serviceConsole.security.rulesEmpty')"
            :skeleton="3"
            @retry="retryLoadRules"
          >
            <a-table
              class="security-rules-table"
              row-key="id"
              :data="securityState.rules"
              :columns="securityColumns"
              :pagination="false"
              size="small"
            >
              <template #operation="{ record }">
                <a-button
                  :disabled="securityState.submitting"
                  type="text"
                  status="danger"
                  @click="deleteSecurityRule(record)"
                  >{{ $t('serviceConsole.security.delete') }}</a-button
                >
              </template>
            </a-table>

            <div class="security-rules-cards">
              <div v-for="rule in securityState.rules" :key="rule.id" class="security-rule-card">
                <div class="security-rule-card__row">
                  <span class="security-rule-card__label">{{ $t('serviceConsole.security.direction') }}</span>
                  <span class="security-rule-card__value">{{ rule.direction_label }}</span>
                </div>
                <div class="security-rule-card__row">
                  <span class="security-rule-card__label">{{ $t('serviceConsole.security.protocol') }}</span>
                  <span class="security-rule-card__value">{{ rule.protocol_label || rule.protocol || '--' }}</span>
                </div>
                <div class="security-rule-card__row">
                  <span class="security-rule-card__label">{{ $t('serviceConsole.security.port') }}</span>
                  <span class="security-rule-card__value">{{ rule.port }}</span>
                </div>
                <div class="security-rule-card__row">
                  <span class="security-rule-card__label">{{ $t('serviceConsole.security.source') }}</span>
                  <span class="security-rule-card__value">{{ rule.ip }}</span>
                </div>
                <div v-if="rule.description" class="security-rule-card__row">
                  <span class="security-rule-card__label">{{ $t('serviceConsole.security.description') }}</span>
                  <span class="security-rule-card__value">{{ rule.description }}</span>
                </div>
                <div class="security-rule-card__actions">
                  <a-button
                    size="small"
                    :disabled="securityState.submitting"
                    type="text"
                    status="danger"
                    @click="deleteSecurityRule(rule)"
                    >{{ $t('serviceConsole.security.delete') }}</a-button
                  >
                </div>
              </div>
            </div>
          </panel-state>
        </div>
      </panel-state>
    </a-card>
  </section>
</template>
<script setup lang="ts">
import { securityColumns } from '../../composables/useConsoleTables';
import { useServiceConsoleContext } from '../context';
import PanelState from '../PanelState.vue';

const {
  securityState,
  activeSecurityGroup,
  loadSecurityGroups,
  loadSecurityGroupRules,
  selectSecurityGroup,
  openSecurityGroupDialog,
  openSecurityRuleDialog,
  applySecurityGroup,
  deleteSecurityGroup,
  deleteSecurityRule,
} = useServiceConsoleContext();

/** 规则加载失败后的重试：重新拉当前选中的安全组规则 */
function retryLoadRules() {
  const groupId = Number(activeSecurityGroup.value?.id || 0);
  if (groupId > 0) void loadSecurityGroupRules(groupId);
}
</script>
