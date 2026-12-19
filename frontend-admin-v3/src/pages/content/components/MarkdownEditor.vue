<template>
  <div class="md-editor">
    <div class="md-editor__bar">
      <div class="md-editor__tools">
        <t-tooltip v-for="tool in tools" :key="tool.key" :content="tool.tip" placement="top">
          <t-button
            class="md-editor__tool"
            size="small"
            variant="text"
            :data-tool="tool.key"
            @mousedown.prevent
            @click="applyTool(tool.key)"
          >
            {{ tool.label }}
          </t-button>
        </t-tooltip>
      </div>
      <t-switch
        :value="previewMode"
        :label="[t('content.edit.mdPreview'), t('content.edit.mdEdit')]"
        @change="togglePreview"
      />
    </div>

    <div v-show="!previewMode" ref="inputHostRef" class="md-editor__input">
      <t-textarea
        :value="modelValue"
        :autosize="{ minRows: 14, maxRows: 24 }"
        :maxlength="30000"
        :placeholder="placeholder"
        @change="handleChange"
      />
    </div>

    <div v-show="previewMode" class="md-editor__preview">
      <!-- renderedHtml 由与官网/控制台同一份 createMarkdownRenderer 产出（sanitizeRenderedHtml 白名单） -->
      <!-- eslint-disable-next-line vue/no-v-html -- 内容已过 sanitizeRenderedHtml 白名单净化 -->
      <div class="md-prose" v-html="renderedHtml" />
      <div v-if="!modelValue.trim()" class="md-editor__preview-empty">{{ t('content.edit.bodyPlaceholder') }}</div>
    </div>

    <p class="md-editor__hint">{{ t('content.edit.mdHint') }}</p>
  </div>
</template>
<script setup lang="ts">
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';

import { t } from '@/locales';

defineOptions({ name: 'AdminMarkdownEditor' });

const props = withDefaults(
  defineProps<{
    modelValue?: string;
    placeholder?: string;
  }>(),
  { modelValue: '', placeholder: '' },
);

const emit = defineEmits<{ (event: 'update:modelValue', value: string): void }>();

interface EditorTool {
  key: string;
  label: string;
  tip: string;
}

const tools = computed<EditorTool[]>(() => [
  { key: 'h2', label: 'H2', tip: t('content.edit.mdHeading2') },
  { key: 'h3', label: 'H3', tip: t('content.edit.mdHeading3') },
  { key: 'bold', label: t('content.edit.mdBold'), tip: t('content.edit.mdBold') },
  { key: 'italic', label: t('content.edit.mdItalic'), tip: t('content.edit.mdItalic') },
  { key: 'bullet', label: t('content.edit.mdBulletList'), tip: t('content.edit.mdBulletList') },
  { key: 'ordered', label: t('content.edit.mdOrderedList'), tip: t('content.edit.mdOrderedList') },
  { key: 'quote', label: t('content.edit.mdQuote'), tip: t('content.edit.mdQuote') },
  { key: 'link', label: t('content.edit.mdLink'), tip: t('content.edit.mdLink') },
  { key: 'image', label: t('content.edit.mdImage'), tip: t('content.edit.mdImage') },
  { key: 'divider', label: t('content.edit.mdDivider'), tip: t('content.edit.mdDivider') },
]);

const inputHostRef = ref<HTMLElement | null>(null);
const previewMode = ref(false);
const renderedHtml = ref('');

/**
 * 预览渲染器与官网/控制台同源（shared/content 的 createMarkdownRenderer），
 * 否则「预览好看、上线变样」。markdown-it 约 116KB，只在真的点开预览时才拉，
 * 不走管理端首屏包。
 */
type MarkdownRender = (content: string, options?: { imageAltFallback?: string }) => string;
let rendererPromise: Promise<MarkdownRender> | null = null;

function getRenderer(): Promise<MarkdownRender> {
  if (!rendererPromise) {
    rendererPromise = import('@turaidc/shared/content').then(
      (module) => module.createMarkdownRenderer({ demoteHeadings: true, imageAltFallback: 'image' }) as MarkdownRender,
    );
  }
  return rendererPromise;
}

function textareaElement(): HTMLTextAreaElement | null {
  return inputHostRef.value?.querySelector('textarea') ?? null;
}

function handleChange(value: string | number) {
  emit('update:modelValue', String(value ?? ''));
}

async function applyEdit(nextValue: string, start: number, end = start) {
  emit('update:modelValue', nextValue);
  await nextTick();
  const element = textareaElement();
  if (!element) return;
  element.focus();
  element.setSelectionRange(start, end);
}

