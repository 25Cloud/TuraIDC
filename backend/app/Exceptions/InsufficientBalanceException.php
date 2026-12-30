<?php

declare(strict_types=1);

namespace App\Exceptions;

final class InsufficientBalanceException extends BusinessException
{
    public function __construct()
    {
        parent::__construct('余额不足');
    }
}
