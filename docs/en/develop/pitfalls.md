---
source: develop/pitfalls.md
sourceHash: e68b7730dbbb291fce14d20e1eb7d1126f6477c149918104d8e9a9f04f06c11a
translatedAt: 2026-10-26
---

# Engineering Pitfalls Log

Records the pitfalls actually hit in real tasks that are easy to repeat, in the form symptom → root cause → countermeasure. For deployment-side problems see the [deployment and scheduling guide](../guide/deploy/scheduling.md#35-增量更新的实测坑).

## 1. Domain Modeling

### 1.1 Do not infer entity hierarchy from field names

**Symptom**: While modeling product tiers, seeing `product_type` / `ProductType` and taking it as the top level of the product category tree yields a four-layer model of "product type = first layer, first-level group = second layer…", and the glossary is written the same way.

**Root cause**: The `product_types` table **does not exist at all**. `ProductType` is merely a constant enum in `App\Constants\ProductType` (`cloud_server`, `web_hosting` …); it hangs on the group as the **field** `first_product_groups.product_type`, so it is an attribute, not a hierarchy level. The real structure has three levels only: `first/second/third_product_groups`.

**Countermeasure**: Before modeling, look at the real data with one read-only SQL statement (`SHOW TABLES LIKE '%product%'` plus a few rows from each table); do not infer hierarchy from field names, class names, or comments. The cost of wrong modeling is a full glossary rewrite, and wrong conclusions get carried into dozens of files.

### 1.2 Code comments can be one-sided or stale; the UI and the live database prevail

The class comment of `SiteProductGroupQuery` says "first-level menu = first_product_groups.code", which is not wrong in itself; but the admin side calls the top bar of that same entity the "first-level menu" and calls the root of the category tree the "first-level category", and both are the same table. Reading only the comment leads to the conclusion that "first-level menu refers to two entities".

**Countermeasure**: Comments are for understanding intent, **not for deciding facts**. When terms conflict, put the admin UI screenshot or actual rendering next to the live database data — the real presentation outranks any comment on either side.

### 1.3 Adding a field to an entity requires a full-chain consistency check

**Symptom**: After adding the four trial columns to `products` (post-v0.5.2), only the migration/model/one service were touched, and four pits followed in sequence: the 4 `select` column-limited queries on the site and admin sides didn't include the new columns (resources read default values forever — production testing revealed "trial enabled but the API says disabled"); the admin edit-page payload didn't carry the new fields while the service layer wrote unconditional defaults — one save reset stock/setup fee/sorting/trial; the existing "sync from upstream" feature only synced pricing/config, the new fields weren't in its scope, so upstream adjustments never propagated via the sync button; the API contract tests' field whitelists were missing the new key, exposed only by CI.

**Root cause**: A field's read/write points are scattered across a dozen-plus places; adding it only touched the path of "the feature being written at the time" without back-tracing the other readers/writers. Column-limited queries and payload whitelists are the two easiest to miss — they don't error, they silently return defaults.

**Countermeasure**: Run this checklist before adding a field (locate every point by grepping the field name or a sibling column of the same table):

1. Migration + model `fillable` / `casts`;
2. FormRequest validation rules + service-layer payload assembly — **the update path must keep the old value when the key is absent**, or minimal-field-set saves (edit page, scripts) reset the field to its default;
3. **Every `select([...])` column-limited query** gets the new column: grep a sibling column (e.g. `'config_options',`) to find all such points and patch each;
4. Output-side Resources plus the corresponding **API contract tests' field whitelists** (`Whitelist()` methods);
5. Frontend edit page: form field, detail backfill, **submit payload echoes the value verbatim**;
6. **Extension consistency across existing features**: every feature that operates "per field dimension" (sync from upstream, batch update, copy/clone, import/export) must be checked for whether the new field is within its scope;
7. Four-locale i18n + Feature/e2e coverage.

Items 3, 4 and 6 don't error when skipped — they fail silently in production. That is what makes them the most dangerous.

## 2. Bulk Text Replacement

Terminology unification naturally invites scripted bulk replacement, but this project has been bitten three times. **Conclusion: change each place with an editing tool; use bulk only to "preview the blast radius first".**

### 2.1 Nested arrays in a PowerShell hashtable get flattened

```powershell
$map = @{ 'a.vue' = @( @('旧文案','新文案') ) }   # 期望 $r 是数组
foreach ($r in $map['a.vue']) { $c.Replace($r[0], $r[1]) }
# 实际 $r 是字符串 → $r[0]/$r[1] 取到的是「第一个/第二个字符」
```

Real consequence: `Replace("按","产")` and `Replace("用","户")` turned `按旧端` into `产旧端` and `复用 syncSelectionRoute` into `户户 syncSelectionRoute`.

**Countermeasure**: Do not put arrays of replacement pairs inside a hashtable. For bulk work use a flat array `$pairs = @(@('a','b'), @('c','d'))`, or simply edit each place.

### 2.2 Scan all extensions in one pass

Scanning `.vue/.ts/.js` but missing `.less` left one old term in `layout.less`, found only by grepping the build output after deployment.

**Countermeasure**: `$ext = @('*.vue','*.ts','*.js','*.less','*.scss')` in one list; the `.md` files under `docs/` usually have to be scanned as well.

### 2.3 Partial matches produce semantically broken sentences

The original text `下方为二级 / 三级分类` with the replacement pair `三级分类` → `三级分组` becomes `下方为二级 / 三级分组` — the counterpart that belonged after the second-level label is gone, the sentence reads broken, yet grep reports nothing.

**Countermeasure**: After replacing, you must run **both a leftover check and a line-by-line diff review**:

```powershell
# 1) 残留检查
Select-String -Path <文件> -Pattern '旧术语'
# 2) 找出「不像预期」的改动行：所有改动都应含新术语，不含的就是意外
git diff -U0 | Where-Object { $_ -match '^[+-]' -and $_ -notmatch '^(---|\+\+\+)' -and $_ -notmatch '新术语' }
```

### 2.4 After a Chinese replacement, confirm the file encoding is intact

To decide whether a file was written badly, read it back explicitly as UTF-8 with `.NET` and check that the target term is present; do not judge by eye from the diff.

### 2.5 Moving across drives into the system temp directory hits EXDEV

When the repository is on `E:` and the system temp directory is on `C:`, `renameSync('E:\\TuraIDC\\docs\\x.md', '%TEMP%\\x.md')` fails outright: `EXDEV: cross-device link not permitted` — rename cannot cross volumes.

To "move a retired file out of the repository", use **copy then delete** (`copyFileSync` + `rmSync`). The temp directory suits newly created intermediate artifacts, not finished files that have to be relocated.

## 3. Verification and Testing

### 3.1 Confirm the database is reachable before running the full suite

When the database is unreachable, `php artisan test` does not report an error immediately: every test case stalls 4–20 seconds on a connection timeout, the whole suite runs for ten-plus minutes, and output buffering hides any progress.

**Countermeasure**: Test connectivity on its own first, then decide which subset to run. The databases referenced by the local `.env` and `phpunit.xml.dist` are usually both unreachable; then only test cases extending the bare `PHPUnit\Framework\TestCase` (no Laravel bootstrap, no database connection) can run, and every other failure is a `QueryException`/`PDOException` unrelated to the code change — report that explicitly as uncovered risk.

### 3.2 Decide whether an e2e failure is pre-existing: baseline with `git stash`

When an e2e run goes red, first separate "broken by my change" from "already red":

```bash
git stash push -m verify      # 回到 HEAD
pnpm run test:e2e -- <spec>   # 基线上跑同一个用例
git stash pop                 # 恢复改动
```

Identical failure text on the baseline → pre-existing problem; baseline passes → introduced by this change.

### 3.3 Mojibake in Playwright report files is not trustworthy

On a Chinese-language Windows environment, the `test-results/**/error-context.md` files Playwright writes show mojibake such as `鍟嗗搧鍒嗙被` (UTF-8 decoded as GBK). **That is an encoding problem in the report file; it does not mean the test code contains mojibake.** Judge the real failure from the terminal output (the part filtered by `Select-String`), or read the source file back as UTF-8 to verify.

### 3.4 The webServer in `playwright.config.ts` cannot use a Unix environment-variable prefix

`'VITE_API_BASE_URL=... pnpm exec vite ...'` is Unix shell syntax that Windows cmd does not accept, so the webServer fails to start and the whole e2e suite cannot run on Windows. The correct form is Playwright's `env` field (`frontend-admin-v3/playwright.config.ts` is the working reference).

Also, `tablet` in `projects` (`devices['iPad (gen 7)']`) uses WebKit, and with the browser not installed **only the tablet project fails wholesale**, while desktop/mobile pass. `pnpm exec playwright install webkit` installs it.

### 3.5 A stray import in an SFC crashes the whole component at runtime

During the v0.4.1 internationalization work, a bulk script inserted `import { t } from '@/locales'` on **line 1 of the file**, that is, **outside** the `<template>` tag. Vue's SFC parser ignores it outright, so:

- Bare `t('...')` calls in the template and in the script throw `ReferenceError: t is not defined` during setup
- The error fires in `setup()`, the whole component fails to mount, **the page goes fully blank and the console holds only one hard-to-locate warning**
- `pnpm run build`, type checking, and `vue-tsc` **all pass** — none of them validates that no top-level statements appear outside the script block

The victims at the time were the website layout `src/layout/WebsiteLayout.vue` (the whole site), plus `src/views/website/Home/components/HomeHeroCarousel.vue` and `HomeProductTabs.vue` (the home page).

**How it was found**: the `playwright test` failure screenshots were pure white (`APP_LEN=0`); a small Playwright probe script then attached a `pageerror` listener and printed the full stack, which pointed straight at `setup (...)`.

**How to prevent it**:

```powershell
# 扫所有 .vue，找出「第一行就是 import/export」的文件
Get-ChildItem -Recurse -Include *.vue -Path <app>\src | ForEach-Object {
  $first = Get-Content $_.FullName -Encoding UTF8 -TotalCount 1
  if ($first -match '^\s*(import|export)\s') { "$($_.Name) :: $first" }
}
```

This class of error **surfaces only through runtime verification**; no static check or build reports it. After any UI change, run the e2e suite or actually look at the page.

### 3.6 `preg_match_all` returns a count, so `=== 1` silently disables the guard

`I18nLocaleConsistencyTest::test_templates_have_no_hardcoded_chinese` contains two regex scans, one of which was written as:

```php
if (preg_match_all('/>([^<>{}]*中文[^<>{}]*)</u', $tpl, $m) === 1) {
```

`preg_match_all` returns the **number of matches**, not a boolean. With dozens of hardcoded Chinese strings on a real page it returns dozens, so `=== 1` is always false — **the "no hardcoded Chinese in the template layer" guard never executed from the day it was written**.

The same snippet had a companion problem: on a hit it skipped text containing newlines via `str_contains($text, "\n") => continue`, intending to exclude multi-line content blocks, but text nodes in Vue templates **almost always carry indentation newlines**, so real hits were waived through as well. The correct approach is to **split by line and judge line by line**.

**Lesson**: when writing an automated guard, first build an input that **must fail** and verify that it really goes red. "Tests always green" is not a virtue here — it means the test is not working at all. Use `> 0` rather than `=== 1` as the condition.

#### 3.6.1 Fixing this guard hit three more pitfalls and the count kept changing

After fixing those two spots, the same guard exposed three new problems, and the hit count moved `0 → 171 → 12 → 1005 → 482`:

| Approach                                                         | Result          | Problem                                                                                                                                                                                                                              |
| ---------------------------------------------------------------- | --------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Take only the **first** `<template>` block of each `.vue`        | 171             | Everything from the second block onward in a 3000+ line SFC is blind                                                                                                                                                                 |
| **Collect every block but return only the content between tags** | 12              | The most deceptive error: the plain-text criterion is `>文本<`, and after the outer tags are stripped `<template #title>等级列表</template>` is left with only its text content, with no `>` or `<` around it, so it can never match |
| "Record a block at every closing tag"                            | 1005 (inflated) | Nested blocks are counted twice, inner and outer                                                                                                                                                                                     |
| **Pop the root `<template>` block with a stack (tags included)** | 482             | Correct count                                                                                                                                                                                                                        |

Key points:

1. **An SFC has exactly one root `<template>` block**, and the nested `<template #slot>` blocks all live inside it. Popping the root block with a stack (from the first `<template>` to the `</template>` that returns the depth to zero) covers all nested content without double counting. Linear pairing of "open tag → the first close tag after it" truncates early at an **inner** close.
2. **The returned fragment must include the tags**. The regex locates text nodes via `>文本<`, and after the outer tags are stripped a single-line paragraph has nothing to match against.
3. **Cross-check every new criterion against an independent implementation**. This round was only baselined after an equivalent JS scanner independently computed the same 482.

#### 3.6.2 With a large backlog, use a debt ratchet — neither clear it to zero nor wave it through

Clearing 482 occurrences one by one is not a single-sitting volume of work, and leaving the guard on a wrong criterion is the same as having no guard. The landing pattern is to freeze the backlog as app → file → occurrence count (`TEMPLATE_CHINESE_BASELINE`):

- Chinese appears in a file outside the list → red
- Occurrence count in a listed file **exceeds** the registered value → red (the message carries the `89 → 90` delta)
- Count goes down → green; lower the baseline number along the way, so the progress shows in the diff

After writing it you **must** verify that it goes red: green at baseline → lower one file's baseline by 1 → red with an exact message → green again after restoring. The actual output this round: `frontend-admin-v3 有 1 个文件的硬编码中文超出基线：pages/products/edit.vue（89 → 90）`.

### 3.7 Once the app adapts to the browser language, e2e must pin the locale in the config

Initial locale on first paint in all three frontends goes through `resolveInitialLocale` in `shared/locale` (explicit choice > browser preference > default zh_CN). Playwright's default context follows the host environment, which is `en-US` locally and in CI, so **pages render in English while every spec asserts on Chinese** — a whole batch of red runs that "look like regressions but are environment differences".

Measured scale: one console run gave **13 failed / 7 passed**, all from this cause.

**Correct approach**: pin it once in the top-level `use` of each app's `playwright.config.ts`, which covers every spec.

```ts
use: {
  locale: 'zh-CN',   // 应用会按浏览器偏好自适应，不钉的话断言里的中文匹配不上
  baseURL: 'http://127.0.0.1:5176',
},
```

After pinning, the console run gave **20 passed / 0 failed**.

**Do not** write `localStorage['turaidc-locale:<app>']` from `page.addInitScript` in every spec — that is a second mechanism. Anything the config layer can cover should not be pushed down into test cases a second time. (The two do not even share a source: the config layer pins `navigator.language` and takes the detection branch, while writing storage in a spec takes the explicit-choice branch.)

Note that `devices['Desktop Chrome']` does not include `locale`, so a project-level `use` will not override this top-level setting.

### 3.8 After a new Vite dependency the dev server keeps returning 504

After a new frontend dependency is introduced (in this case, extracting the locale infrastructure into `shared/locale`), the dev server keeps returning `504 (Outdated Optimize Dep)` and the page is only an empty `#app` shell. The cause is that the dependency pre-bundling cache hash changed, while the browser still requests modules under the old hash.

Fix: delete `node_modules/.vite` and start the dev server again (a restart alone is not enough; the cache must go). Note that the e2e `webServer` only waits for the port, not for dependency optimization to finish, so **the first run always fails and the second passes**, which is easily misread as flakiness — when a run fails first and passes on retry, suspect 504 before changing code.

### 3.9 `git grep` cannot see untracked files, so post-reorganization checks silently miss them

After bulk relocations, renames, or new files, a repository-wide check with `git grep` / `git status` / `git diff` **misses every new file** — they are still untracked at that point. This happened once during a docs-site reorganization: `git grep 'docs/references'` reported 0 hits across 90 documents, while the body actually contained 53 old paths.

Countermeasure: run the check with a filesystem-level full-text search (editor search or `rg`), or `git add -A` first so the files become tracked before searching. For deciding whether leftover references remain, the latter is closer to the real post-commit state.

### 3.10 A single bare `@` in a locale pack blanks the whole app, and the build and type check still pass

In vue-i18n message syntax `@` is the **linked message** prefix (`@:key`, `@.lower:key`). Writing `@` as an ordinary character in a translation throws at compile time:

```text
SyntaxError: Message compilation error: Invalid linked format
1  |  完整邮箱地址，例如 no-reply@example.com
   |                     ^
```

The error surfaces while the component renders (the first `$t()` that compiles this message), **the whole component fails to mount and the page goes blank**, while `vue-tsc`, `eslint` and `vite build` all pass — they treat the JSON as data and never compile messages.

Measured impact: the admin plugin-config page (an SMTP account placeholder containing `no-reply@example.com`) rendered a completely blank page, with `#app` `innerHTML` length 0 and the real cause visible only through `pageerror`.

**Countermeasure**: a literal `@` inside a message must be written as `{'@'}` (the existing `plugins.smtp` key "letters, digits, underscores, dots, hyphens or `{'@'}`" already does this). The same care applies to `|` (plural branches) and unbalanced `{`/`}`.

**How to scan**:

```js
// 扫所有语言 JSON，找出仍然裸用 @ 的值
for (const [k, v] of flatten(JSON.parse(readFileSync(file, "utf8")))) {
  if (/@(?![.:])/.test(v.replace(/\{'@'\}/g, ""))) console.log(k, v);
}
```

**How to find it**: when a failing e2e screenshot is a solid white page, do not stare at the assertions — attach a `pageerror` listener and print the stack first.

### 3.11 PowerShell `Get-Content -Raw` + `Set-Content` rewrites UTF-8 source files as mojibake

When you want to "bulk replace one string with another", the snippet below turns **every Chinese character in the file into mojibake** such as `浜戞湇鍔″櫒` on Windows PowerShell 5.1:

```powershell
$c = Get-Content $p -Raw          # 5.1 默认按 ANSI 解码，UTF-8 中文立刻变成乱码字符
$c = $c.Replace('旧', '新')
Set-Content -Path $p -Value $c -Encoding UTF8
```

One run corrupted 1090 lines (`git diff` showed 1090 insertions / 1091 deletions), and the tests **still ran** (only the Chinese assertions failed), which makes it easy to misdiagnose as a behavioural regression.

**Countermeasure**:

1. Change one spot at a time with an editing tool (the `edit` tool or an editor's replace), never whole-file read/write in PowerShell;
2. If a script is genuinely needed, read and write with Node buffers: fetch raw bytes via `execFileSync('git', ['show', 'HEAD:' + p])` and write them back with `fs.writeFileSync(p, buf)`;
3. If it is already corrupted: `git checkout -- <file>` is blocked by the safety net, so restore with `git show HEAD:<path>` written back as bytes and then re-apply each change by hand (**this also discards anyone else's edits to that file in the meantime**, so check what else has to be replayed first).

### 3.12 Never call `new finfo()` directly: a machine without ext-fileinfo turns the upload endpoint into a 500

`StoreMediaFileRequest` used to call `new finfo(FILEINFO_MIME_TYPE)` inside its `after()` hook for a second type check. `ext-fileinfo` is not a mandatory PHP extension; when it is missing, `new finfo()` throws an **`Error`, not an `Exception`**, so the framework never converts it into a 422 — it becomes a 500 "internal server error" plus a request id, and the customer has no idea what happened. Observed shape: the 500 arrives in about 20 ms and the file has already landed in PHP's temp directory.

**Countermeasure**: gate it with `class_exists(finfo::class)`; when the extension is missing, skip this second check — Laravel's `mimetypes` rule already goes through Symfony's MimeTypeGuesser, which falls back to extension-based detection without fileinfo and still rejects obviously wrong types.

Other places in the same family ("infrastructure problem disguised as a 500"): disk exhaustion used to throw `RuntimeException`, and unsupported media types used to throw `InvalidArgumentException`. All of these should throw `BusinessException` so the frontend receives a 422 plus one actionable sentence instead of a request id.

**Triage habit**: when you get a request id from a customer, first check whether the 500 finished suspiciously fast (tens of milliseconds). That usually means it blew up during validation or entry, not in business logic — suspect missing extensions, directory permissions, or disk space first.

### 3.13 A catch-all message such as "validation failed" swallows the real cause of a 422

`bootstrap/app.php` normalises every `ValidationException` into `{code: 42200, message: '<generic validation-failed text>', data: {errors: {...}}}`, with the real reason inside `data.errors`. The admin's `errorMessage()` then ran the field errors through a "must be Chinese" filter — the intent was to keep English stack traces off the screen. But when a deployment sets `APP_LOCALE=en`, Laravel's field message is `The third product group id field is required.`, which the filter drops, leaving the administrator with nothing but the generic line.

**Countermeasure**: field-level validation errors come from the validator as structured name → [message] data and never carry stack traces, so keep the Chinese filter only for the top-level `message` and require no language for the `errors` map (see `firstNonEmptyMessage`). What you really should do is write the messages for key fields in the FormRequest's `messages()`, so no locale can drop them.

### 3.14 A failed upstream provisioning must not be treated as a retryable error, or one purchase creates four upstream orders

Post-payment fulfilment runs once synchronously and then through the `provision` queue with `$tries=3`. As long as the failure is thrown as an ordinary exception, the queue replays the same purchase — clear cart → add to cart → checkout — and the upstream ends up with three identical extra orders. What the customer integrating Mofang Finance saw was "one new order, it failed, and four identical orders were fired off".

The real trap sits **after a successful checkout**: once `/cart/settle` returns success the upstream order already exists, so if the local side cannot parse the invoice number, or the request dies on the way back, `provision_data` never receives `upstream_invoice_id`. The next retry reads 0 from `assertNoUnresolvedUpstreamProvisionInvoice`, the guard lets it through, and that is exactly how the duplicate orders happen.

**Three layers now in place** (`ProvisionService` + `ZjmfProvisionService`):

1. After a successful checkout, look the upstream instance up by hostname and adopt it instead of ordering again. If the lookup finds nothing or cannot run at all, write the `upstream_provision_uncertain_at` marker and throw `ProvisionRetryNotAllowedException`, which **stops** the queue retry and hands the case to a human.
2. The guard recognises only two terminal states: `upstream_invoice_id > 0` with no instance id, and the uncertain marker. Both require an administrator to verify upstream first and then force a new attempt through "provision upstream" on the admin side.
3. `ensureLocalService` locks per order and re-checks by `order_id + product_id`, so concurrent fulfilment cannot create two services for one order (the screenshot with two service rows pointing at the same upstream instance came from exactly that).

**Countermeasure**: every failure path that may have created an upstream order must leave an idempotent checkpoint — invoice number, instance id, or hostname — and must end automatic retries with a non-retryable exception type. Never let that class of failure fall into a generic exception that the queue retries.

### 3.15 A frontend image build silently drops a repository-root directory, and only Docker notices

All three frontends reach demo data through the `@demo-fixtures` alias — declared in `tsconfig` `paths` and in each `vite` config as `path.resolve(__dirname, '../demo/fixtures')` — so module resolution leaves the frontend directory and lands on `demo/fixtures/*.json` at the repository root. Those files are demo fixtures and are only genuinely imported when `VITE_DEMO_MODE=true`.

Locally and in CI the checkout is complete, the files are present, and `pnpm run build:frontends` goes green. The image build, however, assembles its context only from the `COPY` list in `deploy/docker/frontends/Dockerfile`. Without `demo/fixtures`, `vue-tsc` fails with:

```
error TS2307: Cannot find module '@demo-fixtures/admin.json' or its corresponding type declarations.
```

Two things make that expensive: it surfaces only after `pnpm install`, so one round trip burns several minutes, and the `Frontend (Vue 3)` CI job stays green the whole time because the two builds do not see the same file tree.

**Countermeasure**: `backend/scripts/check_frontend_build_context.mjs` collects every `tsconfig` `paths` / `vite` alias target that resolves outside its own frontend, cross-checks each one against the Dockerfile `COPY` list, and also verifies that every `COPY` source exists on disk. Both `ci.yml` (before installing dependencies) and `docker-image.yml` (before Buildx starts) run it, so the failure takes seconds instead of minutes and it names the missing directory. Whenever a new cross-directory alias (`@xxx` → `../xxx`) is added, put that directory into the frontends Dockerfile `COPY` first.

## 4. Committing

### 4.1 Do not use `--no-verify`

An older rule said commits had to be made with `--no-verify`. The cause was that lint-staged's `*.{css,scss,json,md}` → `prettier --write` exploded minified assets under `backend/public/media/` into tens of thousands of lines, producing a meaningless diff. That root cause is fixed: the directory is now listed in `.prettierignore`, prettier leaves it alone, and a normal commit works.

**Do not use `git commit --no-verify`**: it skips not only prettier but also commitlint and `check:architecture --changed`, letting problems that should have been caught land in history.

### 4.2 Keep BOMs out of commit messages

`Out-File -Encoding utf8` writes a UTF-8 BOM under Windows PowerShell 5.1 (visible as `﻿Fix:` in `git commit` output). Git strips it automatically and functionality is unaffected, but the subject line shows a stray character. Use the BOM-free form:

```powershell
[System.IO.File]::WriteAllText($p, $msg, (New-Object System.Text.UTF8Encoding($false)))
git commit -F $p
```

### 4.3 Rebase before pushing

The remote may already have commits from others, and a direct push is rejected. Run `git pull --rebase origin main` first and resolve conflicts by hand — **do not** use `git checkout origin/main -- <file>` to "grab a single file", because that leaves the local HEAD permanently behind the remote; see the note in the deployment documentation.

### 4.4 \`Test:\` is not an allowed commit type

\`commitlint\`'s \`type-enum\` rejects \`Test:\`. Allowed types are
Feat / Fix / Refactor / Chore / Docs / Build / Ci / Style / Perf / Revert.
Use \`Chore:\` or \`Ci:\` for test-related commits. The subject after the colon must
begin with Chinese text; an English abbreviation at the start (\`Chore: CI …\`) is
rejected by the subject rules as well.

### 4.5 A failing lint-staged task reverts the entire staging area

When any pre-commit task fails, lint-staged restores the working tree to its
pre-staging state (look for \`Backing up original state… / Reverting to original state\`).
Whatever was \`git add\`ed for that attempt is lost — especially generated output from
\`node backend/scripts/i18n/docs-i18n.mjs trad …\`, which you must regenerate.
Seeing the revert log means: fix the lint failure first, then stage again. Do not assume
the fixed files are still there.

### 4.6 Batch commits before pushing

\`concurrency: cancel-in-progress\` only applies to a _new push_ on the same branch.
Pushing commit by commit starts a CI run per commit (earlier runs are cancelled, but runner
minutes are still spent and the logs become noisy). Batch one topic into a single push so CI
runs once against the last commit; keep commits coarse — one walkthrough fix or one
infrastructure change per commit.

### 4.7 Three shapes of false CI failures

All three have actually happened in this repository; check them before touching business code:

1. **Passes locally in one second, fails three retries in CI**: with multiple workers on a
   4-core runner, preview cold start competes with component animations (typical symptom: a
   drawer element "not visible after 15s"). Fix: drop that app to 1 worker (adds 1–2 minutes
   of wall clock but is stable) and relax individual assertion timeouts to 30s.
2. **Node version behaviour differences**: \`navigator.language\` is built in only in newer
   Node releases, so a unit test that uses "the initial locale" as its baseline produces
   different baselines locally and in CI (\`'首页' !== 'Home'\`). Fix: switch the locale to a
   fixed value explicitly before asserting instead of relying on runtime initial state.
3. **Lockfile out of sync with package.json**: adding a dependency and committing only
   \`package.json\` makes CI's \`pnpm install --frozen-lockfile\` fail. Fix: always commit
   \`pnpm-lock.yaml\` together with the dependency (generate it with
   \`pnpm install --lockfile-only\`).

### 4.8 The regression surface of on-demand component imports outweighs the bundle savings

Switching admin's TDesign from the global `app.use(TDesign)` to unplugin-based on-demand
imports (-220KB first-screen) passed builds and unit tests, but e2e exposed a layout
regression on the "coupon campaigns" case: the top `.operations-container` overlays page
buttons and intercepts clicks (`subtree intercepts pointer events`). One missing component
style collapses the header height — and that kind of breakage is not fully caught by e2e
(it surfaced on exactly one page).

Conclusion: **on-demand imports fit apps with a small component surface** (console is stable
with it). For apps with heavy tables/forms/trees/uploads (admin), either do per-page screenshot
diffs as visual regression, or keep the full import. The P0 items (locale on-demand loading,
local icon components) do not touch component registration or styles, and their -472KB of
savings are already shipped.

### 4.9 Local upstream bindings go stale silently

MW (`cnmrnmb.online`) deleted every product and re-listed them, so all upstream product IDs
changed. 86 of the 99 local `product_upstream_bindings` rows pointed at IDs that no longer
exist upstream — and **nothing warned**. The products stayed on sale and customers could
still order them; the failure only surfaced at provisioning time.

How it was handled (reusable):

1. **Collect evidence read-only first**: pull the full upstream catalog and diff it against
   local bindings by ID to get "still valid / stale";
2. **Do not match by group name alone**: local groups are hand-made (`镇江铂金BGP`) while the
   upstream reorganized into `MW|镇江铂金 ①区` / `②区`. They are not 1:1, so an explicit
   "local group → upstream group" map has to be built by a human first;
3. **Match specs too**: extract CPU / memory / bandwidth from the names for a 1:1 match. What
   does not match falls into two buckets — "series discontinued upstream" (→ unpublish) and
   "upstream changed the product granularity" (e.g. 10 single-spec products ↔ 1 multi-spec
   product; that needs a product-structure rework, not an ID swap);
4. **Back up before writing**: JSON snapshots of the binding and product rows plus two
   `CREATE TABLE AS SELECT` snapshot tables, so a single SQL statement rolls it back;
5. **Verify after writing**: spot-check "product → new upstream ID → status", then confirm the
   upstream really returns each ID.

**Do not assume prices should simply mirror upstream.** Run a price diff first: 16 of the 34
rebound products were priced below the upstream list price (worst case -91 per order). The
direction (same price / markup rate / unpublish) is a business decision and must be confirmed
before syncing.

**A product defect surfaced along the way**: admin's "batch sync pricing" had never actually
worked for ZJMF-style upstreams — their product list API returns no prices, and
`batchSyncProducts()` lacked the `hydrateSelectedPricing()` step that
`bulkConnectSupplierProducts()` already had, so every item was skipped with
"upstream product has no importable price". Fixed in
`ProductSyncService::batchSyncProducts()`. Paths that only break when onboarding a _new_
supplier have no test coverage, so run them against a real upstream before calling them usable.
