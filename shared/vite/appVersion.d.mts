/**
 * 系统版本号的真源是 `docs/internal/changelog.md` 的最新版本小节。
 * 各前端 `package.json` 的 version 只是脚手架元数据，发布时不受维护，
 * 用它显示版本会长期停在旧号（后台侧栏曾长期显示 v0.5.0）。
 */
export const CHANGELOG_RELATIVE_PATH: string;

/**
 * 从仓库根解析系统版本号（形如 `0.5.3`）。
 * 解析不到（文件缺失 / 没有版本小节）返回空串，由调用方回退并告警。
 */
export function resolveAppVersion(repositoryRoot: string): string;
