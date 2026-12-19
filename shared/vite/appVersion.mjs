import { readFileSync } from 'node:fs';
import path from 'node:path';

/** 版本号真源：变更记录的最新版本小节（发布提交一定会改它） */
export const CHANGELOG_RELATIVE_PATH = 'docs/internal/changelog.md';

/** 小标题形如 `## [v0.5.3] - 2026-12-17`，也接受不带 v 的写法 */
const RELEASE_HEADING = /^##\s*\[v?(\d+\.\d+\.\d+)[^\]]*\]/m;

/**
 * 解析仓库里的系统版本号。
 *
 * 为什么以变更记录为真源：发布流程是「打 tag + 写一节变更记录」，而三个前端的
 * `package.json` 只是各自脚手架的元数据，发布时并没人记得改——后台侧栏因此长期
 * 显示 v0.5.0，而系统已经到 v0.5.3。版本号只留一处、且是发布必然要改的那一处，
 * 才不会再次漂移。
 *
 * 解析失败返回空串，由调用方决定回退（构建期打警告，不要静默显示旧号）。
 */
export function resolveAppVersion(repositoryRoot) {
  const changelogPath = path.join(repositoryRoot, CHANGELOG_RELATIVE_PATH);

  try {
    const matched = RELEASE_HEADING.exec(readFileSync(changelogPath, 'utf8'));

    return matched ? matched[1] : '';
  } catch {
    return '';
  }
}
