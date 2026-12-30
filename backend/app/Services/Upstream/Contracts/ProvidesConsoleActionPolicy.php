<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

interface ProvidesConsoleActionPolicy
{
    /** @return list<string> 插件实际支持的实例动作 */
    public function consoleActions(): array;
}
