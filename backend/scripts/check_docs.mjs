import { existsSync, readFileSync, readdirSync, statSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

import {
  LOCALE_DIRS,
  areFencesEquivalent,
  countProseHan,
  docsRelative,
  extractCodeFences,
  extractHeadingLevels,
  extractLinkDestinations,
  expectedLocaleDestination,
  isLocalePath,
  listSourcePages,
  localeTargetPath,
  normalizeLinkForComparison,
  parseFrontMatter as parseTranslationFrontMatter,
  sha256,
  walkMarkdown as walkLocaleMarkdown,
} from "./i18n/docs-i18n-lib.mjs";

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(scriptDir, "../..");
const docsRoot = path.join(root, "docs");
const flags = new Set(process.argv.slice(2));
const knownFlags = new Set([
  "--freshness",
  "--strict-freshness",
  "--strict-i18n",
]);
const checkFreshness =
  flags.has("--freshness") || flags.has("--strict-freshness");
const strictFreshness = flags.has("--strict-freshness");
const strictI18n = flags.has("--strict-i18n");

const errors = [];
const freshnessFindings = [];
const i18nFindings = [];

const catalogStatuses = new Set([
  "current",
  "needs-review",
  "active",
  "进行中",
  "completed",
  "tech-debt",
  "generated",
  "archived",
  "template",
  "experimental",
]);

const requiredGeneratedCatalogPaths = new Set([
  "develop/database.md",
  "develop/api/backend-api-catalog.md",
]);
const statusesRequiringReviewBy = new Set(["current", "active"]);
const requiredDirectories = [
  "develop",
  "develop/api",
  "develop/plugins",
  "develop/integrations",
  "guide",
  "guide/deploy",
  "guide/configure",
  "guide/operate",
  "guide/maintain",
  "guide/migrate",
  "internal",
  "internal/designs",
  "internal/execution-plans",
  "internal/execution-plans/active",
  "internal/execution-plans/completed",
  "internal/execution-plans/tech-debt",
  "internal/product-specs",
  "internal/governance",
];
const requiredFiles = [
  "README.md",
  "guide/index.md",
  "develop/index.md",
  "internal/README.md",
  "internal/designs/index.md",
  "internal/product-specs/README.md",
  "internal/execution-plans/README.md",
  "catalog.json",
];

for (const flag of flags) {
  if (!knownFlags.has(flag)) {
    errors.push(`unknown option: ${flag}`);
  }
}

function toRepoPath(filePath) {
  return path.relative(root, filePath).split(path.sep).join("/");
}

function toDocsPath(filePath) {
  return path.relative(docsRoot, filePath).split(path.sep).join("/");
}

function isWithin(basePath, candidatePath) {
  const relative = path.relative(basePath, candidatePath);

  return (
    relative === "" ||
    (!relative.startsWith(`..${path.sep}`) &&
      relative !== ".." &&
      !path.isAbsolute(relative))
  );
}

function isFile(filePath) {
  try {
    return statSync(filePath).isFile();
  } catch {
    return false;
  }
}

function isDirectory(filePath) {
  try {
    return statSync(filePath).isDirectory();
  } catch {
    return false;
  }
}

function walkMarkdown(directoryPath) {
  if (!isDirectory(directoryPath)) {
    return [];
  }

  const files = [];
  const entries = readdirSync(directoryPath, { withFileTypes: true }).sort(
    (left, right) => left.name.localeCompare(right.name),
  );

  for (const entry of entries) {
    const entryPath = path.join(directoryPath, entry.name);
    if (entry.isDirectory()) {
      files.push(...walkMarkdown(entryPath));
    } else if (entry.isFile() && /\.md$/i.test(entry.name)) {
      files.push(entryPath);
    }
  }

  return files;
}

function isIndexMarkdown(filePath) {
  return /^(readme|index)\.md$/i.test(path.basename(filePath));
}

function maskCharacters(value) {
  return value.replace(/[^\r\n]/g, " ");
}

function maskNonProse(markdown) {
  let masked = markdown.replace(/<!--[\s\S]*?-->/g, maskCharacters);
  const lines = masked.split(/(?<=\n)/);
  let fence = null;

  masked = lines
    .map((line) => {
      const fenceMatch = line.match(/^\s*(`{3,}|~{3,})/);
      if (fenceMatch) {
        const marker = fenceMatch[1];
        if (!fence) {
          fence = marker[0];
        } else if (fence === marker[0]) {
          fence = null;
        }

        return maskCharacters(line);
      }

      if (fence) {
        return maskCharacters(line);
      }

      return line;
    })
    .join("");

  return masked.replace(/`[^`\r\n]*`/g, maskCharacters);
}

function lineNumberAt(markdown, index) {
  let line = 1;
  for (let position = 0; position < index; position += 1) {
    if (markdown[position] === "\n") {
      line += 1;
    }
  }

  return line;
}

function parseMarkdownDestination(value) {
  const trimmed = value.trim();
  if (!trimmed) {
    return "";
  }

  if (trimmed.startsWith("<")) {
    const closingIndex = trimmed.indexOf(">");
    return closingIndex === -1
      ? trimmed
      : trimmed.slice(1, closingIndex).trim();
  }

  let destination = "";
  let escaped = false;
  for (const character of trimmed) {
    if (escaped) {
      destination += character;
      escaped = false;
      continue;
    }

    if (character === "\\") {
      escaped = true;
      continue;
    }

    if (/\s/.test(character)) {
      break;
    }

    destination += character;
  }

  return destination;
}

function normaliseReferenceLabel(label) {
  return label.trim().replace(/\s+/g, " ").toLocaleLowerCase();
}

function isExternalDestination(destination) {
  return (
    destination.startsWith("//") ||
    /^[a-z][a-z\d+.-]*:/i.test(destination) ||
    destination.startsWith("#") ||
    destination.startsWith("?")
  );
}

function decodeLinkPath(value) {
  try {
    return decodeURIComponent(value);
  } catch {
    return value;
  }
}

function validateLocalLink(sourceFile, destination, lineNumber) {
  if (!destination || isExternalDestination(destination)) {
    return;
  }

  const targetWithoutFragment = destination.split(/[?#]/, 1)[0];
  if (!targetWithoutFragment) {
    return;
  }

  const decodedTarget = decodeLinkPath(targetWithoutFragment).replace(
    /\\/g,
    "/",
  );
  let targetPath;
  if (decodedTarget.startsWith("/docs/")) {
    targetPath = path.resolve(root, decodedTarget.slice(1));
  } else if (decodedTarget.startsWith("/")) {
    return;
  } else if (
    path.win32.isAbsolute(decodedTarget) ||
    path.posix.isAbsolute(decodedTarget)
  ) {
    errors.push(
      `${toRepoPath(sourceFile)}:${lineNumber} local link must not use an absolute filesystem path: ${destination}`,
    );
    return;
  } else if (decodedTarget.startsWith("docs/")) {
    targetPath = path.resolve(root, decodedTarget);
  } else {
    targetPath = path.resolve(path.dirname(sourceFile), decodedTarget);
  }

  if (!isWithin(root, targetPath)) {
    errors.push(
      `${toRepoPath(sourceFile)}:${lineNumber} local link escapes the repository: ${destination}`,
    );
    return;
  }

  if (!existsSync(targetPath)) {
    errors.push(
      `${toRepoPath(sourceFile)}:${lineNumber} broken local link: ${destination}`,
    );
    return;
  }

  if (isDirectory(targetPath)) {
    errors.push(
      `${toRepoPath(sourceFile)}:${lineNumber} local link points to a directory: ${destination}`,
    );
  }
}

function checkMarkdownLinks(markdownFiles) {
  for (const markdownFile of markdownFiles) {
    const source = readFileSync(markdownFile, "utf8");
    const prose = maskNonProse(source);
    const definitions = new Map();
    const definitionPattern = /^\s{0,3}\[([^\]\r\n]+)]:\s*(.+?)\s*$/gm;
    let match;

    while ((match = definitionPattern.exec(prose))) {
      const label = normaliseReferenceLabel(match[1]);
      const destination = parseMarkdownDestination(match[2]);
      definitions.set(label, destination);
      validateLocalLink(
        markdownFile,
        destination,
        lineNumberAt(source, match.index),
      );
    }

    const inlinePattern = /!?\[[^\]\r\n]*]\(([^\r\n)]*)\)/g;
    while ((match = inlinePattern.exec(prose))) {
      const destination = parseMarkdownDestination(match[1]);
      validateLocalLink(
        markdownFile,
        destination,
        lineNumberAt(source, match.index),
      );
    }

    const referencePattern = /!?\[([^\]\r\n]+)]\[([^\]\r\n]*)]/g;
    while ((match = referencePattern.exec(prose))) {
      const label = normaliseReferenceLabel(match[2] || match[1]);
      const lineNumber = lineNumberAt(source, match.index);
      if (!definitions.has(label)) {
        errors.push(
          `${toRepoPath(markdownFile)}:${lineNumber} undefined reference link: ${match[0]}`,
        );
        continue;
      }

      validateLocalLink(markdownFile, definitions.get(label), lineNumber);
    }
  }
}

function parseYamlScalar(value) {
  const trimmed = value.trim();
  if (!trimmed) {
    return "";
  }

  if (
    (trimmed.startsWith('"') && trimmed.endsWith('"')) ||
    (trimmed.startsWith("'") && trimmed.endsWith("'"))
  ) {
    return trimmed.slice(1, -1).trim();
  }

  return trimmed.replace(/\s+#.*$/, "").trim();
}

function parseFrontMatter(markdown) {
  const source = markdown.replace(/^\uFEFF/, "");
  const lines = source.split(/\r?\n/);
  if (lines[0]?.trim() !== "---") {
    return null;
  }

  const properties = {};
  for (let index = 1; index < lines.length; index += 1) {
    const line = lines[index];
    if (line.trim() === "---" || line.trim() === "...") {
      return properties;
    }

    const property = line.match(/^([A-Za-z][A-Za-z\d_-]*):(?:\s*(.*))?$/);
    if (property) {
      properties[property[1]] = parseYamlScalar(property[2] ?? "");
    }
  }

  return null;
}

function isValidDate(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    return false;
  }

  const date = new Date(`${value}T00:00:00.000Z`);
  return (
    !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value
  );
}

function checkExecPlanRecords() {
  for (const folder of ["active", "completed", "tech-debt"]) {
    const directoryPath = path.join(
      docsRoot,
      "internal",
      "execution-plans",
      folder,
    );
    for (const markdownFile of walkMarkdown(directoryPath)) {
      if (isIndexMarkdown(markdownFile)) {
        continue;
      }

      const source = readFileSync(markdownFile, "utf8");
      const frontMatter = parseFrontMatter(source);
      const displayPath = toRepoPath(markdownFile);
      if (!frontMatter) {
        errors.push(`${displayPath} must start with YAML front matter`);
      } else {
        for (const property of ["status", "updated", "owner"]) {
          if (!frontMatter[property]) {
            errors.push(`${displayPath} front matter is missing ${property}`);
          }
        }

        if (frontMatter.status && !catalogStatuses.has(frontMatter.status)) {
          errors.push(
            `${displayPath} has unsupported status: ${frontMatter.status}`,
          );
        }

        if (frontMatter.updated && !isValidDate(frontMatter.updated)) {
          errors.push(`${displayPath} updated must use YYYY-MM-DD`);
        }
      }

      const prose = maskNonProse(source);
      for (const heading of ["进度", "决策日志"]) {
        const headingPattern = new RegExp(`^##\\s+${heading}\\s*#*\\s*$`, "m");
        if (!headingPattern.test(prose)) {
          errors.push(
            `${displayPath} is missing required heading: ## ${heading}`,
          );
        }
      }
    }
  }
}

function resolveCatalogPath(recordPath, recordLabel) {
  if (typeof recordPath !== "string" || !recordPath.trim()) {
    errors.push(`${recordLabel} path must be a non-empty string`);
    return null;
  }

  const normalized = recordPath.trim().replace(/\\/g, "/");
  if (normalized.startsWith("/") || path.win32.isAbsolute(normalized)) {
    errors.push(`${recordLabel} path must be relative to docs/: ${recordPath}`);
    return null;
  }

  const resolved = path.resolve(docsRoot, normalized);
  if (!isWithin(docsRoot, resolved)) {
    errors.push(`${recordLabel} path escapes docs/: ${recordPath}`);
    return null;
  }

  return resolved;
}

/**
 * records 必须按 path 字段升序排列。
 *
 * 这不是洁癖。在无序（实际等同于「新记录追加到数组末尾」）的约定下，任意两个并行 PR
 * 新增文档都会改到数组的同一行，git 每次都判为冲突——本仓库连续三个 PR 都因此手工解过
 * 一次。按 path 排序后，不同目录的新增会落在相隔几十行的位置，git 能自动合并。
 *
 * 两个实现细节是有意的：
 *
 * 1. 比较**原始 record.path 字符串**，而不是 resolveCatalogPath() 归一化后的结果。
 *    归一化会把 './b.md' 折成 'b.md'、'zz/../c.md' 折成 'c.md'，一旦有人这样写路径，
 *    「文件里的字面顺序」与「归一化后的顺序」就会分歧，于是出现「明明排好序了却报未排序」
 *    这种无从下手的报错。字面顺序才是 git 看到的顺序，也是本校验真正要约束的东西。
 * 2. 遍历**全部记录**，而不是通过了其它校验的子集。否则一条状态非法的记录被剔除后，
 *    它前后两条会被直接相邻比较，真实乱序可能被掩盖。
 */
function checkCatalogOrder(records) {
  let previous = null;
  for (const [index, record] of records.entries()) {
    if (!record || typeof record !== "object" || Array.isArray(record)) {
      continue;
    }
    if (typeof record.path !== "string" || !record.path.trim()) {
      continue;
    }

    const current = record.path;
    if (previous !== null && current < previous.path) {
      errors.push(
        `docs/catalog.json records[${index}] 破坏 path 升序：${current} 应排在 ${previous.path} 之前`,
      );
    }
    previous = { index, path: current };
  }
}

function checkCatalog(markdownFiles) {
  const catalogPath = path.join(docsRoot, "catalog.json");
  if (!isFile(catalogPath)) {
    return [];
  }

  let catalog;
  try {
    catalog = JSON.parse(readFileSync(catalogPath, "utf8"));
  } catch (error) {
    errors.push(`docs/catalog.json is not valid JSON: ${error.message}`);
    return [];
  }

  if (!catalog || typeof catalog !== "object" || Array.isArray(catalog)) {
    errors.push("docs/catalog.json must be an object");
    return [];
  }

  if (catalog.version !== 1) {
    errors.push("docs/catalog.json version must be 1");
  }

  if (!Array.isArray(catalog.records)) {
    errors.push("docs/catalog.json records must be an array");
    return [];
  }

  const catalogPaths = new Set();
  const validRecords = [];
  for (const [index, record] of catalog.records.entries()) {
    const recordLabel = `docs/catalog.json records[${index}]`;
    if (!record || typeof record !== "object" || Array.isArray(record)) {
      errors.push(`${recordLabel} must be an object`);
      continue;
    }

    const targetPath = resolveCatalogPath(record.path, recordLabel);
    if (targetPath) {
      const normalizedPath = toDocsPath(targetPath);
      if (catalogPaths.has(normalizedPath)) {
        errors.push(
          `${recordLabel} duplicates catalog path: ${normalizedPath}`,
        );
      }
      catalogPaths.add(normalizedPath);

      if (!/\.md$/i.test(targetPath)) {
        errors.push(
          `${recordLabel} path must point to a Markdown record: ${record.path}`,
        );
      } else if (!isFile(targetPath)) {
        errors.push(`${recordLabel} points to a missing file: ${record.path}`);
      }
    }

    if (
      typeof record.status !== "string" ||
      !catalogStatuses.has(record.status)
    ) {
      errors.push(
        `${recordLabel} has unsupported status: ${record.status ?? "(missing)"}`,
      );
    }

    if (typeof record.summary !== "string" || !record.summary.trim()) {
      errors.push(`${recordLabel} summary must be a non-empty string`);
    }

    if (
      targetPath &&
      typeof record.status === "string" &&
      catalogStatuses.has(record.status)
    ) {
      validRecords.push({ index, path: toDocsPath(targetPath), record });
    }
  }

  checkCatalogOrder(catalog.records);

  for (const markdownFile of markdownFiles) {
    if (isIndexMarkdown(markdownFile)) {
      continue;
    }

    const relativePath = toDocsPath(markdownFile);
    if (isLocalePath(relativePath)) {
      // 译文页面由 docs-i18n 的 front matter 契约治理，不重复登记进中文目录
      continue;
    }
    if (!catalogPaths.has(relativePath)) {
      errors.push(`docs/catalog.json is missing a record for ${relativePath}`);
    }
  }

  for (const generatedPath of requiredGeneratedCatalogPaths) {
    const record = validRecords.find(
      ({ path: recordPath }) => recordPath === generatedPath,
    );
    if (!record) {
      errors.push(
        `docs/catalog.json is missing generated record for ${generatedPath}`,
      );
      continue;
    }

    if (record.record.status !== "generated") {
      errors.push(
        `docs/catalog.json record for ${generatedPath} must use status generated`,
      );
    }
  }

  return validRecords;
}

function checkCatalogFreshness(records) {
  const today = new Date().toISOString().slice(0, 10);
  for (const { index, path: recordPath, record } of records) {
    const label = `docs/catalog.json records[${index}] (${recordPath})`;
    const reviewBy = record.review_by;
    if (typeof reviewBy !== "string" || !reviewBy.trim()) {
      if (statusesRequiringReviewBy.has(record.status)) {
        freshnessFindings.push(`${label} is missing required review_by`);
      }
      continue;
    }

    if (!isValidDate(reviewBy)) {
      freshnessFindings.push(`${label} review_by must use YYYY-MM-DD`);
    } else if (reviewBy < today) {
      freshnessFindings.push(`${label} review_by expired on ${reviewBy}`);
    }
  }
}

/**
 * 译文页面的契约校验。
 *
 * 译文不进 catalog.json，但必须回答三个问题：它翻的是哪一页（source）、翻的是不是
 * 当前版本（sourceHash）、有没有把不该动的东西动了（代码块、标题层级、链接目标）。
 * 繁体两版由脚本生成，源一改就必须重跑；英文允许滞后，只在 --strict-i18n 下阻断。
 */
function checkDocumentationI18n() {
  const sourcePages = listSourcePages();
  const sourceByPath = new Map(
    sourcePages.map((page) => [page.relativePath, page]),
  );

  for (const locale of LOCALE_DIRS) {
    const localeRoot = path.join(docsRoot, locale);
    for (const markdownFile of walkLocaleMarkdown(localeRoot)) {
      const relativePath = docsRelative(markdownFile);
      const mirroredPath = relativePath.slice(locale.length + 1);
      const markdown = readFileSync(markdownFile, "utf8");
      const { data, body, hasFrontMatter } =
        parseTranslationFrontMatter(markdown);

      if (!hasFrontMatter || !data.source) {
        errors.push(`${relativePath}: 译文页面必须在 front matter 记录 source`);
        continue;
      }

      if (data.source !== mirroredPath) {
        errors.push(
          `${relativePath}: front matter source 应指向镜像路径 ${mirroredPath}`,
        );
      }

      const sourcePage = sourceByPath.get(data.source);
      if (!sourcePage) {
        errors.push(
          `${relativePath}: source 指向的页面不存在或不可翻译 ${data.source}`,
        );
        continue;
      }

      const sourceText = readFileSync(sourcePage.absolutePath, "utf8");
      const sourceBody = parseTranslationFrontMatter(sourceText).body;
      const currentHash = sha256(sourceText);

      if (!data.sourceHash) {
        errors.push(
          `${relativePath}: front matter 缺少 sourceHash（翻译完成后运行 docs-i18n stamp）`,
        );
      } else if (data.sourceHash !== currentHash) {
        const label = `${relativePath}: 译文已过期（中文源 ${data.source} 有改动）`;
        if (locale === "en") {
          i18nFindings.push(label);
        } else {
          errors.push(
            `${label}；运行 node backend/scripts/i18n/docs-i18n.mjs trad ${locale}`,
          );
        }
      }

      if (locale !== "en") {
        continue;
      }

      if (data.allowCjk !== "true") {
        const han = countProseHan(body);
        if (han > 0) {
          errors.push(`${relativePath}: 正文残留中文 ${han} 字`);
        }
      }

      const sourceFences = extractCodeFences(sourceBody);
      const targetFences = extractCodeFences(body);
      if (sourceFences.length !== targetFences.length) {
        errors.push(
          `${relativePath}: 代码块数量与中文源不一致（${sourceFences.length} -> ${targetFences.length}）`,
        );
      } else {
        for (const [index, fence] of sourceFences.entries()) {
          if (!areFencesEquivalent(fence, targetFences[index])) {
            errors.push(
              `${relativePath}: 第 ${index + 1} 个代码块代码指令与中文源不一致（注释与 code-group 标签允许翻译）`,
            );
          }
        }
      }

      if (
        extractHeadingLevels(sourceBody).join(",") !==
        extractHeadingLevels(body).join(",")
      ) {
        errors.push(`${relativePath}: 标题层级结构与中文源不一致`);
      }

      const expectedLinks = extractLinkDestinations(sourceBody).map(
        (destination) =>
          normalizeLinkForComparison(
            expectedLocaleDestination(destination, data.source),
          ),
      );
      const balance = new Map();
      for (const link of expectedLinks) {
        balance.set(link, (balance.get(link) ?? 0) + 1);
      }
      for (const link of extractLinkDestinations(body)) {
        const normalized = normalizeLinkForComparison(link);
        balance.set(normalized, (balance.get(normalized) ?? 0) - 1);
      }
      const drifted = [...balance.entries()].filter(([, count]) => count !== 0);
      if (drifted.length > 0) {
        errors.push(
          `${relativePath}: 链接目标与中文源不一致（${drifted
            .map(([link, count]) => `${count > 0 ? "缺" : "多"} ${link}`)
            .join("，")}）`,
        );
      }
    }

    const untranslated = sourcePages.filter(
      ({ relativePath }) => !existsSync(localeTargetPath(locale, relativePath)),
    );
    if (untranslated.length > 0) {
      const sample = untranslated
        .slice(0, 5)
        .map(({ relativePath }) => relativePath)
        .join("，");
      i18nFindings.push(
        `${locale}: 还有 ${untranslated.length} 篇未翻译（${sample}${untranslated.length > 5 ? " …" : ""}）`,
      );
    }
  }
}

if (!isDirectory(docsRoot)) {
  errors.push("required docs/ directory is missing");
} else {
  for (const directory of requiredDirectories) {
    if (!isDirectory(path.join(docsRoot, directory))) {
      errors.push(`required docs directory is missing: docs/${directory}`);
    }
  }

  for (const file of requiredFiles) {
    if (!isFile(path.join(docsRoot, file))) {
      errors.push(`required docs file is missing: docs/${file}`);
    }
  }

  const markdownFiles = walkMarkdown(docsRoot);
  const navigationFiles = [
    path.join(root, "AGENTS.md"),
    ...markdownFiles,
  ].filter(isFile);
  checkMarkdownLinks(navigationFiles);
  const catalogRecords = checkCatalog(markdownFiles);
  checkExecPlanRecords();
  checkDocumentationI18n();
  if (checkFreshness) {
    checkCatalogFreshness(catalogRecords);
  }
}

if (freshnessFindings.length > 0) {
  console.log("Documentation freshness findings:");
  for (const finding of [...new Set(freshnessFindings)].sort()) {
    console.log(`  - ${finding}`);
  }
  console.log("");
}

if (i18nFindings.length > 0) {
  console.log("Documentation i18n findings:");
  for (const finding of [...new Set(i18nFindings)].sort()) {
    console.log(`  - ${finding}`);
  }
  console.log("");
}

if (
  errors.length > 0 ||
  (strictFreshness && freshnessFindings.length > 0) ||
  (strictI18n && i18nFindings.length > 0)
) {
  console.log("Documentation check failed:");
  for (const error of [...new Set(errors)].sort()) {
    console.log(`  - ${error}`);
  }
  if (strictFreshness && freshnessFindings.length > 0) {
    console.log(
      "  - freshness findings fail because --strict-freshness is enabled",
    );
  }
  if (strictI18n && i18nFindings.length > 0) {
    console.log("  - i18n findings fail because --strict-i18n is enabled");
  }
  process.exit(1);
}

if (freshnessFindings.length > 0 || i18nFindings.length > 0) {
  console.log(
    "Documentation check passed with non-blocking freshness/i18n findings.",
  );
} else {
  console.log("Documentation check passed.");
}
