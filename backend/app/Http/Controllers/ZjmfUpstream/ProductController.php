<?php

declare(strict_types=1);

namespace App\Http\Controllers\ZjmfUpstream;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\ZjmfUpstream\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 上游商品接口（被魔方财务对接）。
 *
 * 协议约束：所有响应固定 HTTP 200，业务状态放 body.status。
 * 魔方财务 GET 用 query string 传参（http_build_query）。
 */
class ProductController extends Controller
{
    public function __construct(
        private readonly ProductService $products,
    ) {}

    public function all(): JsonResponse
    {
        return response()->json([
            'status' => 200,
            'msg' => '请求成功',
            'data' => $this->products->all(),
        ], 200);
    }

    public function proInfo(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 200,
            'msg' => '请求成功',
            'data' => $this->products->infos($this->pidsFromRequest($request)),
        ], 200);
    }

    public function proDetail(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 200,
            'msg' => '请求成功',
            'data' => $this->products->details($this->pidsFromRequest($request)),
        ], 200);
    }

    /**
     * GET /api/product/{id}：魔方财务 3.8.0 导入上游商品时探测单商品能力
     * （ZjmfFinanceApiController::inspectFinanceLocalProxyProducts）。上游未实现
     * 本地代理模式：data 里不携带 is_local_proxy，下游即按 legacy 通道导入。
     */
    public function legacyDetail(Request $request): JsonResponse
    {
        $product = Product::query()->find((int) $request->route('id', 0));

        if (! $product instanceof Product || (int) $product->status !== 1) {
            return response()->json(['status' => 400, 'msg' => '商品不存在或已下架'], 200);
        }

        return response()->json([
            'status' => 200,
            'msg' => '请求成功',
            'data' => [
                'id' => (int) $product->id,
                'name' => (string) ($product->custom_display_name ?? ''),
                'module' => '',
                'is_local_proxy' => 0,
                'allowed_proxy_modes' => [],
                'proxy_mode' => '',
            ],
        ], 200);
    }

    public function config(Request $request): JsonResponse
    {
        $result = $this->products->config((int) $request->query('pid', 0));

        return response()->json($result, 200);
    }

    public function trialLimit(Request $request): JsonResponse
    {
        $result = $this->products->trialLimit((int) $request->query('pid', 0));

        return response()->json($result, 200);
    }

    /**
     * cart/stock_control：魔方财务下游结算前的上游库存检查。
     */
    public function stockControl(Request $request): JsonResponse
    {
        $result = $this->products->stockControl((int) $request->query('pid', 0));

        return response()->json($result, 200);
    }

    /**
     * pids 兼容单值与数组两种传参（魔方财务 http_build_query 数组形式）。
     *
     * @return list<int>
     */
    private function pidsFromRequest(Request $request): array
    {
        $pids = (array) $request->query('pids', []);

        return array_values(array_filter(
            array_map('intval', $pids),
            static fn (int $pid): bool => $pid > 0
        ));
    }
}
