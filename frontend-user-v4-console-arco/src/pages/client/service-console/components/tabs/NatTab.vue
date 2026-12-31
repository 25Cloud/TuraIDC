<template>
  <section class="console-panel-section">
    <a-card :title="$t('serviceConsole.nat.title')" :bordered="false">
      <template #extra>
        <a-space>
          <a-button :loading="natState.loading" @click="loadNatForwardings">{{
            $t('serviceConsole.refresh')
          }}</a-button>
          <a-button
            v-if="natState.can_create"
            :disabled="natState.supported === false"
            type="primary"
            @click="openNatForwardingDialog"
            >{{ $t('serviceConsole.nat.addForward') }}</a-button
          >
        </a-space>
      </template>
      <!-- 加载中盖整块遮罩 + 骨架；加载失败与「真的没有规则」分成两个可区分的视图 -->
      <panel-state
        :loading="natState.loading"
        :loaded="natState.loaded"
        :error="natState.error"
        :unsupported="natState.supported === false"
        :unsupported-text="natState.message || $t('serviceConsole.nat.unsupported')"
        :empty="natState.list.length === 0"
        :empty-text="
          natState.can_create ? $t('serviceConsole.nat.emptyCanCreate') : $t('serviceConsole.nat.emptyNotCreatable')
        "
        @retry="loadNatForwardings"
      >
        <a-table row-key="id" :data="natState.list" :columns="natColumns" :pagination="false" size="small">
          <template #operation="{ record }">
            <a-button
              v-if="record.can_delete !== false"
              :disabled="natState.submitting"
              type="text"
              status="danger"
              @click="deleteNatForwarding(record)"
              >{{ $t('serviceConsole.nat.delete') }}</a-button
            >
            <span v-else>--</span>
          </template>
        </a-table>
      </panel-state>
    </a-card>
  </section>
</template>
<script setup lang="ts">
import { natColumns } from '../../composables/useConsoleTables';
import { useServiceConsoleContext } from '../context';
import PanelState from '../PanelState.vue';

const { natState, loadNatForwardings, openNatForwardingDialog, deleteNatForwarding } = useServiceConsoleContext();
</script>
