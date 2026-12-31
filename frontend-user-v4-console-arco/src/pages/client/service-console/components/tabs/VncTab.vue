<template>
  <section class="console-panel-section">
    <a-card :title="$t('serviceConsole.vnc.title')" :bordered="false">
      <div class="vnc-panel">
        <div class="vnc-toolbar">
          <p>{{ vncUrl ? $t('serviceConsole.vnc.loadedTip') : $t('serviceConsole.vnc.connectTip') }}</p>
          <a-space>
            <a-button :loading="actionLoading" type="primary" @click="handleOpenVnc()">{{
              $t('serviceConsole.vnc.connect')
            }}</a-button>
            <a-button :loading="actionLoading" type="outline" @click="handleOpenVnc('window')">{{
              $t('serviceConsole.vnc.openInWindow')
            }}</a-button>
          </a-space>
        </div>

        <div class="vnc-frame-shell">
          <a v-if="externalVncUrl" :href="externalVncUrl" target="_blank" rel="noopener noreferrer" class="vnc-empty">
            {{ $t('serviceConsole.vnc.openInWindow') }}
          </a>
          <iframe
            v-else-if="vncUrl"
            :key="vncUrl"
            class="vnc-frame"
            :src="vncUrl"
            :title="$t('serviceConsole.vnc.title')"
            allow="clipboard-read; clipboard-write; fullscreen"
            referrerpolicy="no-referrer"
          />
          <div v-else class="vnc-empty">{{ $t('serviceConsole.vnc.waiting') }}</div>
        </div>
      </div>
    </a-card>
  </section>
</template>
<script setup lang="ts">
import { useServiceConsoleContext } from '../context';

const { vncUrl, externalVncUrl, actionLoading, handleOpenVnc } = useServiceConsoleContext();
</script>
