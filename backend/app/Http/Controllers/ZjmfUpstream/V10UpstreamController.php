<?php

declare(strict_types=1);

namespace App\Http\Controllers\ZjmfUpstream;

use App\Http\Controllers\Controller;
use App\Http\Requests\ZjmfUpstream\V10AuthRequest;
use App\Http\Requests\ZjmfUpstream\V10CloudQuoteRequest;
use App\Http\Requests\ZjmfUpstream\V10PurchaseRequest;
use App\Services\ZjmfUpstream\V10CatalogService;
use App\Services\ZjmfUpstream\V10CloudOptions;
use App\Services\ZjmfUpstream\V10CloudPurchaseService;
use App\Services\ZjmfUpstream\V10CloudQuoteService;
use App\Services\ZjmfUpstream\ZjmfUpstreamService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 魔方财务选择 V10 供应商时，按 V10.7.2 的字段层级返回结果。 */
class V10UpstreamController extends Controller
{
    public function __construct(private readonly V10CatalogService $catalog) {}

    public function auth(V10AuthRequest $request, ZjmfUpstreamService $service): JsonResponse
    {
        return $this->respond($service->login(
            $request->validated('username'),
            $request->validated('password'),
            (string) $request->ip(),
            protocol: 'v10',
        ));
    }

    public function account(Request $request): JsonResponse
    {
        // 财务只需可用现金余额和币种前缀，不能透传用户资料或授信额度。
        $user = $request->attributes->get('zjmf_upstream_user');

        return $this->v10Result(['account' => [
            'credit' => Money::format($user->balance),
            'currency_prefix' => '¥',
        ]]);
    }

    public function products(): JsonResponse
    {
        return $this->v10Result($this->catalog->nativeListing());
    }

    public function groups(): JsonResponse
    {
        return $this->v10Result($this->catalog->nativeGroups());
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $basis = $request->query('price_basis', 'agent');
        if (! in_array($basis, ['standard', 'agent'], true)) {
            return $this->respond(['status' => 400, 'msg' => '价格类型无效']);
        }

        // 本地代理必须导入完整的 mf_cloud 配置快照，不能把接口代理的空选配当成同步成功。
        if ($request->query('mode') === 'sync') {
            return $this->respond(['status' => 400, 'msg' => '暂不支持本地代理，请选择接口代理']);
        }

        $user = $basis === 'agent' ? $request->attributes->get('zjmf_upstream_user') : null;
        $data = $this->catalog->nativeDetail($id, $user);

        return $data === null
            ? $this->respond(['status' => 400, 'msg' => '商品不可用'])
            : $this->v10Result($data);
    }

    public function orderPage(Request $request, int $id): JsonResponse
    {
        return $this->v10Result($this->catalog->cloud($id)->orderPage($request->query('scene') === 'recommend'));
    }

    public function images(int $id): JsonResponse
    {
        return $this->v10Result($this->catalog->cloud($id)->images());
    }

    public function line(Request $request, int $id, int $lineId): JsonResponse
    {
        // 3.7.6 的线路代理在路径和查询串重复传本地商品号。原版按 line_id 查询。
        $productId = V10CloudOptions::productIdForLine($lineId);
        if ($id !== $productId && ($request->query('product_id') !== (string) $id || $request->query('line_id') !== (string) $lineId)) {
            return $this->respond(['status' => 400, 'msg' => '商品线路不可用']);
        }

        return $this->v10Result($this->catalog->cloud($productId)->line($lineId));
    }

    public function centers(int $id): JsonResponse
    {
        return $this->v10Result($this->catalog->cloud($id)->centers());
    }

    public function networks(Request $request, int $id): JsonResponse
    {
        $area = $request->filled('data_center_id') ? $request->integer('data_center_id') : null;

        return $this->v10Result($this->catalog->cloud($id)->vpcNetworks($area));
    }

    public function fields(int $id): JsonResponse
    {
        $this->catalog->cloud($id);

        return $this->v10Result(['data' => []]);
    }

    public function durations(V10CloudQuoteRequest $request, int $id, V10CloudQuoteService $quotes): JsonResponse
    {
        return $this->v10Result($quotes->durations($this->catalog->cloud($id), $request->user(), $request->validated()));
    }

    public function quote(V10CloudQuoteRequest $request, int $id, V10CloudQuoteService $quotes): JsonResponse
    {
        return $this->v10Result($quotes->quote($this->catalog->cloud($id), $request->user(), $request->validated()));
    }

    public function checkCart(V10CloudQuoteRequest $request, V10CloudPurchaseService $purchases): JsonResponse
    {
        // 原版开通只发这四个字段。页面试算的活动、价格口径等字段不得写入开通购物车。
        $trial = $request->query->count() > 0
            || array_diff(array_keys($request->all()), ['product_id', 'qty', 'config_options', 'self_defined_field']) !== [];

        return $this->respond($purchases->add(
            $request->user(), $this->session($request), $request->validated(), $trial
        ));
    }

    public function clearCart(V10PurchaseRequest $request, V10CloudPurchaseService $purchases): JsonResponse
    {
        return $this->respond($purchases->clear($request->user(), $this->session($request), $request->validated()));
    }

    public function settle(V10PurchaseRequest $request, V10CloudPurchaseService $purchases): JsonResponse
    {
        return $this->respond($purchases->settle($request->user(), $this->session($request), $request->validated(), (string) $request->ip()));
    }

    public function pay(V10PurchaseRequest $request, V10CloudPurchaseService $purchases): JsonResponse
    {
        return $this->respond($purchases->pay($request->user(), $this->session($request), $request->integer('id')));
    }

    private function session(Request $request): string
    {
        return (string) $request->attributes->get('zjmf_v10_purchase_session');
    }

    private function v10Result(array $data): JsonResponse
    {
        return $this->respond(['status' => 200, 'msg' => '请求成功', 'data' => $data]);
    }

    private function respond(array $body): JsonResponse
    {
        return response()->json($body, 200, ['Cache-Control' => 'private, no-store']);
    }
}
