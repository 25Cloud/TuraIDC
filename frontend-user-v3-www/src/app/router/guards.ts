import { useAppStore } from "@/stores/app";
import { setToken } from "@/utils/auth";
import { applyRouteMeta } from "@/utils/pageMeta";

// 兜底公开站地址：VITE_PUBLIC_SITE_URL 未配置时用于 canonical/og:url。
// 旧值是历史演示域名（coyjs.cn），会随产物进全站 meta 误导排查，改为生产域名。
const DEFAULT_PUBLIC_SITE_URL = "https://idc.25y.cn";
const DYNAMIC_IMPORT_RELOAD_KEY = "www-router-dynamic-import-reload";
const dynamicImportErrorPattern =
  /Failed to fetch dynamically imported module|Importing a module script failed/i;

export function registerClientGuards(router) {
  router.beforeEach((to) => {
    const rawToken = to.query?._token;
    const token = Array.isArray(rawToken) ? rawToken[0] : rawToken;

    if (typeof token !== "string" || token.trim() === "") {
      return true;
    }

    setToken(token.trim());
    const query = { ...to.query };
    delete query._token;

    return {
      path: to.path,
      query,
      hash: to.hash,
      replace: true,
    };
  });

  router.afterEach((to) => {
    if (typeof window === "undefined") {
      return;
    }

    // 同步 title / description / og:* / canonical / robots，避免动态页面沿用首页 meta
    const appStore = useAppStore();
    applyRouteMeta(to, {
      siteUrl: import.meta.env.VITE_PUBLIC_SITE_URL || DEFAULT_PUBLIC_SITE_URL,
      siteName: appStore.siteName || "",
      browserTitle: appStore.browserTitle || "",
      siteLogo: appStore.siteLogo || "",
    });

    if (
      window.sessionStorage.getItem(DYNAMIC_IMPORT_RELOAD_KEY) === to.fullPath
    ) {
      window.sessionStorage.removeItem(DYNAMIC_IMPORT_RELOAD_KEY);
    }
  });

  router.onError((error, to) => {
    if (typeof window === "undefined") {
      return;
    }

    const message = String(error?.message || "");
    if (!dynamicImportErrorPattern.test(message)) {
      return;
    }

    const targetPath =
      typeof to?.fullPath === "string"
        ? to.fullPath
        : `${window.location.pathname}${window.location.search}${window.location.hash}`;

    if (
      window.sessionStorage.getItem(DYNAMIC_IMPORT_RELOAD_KEY) === targetPath
    ) {
      window.sessionStorage.removeItem(DYNAMIC_IMPORT_RELOAD_KEY);
      return;
    }

    window.sessionStorage.setItem(DYNAMIC_IMPORT_RELOAD_KEY, targetPath);
    window.location.assign(targetPath);
  });
}
