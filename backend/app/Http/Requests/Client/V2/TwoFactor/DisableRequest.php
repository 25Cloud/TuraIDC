<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TwoFactor;

/**
 * 关闭两步验证：密码 + 验证码/恢复码（见 StepUpRequest 的说明）。
 */
class DisableRequest extends StepUpRequest {}
