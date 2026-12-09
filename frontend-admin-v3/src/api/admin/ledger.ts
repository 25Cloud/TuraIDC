import { request } from '@/utils/request';

import type {
  AnnualRevenueSummary,
  FinanceLedgerListParams,
  FinanceLedgerRecord,
  FinanceLedgerSummary,
  ProductIncomeSummary,
  RevenueRanking,
} from './types';

export const ledgerApi = {
  list: (params: FinanceLedgerListParams) =>
    request.get<{ list?: FinanceLedgerRecord[]; total?: number; page?: number; page_size?: number }>({
      url: '/v2/admin/finance/ledger',
      params,
    }),
  summary: (params: FinanceLedgerListParams) =>
    request.get<FinanceLedgerSummary>({
      url: '/v2/admin/finance/ledger/summary',
      params,
    }),
  detail: (id: number | string) => request.get<FinanceLedgerRecord>({ url: `/v2/admin/finance/ledger/${id}` }),
};

export const productIncomeApi = {
  summary: (params: { start_date: string; end_date: string }) =>
    request.get<ProductIncomeSummary>({ url: '/v2/admin/finance/product-income-summary', params }),
};

export const annualRevenueApi = {
  summary: (params: { year?: number }) =>
    request.get<AnnualRevenueSummary>({ url: '/v2/admin/finance/annual-revenue-summary', params }),
};

export const revenueRankingApi = {
  list: (params: { month?: string; start_date?: string; end_date?: string; limit?: number }) =>
    request.get<RevenueRanking>({ url: '/v2/admin/finance/revenue-ranking', params }),
};
