<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

/** 上游只管理实例运行；续费定价和到期时间由本站维护。 */
interface UsesLocalRenewalBilling {}
