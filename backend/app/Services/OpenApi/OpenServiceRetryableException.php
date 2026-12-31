<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;

/**
 * 明确未执行/明确业务拒绝的 OpenAPI 实例操作异常。
 *
 * 仅当主服务/运行时能确定没有产生上游副作用（归属、参数、不支持能力、
 * 前置状态、明确业务拒绝）时抛出；动作锁 guard 会释放幂等占用允许同 key 重试。
 * 未知结果、超时、502 等不得使用本类型，幂等占用必须保留。
 */
final class OpenServiceRetryableException extends BusinessException {}
