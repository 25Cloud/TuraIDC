<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Service;
use App\Models\Supplier;

/**
 * 不创建上游账单的直扣续费：由插件确认实际到期时间，实例标识不转成整数。
 */
interface ProvidesDirectInvoiceRenewal extends ProvidesRenewal
{
    /** @return list<string> 严格允许的续费周期，空列表表示不可续费 */
    public function directRenewalCycles(): array;

    /** 提交扣费前的只读报价与成本校验；失败不会留下扣费检查点。 */
    public function validateRenewal(Supplier $supplier, Service $service, string $instanceId, string $billingCycle): void;

    /** @return array{next_due_at: int} 上游确认的到期时间戳 */
    public function renewInstance(Supplier $supplier, string $instanceId, string $billingCycle): array;
}
