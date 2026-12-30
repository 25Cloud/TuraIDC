<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** 财务先保存上游逻辑网络编号。旧版魔方云在已付款主机开通时按 vpc_name 建网。 */
final class LocalProxyVpcService
{
    private const TABLE = 'zjmf_local_vpc_networks';

    public function __construct(private readonly LocalProxyCatalog $catalog) {}

    public function available(User $user, array $ids, int $product, int $area): ?array
    {
        $detail = $this->catalog->detail($user, $ids, $product);
        $payload = $detail['other_params'] ?? [];
        if (empty($payload['config']['support_vpc_network'])
            || ! in_array($area, array_column($payload['data_center'], 'id'), true)) {
            return null;
        }

        return $detail;
    }

    public function create(User $user, array $ids, int $product, array $data): array
    {
        LocalProxyAccess::assertPurchaseEnabled();
        $area = (int) $data['data_center_id'];
        $detail = $this->available($user, $ids, $product, $area);
        if (! $detail || ($detail['product']['stock_control'] && ! $detail['product']['qty'])) {
            throw new BusinessException('商品不可用');
        }
        $now = now();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $id = random_int(1, 2147483647);
            try {
                DB::table(self::TABLE)->insert([
                    'id' => $id, 'user_id' => $user->id, 'product_id' => $product,
                    'data_center_id' => $area, 'config_version' => $detail['config_version'],
                    'name' => $data['name'], 'created_at' => $now, 'updated_at' => $now,
                ]);

                return ['id' => $id, 'name' => $data['name'], 'data_center_id' => $area, 'ips' => ''];
            } catch (UniqueConstraintViolationException) {
            }
        }

        throw new BusinessException('分配 VPC 编号失败，请重试');
    }

    public function claim(array $vpc, User $buyer, int $product, int $version, string $identity): void
    {
        DB::transaction(function () use ($vpc, $buyer, $product, $version, $identity): void {
            $row = DB::table(self::TABLE)->where([
                'id' => (int) ($vpc['id'] ?? 0), 'user_id' => $buyer->id, 'product_id' => $product,
                'data_center_id' => (int) ($vpc['data_center_id'] ?? 0), 'config_version' => $version,
            ])->lockForUpdate()->first();
            if (! $row || ($row->identity !== null && ! hash_equals((string) $row->identity, $identity))) {
                throw new BusinessException('VPC 不可用或与原主机绑定不一致');
            }
            if ($row->identity === null) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['identity' => $identity, 'updated_at' => now()]);
            }
        }, 3);
    }

    public function provisionName(Invoice $invoice, array $vpc, string $identity, int $version): string
    {
        $network = DB::table(self::TABLE)->where([
            'id' => (int) ($vpc['id'] ?? 0), 'data_center_id' => (int) ($vpc['data_center_id'] ?? 0),
            'user_id' => $invoice->user_id, 'product_id' => $invoice->product_id,
            'config_version' => $version, 'identity' => $identity,
        ])->lockForUpdate()->first();
        if (! $network) {
            throw new BusinessException('VPC 与原订单绑定不一致');
        }

        return 'VPC-'.substr(hash('sha256', $invoice->idempotency_key.':'.$network->id), 0, 16);
    }
}