/** 选中区域包一层符号；没有选中时插入占位词并选中它，直接输入即可替换 */
function wrapSelection(before: string, after: string, placeholder: string) {
  const element = textareaElement();
  const value = props.modelValue;
  const start = element?.selectionStart ?? value.length;
  const end = element?.selectionEnd ?? value.length;
  const selected = value.slice(start, end);
  const inner = selected || placeholder;
  const next = `${value.slice(0, start)}${before}${inner}${after}${value.slice(end)}`;
  const innerStart = start + before.length;
  void applyEdit(next, innerStart, innerStart + inner.length);
}

/** 给选中行（没选中就当前行）加/去行首前缀 */
function toggleLinePrefix(prefix: string, numbering = false) {
  const element = textareaElement();
  const value = props.modelValue;
  const start = element?.selectionStart ?? value.length;
  const end = element?.selectionEnd ?? value.length;
  const lineStart = value.lastIndexOf('\n', Math.max(0, start - 1)) + 1;
  const lineEndRaw = value.indexOf('\n', end);
  const lineEnd = lineEndRaw === -1 ? value.length : lineEndRaw;
  const block = value.slice(lineStart, lineEnd);
  const lines = block.split('\n');

  const alreadyPrefixed = numbering
    ? lines.every((line) => /^\s*\d+\.\s+/.test(line) || !line.trim())
    : lines.every((line) => line.startsWith(prefix) || !line.trim());

  const nextLines = lines.map((line, index) => {
    if (alreadyPrefixed) {
      return numbering ? line.replace(/^(\s*)\d+\.\s+/, '$1') : line.slice(prefix.length);
    }
    return numbering ? `${index + 1}. ${line}` : `${prefix}${line}`;
  });

  const nextBlock = nextLines.join('\n');
  const next = `${value.slice(0, lineStart)}${nextBlock}${value.slice(lineEnd)}`;
  void applyEdit(next, lineStart + nextBlock.length, lineStart + nextBlock.length);
}

/** 块级插入：保证与前后文之间有空行，markdown 才会把标题/分隔线单独成块 */
function insertBlock(fragment: string) {
  const element = textareaElement();
  const value = props.modelValue;
  const start = element?.selectionStart ?? value.length;
  const end = element?.selectionEnd ?? value.length;

  const needsLeadingBlank = start > 0 && !value.slice(0, start).endsWith('\n\n');
  const head = needsLeadingBlank ? (value.slice(0, start).endsWith('\n') ? '\n' : '\n\n') : '';
  const rest = value.slice(end);
  const needsTrailingBlank = rest.length > 0 && !rest.startsWith('\n');
  const tail = needsTrailingBlank ? '\n\n' : '\n';

  const inserted = `${head}${fragment}${tail}`;
  const next = `${value.slice(0, start)}${inserted}${rest}`;
  const caret = start + inserted.length;
  void applyEdit(next, caret, caret);
}

function applyTool(key: string) {
  switch (key) {
    case 'h2':
      return toggleLinePrefix('## ');
    case 'h3':
      return toggleLinePrefix('### ');
    case 'bold':
      return wrapSelection('**', '**', t('content.edit.mdBold'));
    case 'italic':
      return wrapSelection('*', '*', t('content.edit.mdItalic'));
    case 'bullet':
      return toggleLinePrefix('- ');
    case 'ordered':
      return toggleLinePrefix('', true);
    case 'quote':
      return toggleLinePrefix('> ');
    case 'link':
      return wrapSelection('[', '](https://)', t('content.edit.mdLink'));
    case 'image':
      return insertBlock(`![${t('content.edit.mdImage')}](https://)`);
    case 'divider':
      return insertBlock('---');
    default:
      return undefined;
  }
}

watch(
  () => props.modelValue,
  async (value) => {
    if (!previewMode.value) return;
    await renderPreview(value);
  },
);

async function renderPreview(value: string) {
  const render = await getRenderer();
  renderedHtml.value = value.trim() ? render(value, { imageAltFallback: t('content.edit.mdImage') }) : '';
}

async function togglePreview(value: unknown) {
  const next = Boolean(value);
  previewMode.value = next;
  if (!next) return;
  try {
    await renderPreview(props.modelValue);
  } catch (error) {
    MessagePlugin.error(String((error as Error)?.message || 'Markdown 预览渲染失败'));
  }
}

// 组件卸载后仍然可能收到动态导入的回调，避免继续改已销毁的状态
onBeforeUnmount(() => {
  rendererPromise = null;
});
</script>
<style lang="less" scoped>
.md-editor {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s, 8px);
  width: 100%;
  // 表单控件区是 flex 容器，工具栏的 min-content 宽度会把整块撑出卡片（窄屏实测溢出 150px）
  min-width: 0;
}

