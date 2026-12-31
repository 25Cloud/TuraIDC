<!--
  ISO / 启动项面板。

  三态同快照面板（PanelState 负责渲染）：
  - supported === false：不支持说明，操作区不出现；
  - error 非空：错误块 + 重试；
  - 正常但 images 为空：空态（文案用后端 message）。

  交互：镜像下拉 + 挂载；已挂载时显示当前镜像名与卸载；启动项用 RadioGroup，
  改完立即提交（后端会回一句人话，直接 toast），失败后回拉面板把单选框复原。
-->
<template>
  <section class="console-panel-section">
    <a-card :title="$t('serviceConsole.iso.title')" :bordered="false">
      <template #extra>
        <a-button :loading="isoState.loading" @click="loadIsoPanel">{{ $t('serviceConsole.refresh') }}</a-button>
      </template>

      <panel-state
        :loading="isoState.loading"
        :loaded="isoState.loaded"
        :error="isoState.error"
        :unsupported="isoState.supported === false"
        :unsupported-text="isoState.message || $t('serviceConsole.iso.unsupported')"
        :empty="isoState.images.length === 0 && !isoState.current_iso"
        :empty-text="isoState.message || $t('serviceConsole.iso.empty')"
        @retry="loadIsoPanel"
      >
        <div class="iso-current">
          <span class="iso-current__label">{{ $t('serviceConsole.iso.currentImage') }}</span>
          <strong class="iso-current__name">{{ currentImageText }}</strong>
          <a-button
            v-if="isoState.current_iso && isoState.can_unmount"
            size="small"
            :disabled="isoState.submitting"
            type="text"
            status="danger"
            @click="unmountIso"
          >
            {{ $t('serviceConsole.iso.unmount') }}
          </a-button>
        </div>

        <a-form :model="isoForm" layout="vertical" class="iso-form">
          <a-form-item :label="$t('serviceConsole.iso.mountLabel')" field="iso_id">
            <a-space class="iso-form__row">
              <a-select
                v-model:popup-visible="selectPopups.field1"
                :model-value="isoForm.iso_id"
                class="iso-form__select"
                :disabled="!isoState.can_mount || isoState.submitting"
                :placeholder="$t('serviceConsole.iso.selectPlaceholder')"
                allow-clear
                role="combobox"
                :aria-label="$t('serviceConsole.iso.selectPlaceholder')"
                :aria-expanded="Boolean(selectPopups.field1)"
                @update:model-value="isoForm.iso_id = String($event ?? '')"
              >
                <a-option
                  v-for="option in imageOptions"
                  :key="String(option.value)"
                  :value="option.value"
                  :label="option.label"
                  role="option"
                  :aria-selected="String(isoForm.iso_id ?? '') === String(option.value ?? '')"
                />
              </a-select>
              <a-button
                :disabled="!isoState.can_mount || !isoForm.iso_id"
                :loading="isoState.submitting"
                type="primary"
                @click="mountIso"
              >
                {{ $t('serviceConsole.iso.mount') }}
              </a-button>
            </a-space>
          </a-form-item>

          <a-form-item
            v-if="isoState.bootorder_options.length"
            :label="$t('serviceConsole.iso.bootOrder')"
            field="bootorder"
          >
            <a-radio-group
              :model-value="isoState.bootorder"
              :disabled="!isoState.can_set_bootorder || isoState.submitting"
              type="button"
              @change="setIsoBootOrder"
            >
              <a-radio v-for="option in isoState.bootorder_options" :key="option.value" :value="option.value">
                {{ option.label || option.value }}
              </a-radio>
            </a-radio-group>
          </a-form-item>
        </a-form>
      </panel-state>
    </a-card>
  </section>
</template>
<script setup lang="ts">
import { computed, reactive } from 'vue';

import { t } from '@/locales';

import { useServiceConsoleContext } from '../context';
import PanelState from '../PanelState.vue';

const { isoState, isoForm, loadIsoPanel, mountIso, unmountIso, setIsoBootOrder } = useServiceConsoleContext();

const currentImageText = computed(() => {
  if (!isoState.current_iso) return t('serviceConsole.iso.notMounted');

  return isoState.current_iso_name || isoState.current_iso;
});

const imageOptions = computed(() =>
  isoState.images.map((item) => ({
    label: item.name || String(item.id),
    value: String(item.id),
  })),
);

const selectPopups = reactive<Record<string, boolean>>({});
</script>
