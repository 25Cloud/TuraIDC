/**
 * 繁中（香港）语言包的加载包装。
 *
 * 与 en_US.pack.js 同一原因：动态 JSON import 带 import attribute 在开发服务器
 * 下会被浏览器按 MIME 拒绝，语言包注入失败后静默回退中文。改成动态 import 一个
 * .js 包装模块、内部静态 JSON import，dev 与构建产物都能正常加载。
 */
import messages from "./zh_HK.json" with { type: "json" };

export default messages;
