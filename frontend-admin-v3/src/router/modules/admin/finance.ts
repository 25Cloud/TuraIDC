import type { RouteRecordRaw } from 'vue-router';

export const financeRoutes: RouteRecordRaw[] = [
  {
    path: 'orders',
    name: 'AdminOrdersRedirect',
    redirect: '/admin/finance/invoices',
    meta: {
      title: {
        zh_CN: '旧订单入口',
        zh_TW: '舊訂單入口',
        en_US: 'Orders Redirect',
      },
      permission: 'invoice.list',
      hidden: true,
    },
  },
  {
    path: 'finance/orders',
    name: 'AdminFinanceOrders',
    component: () => import('@/pages/finance/orders/index.vue'),
    meta: {
      title: {
        zh_CN: '全部订单',
        zh_TW: '全部訂單',
        en_US: 'All Orders',
      },
      permission: 'order.list',
      keepAlive: false,
      orderTab: 'all',
    },
  },
  {
    path: 'finance/orders/normal',
    name: 'AdminFinanceNormalOrders',
    component: () => import('@/pages/finance/orders/index.vue'),
    meta: {
      title: {
        zh_CN: '普通订单',
        zh_TW: '普通訂單',
        en_US: 'Normal Orders',
      },
      permission: 'order.list',
      keepAlive: false,
      orderTab: 'orders',
    },
  },
  {
    path: 'finance/orders/renewals',
    name: 'AdminFinanceRenewalOrders',
    component: () => import('@/pages/finance/orders/index.vue'),
    meta: {
      title: {
        zh_CN: '续费订单',
        zh_TW: '續費訂單',
        en_US: 'Renewals',
      },
      permission: 'order.list',
      keepAlive: false,
      orderTab: 'renewals',
    },
  },
  {
    path: 'finance/orders/upgrades',
    name: 'AdminFinanceUpgradeOrders',
    component: () => import('@/pages/finance/orders/index.vue'),
    meta: {
      title: {
        zh_CN: '附加配置',
        zh_TW: '附加配置',
        en_US: 'Upgrades',
      },
      permission: 'order.list',
      keepAlive: false,
      orderTab: 'upgrade',
    },
  },
  {
    path: 'orders/create',
    name: 'AdminOrderCreate',
    component: () => import('@/pages/orders/create/index.vue'),
    meta: {
      title: {
        zh_CN: '代客下单',
        zh_TW: '代客下單',
        en_US: 'Place Order',
      },
      permission: 'order.manage',
    },
  },
  {
    path: 'finance/orders/:id',
    name: 'AdminFinanceOrderDetail',
    component: () => import('@/pages/finance/orders/detail/index.vue'),
    meta: {
      title: {
        zh_CN: '订单详情',
        zh_TW: '訂單詳情',
        en_US: 'Order Detail',
      },
      permission: 'order.detail',
      hidden: true,
    },
  },
  {
    path: 'finance/invoices',
    name: 'AdminFinanceInvoices',
    component: () => import('@/pages/finance/invoices/index.vue'),
    meta: {
      title: {
        zh_CN: '账单管理',
        zh_TW: '賬單管理',
        en_US: 'Invoices',
      },
      permission: 'invoice.list',
    },
  },
  {
    // 开票管理（税务发票）：与上面的「账单管理」是两件事。
    // 权限用 invoice.manage：开具会产生税务票据，比查看敏感。
    path: 'finance/tax-invoices',
    name: 'AdminFinanceTaxInvoices',
    component: () => import('@/pages/finance/tax-invoices/index.vue'),
    meta: {
      title: {
        zh_CN: '开票管理',
        zh_TW: '開票管理',
        en_US: 'Tax Invoices',
      },
      permission: 'invoice.manage',
    },
  },
  {
    path: 'finance/recharges',
    name: 'AdminFinanceRecharges',
    component: () => import('@/pages/finance/recharges/index.vue'),
    meta: {
      title: {
        zh_CN: '充值管理',
        zh_TW: '充值管理',
        en_US: 'Recharges',
      },
      permission: 'invoice.list',
      keepAlive: false,
    },
  },
  {
    path: 'finance/new-customers',
    name: 'AdminFinanceNewCustomers',
    component: () => import('@/pages/finance/new-customers/index.vue'),
    meta: {
      title: {
        zh_CN: '新客户',
        zh_TW: '新客戶',
        en_US: 'New Customers',
      },
      permission: 'finance.report',
      hidden: true,
    },
  },
  {
    path: 'finance/ledger',
    name: 'AdminFinanceLedger',
    component: () => import('@/pages/finance/ledger/index.vue'),
    meta: {
      title: {
        zh_CN: '资金流水',
        zh_TW: '資金流水',
        en_US: 'Ledger',
      },
      permission: 'invoice.list',
      keepAlive: false,
    },
  },
  {
    path: 'finance/payment-reconciliation',
    name: 'AdminFinancePaymentReconciliation',
    component: () => import('@/pages/finance/payment-reconciliation/index.vue'),
    meta: {
      title: {
        zh_CN: '渠道对账',
        zh_TW: '渠道對帳',
        en_US: 'Payment Reconciliation',
      },
      permission: 'invoice.list',
      keepAlive: false,
    },
  },
  {
    path: 'finance/annual-revenue',
    name: 'AdminFinanceAnnualRevenue',
    component: () => import('@/pages/finance/reports/index.vue'),
    meta: {
      reportTab: 'annual-revenue',
      title: {
        zh_CN: '年度收入',
        zh_TW: '年度收入',
        en_US: 'Annual Revenue',
      },
      permission: 'finance.report',
      keepAlive: false,
    },
  },
  {
    path: 'finance/revenue-ranking',
    name: 'AdminFinanceRevenueRanking',
    component: () => import('@/pages/finance/reports/index.vue'),
    meta: {
      reportTab: 'revenue-ranking',
      title: {
        zh_CN: '收入排名',
        zh_TW: '收入排名',
        en_US: 'Revenue Ranking',
      },
      permission: 'finance.report',
      keepAlive: false,
    },
  },
  {
    path: 'finance/product-income',
    name: 'AdminFinanceProductIncome',
    component: () => import('@/pages/finance/reports/index.vue'),
    meta: {
      reportTab: 'product-income',
      title: {
        zh_CN: '产品收入',
        zh_TW: '產品收入',
        en_US: 'Product Income',
      },
      permission: 'finance.report',
    },
  },
  {
    path: 'finance/renewals',
    name: 'AdminFinanceRenewals',
    redirect: '/admin/finance/orders/renewals',
    meta: {
      title: {
        zh_CN: '续费订单',
        zh_TW: '續費訂單',
        en_US: 'Renewals',
      },
      permission: 'invoice.list',
      hidden: true,
    },
  },
  {
    path: 'finance/upgrades',
    name: 'AdminFinanceUpgrades',
    redirect: '/admin/finance/orders/upgrades',
    meta: {
      title: {
        zh_CN: '附加配置订单',
        zh_TW: '附加配置訂單',
        en_US: 'Upgrades',
      },
      permission: 'invoice.list',
      hidden: true,
    },
  },
  {
    path: 'services',
    name: 'AdminServices',
    component: () => import('@/pages/services/index.vue'),
    meta: {
      title: {
        zh_CN: '实例列表',
        zh_TW: '實例列表',
        en_US: 'Instances',
      },
      permission: 'product.list',
    },
  },
  {
    path: 'services/:id',
    name: 'AdminServiceDetail',
    component: () => import('@/pages/services/detail/index.vue'),
    meta: {
      title: {
        zh_CN: '实例管理',
        zh_TW: '例項管理',
        en_US: 'Instance Detail',
      },
      permission: 'product.list',
      hidden: true,
    },
  },
];
