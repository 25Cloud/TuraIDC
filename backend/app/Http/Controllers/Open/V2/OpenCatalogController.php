<?php

declare(strict_types=1);

namespace App\Http\Controllers\Open\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Open\V2\OpenBatchQuotesRequest;
use App\Http\Requests\Open\V2\OpenProductBatchOptionsRequest;
use App\Http\Requests\Open\V2\OpenReferencePricesRequest;
use App\Services\OpenApi\OpenCatalogService;
use Illuminate\Http\JsonResponse;

/**
 * 开放接口商品目录只读端点：批量选购选项、参考价、逐商品批量报价。
 */
final class OpenCatalogController extends Controller
{
    public function __construct(private readonly OpenCatalogService $catalog) {}

    public function batchPurchaseOptions(OpenProductBatchOptionsRequest $request): JsonResponse
    {
        return $this->success($this->catalog->batchPurchaseOptions((string) $request->validated('product_ids')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function referencePrices(OpenReferencePricesRequest $request): JsonResponse
    {
        return $this->success(
            $this->catalog->referencePrices($request->user(), (string) $request->validated('product_ids'))
        )->header('Cache-Control', 'private, no-store');
    }

    public function batchQuotes(OpenBatchQuotesRequest $request): JsonResponse
    {
        $user = $request->attributes->get('api_key_user');
        $data = $request->validated();

        return $this->success($this->catalog->batchQuotes($user, $data, [
            'request_id' => 'open:'.$request->attributes->get('api_key')->key_prefix,
            'ip_address' => (string) $request->ip(),
        ]))->header('Cache-Control', 'private, no-store');
    }
}
