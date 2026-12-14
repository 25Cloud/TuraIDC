<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TwoFactor;

/**
 * 重新生成恢复码：密码 + 验证码/恢复码（见 StepUpRequest 的说明）。
 */
class RegenerateRecoveryCodesRequest extends StepUpRequest {}
