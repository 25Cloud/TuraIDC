<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Services\Finance\CurrencyService;
use Illuminate\Http\JsonResponse;

/**
 * 用户端可选币种。
 *
 * 公开接口：前台在未登录时也要能切换展示币种（商品列表页）。
 * 只暴露币种代码、名称、符号与小数位，不含汇率明细——
 * 汇率是内部结算依据，前端只需要「按该币种展示什么金额」。
 */
class CurrencyController extends Controller
{
    public function __construct(
        private readonly CurrencyService $service,
    ) {}

    /**
     * 可选币种列表。
     */
    public function enabled(): JsonResponse
    {
        return $this->success([
            'multi_currency' => $this->service->isMultiCurrencyEnabled(),
            'base_code' => $this->service->baseCode(),
            'list' => $this->service->enabledCurrencies(),
        ]);
    }
}
