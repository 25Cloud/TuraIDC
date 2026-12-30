import { computed, reactive } from "vue";
import { t } from "@/locales";
import {
  buildOsGroups,
  buildPricingEntries,
  OS_KEYS,
  parseField,
  parseParamOptions,
  REGION_FIELD_KEYS,
} from "@/utils/websiteProductConfig";
import { resolveNumberOptionBounds } from "@/domains/products/configNumberOptionBounds";
import {
  isCpuConfigKey,
  resolveMachineSpecPresentation,
} from "./machineSpecResolver.js";

const MACHINE_KEYS = [
  "cpu",
  "core",
  "memory",
  "ram",
  "disk",
  "storage",
  "ssd",
  "hdd",
  "系统盘",
  "数据盘",
  "内存",
  "硬盘",
];
const NETWORK_KEYS = [
  "bandwidth",
  "traffic",
  "ip",
  "flow",
  "net",
  "port",
  "speed",
  "mbps",
  "带宽",
  "流量",
  "下行",
  "上行",
  "ipv4",
  "ipv6",
  "数量",
];
const REGION_FLAGS = {
  美国: "🇺🇸",
  US: "🇺🇸",
  香港: "🇭🇰",
  HK: "🇭🇰",
  日本: "🇯🇵",
  JP: "🇯🇵",
  新加坡: "🇸🇬",
  SG: "🇸🇬",
  韩国: "🇰🇷",
  KR: "🇰🇷",
  台湾: "🇹🇼",
  TW: "🇹🇼",
  德国: "🇩🇪",
  DE: "🇩🇪",
  英国: "🇬🇧",
  GB: "🇬🇧",
  中国: "🇨🇳",
  CN: "🇨🇳",
};
const QTY_OPTION_TYPES = [4, 7, 9, 11, 14, 15, 16, 17, 18, 19];
export const DATA_DISK_KEY = /^data_disk_size(?:_\d+)?$/;

/**
 * 数字配置项是否进入当前配置摘要。
 * 未添加或已删除的数据盘容量为 0（含负数/空值），与报价 payload 只认正值的口径一致；
 * 其他数字配置项保持原有展示规则。
 */
export function shouldShowNumberConfigInSummary(cfg, value) {
  if (value === undefined || value === null) {
    return false;
  }

  return !(DATA_DISK_KEY.test(String(cfg?.key || "")) && Number(value) <= 0);
}

// 上游把「明确禁止」这类购买须知做成了普通单选配置项，后端归一化后
// option_mode 会是 text。这类项只展示文案，不能进选配控件、不能计价、不能提交。
const TEXT_OPTION_MODE = "text";
// 区间型（滑块/数量）的呈现模式，由后端 Presenter 归一化下发
const RANGE_OPTION_MODE = "range";

/**
 * 取多级链路名称（A^B^C）的最后一段。
 *
 * '^' 是上游把层级拼在一起的连接符：「CentOS^CentOS-7.9」「中国^香港^HK-2」。
 * 按钮文字用末尾段，但必须原样返回 —— 只差【原生】/【非原生】后缀的两个区域
 * 变体就靠后缀区分，裁掉后缀等于把两者合成一个按钮。
 */
function lastLinkageSegment(raw) {
  const parts = String(raw || "")
    .split("^")
    .map((part) => part.trim());

  for (let index = parts.length - 1; index >= 0; index -= 1) {
    if (parts[index]) {
      return parts[index];
    }
  }

  return "";
}