.md-editor__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-s, 8px);
  min-width: 0;
  padding-bottom: var(--td-comp-margin-xs, 4px);
  border-bottom: thin solid var(--td-border-color);
}

.md-editor__tools {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 2px;
  min-width: 0;
  // 窄屏（手机管理端）工具栏横向滚动，不折行堆成两排
  overflow-x: auto;
  scrollbar-width: none;

  &::-webkit-scrollbar {
    display: none;
  }
}

.md-editor__tool {
  flex: 0 0 auto;
  white-space: nowrap;
}

.md-editor__input,
.md-editor__preview {
  min-height: 260px;
}

.md-editor__preview {
  position: relative;
  padding: var(--td-comp-paddingTB-m, 12px) var(--td-comp-paddingLR-m, 16px);
  overflow-x: auto;
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-default, 3px);
  background: var(--td-bg-color-container);
}

.md-editor__preview-empty {
  color: var(--td-text-color-placeholder);
}

.md-editor__hint {
  margin: 0;
  color: var(--td-text-color-placeholder);
  font-size: var(--td-font-size-size-1, 12px);
  line-height: 1.6;
}

// 窄屏（手机管理端）工具栏与预览开关并排放不下：开关另起一行右对齐，
// 工具栏独占一行横向滚动，避免按钮被开关盖掉一半
@media (width <= 500px) {
  .md-editor__bar {
    flex-wrap: wrap;
    row-gap: var(--td-comp-margin-xs, 4px);
  }

  .md-editor__tools {
    flex-basis: 100%;
  }

  .md-editor__bar > .t-switch {
    margin-left: auto;
  }
}

/*
 * 预览是「上线后长什么样」的样本，排版规则要与官网/控制台正文对齐：
 * 管理端 style/reset.less 同样把 ul/ol/li 的 list-style 清成 none，
 * 不补回来预览里的编号列表会和平线上一样丢符号。
 */
.md-prose {
  color: var(--td-text-color-primary);
  font: var(--td-font-body-medium);
  line-height: 1.8;
  overflow-wrap: break-word;

  :deep(h1),
  :deep(h2),
  :deep(h3),
  :deep(h4) {
    margin: var(--td-comp-margin-l, 16px) 0 var(--td-comp-margin-s, 8px);
    font-weight: 600;
    line-height: 1.45;
  }

  :deep(p) {
    margin: 0 0 var(--td-comp-margin-m, 12px);
  }

  :deep(ul),
  :deep(ol) {
    margin: 0 0 var(--td-comp-margin-m, 12px);
    padding-left: 1.7em;
  }

  :deep(ul) {
    list-style: disc;
  }

  :deep(ol) {
    list-style: decimal;
  }

  :deep(ul ul) {
    list-style: circle;
  }

  :deep(ol ol) {
    list-style: lower-alpha;
  }

  :deep(li) {
    margin-bottom: var(--td-comp-margin-xs, 4px);
    list-style: inherit;
  }

  :deep(li > p) {
    margin-bottom: var(--td-comp-margin-xs, 4px);
  }

  :deep(li > p:last-child) {
    margin-bottom: 0;
  }

  :deep(a) {
    color: var(--td-brand-color);
  }

  :deep(blockquote) {
    margin: 0 0 var(--td-comp-margin-m, 12px);
    padding: var(--td-comp-paddingTB-s, 8px) var(--td-comp-paddingLR-m, 16px);
    border-left: 4px solid var(--td-brand-color);
    background: var(--td-bg-color-component);
    color: var(--td-text-color-secondary);
  }

  :deep(pre) {
    margin: 0 0 var(--td-comp-margin-m, 12px);
    padding: var(--td-comp-paddingTB-m, 12px) var(--td-comp-paddingLR-m, 16px);
    overflow-x: auto;
    background: var(--td-bg-color-component);
  }

  :deep(code) {
    padding: 2px 6px;
    background: var(--td-bg-color-component);
  }

  :deep(table) {
    width: 100%;
    margin: 0 0 var(--td-comp-margin-m, 12px);
    border-collapse: collapse;
  }

  :deep(th),
  :deep(td) {
    padding: var(--td-comp-paddingTB-s, 8px) var(--td-comp-paddingLR-s, 12px);
    border: thin solid var(--td-border-color);
    text-align: left;
  }

  :deep(img) {
    max-width: 100%;
    height: auto;
  }
}
</style>
