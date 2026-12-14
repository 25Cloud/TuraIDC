/**
 * 站长统计代码注入。
 *
 * 内容是管理员在后台粘贴的完整 HTML 片段（含 <script>…</script>），由注入点
 * 原样插入 —— 这是「前端渲染即转义」不变量的显式例外：统计代码必须可执行，
 * 任何转义都会让它失效。信任边界是「只有 SETTINGS_MANAGE 权限的管理员能写
 * 这个设置」（后端 UpdateSettingsRequest::RAW_CODE_KEYS 原样落库），普通用户
 * 没有任何写入口。
 *
 * 两个实现细节：
 * - innerHTML / <template> 解析出来的 <script> 节点是惰性的、不会执行，
 *   必须重建 script 节点（复制属性与文本）再挂到 DOM 上；
 * - SSR 通道（SeoRenderService）与运行时通道可能都注入同一片段，约定用
 *   <meta name="site-analytics"> 做已注入标记，谁先注入谁负责打标记，
 *   后到的通道看到标记就跳过，保证统计只挂一次。
 */

const ANALYTICS_MARKER_SELECTOR = 'meta[name="site-analytics"]';

export function injectSiteAnalyticsCode(code: string): void {
  if (typeof document === "undefined") {
    return;
  }

  const snippet = (code || "").trim();
  if (!snippet) {
    return;
  }

  if (document.querySelector(ANALYTICS_MARKER_SELECTOR)) {
    return;
  }

  const head = document.head || document.documentElement;
  const marker = document.createElement("meta");
  marker.setAttribute("name", "site-analytics");
  marker.setAttribute("content", "1");
  head.appendChild(marker);

  // 解析片段：script 节点需要重建才能执行，其余节点（style/meta 等）可原样挂载。
  const container = document.createElement("div");
  container.innerHTML = snippet;

  const nodes: Node[] = [];
  container.childNodes.forEach((node) => {
    nodes.push(node);
  });

  nodes.forEach((node) => {
    if (node.nodeName === "SCRIPT") {
      head.appendChild(rebuildScriptNode(node as HTMLScriptElement));
      return;
    }
    head.appendChild(node);
  });
}

function rebuildScriptNode(source: HTMLScriptElement): HTMLScriptElement {
  const script = document.createElement("script");
  Array.from(source.attributes).forEach((attr) => {
    script.setAttribute(attr.name, attr.value);
  });
  script.text = source.text;
  return script;
}
