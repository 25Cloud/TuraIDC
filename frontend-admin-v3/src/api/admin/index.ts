import { agentDiscountApi } from './agentDiscount';
import { autoRefundApi } from './autoRefund';
import { contentApi, mediaApi, siteHeroApi } from './content';
import { couponCampaignsApi, couponsApi } from './coupon';
import { dashboardApi } from './dashboard';
import { databaseApi } from './database';
import { financeMenuApi, invoiceApi, orderApi } from './finance';
import { annualRevenueApi, ledgerApi, productIncomeApi, revenueRankingApi } from './ledger';
import { logsApi } from './logs';
import { memberLevelsApi } from './memberLevel';
import { openApiApi } from './openApi';
import { adminOrderApi } from './order';
import { pluginsApi } from './plugins';
import { referralApi } from './referral';
import { schedulesApi, settingsApi } from './settings';
import { cpuModelCatalogApi, instanceSpecCatalogApi } from './spec';
import { ticketsApi } from './ticket';
import { verificationsApi } from './verification';

// Shared admin API types.
export * from './types';

// Combine all domain APIs into a single adminApi object (matching original structure)
export const adminApi = {
  // Dashboard
  dashboardStats: dashboardApi.stats,
  dashboardRecentInvoices: dashboardApi.recentInvoices,
  dashboardMonthlyRevenue: dashboardApi.monthlyRevenue,

  // Invoices
  invoices: invoiceApi,

  // Orders
  orders: orderApi,

  // 代客下单（报价 + 建单）
  adminOrders: adminOrderApi,

  // Finance Menu
  financeMenu: financeMenuApi,

  // Finance Ledger（资金流水台账，管理端此前无入口）
  ledger: ledgerApi,

  // Product Income（产品收入报表）
  productIncome: productIncomeApi,

  // Annual Revenue（年度收入统计）
  annualRevenue: annualRevenueApi,

  // Revenue Ranking（收入排名）
  revenueRanking: revenueRankingApi,

  // Auto Refund（插件 addons/auto_refund，插件未启用时接口整体 404）
  autoRefund: autoRefundApi,

  // Settings
  settings: settingsApi,

  // Database
  database: databaseApi,

  // Logs
  logs: logsApi,

  // Schedules
  schedules: schedulesApi,

  // Member Levels
  memberLevels: memberLevelsApi,

  // Agent Discounts
  agentDiscount: agentDiscountApi,

  // Content
  content: contentApi,

  // Media
  media: mediaApi,

  // Site Hero
  siteHero: siteHeroApi,

  // Instance Spec Catalog
  instanceSpecCatalog: instanceSpecCatalogApi,

  // CPU Model Catalog
  cpuModelCatalog: cpuModelCatalogApi,

  // Coupons
  coupons: couponsApi,

  // Coupon Campaigns
  couponCampaigns: couponCampaignsApi,

  // Referral
  referral: referralApi,

  // Tickets
  tickets: ticketsApi,

  // Verifications
  verifications: verificationsApi,

  // Integration Plugins
  plugins: pluginsApi,

  // Open API
  openApi: openApiApi,
};
