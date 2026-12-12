import { t } from "@/locales";
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { ElMessage } from "element-plus/es/components/message/index.mjs";
import siteApi from "@/api/site";
import {
  resolveMissingPurchaseRequirements,
  resolvePurchaseRequirementList,
  resolvePurchaseRequirementSummary,
} from "@/utils/productPurchaseRequirements";
import {
  normalizeMoneyText,
  resolveProductDisplayName,
} from "@/utils/websiteProductConfig";
import { useUserStore } from "@/stores/user";
import { getToken } from "@/utils/auth";
import { navigateToConsole } from "@/utils/consoleUrl";
import {
  buildIdempotencyKey,
  encodePendingWebsiteCheckout,
  savePendingWebsiteCheckout,
} from "@/utils/websiteCheckout";
import {
  buildPendingCouponRedirectUrl,
  clearPendingWebsiteCoupon,
  getPendingWebsiteCouponId,
} from "@/utils/websiteCoupon";

export function useWebsiteProductCheckout({
  productDetail,
  configForm: _configForm,
  pricingEntries,
  buildConfigPayload,
  initProductDefaults,
  resetConfigForm,
}) {
  const userStore = useUserStore();
  const configLoading = ref(false);
  const submitting = ref(false);
  const selectedCycle = ref("");
  const quantity = ref(1);
  const quoteResult = ref(null);
  const quoteLoading = ref(false);
  // 报价接口失败（500 / 超时 / 网络错误）时必须可见：以前这里静默清空报价，
  // 费用面板退回基础价格、结算按钮置灰，用户看不出是失败、还是在算、还是售罄。
  const quoteError = ref("");
  const quoteToken = ref("");
  const productStock = ref(null);
  const productStockLoading = ref(false);
  const productStockError = ref("");
  const selectedCouponId = ref(getPendingWebsiteCouponId());
  const productDetailCache = {};
  const productDetailPending = {};
  const PRODUCT_DETAIL_PREFETCH_CONCURRENCY = 2;
  // 单分类详情预取上限：只预取前几台（列表式首选商品附近的机型），
  // 避免大分类（page_size=50）对全部商品逐个发请求拖慢目录加载
  const PRODUCT_DETAIL_PREFETCH_LIMIT = 3;

  let currentProductId = 0;
  let detailToken = 0;
  let stockToken = 0;
  let quoteTokenId = 0;
  let prefetchToken = 0;
  let quoteTimer = null;
  let detailAbortController = null;
  let stockAbortController = null;
  let quoteAbortController = null;
  let prefetchAbortController = null;
  let quoteWatchSuspendCount = 0;

  const selectedProduct = computed(() => productDetail.value);
  const selectedProductDisplayName = computed(() =>
    resolveProductDisplayName(selectedProduct.value),
  );
  const selectedPricingEntry = computed(
    () =>
      pricingEntries.value.find((item) => item.cycle === selectedCycle.value) ||
      null,
  );
  const cyclePrice = computed(
    () => selectedPricingEntry.value?.amount || "0.00",
  );
  const baseAmount = computed(
    () => quoteResult.value?.base_amount ?? cyclePrice.value,
  );
  const setupFee = computed(
    () =>
      quoteResult.value?.setup_fee ??
      productDetail.value?.setup_fee_display ??
      normalizeMoneyText(productDetail.value?.setup_fee || 0),
  );
  const quoteItems = computed(() => quoteResult.value?.items || []);
  const appliedCoupon = computed(() => quoteResult.value?.coupon || null);
  const availableCoupons = computed(
    () => quoteResult.value?.available_coupons || [],
  );
  const totalPrice = computed(() => {
    if (quoteResult.value) {
      return quoteResult.value.total_amount || "0.00";
    }

    return (
      Number(selectedPricingEntry.value?.total_amount || 0) * quantity.value
    ).toFixed(2);
  });
  const agentDiscountAmount = computed(() =>
    normalizeMoneyText(quoteResult.value?.agent_discount_amount),
  );
  const agentOriginalAmount = computed(() =>
    normalizeMoneyText(quoteResult.value?.original_total_amount),
  );
  const agentAmount = computed(() =>
    normalizeMoneyText(quoteResult.value?.agent_amount),
  );
  const agentGroupName = computed(() =>
    String(quoteResult.value?.agent_group_name || ""),
  );
  // 折扣层级：代理折扣还是客户折扣（普惠层）。字段沿用 agent_* 载荷，
  // kind 由后端区分，前端只负责标签文案——对访客显示「客户折扣」而不是「代理折扣」。
  const discountKind = computed(() =>
    String(quoteResult.value?.agent_discount_kind || ""),
  );
  const discountLabel = computed(() =>
    discountKind.value === "customer"
      ? t("product.list.customerDiscount", { name: agentGroupName.value })
      : t("product.list.agentDiscount", { name: agentGroupName.value }),
  );
  const discountPercentLabel = computed(() =>
    discountKind.value === "customer"
      ? t("product.list.customerDiscountPercent", {
          name: agentGroupName.value,
          percent: agentDiscountPercent.value,
        })
      : t("product.list.agentDiscountPercent", {
          name: agentGroupName.value,
          percent: agentDiscountPercent.value,
        }),
  );
  const hasAgentDiscount = computed(() => {
    const quote = quoteResult.value;
    const rate = Number(quote?.agent_discount_rate);
    return Boolean(
      quote &&
      quote.agent_discount_rate !== null &&
      quote.agent_discount_rate !== undefined &&
      Number.isFinite(rate) &&
      rate < 100,
    );
  });
  const agentDiscountPercent = computed(() => {
    const rate = Number(quoteResult.value?.agent_discount_rate);
    if (!Number.isFinite(rate) || rate <= 0) return "";
    const value = Math.round((rate / 10) * 10) / 10;
    return t("product.checkout.discountRate", { rate: value });
  });
  const selectedCycleLabel = computed(
    () => selectedPricingEntry.value?.label || "",
  );
  const resolvedStock = computed(() => {
    if (productStock.value !== null && productStock.value !== undefined) {
      return Number(productStock.value);
    }

    return null;
  });
  const stockClass = computed(() => {
    if (productStockLoading.value || productStockError.value) return "sync";
    const stock = resolvedStock.value;
    if (stock === null) return "sync";
    if (stock === -1 || stock > 10) return "ok";
    if (stock > 0) return "warn";
    return "empty";
  });
  const stockLabel = computed(() => {
    if (productStockLoading.value) return t("product.checkout.stockSyncing");
    if (productStockError.value) return t("product.checkout.stockSyncFailed");
    const stock = resolvedStock.value;
    if (stock === null) return t("product.checkout.stockSyncing");
    if (stock === -1 || stock > 10)
      return t("product.checkout.stockSufficient");
    if (stock > 0) return t("product.checkout.stockLow");
    return t("product.checkout.stockOutOfStock");
  });
  const stockHint = computed(() => {
    if (productStockLoading.value)
      return t("product.checkout.stockSyncingHint");
    if (productStockError.value)
      return t("product.checkout.stockSyncRetryHint");
    const stock = resolvedStock.value;
    if (stock === null) return t("product.checkout.stockSyncingHint");
    if (stock === -1 || stock > 10)
      return t("product.checkout.stockSufficientHint");
    if (stock > 0) return t("product.checkout.stockRemainingHint", { stock });
    return t("product.checkout.stockInsufficientHint");
  });
  const canSubmit = computed(() => {
    const stock = resolvedStock.value;
    return (
      Boolean(
        selectedCycle.value && selectedProduct.value && quoteToken.value,
      ) &&
      !productStockLoading.value &&
      !productStockError.value &&
      stock !== null &&
      stock !== 0
    );
  });
  const purchaseRequirementList = computed(() =>
    resolvePurchaseRequirementList(selectedProduct.value),
  );
  const purchaseRequirementSummary = computed(() =>
    resolvePurchaseRequirementSummary(selectedProduct.value),
  );

  function resetQuoteState() {
    quoteResult.value = null;
    quoteToken.value = "";
  }

  function suspendQuoteWatch() {
    quoteWatchSuspendCount += 1;
  }

  function resumeQuoteWatch(triggerQuote = false) {
    quoteWatchSuspendCount = Math.max(quoteWatchSuspendCount - 1, 0);

    if (quoteWatchSuspendCount === 0 && triggerQuote) {
      fetchQuote();
    }
  }

  function applyQuoteResult(payload, nextCouponId = selectedCouponId.value) {
    quoteResult.value = payload || null;
    quoteToken.value = String(payload?.quote_token || "");
    selectedCouponId.value = Number(
      nextCouponId || payload?.user_coupon_id || 0,
    );
  }

  function normalizeProductId(id) {
    const productId = Number(id || 0);
    return Number.isFinite(productId) && productId > 0 ? productId : 0;
  }

  function isCanceledError(error) {
    return error?.code === "ERR_CANCELED" || error?.name === "CanceledError";
  }

  function getCachedProductDetail(id) {
    return productDetailCache[normalizeProductId(id)] || null;
  }

  function cacheProductDetail(id, product) {
    const productId = normalizeProductId(id);
    if (productId > 0 && product) {
      productDetailCache[productId] = product;
    }
  }

  function fetchProductDetail(id, options = {}) {
    const productId = normalizeProductId(id);
    if (!productId) {
      return Promise.resolve(null);
    }

    const cached = getCachedProductDetail(productId);
    if (cached) {
      return Promise.resolve(cached);
    }

    if (productDetailPending[productId]) {
      return productDetailPending[productId];
    }

    const request = siteApi
      .product(
        productId,
        options.signal ? { signal: options.signal } : undefined,
      )
      .then((res) => {
        const product = res.data.product || null;
        cacheProductDetail(productId, product);
        return product;
      })
      .finally(() => {
        if (productDetailPending[productId] === request) {
          delete productDetailPending[productId];
        }
      });

    productDetailPending[productId] = request;
    return request;
  }

  function applyProductDetail(product) {
    productDetail.value = product;
    suspendQuoteWatch();
    try {
      initProductDefaults({
        selectedCycleRef: selectedCycle,
        quantityRef: quantity,
        resetQuoteState,
      });
    } finally {
      resumeQuoteWatch(true);
    }
  }

  function resetSelection() {
    currentProductId = 0;
    detailAbortController?.abort();
    stockAbortController?.abort();
    quoteAbortController?.abort();
    productDetail.value = null;
    resetConfigForm();
    selectedCycle.value = "";
    quantity.value = 1;
    resetQuoteState();
    productStock.value = null;
    productStockLoading.value = false;
    productStockError.value = "";
  }

  function buildOrderPayload() {
    const payload = {
      product_id: Number(selectedProduct.value?.id || 0),
      billing_cycle: selectedCycle.value,
      quantity: quantity.value,
      config: buildConfigPayload(),
      quote_token: quoteToken.value,
    };

    if (selectedCouponId.value > 0) {
      payload.user_coupon_id = selectedCouponId.value;
    }

    return payload;
  }

  function redirectToConsoleCheckout(orderPayload, idempotencyKey) {
    const pendingCheckout = {
      source: "website-products",
      createdAt: Date.now(),
      idempotencyKey,
      orderPayload,
    };

    savePendingWebsiteCheckout(pendingCheckout);
    const checkoutPayload = encodePendingWebsiteCheckout(pendingCheckout);
    const checkoutPath = buildPendingCouponRedirectUrl(
      "/client/checkout-resume",
      orderPayload.user_coupon_id,
    );
    ElMessage.success(t("product.checkout.enteringConsole"));

    navigateToConsole(
      checkoutPath,
      checkoutPayload ? { checkout_payload: checkoutPayload } : {},
    );
  }

  async function requestQuote(nextCouponId = selectedCouponId.value) {
    return siteApi.productQuote(
      selectedProduct.value.id,
      {
        billing_cycle: selectedCycle.value,
        config: buildConfigPayload(),
        quantity: quantity.value,
        user_coupon_id: Number(nextCouponId || 0) || undefined,
      },
      {
        signal: quoteAbortController?.signal,
      },
    );
  }

  function looksLikeCouponError(error) {
    const message = String(
      error?.response?.data?.message || error?.message || "",
    );
    return message.includes("优惠券") || message.includes("优惠码");
  }

  async function executeQuote(
    nextCouponId = selectedCouponId.value,
    options = {},
  ) {
    if (!selectedProduct.value || !selectedCycle.value) {
      resetQuoteState();
      return false;
    }

    const snapshot = options.rollbackOnError
      ? {
          quoteResult: quoteResult.value,
          quoteToken: quoteToken.value,
          selectedCouponId: selectedCouponId.value,
        }
      : null;

    const token = ++quoteTokenId;
    quoteAbortController?.abort();
    quoteAbortController = new AbortController();
    quoteLoading.value = true;
    quoteError.value = "";

    try {
      const res = await requestQuote(nextCouponId);
      if (
        token !== quoteTokenId ||
        currentProductId !== Number(selectedProduct.value?.id || 0)
      ) {
        return false;
      }

      applyQuoteResult(res.data || null, nextCouponId);
      quoteError.value = "";
      return true;
    } catch (error) {
      if (error?.code === "ERR_CANCELED" || error?.name === "CanceledError") {
        return false;
      }

      if (snapshot) {
        // 回滚到上一份有效报价：此时仍有可用凭证，不算失败态
        quoteResult.value = snapshot.quoteResult;
        quoteToken.value = snapshot.quoteToken;
        selectedCouponId.value = snapshot.selectedCouponId;
        return false;
      }

      if (
        Number(nextCouponId || 0) > 0 &&
        options.fallbackInvalidCoupon &&
        looksLikeCouponError(error)
      ) {
        selectedCouponId.value = 0;
        clearPendingWebsiteCoupon();

        try {
          const fallbackRes = await requestQuote(0);
          applyQuoteResult(fallbackRes.data || null, 0);
          quoteError.value = "";
          return false;
        } catch {
          resetQuoteState();
          quoteError.value = t("product.checkout.quoteFailed");
          return false;
        }
      }

      resetQuoteState();
      // 失败必须可见：否则费用面板只剩基础价、结算按钮无解释地置灰
      quoteError.value = t("product.checkout.quoteFailed");
      return false;
    } finally {
      if (token === quoteTokenId) {
        quoteLoading.value = false;
      }
    }
  }

  // 错误态的「重试」入口：跳过 250ms 防抖，直接重发报价
  function retryQuote() {
    clearTimeout(quoteTimer);
    void executeQuote(selectedCouponId.value, { fallbackInvalidCoupon: true });
  }

  function handleCouponChange(value) {
    if (!selectedProduct.value || !selectedCycle.value) {
      selectedCouponId.value = Number(value || 0);
      return;
    }

    selectedCouponId.value = Number(value || 0);
    fetchQuote();
  }

  async function clearCoupon() {
    selectedCouponId.value = 0;
    clearPendingWebsiteCoupon();
    await executeQuote(0, { fallbackInvalidCoupon: false });
  }

  function fetchQuote() {
    if (quoteWatchSuspendCount > 0) {
      return;
    }

    clearTimeout(quoteTimer);
    quoteTimer = setTimeout(() => {
      executeQuote(selectedCouponId.value, { fallbackInvalidCoupon: true });
    }, 250);
  }

  async function ensurePurchaseRequirementsBeforeCheckout() {
    const requirements = resolvePurchaseRequirementList(selectedProduct.value);
    if (!requirements.length) {
      return true;
    }

    if (!getToken()) {
      ElMessage.warning(t("product.checkout.loginRequired"));
      navigateToConsole("/client/login");
      return false;
    }

    let user = userStore.info;
    if (!user) {
      try {
        user = await userStore.fetchUserInfo();
      } catch {
        ElMessage.warning(t("product.checkout.sessionExpired"));
        navigateToConsole("/client/login");
        return false;
      }
    }

    const missing = resolveMissingPurchaseRequirements(
      selectedProduct.value,
      user,
    );
    if (!missing.length) {
      return true;
    }

    const primary = missing[0];
    ElMessage.warning(
      primary.unmetMessage || t("product.checkout.prerequisitesRequired"),
    );
    navigateToConsole(primary.route || "/client/profile");
    return false;
  }

  async function submitOrder() {
    if (productStockLoading.value) {
      ElMessage.warning(t("product.checkout.stockSyncingNotice"));
      return;
    }

    if (productStockError.value) {
      ElMessage.warning(t("product.checkout.stockSyncFailedNotice"));
      return;
    }

    if (resolvedStock.value === 0) {
      ElMessage.warning(t("product.checkout.purchaseUnavailable"));
      return;
    }

    if (!quoteToken.value) {
      ElMessage.warning(t("product.checkout.quoteExpired"));
      return;
    }

    if (!canSubmit.value) {
      ElMessage.warning(t("product.checkout.selectBillingCycle"));
      return;
    }

    if (quoteLoading.value) {
      ElMessage.warning(t("product.checkout.pricingInProgress"));
      return;
    }

    if (!(await ensurePurchaseRequirementsBeforeCheckout())) {
      return;
    }

    submitting.value = true;

    try {
      const orderPayload = buildOrderPayload();
      const idempotencyKey = buildIdempotencyKey("website-order");

      redirectToConsoleCheckout(orderPayload, idempotencyKey);
    } catch (error) {
      ElMessage.error(
        error?.response?.data?.message ||
          t("product.checkout.consoleRedirectFailed"),
      );
    } finally {
      submitting.value = false;
    }
  }

  async function loadProductDetail(id) {
    const productId = normalizeProductId(id);
    if (!productId) {
      return false;
    }

    const token = ++detailToken;
    const cached = getCachedProductDetail(productId);
    if (cached) {
      if (token !== detailToken || currentProductId !== productId) {
        return false;
      }

      applyProductDetail(cached);
      return true;
    }

    detailAbortController?.abort();
    detailAbortController = new AbortController();
    configLoading.value = true;
    try {
      const product = await fetchProductDetail(productId, {
        signal: detailAbortController.signal,
      });
      if (token !== detailToken || currentProductId !== productId) {
        return false;
      }

      if (product) {
        applyProductDetail(product);
        return true;
      }

      productDetail.value = null;
      resetConfigForm();
      selectedCycle.value = "";
      quantity.value = 1;
      resetQuoteState();
      return false;
    } catch (error) {
      if (isCanceledError(error)) {
        return false;
      }

      if (token === detailToken && currentProductId === productId) {
        productDetail.value = null;
        resetConfigForm();
        selectedCycle.value = "";
        quantity.value = 1;
        resetQuoteState();
      }

      return false;
    } finally {
      if (token === detailToken && currentProductId === productId) {
        configLoading.value = false;
      }
    }
  }

  function loadSelectedProduct(id, options = {}) {
    currentProductId = normalizeProductId(id);

    if (options.refreshStockOnly && productDetail.value) {
      refreshProductStock(currentProductId);
      return;
    }

    const cached = getCachedProductDetail(currentProductId);
    detailAbortController?.abort();
    stockAbortController?.abort();
    quoteAbortController?.abort();
    // 用户已选中商品，中止对该分类其余商品的详情预取，避免与当前商品的请求争抢连接
    cancelProductDetailPrefetch();
    if (!cached) {
      productDetail.value = null;
      resetConfigForm();
      selectedCycle.value = "";
      quantity.value = 1;
    }
    resetQuoteState();
    productStock.value = null;
    productStockLoading.value = false;
    productStockError.value = "";
    void loadProductDetail(currentProductId).finally(() => {
      if (currentProductId === normalizeProductId(id)) {
        refreshProductStock(currentProductId);
      }
    });
  }

  function cancelProductDetailPrefetch() {
    prefetchToken += 1;
    prefetchAbortController?.abort();
    prefetchAbortController = null;
  }

  function prefetchProductDetails(products = []) {
    cancelProductDetailPrefetch();

    const ids = Array.from(
      new Set(
        (Array.isArray(products) ? products : [])
          .map((product) => normalizeProductId(product?.id || product))
          .filter(
            (id) =>
              id > 0 &&
              id !== currentProductId &&
              !getCachedProductDetail(id) &&
              !productDetailPending[id],
          ),
      ),
    ).slice(0, PRODUCT_DETAIL_PREFETCH_LIMIT);

    if (!ids.length) {
      return;
    }

    const token = ++prefetchToken;
    prefetchAbortController = new AbortController();
    let cursor = 0;

    const runWorker = async () => {
      while (token === prefetchToken && cursor < ids.length) {
        const productId = ids[cursor];
        cursor += 1;

        try {
          await fetchProductDetail(productId, {
            signal: prefetchAbortController?.signal,
          });
        } catch (error) {
          if (isCanceledError(error)) {
            return;
          }
        }
      }
    };

    const workerCount = Math.min(
      PRODUCT_DETAIL_PREFETCH_CONCURRENCY,
      ids.length,
    );
    for (let index = 0; index < workerCount; index += 1) {
      void runWorker();
    }
  }

  async function refreshProductStock(id) {
    const productId = normalizeProductId(id);
    if (!productId) {
      return;
    }

    const token = ++stockToken;
    stockAbortController?.abort();
    stockAbortController = new AbortController();
    productStockLoading.value = true;
    productStockError.value = "";
    productStock.value = null;

    try {
      const res = await siteApi.productStock(productId, {
        signal: stockAbortController.signal,
      });
      if (token !== stockToken || currentProductId !== productId) {
        return;
      }

      productStock.value = Number(res.data?.stock ?? 0);
    } catch (error) {
      if (isCanceledError(error)) {
        return;
      }

      if (token !== stockToken || currentProductId !== productId) {
        return;
      }

      productStockError.value =
        error?.response?.data?.message || t("product.checkout.stockSyncFailed");
    } finally {
      if (token === stockToken && currentProductId === productId) {
        productStockLoading.value = false;
      }
    }
  }

  // 用序列化键替代 deep watch，避免每次 configForm 深层遍历
  const quoteTrigger = computed(() => {
    const payload = buildConfigPayload();
    return `${selectedCycle.value}|${quantity.value}|${JSON.stringify(payload)}`;
  });
  watch(quoteTrigger, () => fetchQuote(), { flush: "post" });
  onBeforeUnmount(() => {
    clearTimeout(quoteTimer);
    detailAbortController?.abort();
    stockAbortController?.abort();
    quoteAbortController?.abort();
    cancelProductDetailPrefetch();
    clearPendingWebsiteCoupon();
  });

  return {
    configLoading,
    submitting,
    selectedProduct,
    selectedCycle,
    quantity,
    quoteLoading,
    quoteError,
    retryQuote,
    productStockLoading,
    productStockError,
    selectedProductDisplayName,
    baseAmount,
    setupFee,
    quoteItems,
    appliedCoupon,
    availableCoupons,
    totalPrice,
    agentDiscountAmount,
    agentOriginalAmount,
    agentAmount,
    agentGroupName,
    hasAgentDiscount,
    agentDiscountPercent,
    discountKind,
    discountLabel,
    discountPercentLabel,
    selectedCycleLabel,
    resolvedStock,
    stockClass,
    stockLabel,
    stockHint,
    selectedCouponId,
    canSubmit,
    purchaseRequirementList,
    purchaseRequirementSummary,
    handleCouponChange,
    clearCoupon,
    handleSubmit: submitOrder,
    loadSelectedProduct,
    prefetchProductDetails,
    resetSelection,
  };
}
