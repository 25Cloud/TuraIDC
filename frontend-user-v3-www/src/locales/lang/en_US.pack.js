/**
 * 英文语言包的加载包装。
 *
 * 为什么不能直接 `import("./en_US.json", { with: { type: "json" } })`：
 * 动态 JSON import 带 import attribute 在开发服务器下会被浏览器拒绝——Vite dev
 * 把 JSON 当 ESM 以 text/javascript 返回，而带 `type: "json"` 的模块脚本强制要求
 * JSON MIME，于是模块加载失败、语言包注入 reject、bootstrap 静默回退 zh_CN，
 * 英文/繁体访客在 `pnpm run dev` 下看到的整站都是中文（构建产物不受影响，
 * 所以只在 dev/e2e 暴露）。
 *
 * 改成「动态 import 一个 .js 包装模块 + 内部静态 JSON import」：
 * - dev：动态导入的是 .js，静态 JSON 的 attribute 由 esbuild 剥掉，正常加载；
 * - 构建：仍按语言拆成独立 chunk，只加载当前语言。
 */
import messages from "./en_US.json" with { type: "json" };

export default messages;