export function useWebsiteProductConfigurator(productDetail) {
  const configForm = reactive({});

  function isNumberField(item) {
    // 提示型项即使 option_type 落在区间型里也按数量算，会得到 0~0 的滑块，
    // 这里直接排除，由 noticeConfigs 单独渲染文案。
    if (String(item.option_mode || "") === TEXT_OPTION_MODE) {
      return false;
    }

    // option_mode 是后端判区间的权威口径（isRangeConfigOption：mode 非空时
    // 直接以 mode === 'range' 为准）。只认 option_type 会漏 —— 历史数据把区间项
    // 存成字符串 'quantity'，经接口 (int) 转换后到这里已经是 0，判不出区间型。
    if (String(item.option_mode || "") === RANGE_OPTION_MODE) {
      return true;
    }

    // 兜底仍是 option_type：兼容未下发 option_mode 的老数据。
    // 'quantity' 是历史字符串写法，Number('quantity') 是 NaN、落在集合外。
    const rawType = String(item.option_type ?? "")
      .trim()
      .toLowerCase();
    if (
      rawType === "quantity" ||
      QTY_OPTION_TYPES.includes(Number(item.option_type))
    ) {
      return true;
    }

    const minQ = Number(item.qty_minimum ?? -1);
    const maxQ = Number(item.qty_maximum ?? -1);
    // 有可见 sub 的项一定是离散选项（option_type=20 层级联动这类，值是 sub 的 ID）。
    // min===max 且没有 parameter 的兜底本来是给「父项范围缺失的存量区间项」用的，
    // 用在带 sub 的项上会把整组选项塌成一个数字输入框：选项与真实传参值一起丢。
    const hasVisibleSub = Array.isArray(item.sub)
      ? item.sub.some((subItem) => !subItem.hidden)
      : false;
    if (
      minQ >= 0 &&
      maxQ >= 0 &&
      minQ === maxQ &&
      !item.parameter &&
      !hasVisibleSub
    ) {
      return true;
    }

    const parameter = String(item.parameter || "").trim();
    return parameter !== "" && /^\d+$/.test(parameter);
  }

  function parseSubOptions(item) {
    // 可见 sub 是上游的真实选项清单：label 是选项原文，value 是真实传参值。
    // 只要有一个可见 sub 就必须用 sub —— 此前要求 >=2 才用，只有一个可见 sub 的
    // 项（如「美国数据中心【原生】」这类只差后缀的变体）整条回退到 parameter
    // 拼串，选项名后缀与真实传参值一起丢失，用户端只剩一个被拼串改写过的按钮。
    // parameter 只在完全没有 sub 时兜底（存量快照里的纯 parameter 配置项）。
    const subs = Array.isArray(item.sub)
      ? item.sub.filter((subItem) => !subItem.hidden)
      : [];
    if (subs.length >= 1) {
      // parameter（值|文案,值|文案）是真实传参值的第二来源：sub 缺 value 时按
      // 选项原文回查，避免把库里的自增 id 当参数提交给上游。
      const parameterValues = new Map(
        parseParamOptions(item.parameter).map((option) => [
          option.label,
          option.id,
        ]),
      );

      return subs.map((subItem) => {
        const version = String(
          subItem.version ||
            subItem.option_name ||
            subItem.option_name_first ||
            "",
        );
        // '^' 只拆多级链路，末尾段原样保留：【原生】/【非原生】这类后缀必须
        // 出现在按钮文字里，否则两个变体在用户端不可分辨。
        const label =
          lastLinkageSegment(version) ||
          String(subItem.option_name || "").trim() ||
          String(subItem.id);
        // value 优先级：value → parameter 映射 → option_name_first → id。
        // id 是本地选中标记，只在没有任何真实传参值时兜底。
        const value =
          String(
            subItem.value ||
              parameterValues.get(label) ||
              subItem.option_name_first ||
              subItem.id ||
              "",
          ).trim() || label;

        return {
          id: String(subItem.id),
          label,
          value,
        };
      });
    }

    return parseParamOptions(item.parameter);
  }

  function resolveTextContent(item) {
    const explicit = String(item.text_content || "").trim();
    if (explicit) {
      return explicit;
    }

    const subs = Array.isArray(item.sub)
      ? item.sub.filter((subItem) => !subItem.hidden)
      : [];
    if (subs.length === 1) {
      const only = String(subs[0].option_name || subs[0].label || "").trim();
      if (only) {
        return only;
      }
    }

    return String(item.description || "").trim();
  }

  function parseConfigItem(item) {
    const { key, label } = parseField(item);
    const isNum = isNumberField(item);
    const subOptions = parseSubOptions(item);
    const options = isNum ? [] : subOptions;
    const bounds = resolveNumberOptionBounds(item);
    const defaultNum = isNum
      ? bounds.hasExplicitMin
        ? bounds.min
        : Number(item.parameter) || 1
      : 0;

    return {
      key,
      label,
      hidden: item.hidden === 1,
      sortOrder: Number(item.sort_order || 0),
      isNumber: isNum,
      isTextNotice: String(item.option_mode || "") === TEXT_OPTION_MODE,
      textContent: resolveTextContent(item),
      defaultNum,
      min: isNum ? bounds.min : undefined,
      max: isNum ? bounds.max : undefined,
      unit: String(item.unit || item.suffix_text || "").trim(),
      options,
      subOptions,
      // 配置项联动（对齐魔方商品编辑的「配置项联动」）：
      // {field, values[]} = 仅当依赖项取值为 values 内时本项可选；null = 无联动
      dependsOn: normalizeDependsOn(item.depends_on),
    };
  }

  /**
   * 联动条件归一：结构不完整一律 null（无联动）。
   * 与后端 SiteProductDetailResource::trimConfigDependsOn 同口径。
   */
  function normalizeDependsOn(raw) {
    if (!raw || typeof raw !== "object") {
      return null;
    }
    const field = String(raw.field || "").trim();
    const values = Array.isArray(raw.values)
      ? raw.values.map((value) => String(value).trim()).filter(Boolean)
      : [];
    return field && values.length ? { field, values } : null;
  }

  // field 是上游传参键，会被复用到与规格无关的项上：虚拟主机与 CDN 的全部
  // 配置项（绑定域名数、WEB空间、带宽、流量、连接数…）field 都是 cpu。只看 key
  // 会把这些项误分到机器规格区，连 bandwidth/traffic 也进不了网络区，整组配置
  // 消失。名称必须同时命中；名称为空时没有第二判据，退回只看 key。
  function matchesConfigKeywords(cfg, keywords) {
    const hit = (text) =>
      keywords.some((keyword) =>
        String(text).toLowerCase().includes(keyword.toLowerCase()),
      );
    const label = String(cfg.label || "").trim();

    return hit(cfg.key) && (!label || hit(label));
  }

  function isMachine(cfg) {
    return matchesConfigKeywords(cfg, MACHINE_KEYS);
  }

  function isNetwork(cfg) {
    return matchesConfigKeywords(cfg, NETWORK_KEYS);
  }

  const allParsedConfigs = computed(() => {
    const raw = productDetail.value?.config_options || [];
    return raw
      .map(parseConfigItem)
      .filter(
        (cfg) =>
          cfg.key &&
          !cfg.hidden &&
          !OS_KEYS.includes(cfg.key) &&
          !REGION_FIELD_KEYS.includes(cfg.key),
      )
      .sort((left, right) => left.sortOrder - right.sortOrder);
  });

  // 提示型配置项（如「明确禁止」）不参与选配：单独收集为购买须知展示
  const noticeConfigs = computed(() =>
    allParsedConfigs.value.filter((cfg) => cfg.isTextNotice),
  );

  const machineConfigs = computed(() =>
    allParsedConfigs.value.filter((cfg) => !cfg.isTextNotice && isMachine(cfg)),
  );
  const networkConfigs = computed(() =>
    allParsedConfigs.value.filter(
      (cfg) => !cfg.isTextNotice && !isMachine(cfg) && isNetwork(cfg),
    ),
  );
  const otherConfigs = computed(() =>
    allParsedConfigs.value.filter(
      (cfg) => !cfg.isTextNotice && !isMachine(cfg) && !isNetwork(cfg),
    ),
  );

  const regionOptions = computed(() => {
    const raw = productDetail.value?.config_options || [];
    const items = raw.filter((configItem) => {
      const { key } = parseField(configItem);
      return REGION_FIELD_KEYS.includes(key);
    });

    if (!items.length) {
      return [];
    }

    // 合并「全部」区域类配置项，而不是只取第一条：同一供应商把「原生 / 非原生」
    // 这类变体同步成两个 area 配置项时，只取第一条会让另一组变体凭空消失。
    // 按提交值去重，防止同一选项在多条配置项里重复铺按钮。
    const seen = new Set();
    const options = [];
    for (const item of items) {
      const subOptions = parseSubOptions(item);
      const candidates = subOptions.length
        ? subOptions
        : parseParamOptions(item.parameter);

      for (const option of candidates) {
        const dedupeKey = String(
          option.value || option.id || option.label || "",
        );
        if (dedupeKey === "" || seen.has(dedupeKey)) {
          continue;
        }
        seen.add(dedupeKey);
        options.push(option);
      }
    }

    return options.map((option) => {
      const flag =
        Object.entries(REGION_FLAGS).find(([keyword]) =>
          option.label.includes(keyword),
        )?.[1] || "";
      return { ...option, flag };
    });
  });

  const regionConfigItem = computed(() => {
    const raw = productDetail.value?.config_options || [];
    const items = raw.filter((item) => {
      const { key } = parseField(item);
      return REGION_FIELD_KEYS.includes(key);
    });

    if (!items.length) {
      return null;
    }

    // 多个区域类配置项时，提交参数必须落在「拥有当前选中项」的那一条上，
    // 否则会把 A 组的选中值塞进 B 组的字段名。选不出就退回第一条。
    // 只读 configForm.region（选中值的兼容镜像），不读 regionValue ——
    // regionValue 又依赖本 computed 推出的 field key，读了就是循环依赖。
    const current = String(configForm.region || "").trim();
    if (current !== "" && items.length > 1) {
      const owner = items.find((item) => {
        const subs = parseSubOptions(item);
        const candidates = subs.length
          ? subs
          : parseParamOptions(item.parameter);
        return candidates.some(
          (option) => String(option.value || option.id || "") === current,
        );
      });
      if (owner) {
        return owner;
      }
    }

    return items[0];
  });
  const regionFieldKey = computed(
    () => parseField(regionConfigItem.value || {}).key || "region",
  );

  /**
   * 地区值的唯一读写入口。
   *
   * 各上游给地区字段起的 key 不同（region / area / node…）。此前列表式配置区按
   * configForm.region 读写、独立配置页按 configForm[regionFieldKey] 写，两边各存
   * 一份：用户点了地区，报价与提交仍拿默认地区，展示与实发不一致。
   * 现在统一读写 regionFieldKey，并把 region 当兼容镜像一起维护。
   */
  const regionValue = computed({
    get: () => {
      const key = regionFieldKey.value;
      const value = configForm[key];

      return value !== undefined && value !== null && value !== ""
        ? value
        : configForm.region || "";
    },
    set: (value) => {
      configForm[regionFieldKey.value] = value;
      configForm.region = value;
    },
  });

  const osConfig = computed(() => {
    const raw = productDetail.value?.config_options || [];
    return raw.find((item) => {
      const { key } = parseField(item);
      return OS_KEYS.includes(key) && item.hidden !== 1;
    });
  });
  const osFieldKey = computed(
    () => parseField(osConfig.value || {}).key || "os",
  );
  const osGroups = computed(() =>
    buildOsGroups(osConfig.value, { preferSub: true }),
  );
  const currentOsGroup = computed(() =>
    osGroups.value.find((group) => group.id === configForm.os_group),
  );
  const currentOsVersionLabel = computed(() => {
    const version = currentOsGroup.value?.versions?.find(
      (item) => item.id === configForm.os,
    );
    return version?.label || t("product.configurator.selected");
  });

  const pricingEntries = computed(() =>
    buildPricingEntries(productDetail.value),
  );
  const selectedMachineSpec = computed(() =>
    resolveMachineSpecPresentation(productDetail.value, {
      cpu: configForm.cpu,
      memory: configForm.memory,
    }),
  );

  const summaryItems = computed(() => {
    const items = [];

    const regionId = regionValue.value;
    if (regionId) {
      const region = regionOptions.value.find((item) => item.id === regionId);
      if (region) {
        items.push({
          key: "region",
          label: t("websiteProduct.summary.region"),
          value: region.label,
        });
      }
    }

    if (configForm.os) {
      const version = currentOsGroup.value?.versions?.find(
        (item) => item.id === configForm.os,
      );
      if (version) {
        items.push({
          key: "os",
          label: t("websiteProduct.summary.os"),
          value: version.label,
        });
      }
    }

    const cpuModelName = String(
      productDetail.value?.cpu_model_name || "",
    ).trim();
    if (cpuModelName) {
      items.push({
        key: "cpu_model_name",
        label: t("websiteProduct.summary.cpuModel"),
        value: cpuModelName,
      });
    }

    if (selectedMachineSpec.value.cpuText) {
      items.push({
        key: "cpu_spec",
        label: "CPU",
        value: selectedMachineSpec.value.cpuText,
      });
    }

    if (selectedMachineSpec.value.memoryText) {
      items.push({
        key: "memory_spec",
        label: t("websiteProduct.summary.memory"),
        value: selectedMachineSpec.value.memoryText,
      });
    }

    const allConfigs = [
      ...machineConfigs.value,
      ...networkConfigs.value,
      ...otherConfigs.value,
    ];
    for (const cfg of allConfigs) {
      if (isCpuConfigKey(cfg.key, cfg.label)) {
        continue;
      }

      if (cfg.key === "memory" || cfg.key === "ram") {
        continue;
      }

      if (cfg.isNumber) {
        const value = configForm[cfg.key + "_num"];
        if (shouldShowNumberConfigInSummary(cfg, value)) {
          items.push({
            key: cfg.key,
            label: cfg.label,
            value: formatConfigSummaryValue(cfg, value),
          });
        }
        continue;
      }

      const value = configForm[cfg.key];
      if (!value) {
        continue;
      }

      const option = cfg.options.find((item) => item.id === value);
      if (option) {
        items.push({ key: cfg.key, label: cfg.label, value: option.label });
      }
    }

    return items;
  });

  function selectOsGroup(os) {
    configForm.os_group = os.id;
    if (os.versions?.length) {
      configForm.os = os.versions[0].id;
    }
  }

  function formatConfigSummaryValue(cfg, value) {
    const text = String(value ?? "").trim();
    if (!text) {
      return "";
    }

    const key = String(cfg.key || "").toLowerCase();
    const unit = String(cfg.unit || "").trim();
    if (unit && Number.isFinite(Number(text))) {
      return `${text}${unit}`;
    }

    if (["system_disk_size", "data_disk_size"].includes(key)) {
      return `${text}G`;
    }

    if (["bw", "in_bw", "out_bw", "bandwidth"].includes(key)) {
      return `${text}Mbps`;
    }

    if (["flow_limit", "traffic"].includes(key)) {
      return `${text}G`;
    }

    if (["ip_num", "ipv6_num", "snap_num", "backup_num"].includes(key)) {
      return t("product.configurator.unitCount", { text });
    }

    return text;
  }

  function resetConfigForm() {
    Object.keys(configForm).forEach((key) => {
      delete configForm[key];
    });
  }

  function buildConfigPayload() {
    const payload = {};

    if (regionValue.value) {
      // 地区同样只能提交上游认的传参值：regionValue 里存的是选项 id（UI 选中标记），
      // 直接发出去等于把库里的自增 id 当地区参数，与其它配置项的约定相反。
      const selectedRegion = regionOptions.value.find(
        (option) => String(option.id) === String(regionValue.value),
      );
      payload[regionFieldKey.value] =
        selectedRegion && selectedRegion.value
          ? selectedRegion.value
          : regionValue.value;
    }

    if (configForm.os) {
      payload[osFieldKey.value] = configForm.os;
    }

    const allConfigs = [
      ...machineConfigs.value,
      ...networkConfigs.value,
      ...otherConfigs.value,
    ];
    for (const cfg of allConfigs) {
      if (cfg.isNumber) {
        const value = Number(
          configForm[cfg.key + "_num"] ?? cfg.defaultNum ?? 0,
        );
        if (Number.isFinite(value) && value > 0) {
          payload[cfg.key] = value;
        }
        continue;
      }

      // configForm[cfg.key] 存的是被选中项的 id —— 那是 UI 的选中标记，
      // 不是上游认的传参值。直接提交 id 等于把库里的自增 id 发给上游，
      // 与 parseSubOptions 里「优先用 value，避免把 id 提交给上游」的约定相反。
      // 这里按 id 回查选项并提交它的 value；查不到时才退回 id 本身
      // （parseParamOptions 兜底解析出的项没有 value，其 id 就是真实传参值）。
      const selectedId = configForm[cfg.key];
      if (
        selectedId === undefined ||
        selectedId === null ||
        selectedId === ""
      ) {
        continue;
      }

      const matched = cfg.options.find(
        (opt) => String(opt.id) === String(selectedId),
      );
      const submitValue =
        matched && matched.value !== undefined && matched.value !== ""
          ? matched.value
          : selectedId;

      payload[cfg.key] = submitValue;
    }

    return payload;
  }

  function initProductDefaults({
    selectedCycleRef,
    quantityRef,
    resetQuoteState,
  }) {
    resetConfigForm();

    if (pricingEntries.value.length) {
      // 默认不激活试用：试用是「先体验」入口而非默认购买选项，默认选中它会让
      // 合计区显示试用价、客户顺手点购买就下了试用单。选第一个常规周期
      // （月付等）；仅当商品只有试用周期时才回落到试用。
      const regularEntry = pricingEntries.value.find(
        (item) => item.cycle !== "ontrial",
      );
      selectedCycleRef.value = (regularEntry || pricingEntries.value[0]).cycle;
    }

    allParsedConfigs.value.forEach((cfg) => {
      // 提示型配置项（如「明确禁止」）只用于展示购买须知，
      // 写进configForm 会覆盖同 key 真实规格的默认值。
      if (cfg.isTextNotice) return;

      if (cfg.isNumber) {
        configForm[cfg.key + "_num"] = cfg.defaultNum;
      } else if (cfg.options.length) {
        configForm[cfg.key] = cfg.options[0].id;
      }
    });

    if (regionOptions.value.length) {
      regionValue.value = regionOptions.value[0].id;
    }

    if (osGroups.value.length) {
      selectOsGroup(osGroups.value[0]);
    }

    quantityRef.value = 1;
    resetQuoteState?.();
  }

  return {
    configForm,
    osConfig,
    regionFieldKey,
    regionValue,
    regionOptions,
    osGroups,
    currentOsGroup,
    currentOsVersionLabel,
    selectedMachineSpec,
    summaryItems,
    noticeConfigs,
    machineConfigs,
    networkConfigs,
    otherConfigs,
    pricingEntries,
    selectOsGroup,
    resetConfigForm,
    buildConfigPayload,
    initProductDefaults,
  };
}
