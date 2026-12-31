<template>
  <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true" focusable="false">
    <g v-if="name === 'filter-search'">
      <path
        d="M0.666016 3.33333H3.33268M0.666016 8.33333H3.33268M0.666016 13.3333H13.9993M12.834 8.5L14.834 10.5M13.834 5.5C13.834 7.70914 12.0431 9.5 9.83398 9.5C7.62485 9.5 5.83398 7.70914 5.83398 5.5C5.83398 3.29086 7.62485 1.5 9.83398 1.5C12.0431 1.5 13.834 3.29086 13.834 5.5Z"
        stroke="currentColor"
        stroke-opacity="0.9"
        stroke-width="1.33333"
        stroke-linecap="square"
      />
    </g>
    <g v-else-if="name === 'refresh'">
      <path
        d="M13.6668 3.88979C12.3949 2.1391 10.3311 1 8.00017 1C4.38262 1 1.40673 3.74361 1.03846 7.26397L0.969099 7.92702L2.2952 8.06574L2.36456 7.4027C2.66255 4.55417 5.07244 2.33333 8.00017 2.33333C10.0273 2.33333 11.807 3.39792 12.8087 5H10.3335V6.33333H15.0002V1.66667H13.6668V3.88979ZM13.7052 7.93426L13.6358 8.5973C13.3378 11.4458 10.9279 13.6667 8.00017 13.6667C5.97304 13.6667 4.19339 12.6021 3.1917 11H5.66684V9.66667H1.00017V14.3333H2.33351V12.1102C3.60547 13.8609 5.6693 15 8.00017 15C11.6177 15 14.5936 12.2564 14.9619 8.73603L15.0312 8.07298L13.7052 7.93426Z"
        fill="currentColor"
        fill-rule="evenodd"
        clip-rule="evenodd"
        fill-opacity="0.9"
      />
    </g>
    <g v-else-if="name === 'file-copy'">
      <path
        d="M5.99984 2.66663H10.276L12.6665 5.05691V10.6666H5.99984V2.66663ZM7.33317 3.99996V9.33329H11.3332V5.99972H9.33317V3.99996H7.33317Z"
        fill="currentColor"
        fill-rule="evenodd"
        clip-rule="evenodd"
        fill-opacity="0.9"
      />
      <path
        d="M4.99984 6.66663H3.6665L3.6665 13H9.99984V11.6666H4.99984V6.66663Z"
        fill="currentColor"
        fill-opacity="0.9"
      />
    </g>
    <g v-else-if="name === 'edit'">
      <path
        d="M11.4412 1.02209L14.9767 4.55763L6.10521 13.4292L1.85205 14.1468L2.56968 9.89363L11.4412 1.02209ZM10.346 4.00293L11.9959 5.65284L13.0911 4.55763L11.4412 2.90771L10.346 4.00293ZM11.0531 6.59565L9.40319 4.94574L3.81358 10.5353L3.47869 12.5201L5.4635 12.1853L11.0531 6.59565Z"
        fill="currentColor"
        fill-rule="evenodd"
        clip-rule="evenodd"
        fill-opacity="0.9"
      />
    </g>
    <g v-else-if="name === 'chevron-down'">
      <path
        d="M7.99977 10.2761L12.2759 5.99998L11.3331 5.05717L7.99977 8.3905L4.66644 5.05717L3.72363 5.99998L7.99977 10.2761Z"
        fill="currentColor"
        fill-rule="evenodd"
        clip-rule="evenodd"
        fill-opacity="0.9"
      />
    </g>
  </svg>
</template>
<script setup lang="ts">
// 轻量云实例页授权图标，仅保留静态路径，颜色跟随本地主题。
defineProps<{ name: 'filter-search' | 'refresh' | 'file-copy' | 'edit' | 'chevron-down' }>();
</script>
