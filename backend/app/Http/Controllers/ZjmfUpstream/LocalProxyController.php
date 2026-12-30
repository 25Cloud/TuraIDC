<?php

declare(strict_types=1);

namespace App\Http\Controllers\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ZjmfUpstream\V10AuthRequest;
use App\Models\User;
use App\Services\ZjmfUpstream\LocalProxyCatalog;
use App\Services\ZjmfUpstream\LocalProxyVpcService;
use App\Services\ZjmfUpstream\ZjmfUpstreamService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 财务直连 mf_cloud 的本地代理入口：只读商品目录、成本与空网络查询切片。 */
final class LocalProxyController extends Controller
{
    public function login(V10AuthRequest $request, ZjmfUpstreamService $service): JsonResponse
    {
        return $this->respond($service->login(
            $request->validated('username'),
            $request->validated('password'),
            (string) $request->ip(),
            protocol: 'local',
        ));
    }

    public function probe(): JsonResponse
    {
        // testLink 只检查业务状态。探测不创建、读取或清空任何购物车。
        return $this->localResult([]);
    }

    public function listing(Request $request, LocalProxyCatalog $catalog): JsonResponse
    {
        return $this->localResult($catalog->listing($this->upstreamUser($request), $this->authorizedProducts($request)));
    }

    public function credit(Request $request): JsonResponse
    {
        // 财务供应商列表直接读取 data.credit 和 data.currency.prefix。
        return $this->localResult([
            'credit' => Money::format($this->upstreamUser($request)->balance),
            'currency' => ['code' => 'CNY', 'prefix' => '¥', 'suffix' => ''],
        ]);
    }

    public function configuration(Request $request, LocalProxyCatalog $catalog): JsonResponse
    {
        $id = filter_var($request->query('pid'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $this->productResult($catalog->configuration(
            $this->upstreamUser($request),
            $this->authorizedProducts($request),
            $id ?: 0
        ));
    }

    public function show(Request $request, int $id, LocalProxyCatalog $catalog): JsonResponse
    {
        return $this->productResult($catalog->detail(
            $this->upstreamUser($request),
            $this->authorizedProducts($request),
            $id
        ));
    }

    public function networks(Request $request, int $id, LocalProxyVpcService $vpcs): JsonResponse
    {
        $area = filter_var($request->query('data_center_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $area || ! $vpcs->available($this->upstreamUser($request), $this->authorizedProducts($request), $id, $area)) {
            return $this->productResult(null);
        }

        // 新购只支持自动分配，不能把上游代理名下的已有网络共享给不同买家。
        return $this->localResult(['list' => [], 'count' => 0]);
    }

    private function upstreamUser(Request $request): User
    {
        $user = $request->attributes->get('zjmf_upstream_user');
        if (! $user instanceof User) {
            throw new BusinessException('对接账号不可用');
        }

        return $user;
    }

    /** @return list<int> */
    private function authorizedProducts(Request $request): array
    {
        $ids = $request->attributes->get('zjmf_local_products');
        if (! is_array($ids)) {
            return [];
        }
        $valid = [];
        foreach ($ids as $id) {
            if (is_int($id) && $id > 0) {
                $valid[$id] = $id;
            }
        }

        return array_values($valid);
    }

    private function productResult(?array $data): JsonResponse
    {
        return $data === null
            ? $this->respond(['status' => 400, 'msg' => '商品不可用'])
            : $this->localResult($data);
    }

    private function localResult(array $data): JsonResponse
    {
        return $this->respond(['status' => 200, 'msg' => '请求成功', 'data' => $data]);
    }

    private function respond(array $body): JsonResponse
    {
        return response()->json($body, 200, ['Cache-Control' => 'private, no-store']);
    }
}
