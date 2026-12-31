import {
  applyDocumentTitle,
  deriveInitials,
  injectSiteAnalyticsCode,
  persistSplashBranding,
  readSplashBranding,
  syncDocumentTitle,
  updateFavicon,
} from '@turaidc/shared/runtime';
import { defineStore } from 'pinia';
import { computed, ref } from 'vue';

import siteApi from '@/api/site';
import { DEFAULT_SUPPORT_CONTACTS } from '@/data/supportContacts';
import { getSettingStore } from '@/store/modules/setting';
import { resolveApiManagedAssetUrl } from '@/utils/apiOrigin';

// 站点配置接口是品牌唯一真源：不读构建期 VITE_APP_TITLE，避免服务器本地 env
// 写死的品牌在首访时先闪一下再被回包改掉。未解析前用中性描述 + 空 logo/favicon。
const DEFAULT_SITE_NAME = '用户控制台';
const DEFAULT_SITE_LOGO = '';
const DEFAULT_FAVICON = '';

// 上一次访问留下的站点配置缓存：首帧注入脚本用它覆盖标题/favicon，这里把它作为
// ref 初值，避免 Vue 挂载后先渲染默认品牌再被接口回包改写。
const cachedSplashBranding = readSplashBranding();

function normalizeBrandAsset(raw: unknown, fallback: string) {
  const value = String(raw ?? '').trim();

  if (!value) {
    return fallback;
  }

  const normalized = value.replace(/\\/g, '/');

  if (/^https?:\/\//i.test(normalized) || normalized.startsWith('//') || normalized.startsWith('data:')) {
    return normalized;
  }

  if (
    /(?:^|\/)branding\/logo\.svg(?:[?#].*)?$/i.test(normalized) ||
    /(?:^|\/)branding\/logo\.png(?:[?#].*)?$/i.test(normalized)
  ) {
    return DEFAULT_SITE_LOGO;
  }

  if (/(?:^|\/)branding\/logo1\.svg(?:[?#].*)?$/i.test(normalized)) {
    return DEFAULT_FAVICON;
  }

  const managedAssetUrl = resolveApiManagedAssetUrl(normalized, import.meta.env.VITE_API_BASE_URL);
  if (managedAssetUrl) {
    return managedAssetUrl;
  }

  return normalized.startsWith('/') ? normalized : `/${normalized.replace(/^\/+/, '')}`;
}

function pick(raw: Record<string, unknown> | undefined, keys: string[], fallback: string) {
  for (const key of keys) {
    const value = raw?.[key];
    if (value !== undefined && value !== null && String(value).trim() !== '') {
      return String(value).trim();
    }
  }
  return fallback;
}

function pickOptional(raw: Record<string, unknown> | undefined, keys: string[]) {
  for (const key of keys) {
    const value = raw?.[key];
    if (value !== undefined && value !== null && String(value).trim() !== '') {
      return String(value).trim();
    }
  }
  return undefined;
}

export const useSiteBrandingStore = defineStore('site-branding', () => {
  const sidebarCollapsed = ref(false);
  // 品牌未解析（无缓存、接口未回包）前不渲染默认 logo / 名称，避免首访闪默认品牌。
  const brandingResolved = ref(
    Boolean(
      String(
        cachedSplashBranding.site_name || cachedSplashBranding.browser_title || cachedSplashBranding.site_logo || '',
      ).trim(),
    ),
  );
  const siteName = ref(String(cachedSplashBranding.site_name || ''));
  const browserTitle = ref(String(cachedSplashBranding.browser_title || ''));
  const siteLogo = ref(String(cachedSplashBranding.site_logo || ''));
  const siteFavicon = ref(String(cachedSplashBranding.site_favicon || ''));
  const clientConsoleIcon = ref(String(cachedSplashBranding.site_favicon || cachedSplashBranding.site_logo || ''));
  const serviceQqGroup = ref<string>(DEFAULT_SUPPORT_CONTACTS.qqGroup);
  const serviceEmail = ref<string>(DEFAULT_SUPPORT_CONTACTS.email);
  const serviceHours = ref<string>(DEFAULT_SUPPORT_CONTACTS.hours);
  const supportGroupTitle = ref<string>('');
  const supportGroupText = ref<string>('');
  const supportGroupQr = ref<string>(DEFAULT_SUPPORT_CONTACTS.groupQr);
  const supportGroupLink = ref<string>('');
  const termsUrl = ref<string>('');
  const privacyUrl = ref<string>('');
  const frontendUrl = ref<string>('');
  // 备案与许可：登录/注册/忘记密码这些页面也要显示，属于合规硬要求
  const icpRecord = ref<string>('');
  const icpRecordUrl = ref<string>('');
  const publicSecurityRecord = ref<string>('');
  const publicSecurityRecordUrl = ref<string>('');
  const valueAddedLicense = ref<string>('');
  const valueAddedLicenseUrl = ref<string>('');

  const ICP_FILING_URL = 'https://beian.miit.gov.cn/';
  const PUBLIC_SECURITY_FILING_URL = 'https://www.beian.gov.cn/';
  const VALUE_ADDED_LICENSE_URL = 'https://tsm.miit.gov.cn/dxxzsp/xkz/xkzgl/resource/qiyesearch.jsp';

  function isHttpUrl(value: string): boolean {
    return /^https?:\/\//i.test(String(value || '').trim());
  }

  const icpFilingLink = computed(() => (isHttpUrl(icpRecordUrl.value) ? icpRecordUrl.value.trim() : ICP_FILING_URL));

  const publicSecurityFilingLink = computed(() => {
    if (isHttpUrl(publicSecurityRecordUrl.value)) return publicSecurityRecordUrl.value.trim();
    const code = (String(publicSecurityRecord.value || '').match(/\d{6,}/) || [])[0] || '';
    return code
      ? `${PUBLIC_SECURITY_FILING_URL}portal/registerSystemInfo?recordcode=${code}`
      : PUBLIC_SECURITY_FILING_URL;
  });

  const valueAddedLicenseLink = computed(() => {
    if (isHttpUrl(valueAddedLicenseUrl.value)) return valueAddedLicenseUrl.value.trim();
    const license = String(valueAddedLicense.value || '').trim();
    const base = `${VALUE_ADDED_LICENSE_URL}?type=xuke`;
    return license ? `${base}&num=${encodeURIComponent(license)}` : base;
  });

  const brandInitials = computed(() => deriveInitials(siteName.value));

  let fetchPromise: Promise<void> | null = null;

  // 站点配置结果缓存的时间戳与有效期。0 表示尚未成功加载过。
  let hydratedAt = 0;
  const SITE_CONFIG_TTL_MS = 10 * 60 * 1000;

  function toggleSidebar() {
    sidebarCollapsed.value = !sidebarCollapsed.value;
  }

  function applyPageTitle(pageTitle = '') {
    const baseTitle = browserTitle.value || siteName.value || DEFAULT_SITE_NAME;
    applyDocumentTitle(pageTitle, baseTitle, siteFavicon.value || DEFAULT_FAVICON, DEFAULT_FAVICON);
  }

  function hydrateSiteConfig(data: Record<string, unknown> = {}) {
    const previousBaseTitle = browserTitle.value || siteName.value || DEFAULT_SITE_NAME;
    siteName.value = pick(data, ['site_name'], siteName.value || DEFAULT_SITE_NAME);
    browserTitle.value = pick(data, ['browser_title'], siteName.value || DEFAULT_SITE_NAME);
    siteLogo.value = normalizeBrandAsset(pick(data, ['site_logo'], siteLogo.value || ''), '');
    siteFavicon.value = normalizeBrandAsset(pick(data, ['site_favicon'], siteFavicon.value || ''), '');
    clientConsoleIcon.value = normalizeBrandAsset(
      pickOptional(data, ['client_console_icon', 'clientConsoleIcon']) || siteFavicon.value || '',
      siteFavicon.value || '',
    );
    serviceQqGroup.value = pick(
      data,
      ['service_qq_group', 'serviceQqGroup', 'service_phone', 'servicePhone'],
      serviceQqGroup.value || DEFAULT_SUPPORT_CONTACTS.qqGroup,
    );
    serviceEmail.value = pick(
      data,
      ['service_email', 'serviceEmail'],
      serviceEmail.value || DEFAULT_SUPPORT_CONTACTS.email,
    );
    serviceHours.value = pick(
      data,
      ['service_hours', 'serviceHours'],
      serviceHours.value || DEFAULT_SUPPORT_CONTACTS.hours,
    );
    supportGroupTitle.value = pick(data, ['support_group_title', 'supportGroupTitle'], supportGroupTitle.value || '');
    supportGroupText.value = pick(data, ['support_group_text', 'supportGroupText'], supportGroupText.value || '');
    supportGroupQr.value = pick(
      data,
      ['support_group_qr', 'supportGroupQr'],
      supportGroupQr.value || DEFAULT_SUPPORT_CONTACTS.groupQr,
    );
    supportGroupLink.value = pick(data, ['support_group_link', 'supportGroupLink'], supportGroupLink.value || '');
    termsUrl.value = pick(data, ['terms_url'], termsUrl.value || '');
    privacyUrl.value = pick(data, ['privacy_url'], privacyUrl.value || '');
    frontendUrl.value = pick(data, ['frontend_url'], frontendUrl.value || '');
    icpRecord.value = pick(data, ['icp_record', 'icpRecord'], icpRecord.value || '');
    icpRecordUrl.value = pick(data, ['icp_record_url', 'icpRecordUrl'], icpRecordUrl.value || '');
    publicSecurityRecord.value = pick(
      data,
      ['public_security_record', 'publicSecurityRecord'],
      publicSecurityRecord.value || '',
    );
    publicSecurityRecordUrl.value = pick(
      data,
      ['public_security_record_url', 'publicSecurityRecordUrl'],
      publicSecurityRecordUrl.value || '',
    );
    valueAddedLicense.value = pick(
      data,
      ['value_added_license', 'valueAddedLicense', 'value_added_telecom_license'],
      valueAddedLicense.value || '',
    );
    valueAddedLicenseUrl.value = pick(
      data,
      ['value_added_license_url', 'valueAddedLicenseUrl'],
      valueAddedLicenseUrl.value || '',
    );
    syncDocumentTitle(browserTitle.value || siteName.value || DEFAULT_SITE_NAME, previousBaseTitle, DEFAULT_SITE_NAME);
    if (siteFavicon.value) {
      updateFavicon(siteFavicon.value, '');
    }
    brandingResolved.value = true;
    persistSplashBranding({
      site_name: siteName.value,
      browser_title: browserTitle.value,
      site_logo: siteLogo.value,
      site_favicon: siteFavicon.value,
    });

    // 品牌主色与圆角：控制台默认跟随站点配置，用户手动改过色则保留其个性化选择。
    // 接在这里而不是 fetchSiteConfig 的回调里：预取、强刷、SSR 兜底三条取数路径
    // 最终都汇到 hydrateSiteConfig 一处，行为才不会分叉。
    try {
      const settingStore = getSettingStore() as any;
      const tokens = {
        color: pick(data, ['brand_primary_color', 'brandPrimaryColor'], ''),
        radius: pick(data, ['brand_radius', 'brandRadius'], ''),
      };
      if (typeof settingStore.applySiteBrandTokens === 'function') settingStore.applySiteBrandTokens(tokens);
      else settingStore.applySiteBrandColor(tokens.color);
    } catch {
      // 主题应用失败不该连累站点名 / logo 等基础品牌信息的渲染，静默降级即可
    }
  }

  async function fetchSiteConfig(options: { force?: boolean } = {}) {
    if (fetchPromise) {
      return fetchPromise;
    }

    // 站点配置是准静态字典，一次会话内几乎不变。
    // 原实现只有 in-flight 去重（fetchPromise 在 finally 里置 null），没有结果缓存；
    // 而 permission.ts 在 router.beforeEach 里无条件调用它，导致每次路由跳转都多一个网络往返。
    if (!options.force && hydratedAt > 0 && Date.now() - hydratedAt < SITE_CONFIG_TTL_MS) {
      return Promise.resolve();
    }

    fetchPromise = siteApi
      .config({ silentError: true })
      .then((res: any) => {
        hydrateSiteConfig(res.data || {});
        hydratedAt = Date.now();
        void injectSiteAnalyticsOnce();
      })
      .catch(() => {
        // 接口失败时保持中性品牌：不塞默认 logo / favicon，只确保标题不空。
        siteName.value = siteName.value || DEFAULT_SITE_NAME;
        browserTitle.value = browserTitle.value || DEFAULT_SITE_NAME;
        brandingResolved.value = true;
      })
      .finally(() => {
        if (siteFavicon.value) {
          updateFavicon(siteFavicon.value, '');
        }
        fetchPromise = null;
      });

    return fetchPromise;
  }

  // 统计代码只在会话里拉一次；SSR 已注入的页面靠 meta 标记去重。
  let siteAnalyticsInjected = false;
  async function injectSiteAnalyticsOnce() {
    if (siteAnalyticsInjected) {
      return;
    }
    siteAnalyticsInjected = true;
    try {
      const response: any = await siteApi.analytics();
      injectSiteAnalyticsCode(String(response?.data?.code || ''));
    } catch {
      // 统计注入失败不影响站点功能
    }
  }

  return {
    sidebarCollapsed,
    brandingResolved,
    siteName,
    browserTitle,
    siteLogo,
    siteFavicon,
    clientConsoleIcon,
    serviceQqGroup,
    serviceEmail,
    serviceHours,
    supportGroupTitle,
    supportGroupText,
    supportGroupQr,
    supportGroupLink,
    termsUrl,
    privacyUrl,
    frontendUrl,
    icpRecord,
    icpFilingLink,
    publicSecurityRecord,
    publicSecurityFilingLink,
    valueAddedLicense,
    valueAddedLicenseLink,
    brandInitials,
    toggleSidebar,
    applyPageTitle,
    hydrateSiteConfig,
    fetchSiteConfig,
  };
});
