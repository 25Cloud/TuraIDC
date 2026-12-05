import path from 'node:path';
import { fileURLToPath } from 'node:url';

import vue from '@vitejs/plugin-vue';
import vueJsx from '@vitejs/plugin-vue-jsx';
import { TDesignResolver } from 'unplugin-vue-components/resolvers';
import Components from 'unplugin-vue-components/vite';
import type { ConfigEnv, PluginOption, UserConfig } from 'vite';
import { loadEnv } from 'vite';
import svgLoader from 'vite-svg-loader';

import { createApiConnectSrcPlugin } from '../shared/vite/apiConnectSrcPlugin.mjs';
import { createPrecompressedAssetsPlugin, resolveAssetFileName } from '../shared/vite/buildAssets.mjs';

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

const CWD = process.cwd();
const __dirname = path.dirname(fileURLToPath(import.meta.url));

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

  if (normalized.includes('/tdesign-vue-next/') || normalized.includes('/tdesign-icons-vue-next/')) {
    return 'vendor-tdesign';
  }

  // 注意：不要给 qrcode.vue 单独命名 manualChunks 分组——它只被充值/账单/实名
  // 页面 defineAsyncComponent 异步引用，强行分组会让打包器把它与 vue 运行时
  // 实现捆绑成一个首屏 chunk（vue 实现被 entry/vendor-vue/vendor-tdesign 静态
  // 反向依赖，实测 -50KB 首屏）。保持无分组，由打包器自然归入异步 chunk。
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
        // 演示站示例数据（demo/fixtures）：只在 VITE_DEMO_MODE 下被动态 import
        '@demo-fixtures': path.resolve(__dirname, '../demo/fixtures'),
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
        // 仅按需解析 TDesign 组件（JS 从 esm 主入口按名导入，支持 tree-shaking），
        // 替代 main.ts 的全量 app.use(TDesign)。
        // 注意：TDesignResolver（unplugin-vue-components 32.x）只返回 from、不注入
        // 样式；组件样式实际由 esm 组件 JS 自行 import less 携带，全局 token/reset
        // 基座见 main.ts 的 es/style/index.css（不可删）。
        // 图标仍由各页面显式 import（tdesign-icons-vue-next），故关闭 resolveIcons。
        // esm: true → 从 tdesign-vue-next/esm 引入，支持 rollup 静态 tree-shaking。
        dts: false,
        resolvers: [
          TDesignResolver({
            library: 'vue-next',
            resolveIcons: false,
            esm: true,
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
      minify: 'esbuild',
      cssMinify: 'esbuild',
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
        'tdesign-vue-next',
        'tdesign-vue-next/esm',
        'tdesign-icons-vue-next',
        'vue-i18n',
        'dayjs',
        'nprogress',
        'qs',
      ],
    },
  };
};
