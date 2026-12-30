<?php

declare(strict_types=1);

namespace App\Http\Controllers\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ZjmfUpstream\LocalProxyLifecycleRequest;
use App\Http\Requests\ZjmfUpstream\LocalProxyNatRequest;
use App\Http\Requests\ZjmfUpstream\LocalProxyPurchaseRequest;
use App\Http\Requests\ZjmfUpstream\LocalProxyRenewRequest;
use App\Http\Requests\ZjmfUpstream\LocalProxyVpcRequest;
use App\Http\Requests\ZjmfUpstream\V10AuthRequest;
use App\Models\User;
use App\Services\ZjmfUpstream\LocalProxyAccess;
use App\Services\ZjmfUpstream\LocalProxyCatalog;
use App\Services\ZjmfUpstream\LocalProxyDiskService;
use App\Services\ZjmfUpstream\LocalProxyHostService;
use App\Services\ZjmfUpstream\LocalProxyLifecycleService;
use App\Services\ZjmfUpstream\LocalProxyMetricsService;
use App\Services\ZjmfUpstream\LocalProxyNatService;
use App\Services\ZjmfUpstream\LocalProxyPowerService;
use App\Services\ZjmfUpstream\LocalProxyPurchaseService;
use App\Services\ZjmfUpstream\LocalProxyRenewalService;
use App\Services\ZjmfUpstream\LocalProxyRescueService;
use App\Services\ZjmfUpstream\LocalProxySystemService;
use App\Services\ZjmfUpstream\LocalProxyVncService;
use App\Services\ZjmfUpstream\LocalProxyVpcService;
use App\Services\ZjmfUpstream\ZjmfUpstreamService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 财务直连 mf_cloud 的本地代理入口：目录/新购/续费、生命周期、电源与只读资源。 */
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

    public function createNetwork(LocalProxyVpcRequest $request, int $id, LocalProxyVpcService $vpcs): JsonResponse
    {
        return $this->localResult($vpcs->create(
            $this->upstreamUser($request), $this->authorizedProducts($request), $id, $request->validated(),
        ));
    }

    public function purchase(LocalProxyPurchaseRequest $request, LocalProxyPurchaseService $service, string $action): JsonResponse
    {
        if ($request->isRenewalPayment()) {
            return $this->respond(app(LocalProxyRenewalService::class)->pay(
                $this->upstreamUser($request),
                (int) $request->validated('invoiceid'),
            ));
        }

        return $this->localResult($service->purchase(
            $this->upstreamUser($request),
            $this->authorizedProducts($request),
            $action,
            $request->validated(),
            (string) $request->ip(),
        ));
    }

    public function host(Request $request, LocalProxyAccess $access, LocalProxyHostService $hosts): JsonResponse
    {
        $action = (string) $request->route('action');
        if ($action !== 'status') {
            $access->assertEnabled();
        }
        $id = $action === 'header' ? $request->query('host_id') : $request->route('id');

        return $this->respond($hosts->read($access->host($this->upstreamUser($request), $this->hostId($id)), $action));
    }

    public function renew(LocalProxyRenewRequest $request, LocalProxyRenewalService $service): JsonResponse
    {
        return $this->respond($service->renew($this->upstreamUser($request), $request->validated()));
    }

    public function lifecycle(LocalProxyLifecycleRequest $request, LocalProxyLifecycleService $service): JsonResponse
    {
        $action = (string) $request->route('action');
        $id = $action === 'cancel' ? $request->validated('id') : $request->route('id');

        return $this->respond($service->execute(
            $this->upstreamUser($request),
            $this->hostId($id),
            $action,
            $request->validated(),
        ));
    }

    public function power(Request $request, LocalProxyPowerService $service): JsonResponse
    {
        return $this->respond($service->execute(
            $this->upstreamUser($request),
            $this->hostId($request->route('id')),
            (string) $request->route('action'),
            $request->post('_idempotency_key'),
        ));
    }

    public function control(Request $request): JsonResponse
    {
        $id = $this->hostId($request->route('id'));
        $action = (string) $request->route('action');
        $service = match ($action) {
            'vnc' => app(LocalProxyVncService::class),
            'reinstall', 'reset_password' => app(LocalProxySystemService::class),
            'rescue', 'rescue_exit' => app(LocalProxyRescueService::class),
            default => throw new BusinessException('不支持的主机操作'),
        };

        // 凭据和操作参数只接受原生 POST 请求体，地址栏中的值不能补齐表单。
        return $this->respond($service->execute($this->upstreamUser($request), $id, $action, $request->post()));
    }

    public function resource(
        Request $request,
        LocalProxyAccess $access,
        LocalProxyDiskService $disk,
        LocalProxyMetricsService $metrics,
    ): JsonResponse {
        $access->assertEnabled();
        $action = (string) ($request->route('action') ?: 'disk');
        $host = $access->host($this->upstreamUser($request), $this->hostId($request->route('id')));

        return $this->respond($action === 'disk'
            ? $disk->read($host)
            : $metrics->read($host, $action, $request->query()));
    }

    public function nat(LocalProxyNatRequest $request, LocalProxyAccess $access, LocalProxyNatService $service): JsonResponse
    {
        return $this->respond($service->execute(
            $this->upstreamUser($request),
            $this->hostId($request->route('id')),
            $request->method(),
            $request->validated(),
            $request->input('_idempotency_key'),
        ));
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

    private function hostId(mixed $id): int
    {
        if ((! is_string($id) && ! is_int($id)) || (int) $id < 1 || (string) (int) $id !== (string) $id) {
            throw new BusinessException('主机编号无效');
        }

        return (int) $id;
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
