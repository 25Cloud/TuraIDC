import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';

import { resolveAppVersion } from '../vite/appVersion.mjs';

function withChangelog(content) {
  const root = mkdtempSync(path.join(tmpdir(), 'app-version-'));

  if (content !== null) {
    mkdirSync(path.join(root, 'docs/internal'), { recursive: true });
    writeFileSync(path.join(root, 'docs/internal/changelog.md'), content, 'utf8');
  }

  return root;
}

function resolveFor(content) {
  const root = withChangelog(content);

  try {
    return resolveAppVersion(root);
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
}

// ── 侧栏版本号的真源是变更记录的最新版本小节 ──
assert.equal(resolveFor('# 变更记录\n\n## [v0.5.3] - 2026-12-17\n\n### 修复\n'), '0.5.3');

// 不带 v 的写法同样是发布小节的合法形态
assert.equal(resolveFor('## [0.6.0] - 2027-01-02\n'), '0.6.0');

// 只认第一个（最新）小节：下面更早的版本不能顶上来
assert.equal(
  resolveFor('## [v0.6.1] - 2027-02-01\n\n## [v0.6.0] - 2027-01-02\n\n## [v0.5.3] - 2026-12-17\n'),
  '0.6.1',
);

// 正文里出现版本号字样（不是小节标题）不能误判
assert.equal(resolveFor('# 变更记录\n\n升级到 v0.7.0 之后需要注意。\n\n## [v0.6.1] - 2027-02-01\n'), '0.6.1');

// 文件缺失 / 没有版本小节时返回空串，由调用方回退并告警，不编一个版本号出来
assert.equal(resolveFor(null), '');
assert.equal(resolveFor('# 变更记录\n\n还没有任何版本。\n'), '');
