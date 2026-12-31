import { IconCopy as CopyIcon } from '@arco-design/web-vue/es/icon';
import { defineComponent, h } from 'vue';

import { t } from '@/locales';

export const InfoCell = defineComponent({
  name: 'InfoCell',
  props: {
    label: { type: String, required: true },
    value: { type: String, required: true },
    strong: { type: Boolean, default: false },
    copyable: { type: Boolean, default: false },
    warning: { type: Boolean, default: false },
  },
  emits: ['copy'],
  setup(props, { emit }) {
    return () => {
      return h('div', { class: 'detail-cell' }, [
        h('span', props.label),
        h('div', { class: ['detail-cell-value', { 'is-warning': props.warning }] }, [
          h(props.strong ? 'strong' : 'span', props.value),
          props.copyable && props.value && props.value !== '--'
            ? h(
                'button',
                {
                  type: 'button',
                  class: 'copy-link',
                  title: t('serviceConsole.copyLabel', { label: props.label }),
                  'aria-label': t('serviceConsole.copyLabel', { label: props.label }),
                  onClick: () => emit('copy', props.value),
                },
                [h(CopyIcon, { size: '18px' })],
              )
            : null,
        ]),
      ]);
    };
  },
});
