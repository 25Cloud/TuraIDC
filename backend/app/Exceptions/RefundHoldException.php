<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * 实例/订单存在退款期间持久 hold：禁止任何自动/人工开通重试向上游提交，
 * 等待退款完成或管理员核对释放后再处理。不要当作开通失败落 provision_error。
 */
class RefundHoldException extends BusinessException
{
    public function __construct(string $message = '该实例或订单存在退款处理中，暂不能开通；请等待退款完成或人工核对后再试')
    {
        parent::__construct($message, 42200, 422);
    }
}
