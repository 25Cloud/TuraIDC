/**
 * 打印当前页面（浏览器「打印 / 另存为 PDF」）。
 *
 * 只有详情类页面提供入口：列表页打印没有业务意义，还会把筛选条件与分页一起印出去。
 * 打印态排版见 shared/style/print.css —— 隐藏导航、侧栏、操作按钮与页脚，
 * 正文 12pt，表格行与键值卡片不跨页断开。
 */
export function printCurrentPage() {
  window.print();
}
