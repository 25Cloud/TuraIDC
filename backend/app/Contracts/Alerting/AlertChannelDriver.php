<?php

declare(strict_types=1);

namespace App\Contracts\Alerting;

/**
 * 告警通道契约。
 *
 * 每个通道只负责「把一条已经渲染好的消息 POST 出去并判断成败」，
 * 不负责场景开关、去重、台账——那些属于 AlertService 的编排职责。
 * 这样新增通道（短信、Telegram 等）只需实现本接口，不动分发逻辑。
 */
interface AlertChannelDriver
{
    /**
     * 通道标识，取值来自 App\Constants\AlertChannel。
     */
    public function key(): string;

    /**
     * 发送一条消息。
     *
     * 实现方不得抛异常：通道失败是常态（对方服务不可用、地址过期），
     * 必须把失败转成 false + 原因，由调用方统一记账。
     * 告警链路自身异常绝不允许影响主业务。
     *
     * @param  array<string, mixed>  $context  触发上下文，用于渲染附加字段
     * @return array{success: bool, error: string}
     */
    public function send(string $level, string $title, array $context): array;
}
