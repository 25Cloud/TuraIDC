import { readdir, readFile, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { brotliCompressSync, constants as zlibConstants, gzipSync } from 'node:zlib';

import vue from '@vitejs/plugin-vue';
import vueJsx from '@vitejs/plugin-vue-jsx';
import { ArcoResolver } from 'unplugin-vue-components/resolvers';
import Components from 'unplugin-vue-components/vite';
import type { ConfigEnv, Plugin, PluginOption, UserConfig } from 'vite';
import { loadEnv } from 'vite';
import svgLoader from 'vite-svg-loader';

import { createApiConnectSrcPlugin } from '../shared/vite/apiConnectSrcPlugin.mjs';

const CWD = process.cwd();
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const compressionExtensions = new Set(['.css', '.html', '.js', '.json', '.map', '.mjs', '.svg', '.txt', '.xml']);
const compressionThreshold = 1024;

/** 构建时检查真实模块图，禁止间接共享入口把旧 UI 带回控制台。 */
function createConsoleUiBoundaryPlugin(): Plugin {
  return {
    name: 'console-arco-ui-boundary',
    generateBundle() {
      const legacy = [...this.getModuleIds()].filter((id) =>
        /tdesign-vue-next|tdesign-icons-vue-next|tvision-color/.test(id),
      );
      if (legacy.length) this.error(`控制台构建仍依赖旧 UI：${legacy.join(', ')}`);
    },
  };
}

function resolveAssetBase(rawValue = '') {
  const normalized = String(rawValue || '').trim();

  if (!normalized) {
    return '/';
  }

  if (/^https?:\/\//i.test(normalized)) {
    return normalized.endsWith('/') ? normalized : `${normalized}/`;
  }

  if (normalized.startsWith('/')) {
    return normalized.endsWith('/') ? normalized : `${normalized}/`;
  }

  return `/${normalized.replace(/^\/+/, '').replace(/\/+$/, '')}/`;
}

function resolveHintOrigin(assetBase: string) {
  if (!/^https?:\/\//i.test(assetBase)) {
    return '';
  }

  try {
    return new URL(assetBase).origin;
  } catch {
    return '';
  }
}

function resolveManualChunk(id: string) {
  const normalized = id.split(path.sep).join('/');

  if (!normalized.includes('/node_modules/')) {
    return undefined;
  }

  if (normalized.includes('/axios/')) {
    return 'vendor-axios';
  }

  if (
    normalized.includes('/vue/') ||
    normalized.includes('/vue-router/') ||
    normalized.includes('/pinia/') ||
    normalized.includes('/@vue/')
  ) {
    return 'vendor-vue';
  }

  if (normalized.includes('/@arco-design/')) {
    return 'vendor-arco';
  }

  if (normalized.includes('/qrcode.vue/')) {
    return 'vendor-qrcode';
  }

  if (
    normalized.includes('/markdown-it/') ||
    normalized.includes('/entities/') ||
    normalized.includes('/linkify-it/') ||
    normalized.includes('/mdurl/') ||
    normalized.includes('/uc.micro/')
  ) {
    return 'vendor-content';
  }

  return undefined;
}

async function collectOutputFiles(rootDirectory: string): Promise<string[]> {
  const entries = await readdir(rootDirectory, { withFileTypes: true });
  const files = await Promise.all(
    entries.map(async (entry) => {
      const nextPath = path.join(rootDirectory, entry.name);

      if (entry.isDirectory()) {
        return collectOutputFiles(nextPath);
      }

      return [nextPath];
    }),
  );

  return files.flat();
}

function createPrecompressedAssetsPlugin() {
  return {
    name: 'client-precompressed-assets',
    apply: 'build' as const,
    async closeBundle() {
      const distDirectory = path.resolve(__dirname, 'dist');
      const distStats = await stat(distDirectory).catch((): null => null);

      if (!distStats?.isDirectory()) {
        return;
      }

      const files = await collectOutputFiles(distDirectory);

      await Promise.all(
        files.map(async (filePath) => {
          const extension = path.extname(filePath).toLowerCase();

          if (!compressionExtensions.has(extension)) {
            return;
          }

          const buffer = await readFile(filePath);

          if (buffer.byteLength < compressionThreshold) {
            return;
          }

          const gzipBuffer = gzipSync(buffer, { level: 9 });
          const brotliBuffer = brotliCompressSync(buffer, {
            params: {
              [zlibConstants.BROTLI_PARAM_QUALITY]: 11,
            },
          });

          if (gzipBuffer.byteLength < buffer.byteLength) {
            await writeFile(`${filePath}.gz`, gzipBuffer);
          }

          if (brotliBuffer.byteLength < buffer.byteLength) {
            await writeFile(`${filePath}.br`, brotliBuffer);
          }
        }),
      );
    },
  };
}

function createIndexNetworkHintsPlugin(assetBase: string) {
  return {
    name: 'client-index-network-hints',
    apply: 'build' as const,
    transformIndexHtml(html: string) {
      const hintOrigin = resolveHintOrigin(assetBase);

      if (!hintOrigin) {
        return html;
      }

      const hintHost = new URL(hintOrigin).host;
      const dnsPrefetchTag = `    <link rel="dns-prefetch" href="//${hintHost}" />`;
      const preconnectTag = `    <link rel="preconnect" href="${hintOrigin}" crossorigin="anonymous" />`;

      return html.replace('</head>', `${dnsPrefetchTag}\n${preconnectTag}\n  </head>`);
    },
  };
}

function resolveAssetFileName(assetInfo: { name?: string }) {
  const name = String(assetInfo.name || '');
  const extension = path.extname(name).toLowerCase();

  if (extension === '.css') {
    return 'assets/css/[name]-[hash][extname]';
  }

  if (['.png', '.jpg', '.jpeg', '.webp', '.gif', '.svg', '.avif'].includes(extension)) {
    return 'assets/img/[name]-[hash][extname]';
  }

  if (['.woff', '.woff2', '.ttf', '.otf', '.eot'].includes(extension)) {
    return 'assets/fonts/[name]-[hash][extname]';
  }

  return 'assets/misc/[name]-[hash][extname]';
}

// https://vitejs.dev/config/
export default ({ mode }: ConfigEnv): UserConfig => {
  const env = loadEnv(mode, CWD, '');
  const assetBase = resolveAssetBase(
    env.VITE_CONSOLE_ASSET_BASE_URL || env.VITE_CDN_ASSET_HOST || env.VITE_ASSET_BASE_URL || env.VITE_BASE_URL || '',
  );
  return {
    base: assetBase,
    resolve: {
      alias: {
        '@': path.resolve(__dirname, './src'),
        '@shared': path.resolve(__dirname, '../shared'),
        '@turaidc/shared': path.resolve(__dirname, '../shared'),
      },
      dedupe: ['vue'],
    },

    css: {
      preprocessorOptions: {
        less: {
          modifyVars: {
            hack: `true; @import (reference) "${path.resolve('src/style/variables.less')}";`,
          },
          math: 'strict',
          javascriptEnabled: true,
        },
      },
    },

    plugins: [
      vue(),
      vueJsx(),
      // unplugin-vue-components 未声明 vite peer，类型解析可能命中 vite@5，
      // 运行时实际解析为本端 vite@6（API 兼容），仅做类型对齐。
      Components({
        // 只解析 Arco 组件及样式，图标由使用方显式导入。
        dts: false,
        resolvers: [
          ArcoResolver({
            resolveIcons: false,
          }),
        ],
      }) as unknown as PluginOption,
      // 与 admin 相同：vite-svg-loader 未声明 vite peer，类型解析可能命中 vite@5，
      // 运行时实际解析为本端 vite@6，仅做类型对齐避免双 vite 类型伪冲突。
      svgLoader() as unknown as PluginOption,
      createIndexNetworkHintsPlugin(assetBase),
      // 极验脚本由后端代理下发（/api/v2/client/auth/captcha-script），控制台与 API 不同源：
      // 开发态 http 源站要补进 connect/img/media/frame-src，脚本本身还要补进 script-src
      createApiConnectSrcPlugin(env, { scriptDirective: 'script-src' }),
      createPrecompressedAssetsPlugin(),
      createConsoleUiBoundaryPlugin(),
    ],

    server: {
      headers: {
        'X-Content-Type-Options': 'nosniff',
      },
      fs: {
        allow: [path.resolve(__dirname, '..')],
      },
      port: 5173,
      host: '127.0.0.1',
    },
    build: {
      target: 'es2018',
      sourcemap: false,
      minify: 'oxc',
      cssMinify: 'lightningcss',
      cssCodeSplit: true,
      reportCompressedSize: false,
      chunkSizeWarningLimit: 1200,
      rollupOptions: {
        output: {
          entryFileNames: 'assets/js/[name]-[hash].js',
          chunkFileNames: 'assets/js/[name]-[hash].js',
          assetFileNames: resolveAssetFileName,
          manualChunks: resolveManualChunk,
        },
      },
    },
    optimizeDeps: {
      noDiscovery: true,
      include: [
        'vue',
        'vue-router',
        'pinia',
        'axios',
        '@arco-design/web-vue',
        '@arco-design/web-vue/es/icon',
        '@arco-design/color',
        'vue-i18n',
        'dayjs',
        'nprogress',
        'qs',
      ],
    },
  };
};
