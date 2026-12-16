import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { useRoute, useRouter } from "vue-router";
import siteApi, { getCachedCatalog, invalidateCatalogCache } from "@/api/site";
import {
  peekCatalogGroups,
  peekCatalogTypes,
  setCatalogChildren,
  setCatalogGroups,
  setCatalogTypes,
} from "./sharedCatalogCache";
import { getPendingWebsiteCouponId } from "@/utils/websiteCoupon";
import {
  buildWebsiteProductPath,
  buildWebsiteProductRouteQuery,
  hasWebsiteProductRouteParams,
  readWebsiteProductRouteParams,
  resolveWebsiteProductTypeBySegment,
} from "@/utils/productRoute";

const MOBILE_BREAKPOINT = 900;

// 进行中的目录请求去重（api 层缓存负责结果缓存）
const catalogPendingMap = new Map();
// 已访问类型的根分组缓存：切换类型时本地过滤，避免重复请求 productGroups
const rootGroupsByType = new Map();

// 二级与三级分组的自增 ID 各自独立，会出现「二级 #57」与「三级 #57」并存的情况，
// 所以目录内的 key 必须带层级前缀，用裸 ID 做 key 会互相覆盖成别的分类的商品。
function catalogGroupKey(group) {
  const id = Number(group?.effective_product_group_id || group?.id || 0);
  const level = Number(group?.effective_product_group_level || 0);

  if (id <= 0) {
    return "";
  }

  return level > 0 ? `${level}:${id}` : `2:${id}`;
}

function groupMatchesType(group, typeValue) {
  if (!typeValue) {
    return true;
  }

  return [group?.first_product_group_code]
    .map((value) => String(value || "").trim())
    .includes(typeValue);
}

function filterGroupsByType(groups = [], typeValue = "") {
  if (!Array.isArray(groups)) {
    return [];
  }

  return groups.filter((group) => groupMatchesType(group, typeValue));
}

