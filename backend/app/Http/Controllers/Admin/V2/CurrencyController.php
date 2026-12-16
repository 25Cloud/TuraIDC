<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Services\Finance\CurrencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端币种与汇率管理。
 *
 * 权限用 settings.manage：改本位币会影响全站定价口径，
 * 改汇率会影响所有新账单的结算金额，属高风险操作。
 */
class CurrencyController extends Controller
{
    public function __construct(
        private readonly CurrencyService $service,
    ) {}

    /**
     * 币种与汇率总览。
     */
    public function index(): JsonResponse
    {
        return $this->success([
            'config' => $this->service->config(),
            'currencies' => Currency::query()->orderByDesc('is_base')->orderBy('sort_order')->get()
                ->map(static fn (Currency $item): array => [
                    'id' => (int) $item->id,
                    'code' => (string) $item->code,
                    'name' => (string) $item->name,
                    'symbol' => (string) $item->symbol,
                    'decimals' => (int) $item->decimals,
                    'is_base' => (bool) $item->is_base,
                    'enabled' => (bool) $item->enabled,
                    'sort_order' => (int) $item->sort_order,
                ])->all(),
            'rates' => $this->service->rateOverview(),
        ]);
    }

    /**
     * 保存配置（本位币、接口、密钥、自动同步）。
     */
    public function saveConfig(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'base_code' => ['sometimes', 'string', 'size:3'],
            'provider' => ['sometimes', 'string', 'max:50'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:200'],
            'auto_sync' => ['sometimes', 'boolean'],
        ], [
            'base_code.size' => '币种代码必须是 3 位字母',
        ]);

        $this->service->saveConfig($validated);

        return $this->success($this->service->config(), '币种配置已保存');
    }

    /**
     * 新增或更新币种。
     */
    public function saveCurrency(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'code' => ['required', 'string', 'size:3'],
            'name' => ['required', 'string', 'max:50'],
            'symbol' => ['nullable', 'string', 'max:10'],
            'decimals' => ['sometimes', 'integer', 'min:0', 'max:4'],
            'enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ], [
            'code.required' => '请填写币种代码',
            'code.size' => '币种代码必须是 3 位字母',
            'name.required' => '请填写币种名称',
        ]);

        $id = (int) ($validated['id'] ?? 0);
        $record = $id > 0 ? Currency::query()->find($id) : new Currency;

        if (! $record instanceof Currency) {
            return $this->error(40400, '币种不存在');
        }

        $code = strtoupper(trim((string) $validated['code']));

        // 本位币不可被改代码或停用：全站定价与历史账单都依赖它
        if ($record->exists && $record->is_base) {
            if ($code !== (string) $record->code) {
                return $this->error(42200, '本位币的币种代码不可修改');
            }

            // 停用本位币会让全站定价失去基准：报价取不到汇率、
            // 账单无法确定币种。这条注释一直写着但代码没实现。
            if (array_key_exists('enabled', $validated) && ! (bool) $validated['enabled']) {
                return $this->error(42200, '本位币不可停用，请先切换本位币');
            }
        }

        // 归一化后查重：'usd' 与 'USD' 是同一个币种，
        // 不做这一步会因大小写差异插入两条同代码记录。
        $duplicate = Currency::query()
            ->where('code', $code)
            ->when($record->exists, static fn ($q) => $q->where('id', '!=', (int) $record->id))
            ->exists();

        if ($duplicate) {
            return $this->error(42200, '币种代码已存在：'.$code);
        }

        $record->fill([
            'code' => $code,
            'name' => (string) $validated['name'],
            'symbol' => (string) ($validated['symbol'] ?? ''),
            'decimals' => (int) ($validated['decimals'] ?? 2),
            'enabled' => (bool) ($validated['enabled'] ?? false),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
        ])->save();

        return $this->success(['id' => (int) $record->id], '币种已保存');
    }

    /**
     * 手工录入汇率。
     */
    public function setRate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'base_code' => ['required', 'string', 'size:3'],
            'quote_code' => ['required', 'string', 'size:3'],
            'rate' => ['required', 'numeric', 'gt:0'],
        ], [
            'rate.required' => '请填写汇率',
            'rate.gt' => '汇率必须大于零',
        ]);

        $record = $this->service->setManualRate(
            (string) $validated['base_code'],
            (string) $validated['quote_code'],
            (string) $validated['rate'],
            (string) $request->user()->username
        );

        return $this->success([
            'id' => (int) $record->id,
            'rate' => (string) $record->rate,
        ], '汇率已保存');
    }

    /**
     * 从接口同步汇率（默认 API）。
     */
    public function syncRates(): JsonResponse
    {
        $result = $this->service->syncRates();

        $message = match ($result['status'] ?? '') {
            'ok' => '已同步 '.($result['saved'] ?? 0).' 个币种汇率',
            'skipped' => '没有需要同步的币种',
            default => '同步失败：'.(string) ($result['message'] ?? '未知原因'),
        };

        return $this->success(['result' => $result, 'rates' => $this->service->rateOverview()], $message);
    }
}