export function useWebsiteProductsCatalog({
  onProductSelect,
  onResetSelection,
  autoSelectProduct = null,
}) {
  const route = useRoute();
  const router = useRouter();
  const pageLoading = ref(false);
  // 用户主动切换分组 / 三级分组期间的加载态：商品区据此显示骨架屏。
  // 与 pageLoading 分开是為了让「切组」在命中缓存时也能有一帧稳定的切换态，
  // 同时不让首屏初始化把整套侧栏盖住。
  const catalogSwitching = ref(false);
  const catalogLoading = computed(
    () => pageLoading.value || catalogSwitching.value,
  );
  const sidebarCollapsed = ref(false);
  const isMobile = ref(false);
  const mobileProductDrawer = ref(false);
  const mobilePendingProductId = ref(0);

  const productTypes = ref([]);
  const rootGroups = ref([]);
  const childGroups = ref([]);
  const productsByGroup = ref({});

  const activeTypeValue = ref("");
  const activeGroupId = ref(0);
  const activeChildId = ref(0);
  const selectedProductId = ref(0);
  // 卡片式下地址要停留在用户实际所在的层级（1=类型、2=二级、3=三级），
  // 不能因为自动补全了分组就把地址推到更深的段。列表式不用这个值，它会
  // 一路补全到商品段。
  const routeDepth = ref(0);

  let routeSyncSuspendCount = 0;
  let groupToken = 0;
  // 用户主动切换（一级分类 / 二级分组 / 三级分组）的序号：
  // 连续快速点击时只允许最后一次切换落地，旧请求晚返回会被丢弃。
  let catalogSwitchToken = 0;
  let groupAbortController = null;
  // 卡片式把旧三段商品深链规范成四段地址期间，禁止目录态同步把地址改回去
  let cardProductRedirectPending = false;
  // 三级分组商品懒加载缓存：目录聚合接口只带当前分组，切过的分组记住结果，
  // 切回来不再发请求（服务端也有缓存，这里省一次 RTT）
  const childProductsCache = new Map();
  const childProductsPending = new Map();

  const activeType = computed(
    () =>
      productTypes.value.find((type) => type.value === activeTypeValue.value) ||
      null,
  );
  const activeTypeLabel = computed(() => activeType.value?.label || "");
  // 地址里用 slug；老数据/未配置 slug 时退回 code（旧链接同样能解析）。
  const activeTypeSlug = computed(() =>
    String(activeType.value?.slug || activeTypeValue.value || "").trim(),
  );
  // 卡片式不自动选中商品，地址也只保留用户实际所在层级。
  const isCardDisplayMode = computed(
    () => autoSelectProduct !== null && autoSelectProduct.value === false,
  );
  const activeGroup = computed(
    () =>
      rootGroups.value.find((group) => group.id === activeGroupId.value) ||
      null,
  );
  const activeGroupName = computed(() => activeGroup.value?.name || "");
  const activeChildName = computed(() => {
    if (activeChildId.value <= 0) return "";
    return (
      childGroups.value.find((g) => g.id === activeChildId.value)?.name || ""
    );
  });
  const activeCatalogCategoryKey = computed(() => {
    if (activeChildId.value > 0) {
      return catalogGroupKey(
        childGroups.value.find((group) => group.id === activeChildId.value),
      );
    }

    return catalogGroupKey(activeGroup.value);
  });
  // 卡片式下不自动选中第一个商品：没有选中态才能展示卡片网格，
  // 选中态留给 /products/:id 独立配置页去承载。
  const shouldAutoSelectProduct = computed(() => {
    if (autoSelectProduct && autoSelectProduct.value === false) {
      return false;
    }

    return getPendingWebsiteCouponId() <= 0;
  });
  const visibleProducts = computed(() => {
    const categoryKey = activeCatalogCategoryKey.value;
    return categoryKey ? productsByGroup.value[categoryKey] || [] : [];
  });

  function getChildCategoryKey(childId) {
    return catalogGroupKey(
      childGroups.value.find((group) => group.id === childId),
    );
  }

  function hasDisplayPrice(product) {
    const pricingEntries = Array.isArray(product?.pricing_entries)
      ? product.pricing_entries
      : [];
    if (pricingEntries.some((item) => Number(item?.amount || 0) > 0)) {
      return true;
    }

    return Number(product?.primary_price || 0) > 0;
  }

  function shouldSyncRoute(options = {}) {
    return options.syncRoute !== false;
  }

  function withSuspendedRouteSync(task) {
    routeSyncSuspendCount += 1;

    return Promise.resolve(task()).finally(() => {
      routeSyncSuspendCount = Math.max(routeSyncSuspendCount - 1, 0);
    });
  }

  async function syncSelectionRoute(options = {}) {
    if (routeSyncSuspendCount > 0 || cardProductRedirectPending) {
      return;
    }

    // 卡片式下带商品段的地址由路由入口渲染独立配置页，选购页不要再把地址
    // 改回目录态（切换组件期间本页可能还没卸载，这里必须显式让路）。
    if (isCardDisplayMode.value && Number(route.params?.productId || 0) > 0) {
      return;
    }

    // 卡片式：进入 /products/{type}（或只有二级分组）时，目录会自动补全第一个
    // 二级/三级分组，地址要跟着补全到该三级分组，否则刷新、分享、从配置页返回
    // 都会掉回类型层。卡片式地址仍是三段，商品由卡片按钮进入四段地址。
    // 列表式：一路补全到商品段，刷新/分享后能直接落到同一台商品的配置。
    const targetPath = isCardDisplayMode.value
      ? buildWebsiteProductPath({
          typeSlug: activeTypeSlug.value,
          groupId: activeGroupId.value,
          childGroupId: activeChildId.value,
        })
      : buildWebsiteProductPath({
          typeSlug: activeTypeSlug.value,
          groupId: activeGroupId.value,
          childGroupId: activeChildId.value,
          productId: selectedProductId.value,
        });
    // 目录上下文（类型/分组/三级分组）全部写在路径里；查询里只保留优惠券等
    // 无关参数，旧的 ?type= / ?group= / ?child= 写法顺手清掉。
    const targetQuery = buildWebsiteProductRouteQuery(route.query);
    const legacyQueryKeys = ["type", "group", "child"].filter(
      (key) => route.query?.[key] !== undefined,
    );

    if (route.path === targetPath && legacyQueryKeys.length === 0) {
      return;
    }

    // 深链保护：当前 URL 是带参数的商品深链（刷新/直链进入），但本地状态尚未完整解析
    // （分组/目录/商品请求失败或仍为空）时，不要用空状态把 URL 回退到 /products，
    // 否则刷新后深链参数丢失、页面停摆在空目录。保持 URL，等待解析完成或用户手动切换。
    if (
      !options.force &&
      targetPath === "/products" &&
      hasWebsiteProductRouteParams(readWebsiteProductRouteParams(route))
    ) {
      return;
    }

    await router.replace({
      path: targetPath,
      query: targetQuery,
    });
  }

  function resetSelectedProduct(options = {}) {
    selectedProductId.value = 0;
    onResetSelection?.();

    if (shouldSyncRoute(options)) {
      void syncSelectionRoute({ force: options.forceRoute === true });
    }
  }

  function selectProduct(id, options = {}) {
    if (selectedProductId.value === id) {
      onProductSelect?.(id, { refreshStockOnly: true });

      if (shouldSyncRoute(options)) {
        void syncSelectionRoute();
      }

      return;
    }

    selectedProductId.value = id;
    onProductSelect?.(id);

    if (shouldSyncRoute(options)) {
      void syncSelectionRoute();
    }
  }

  function syncDefaultProduct(products = [], options = {}) {
    const targetProductId = Number(options.targetProductId || 0);

    if (!products.length) {
      resetSelectedProduct({ syncRoute: shouldSyncRoute(options) });
      return;
    }

    if (targetProductId > 0) {
      const matchedProduct = products.find(
        (item) => item.id === targetProductId,
      );
      if (matchedProduct) {
        selectProduct(matchedProduct.id, {
          syncRoute: shouldSyncRoute(options),
        });
        return;
      }
    }

    // 卡片式靠「没有选中商品」来展示卡片网格，任何情况下都不自动选中。
    if (isCardDisplayMode.value) {
      resetSelectedProduct({ syncRoute: shouldSyncRoute(options) });
      return;
    }

    // 列表式：用户主动切换分组时强制选中第一个商品。优惠券等场景会关掉
    // shouldAutoSelectProduct，那会让切组后停在空配置面板，必须再手动选一次。
    if (!shouldAutoSelectProduct.value && !options.forceAutoSelect) {
      resetSelectedProduct({ syncRoute: shouldSyncRoute(options) });
      return;
    }

    selectProduct(products[0].id, { syncRoute: shouldSyncRoute(options) });
  }

  async function openMobileProductDrawer() {
    if (
      activeGroupId.value > 0 &&
      visibleProducts.value.length &&
      visibleProducts.value.every((product) => !hasDisplayPrice(product))
    ) {
      invalidateCatalogCache(activeGroupId.value);
      childProductsCache.clear();
      childProductsPending.clear();
      await loadGroupPayload(activeGroupId.value, {
        syncRoute: false,
        targetChildId: activeChildId.value,
        targetProductId: selectedProductId.value,
      });
    }

    mobilePendingProductId.value =
      selectedProductId.value || visibleProducts.value[0]?.id || 0;
    mobileProductDrawer.value = true;
  }

  function confirmMobileProductSelection() {
    if (mobilePendingProductId.value) {
      selectProduct(mobilePendingProductId.value, { syncRoute: true });
    }

    mobileProductDrawer.value = false;
  }

  async function switchGroup(id, options = {}) {
    const switchToken = ++catalogSwitchToken;
    // 命中目录缓存时整条切换没有任何网络等待：不再清空商品区、也不退回落骨架。
    // 此前这两步都是无条件的，切回访问过的分组会白闪一帧骨架，
    // 体感就是「点了没反应，界面自己又重刷了一遍」。
    const cached = getCachedCatalog(
      id,
      Number(options.targetChildId || 0),
      Number(options.ambiguousId || 0),
    );
    if (!cached) {
      catalogSwitching.value = true;
      // 旧二级分组的三级分组与商品必须立刻清掉：侧栏先进入骨架占位，
      // 目录接口返回后再填充，避免上一个分组的子目录残留一帧。
      childGroups.value = [];
      productsByGroup.value = {};
    }
    activeGroupId.value = id;
    activeChildId.value = 0;
    // 用户主动选二级分组：卡片式地址推进到两段，列表式随后补全到商品段。
    // 从地址解析（applyRouteSelection）过来时层级由地址决定，不能覆盖。
    if (!options.preserveRouteDepth) {
      routeDepth.value = 2;
    }
    resetSelectedProduct({ syncRoute: false });
    mobileProductDrawer.value = false;

    try {
      await loadGroupPayload(id, { ...options, forceAutoSelect: true });
    } finally {
      if (switchToken === catalogSwitchToken) {
        catalogSwitching.value = false;
      }
    }
  }

  async function switchChild(id, options = {}) {
    const switchToken = ++catalogSwitchToken;
    // 已加载过的三级分组直接命中 childProductsCache / productsByGroup，没有网络等待：
    // 不再退回落骨架，否则来回切已然相同的子目录也会闪一下白。
    const cachedChildKey = getChildCategoryKey(id);
    const childCached =
      childProductsCache.has(Number(id || 0)) ||
      Boolean(
        cachedChildKey && Array.isArray(productsByGroup.value[cachedChildKey]),
      );
    if (!childCached) {
      catalogSwitching.value = true;
    }
    activeChildId.value = id;
    if (!options.preserveRouteDepth) {
      routeDepth.value = 3;
    }
    resetSelectedProduct({ syncRoute: false });
    mobileProductDrawer.value = false;

    try {
      // 目录聚合接口只带当前三级分组的商品：切到未加载过的分组时按需拉一次，
      // 已加载过的直接用缓存（切回来不再发请求）
      const products = await ensureChildProductsLoaded(id);

      // 连续快速切换时，旧请求可能晚于新选择返回：只允许最新一次切换落选中态
      if (switchToken !== catalogSwitchToken) {
        return;
      }

      syncDefaultProduct(products, { ...options, forceAutoSelect: true });
    } finally {
      if (switchToken === catalogSwitchToken) {
        catalogSwitching.value = false;
      }
    }
  }

  async function switchType(value, options = {}) {
    const switchToken = ++catalogSwitchToken;
    // 该类型的一级分组已加载过（rootGroupsByType 命中）时没有网络等待，
    // 不再退回落骨架；只有真正要去取分组时才清空旧数据并显示骨架。
    const cachedTypeGroups = rootGroupsByType.get(value);
    const typeCached = Boolean(cachedTypeGroups && cachedTypeGroups.length);
    if (!typeCached) {
      catalogSwitching.value = true;
      productsByGroup.value = {};
      childGroups.value = [];
    }
    activeTypeValue.value = value;
    activeGroupId.value = 0;
    activeChildId.value = 0;
    routeDepth.value = 1;
    resetSelectedProduct({ syncRoute: false });
    mobileProductDrawer.value = false;

    try {
      await loadRootGroups({ ...options, forceAutoSelect: true });
    } finally {
      if (switchToken === catalogSwitchToken) {
        catalogSwitching.value = false;
      }
    }
  }

  async function loadRootGroups(options = {}) {
    const typeValue = activeTypeValue.value || "";
    // 优先复用已加载过的类型分组，切换回已访问类型时不重复请求 productGroups
    // 注意：空数组不缓存（如深链时 productsInit 返回不完整导致过滤后为空），
    // 否则后续 loadRootGroups 会命中空缓存永远拿不到真实分组。
    let groups = rootGroupsByType.get(typeValue);
    // 只有真的要发请求时才整页进入 loading：命中缓存时置 pageLoading 会让
    // 侧栏与列表一起退回落骨架，这正是「切换前后基本没变却重刷一遍」的来源。
    const needsFetch = !groups || groups.length === 0;
    if (needsFetch) {
      pageLoading.value = true;
    }
    try {
      if (needsFetch) {
        const res = await siteApi.productGroups({
          first_product_group_code: typeValue || undefined,
        });
        groups = filterGroupsByType(res.data.list || [], typeValue);
        rootGroupsByType.set(typeValue, groups);
      }

      rootGroups.value = groups;

      if (rootGroups.value.length) {
        const targetGroupId = Number(options.targetGroupId || 0);
        const matchedGroup = rootGroups.value.find(
          (group) => group.id === targetGroupId,
        );
        const nextGroupId = matchedGroup?.id || rootGroups.value[0].id;
        activeGroupId.value = nextGroupId;
        await loadGroupPayload(nextGroupId, options);
      } else {
        activeGroupId.value = 0;
        activeChildId.value = 0;
        productsByGroup.value = {};
        childGroups.value = [];
        resetSelectedProduct({ syncRoute: shouldSyncRoute(options) });
      }
    } finally {
      if (needsFetch) {
        pageLoading.value = false;
      }
    }
  }

  async function loadGroupPayload(groupId, options = {}) {
    const token = ++groupToken;
    groupAbortController?.abort();
    groupAbortController = new AbortController();

    // 目录聚合接口只带「根分组商品 + 当前三级分组商品」：
    //  - 路由/交互已知道要看的 child 就带上，避免多一轮请求；
    //  - 旧三段商品深链只给了一个数字时交给服务端解析（三级分组或商品归属）。
    const targetChildId = Number(options.targetChildId || 0);
    const resolveId = Number(options.ambiguousId || 0);
    const cacheKey = `${groupId}:${targetChildId}:${resolveId}`;

    const cached = getCachedCatalog(groupId, targetChildId, resolveId);
    if (cached) {
      applyGroupPayload(cached, options);
      return;
    }

    const pending = catalogPendingMap.get(cacheKey);
    if (pending) {
      try {
        const data = await pending;
        if (token !== groupToken) {
          return;
        }

        applyGroupPayload(data, options);
      } catch {
        // 由发起请求的调用方处理错误
      }

      return;
    }

    pageLoading.value = true;
    const controller = groupAbortController;

    const request = siteApi
      .productGroupCatalog(
        groupId,
        { childGroupId: targetChildId, resolveId },
        { signal: controller.signal },
      )
      .then((res) => res.data);

    catalogPendingMap.set(cacheKey, request);

    try {
      const data = await request;
      if (token !== groupToken) {
        return;
      }

      applyGroupPayload(data, options);
    } catch (error) {
      if (error?.code === "ERR_CANCELED" || error?.name === "CanceledError") {
        return;
      }

      throw error;
    } finally {
      catalogPendingMap.delete(cacheKey);
      if (token === groupToken) {
        pageLoading.value = false;
      }
    }
  }

  /**
   * 按需拉某个三级分组的商品。目录聚合接口只下发当前分组，其余分组在用户
   * 真正切过去时再取（服务端已有 60s 缓存，切回来基本是热响应）。
   */
  async function ensureChildProductsLoaded(childId) {
    const normalizedChildId = Number(childId || 0);
    const childKey = getChildCategoryKey(normalizedChildId);
    if (!childKey) {
      return [];
    }

    if (childProductsCache.has(normalizedChildId)) {
      const cached = childProductsCache.get(normalizedChildId);
      productsByGroup.value = {
        ...productsByGroup.value,
        [childKey]: cached,
      };
      return cached;
    }

    if (Array.isArray(productsByGroup.value[childKey])) {
      return productsByGroup.value[childKey];
    }

    const pending = childProductsPending.get(normalizedChildId);
    if (pending) {
      return pending;
    }

    const child = childGroups.value.find(
      (item) => Number(item.id) === normalizedChildId,
    );
    const level = Number(child?.effective_product_group_level || 3);

    const request = siteApi
      .productGroupProductsAll(normalizedChildId, level, { silentError: true })
      .then((products) => {
        childProductsCache.set(normalizedChildId, products);
        productsByGroup.value = {
          ...productsByGroup.value,
          [childKey]: products,
        };
        return products;
      })
      .catch(() => [])
      .finally(() => {
        childProductsPending.delete(normalizedChildId);
      });

    childProductsPending.set(normalizedChildId, request);
    return request;
  }

  function applyGroupPayload(data, options = {}) {
    // 聚合响应必须属于当前选中的二级分组：快速切组时旧请求可能晚到，
    // 直接套用会把商品错挂到新分组下面（表现为「点了分组但商品不对/不出现」）。
    const payloadGroupId = Number(data?.effective_product_group_id || 0);
    if (payloadGroupId > 0 && payloadGroupId !== Number(activeGroupId.value)) {
      return;
    }

    const children = data.children || [];
    childGroups.value = children;
    // 同步给配置页侧栏：进配置页时首帧就有三级分组，不用再拉一次
    setCatalogChildren(Number(activeGroupId.value) || 0, children);

    const map = {};
    (data.items_by_group || []).forEach((item) => {
      const groupKey = catalogGroupKey(item);
      if (groupKey) {
        map[groupKey] = item.products || [];
      }
    });

    // 聚合接口只带当前三级分组；之前懒加载过的其它分组商品合回来，
    // 切回该分组时不用再请求一遍。
    for (const child of children) {
      const childId = Number(child?.id || 0);
      const childKey = catalogGroupKey(child);
      if (!childKey || map[childKey] || !childProductsCache.has(childId)) {
        continue;
      }
      map[childKey] = childProductsCache.get(childId);
    }

    productsByGroup.value = map;

    // 三段路径的 thirdId 可能是三级分组 ID，也可能是旧深链的商品 ID。
    // 这里拿到真实 children / 商品后才好判定：
    //  - 命中 children → 当作三级分组；
    //  - 否则当商品 ID，再在各级分组商品里找它所属分组的归属。
    const ambiguousId = Number(options.ambiguousId || 0);
    let targetChildId = Number(options.targetChildId || 0);
    let targetProductId = Number(options.targetProductId || 0);

    if (ambiguousId > 0) {
      if (children.some((child) => Number(child.id) === ambiguousId)) {
        targetChildId = ambiguousId;
        targetProductId = 0;
      } else {
        targetProductId = ambiguousId;
      }
    }

    if (children.length) {
      let nextChild =
        children.find((child) => Number(child.id) === targetChildId) ||
        children[0];

      // 旧商品深链只带商品 ID：扫描各级分组的商品，找到它真正所属的三级分组，
      // 避免停在第一个分组、把深链商品丢掉。
      if (targetProductId > 0 && ambiguousId > 0) {
        const owner = children.find((child) => {
          const list = map[catalogGroupKey(child)] || [];
          return list.some((item) => Number(item.id) === targetProductId);
        });
        if (owner) {
          nextChild = owner;
        }
      }

      activeChildId.value = nextChild.id;
      const activeChildKey = catalogGroupKey(nextChild);
      const products = activeChildKey ? map[activeChildKey] || [] : [];

      // 卡片式打开旧的三段商品深链（第三段其实是商品 ID）：解析出它归属的
      // 三级分组后，把地址规范成四段商品地址，交给路由入口按卡片式渲染配置页。
      if (isCardDisplayMode.value && targetProductId > 0) {
        const typeSlug = activeTypeSlug.value;
        if (typeSlug && activeGroupId.value && Number(nextChild.id) > 0) {
          cardProductRedirectPending = true;
          void router
            .replace(
              buildWebsiteProductPath({
                typeSlug,
                groupId: activeGroupId.value,
                childGroupId: Number(nextChild.id),
                productId: targetProductId,
              }),
            )
            .finally(() => {
              cardProductRedirectPending = false;
            });
        }
        return;
      }

      syncDefaultProduct(products, {
        ...options,
        ambiguousId: 0,
        targetChildId: nextChild.id,
        targetProductId,
      });
    } else {
      activeChildId.value = 0;
      const rootKey = catalogGroupKey({
        effective_product_group_id: Number(
          data.effective_product_group_id || 0,
        ),
        effective_product_group_level: Number(
          data.effective_product_group_level || 2,
        ),
      });
      const products = rootKey ? map[rootKey] || [] : [];
      syncDefaultProduct(products, {
        ...options,
        ambiguousId: 0,
        targetProductId,
      });
    }
  }

  async function applyRouteSelection() {
    const routePayload = readWebsiteProductRouteParams(route);

    if (
      !hasWebsiteProductRouteParams(routePayload) ||
      !productTypes.value.length
    ) {
      return false;
    }

    const targetType = resolveWebsiteProductTypeBySegment(
      productTypes.value,
      routePayload.typeSlug,
    );
    const nextTypeValue =
      targetType?.value ||
      activeTypeValue.value ||
      productTypes.value[0]?.value ||
      "";

    if (!nextTypeValue) {
      return false;
    }

    // 地址显式写了多少层就保持多少层（卡片式据此决定地址深度）；
    // 列表式随后会自动补全到商品段。
    routeDepth.value = Number(routePayload.depth || 0);

    const ambiguousId = Number(routePayload.thirdId || 0);
    // 当前已加载的 children 能命中 thirdId 时按三级分组处理；
    // 否则交给 applyGroupPayload 在目标分组目录到达后再判定（可能是旧商品深链）。
    const knownChildId =
      ambiguousId > 0 &&
      childGroups.value.some((child) => Number(child.id) === ambiguousId)
        ? ambiguousId
        : 0;
    const targetChildId =
      Number(routePayload.childGroupId || 0) || knownChildId;
    const targetProductId = Number(routePayload.productId || 0);

    // 卡片式打开四段商品地址：该地址由路由入口渲染独立配置页，
    // 选购页（若仍在切换中）不做选中与地址改写，避免把地址退回目录态。
    if (isCardDisplayMode.value && targetProductId > 0) {
      return true;
    }

    await withSuspendedRouteSync(async () => {
      // 地址只有类型段（/products/{typeSlug}）：把第一个二级分组的目录加载出来，
      // 卡片式保持一段地址，列表式随后会自动补全到商品段。
      if (
        routePayload.groupId <= 0 &&
        !Object.keys(productsByGroup.value).length &&
        rootGroups.value.length
      ) {
        activeTypeValue.value = nextTypeValue;
        activeGroupId.value = rootGroups.value[0].id;
        await loadGroupPayload(activeGroupId.value, { syncRoute: false });
        return;
      }

      if (activeTypeValue.value !== nextTypeValue || !rootGroups.value.length) {
        activeTypeValue.value = nextTypeValue;
        await loadRootGroups({
          targetGroupId: routePayload.groupId,
          targetChildId,
          targetProductId,
          ambiguousId,
          syncRoute: false,
        });
        return;
      }

      if (
        routePayload.groupId > 0 &&
        activeGroupId.value !== routePayload.groupId
      ) {
        await switchGroup(routePayload.groupId, {
          targetChildId,
          targetProductId,
          ambiguousId,
          preserveRouteDepth: true,
          syncRoute: false,
        });
        return;
      }

      if (ambiguousId > 0 && knownChildId === 0) {
        // 同一分组内无法判定 thirdId 是三级分组还是商品：重新解析目录，
        // applyGroupPayload 会找到它所属的三级分组（或按商品选中）。
        await loadGroupPayload(activeGroupId.value, {
          targetChildId,
          targetProductId: 0,
          ambiguousId,
          syncRoute: false,
        });
        return;
      }

      if (
        routePayload.childGroupId > 0 &&
        activeChildId.value !== routePayload.childGroupId
      ) {
        await switchChild(routePayload.childGroupId, {
          targetProductId,
          preserveRouteDepth: true,
          syncRoute: false,
        });
        return;
      }

      if (targetProductId > 0 && selectedProductId.value !== targetProductId) {
        const matchedProduct = visibleProducts.value.find(
          (item) => item.id === targetProductId,
        );

        if (matchedProduct) {
          selectProduct(matchedProduct.id, { syncRoute: false });
        } else if (activeGroupId.value > 0) {
          await loadGroupPayload(activeGroupId.value, {
            targetChildId,
            targetProductId,
            syncRoute: false,
          });
        }
      }
    });

    await syncSelectionRoute();

    return true;
  }

  async function init() {
    pageLoading.value = true;

    try {
      const linked = await initWithAggregatedApi();

      if (!linked && productTypes.value.length && !isMobile.value) {
        if (!rootGroups.value.length) {
          activeTypeValue.value = productTypes.value[0].value;
          await loadRootGroups({ syncRoute: true });
        } else {
          void syncSelectionRoute();
        }
      }
    } finally {
      pageLoading.value = false;
    }
  }

  /**
   * 分组写进共享缓存时按两个 key 各存一份。
   *
   * 选购页手里的一级分类标识是「商品种类 value」（如 light-cloud），
   * 而配置页从商品数据拿到的是后端分组 code（如 type_xo7hkf）——同一个类型
   * 的两种写法。只按 value 存，配置页按 code 取就永远未命中，进配置页会白拉
   * 一次分组列表；两个 key 都写，配置页首帧直接命中。
   */
  function cacheGroupsForType(typeValue, groups) {
    setCatalogGroups(typeValue, groups);

    const backendCode = String(
      groups?.[0]?.first_product_group_code || "",
    ).trim();
    if (backendCode && backendCode !== String(typeValue ?? "")) {
      setCatalogGroups(backendCode, groups);
    }
  }

  async function initWithAggregatedApi() {
    const routePayload = readWebsiteProductRouteParams(route);
    const hasRouteTarget = hasWebsiteProductRouteParams(routePayload);

    // 首帧复用共享缓存：从配置页返回时本组件是重新挂载的，此前一边发请求一边
    // 空着侧栏与卡片（用户看到的「返回又闪白」）。命中缓存就先画出来，
    // 请求照发，数据回来后覆盖。
    if (!productTypes.value.length) {
      const cachedTypes = peekCatalogTypes();
      if (cachedTypes) {
        productTypes.value = cachedTypes;
        const cachedTypeValue = hasRouteTarget
          ? resolveWebsiteProductTypeBySegment(
              cachedTypes,
              routePayload.typeSlug,
            )?.value ||
            cachedTypes[0]?.value ||
            ""
          : cachedTypes[0]?.value || "";

        if (cachedTypeValue && !rootGroups.value.length) {
          const cachedGroups = peekCatalogGroups(cachedTypeValue);
          if (cachedGroups) {
            activeTypeValue.value = cachedTypeValue;
            rootGroupsByType.set(cachedTypeValue, cachedGroups);
            rootGroups.value = filterGroupsByType(
              cachedGroups,
              cachedTypeValue,
            );
          }
        }
      }
    }

    try {
      // 深链（URL 带类型/分组/产品）时按目标类型请求初始化数据：
      // 后端 purchase-context 默认只返回第一个类型的根分组，若深链目标是其他类型
      // （如 isp），不传参会导致 root_groups 缺失该类型分组，前端过滤后为空并回退 /products。
      const res = await siteApi.productsInit(
        hasRouteTarget
          ? { first_product_group_code: routePayload.typeSlug || undefined }
          : undefined,
      );
      const data = res.data || {};
      productTypes.value = data.types || [];

      if (!productTypes.value.length) {
        return false;
      }

      // 把目录写进模块级共享缓存：卡片式点进配置页时，配置页首帧直接复用
      // 这份数据画侧栏，不再重打 product-types / product-groups / children。
      setCatalogTypes(productTypes.value);

      if (hasRouteTarget) {
        // 先用 productsInit 响应的 root_groups 填充本地状态，让 applyRouteSelection
        // 直接切到目标分组；目录由聚合接口按目标分组单独加载。
        const routePayload = readWebsiteProductRouteParams(route);
        const targetType = resolveWebsiteProductTypeBySegment(
          productTypes.value,
          routePayload.typeSlug,
        );
        const nextTypeValue =
          targetType?.value || productTypes.value[0]?.value || "";
        if (nextTypeValue) {
          activeTypeValue.value = nextTypeValue;
          const groups = filterGroupsByType(
            data.root_groups || [],
            nextTypeValue,
          );
          rootGroupsByType.set(nextTypeValue, groups);
          // 上游没带当前类型的分组时保留本地已有值：首帧从共享缓存画好的
          // 侧栏不能被一次空的响应清掉，等 loadRootGroups 拉到再覆盖。
          if (groups.length || !rootGroups.value.length) {
            rootGroups.value = groups;
          }
          cacheGroupsForType(nextTypeValue, groups);
        }

        const linked = await applyRouteSelection();
        return linked;
      }

      // 手机端也直接进目录：一级分组在底部抽屉里选，不再先给一整页卡片让用户点
      const types = productTypes.value;
      const firstTypeValue = types[0]?.value || "";
      activeTypeValue.value = firstTypeValue;
      routeDepth.value = 0;
      rootGroups.value = filterGroupsByType(
        data.root_groups || [],
        firstTypeValue,
      );
      rootGroupsByType.set(firstTypeValue, rootGroups.value);
      cacheGroupsForType(firstTypeValue, rootGroups.value);

      if (rootGroups.value.length) {
        activeGroupId.value = rootGroups.value[0].id;
        await loadGroupPayload(rootGroups.value[0].id, { syncRoute: true });
      }

      return true;
    } catch {
      const res = await siteApi.productTypes();
      productTypes.value = res.data.list || [];
      return false;
    }
  }

  function updateMobileState() {
    if (typeof window === "undefined") {
      return;
    }

    // isMobile 未变化时直接返回，避免 resize 触发不必要的状态切换与重渲染
    const nextMobile = window.innerWidth <= MOBILE_BREAKPOINT;
    if (nextMobile === isMobile.value) return;
    isMobile.value = nextMobile;
  }

  watch(isMobile, async (mobile) => {
    if (mobile) {
      return;
    }

    mobileProductDrawer.value = false;

    if (!activeTypeValue.value && productTypes.value.length) {
      activeTypeValue.value = productTypes.value[0].value;
      await loadRootGroups({ syncRoute: true });
    }
  });

  watch(
    () =>
      [
        route.params.typeSlug,
        route.params.groupId,
        route.params.childGroupId,
        route.params.productId,
        route.params.thirdId,
        route.query.type,
        route.query.group,
        route.query.child,
      ].join("|"),
    async () => {
      if (!productTypes.value.length) {
        return;
      }

      const routePayload = readWebsiteProductRouteParams(route);

      // 卡片式的四段商品地址由路由入口渲染独立配置页，选购页不参与选中/改写。
      if (isCardDisplayMode.value && Number(routePayload.productId || 0) > 0) {
        return;
      }

      if (hasWebsiteProductRouteParams(routePayload)) {
        const currentTypeValue = activeTypeValue.value;
        const currentGroupId = activeGroupId.value;
        const currentChildId = activeChildId.value;
        const currentProductId = selectedProductId.value;
        const thirdId = Number(routePayload.thirdId || 0);
        const targetType = resolveWebsiteProductTypeBySegment(
          productTypes.value,
          routePayload.typeSlug,
        );
        const targetTypeValue = String(targetType?.value || "");
        const thirdAlreadyApplied =
          thirdId > 0 &&
          (thirdId === currentChildId || thirdId === currentProductId);

        const changed =
          (targetTypeValue !== "" &&
            targetTypeValue !== String(currentTypeValue)) ||
          routePayload.groupId !== currentGroupId ||
          routePayload.childGroupId !== currentChildId ||
          (routePayload.productId > 0 &&
            routePayload.productId !== currentProductId) ||
          (thirdId > 0 && !thirdAlreadyApplied);

        if (changed) {
          await applyRouteSelection();
        }

        return;
      }

      routeDepth.value = 0;
    },
  );

  onMounted(() => {
    updateMobileState();
    window.addEventListener("resize", updateMobileState);
    init();
  });

  onBeforeUnmount(() => {
    groupAbortController?.abort();
    window.removeEventListener("resize", updateMobileState);
  });

  return {
    pageLoading,
    catalogLoading,
    catalogSwitching,
    sidebarCollapsed,
    isMobile,
    mobileProductDrawer,
    mobilePendingProductId,
    productTypes,
    rootGroups,
    childGroups,
    activeTypeValue,
    activeGroupId,
    activeChildId,
    selectedProductId,
    routeDepth,
    activeTypeLabel,
    activeTypeSlug,
    isCardDisplayMode,
    activeGroupName,
    activeChildName,
    visibleProducts,
    openMobileProductDrawer,
    confirmMobileProductSelection,
    switchType,
    switchGroup,
    switchChild,
    selectProduct,
    resetSelectedProduct,
    syncDefaultProduct,
  };
}
