<?php

namespace App\Services\System;

use App\Models\ActivityLog;
use App\Models\OperationLog;
use App\Models\Service;
use Illuminate\Support\Facades\Log;

class OperationLogService
{
    public function write(
        ?int $userId,
        string $userType,
        string $action,
        string $module,
        ?int $targetId = null,
        array $detail = [],
        ?string $ipAddress = null,
    ): void {
        // 写 operation_logs（当前主源，保留至 activity_logs 完成验收后停用）
        // 主源写入失败不阻断主流程：调用方（如员工创建）已在此之前完成事务提交，
        // 日志报错会把一次成功的业务动作变成 500。双写侧本来就有兜底，主源补齐同款。
        try {
            OperationLog::query()->create([
                'user_id' => $userId,
                'user_type' => $userType,
                'action' => $action,
                'module' => $module,
                // 列名是 subject_id / context：模型 fillable 里同时留着
                // target_id / detail 是历史遗留，实际表结构从来没有这两列，
                // 以前写进去必然抛 QueryException 并被下面的 catch 吞掉，
                // 也就是这条主源审计其实一直没写成功过。
                'subject_id' => $targetId,
                'context' => $detail,
                'ip_address' => $ipAddress,
            ]);
        } catch (\Throwable $e) {
            Log::warning('operation log write failed', [
                'error' => $e->getMessage(),
                'action' => $action,
                'module' => $module,
            ]);
        }

        // L4 过渡期双写：同步写入 activity_logs（新日志真源）
        // 待 activity_logs 数据经过一个完整账期验收后，移除上方 OperationLog 写入
        $this->writeActivityLog(
            userId: $userId,
            userType: $userType,
            action: $action,
            module: $module,
            targetId: $targetId,
            detail: $detail,
            ipAddress: $ipAddress,
        );
    }

    public function writeServiceConsoleLog(
        Service $service,
        string $action,
        array $detail = [],
        array $context = [],
    ): void {
        [$actorType, $actorUserId, $payload, $ipAddress] = $this->serviceConsolePayload($service, $detail, $context);

        $this->write(
            userId: $actorUserId > 0 ? $actorUserId : null,
            userType: $actorType,
            action: $action,
            module: 'service',
            targetId: (int) $service->id,
            detail: $payload,
            ipAddress: $ipAddress !== '' ? $ipAddress : null,
        );
    }

    /**
     * 与 writeServiceConsoleLog 同一审计格式，但主日志写入失败时向上抛出。
     * 仅用于必须与业务变更同事务提交、否则必须回滚的财务敏感操作（如免费加时）。
     */
    public function writeServiceConsoleLogOrFail(
        Service $service,
        string $action,
        array $detail = [],
        array $context = [],
    ): void {
        [$actorType, $actorUserId, $payload, $ipAddress] = $this->serviceConsolePayload($service, $detail, $context);

        OperationLog::query()->create([
            'user_id' => $actorUserId > 0 ? $actorUserId : null,
            'user_type' => $actorType,
            'action' => $action,
            'module' => 'service',
            'subject_id' => (int) $service->id,
            'context' => $payload,
            'ip_address' => $ipAddress !== '' ? $ipAddress : null,
        ]);

        $this->writeActivityLog(
            userId: $actorUserId > 0 ? $actorUserId : null,
            userType: $actorType,
            action: $action,
            module: 'service',
            targetId: (int) $service->id,
            detail: $payload,
            ipAddress: $ipAddress !== '' ? $ipAddress : null,
            throwOnFailure: true,
        );
    }

    /**
     * @return array{0: string, 1: int, 2: array<string, mixed>, 3: string}
     */
    private function serviceConsolePayload(Service $service, array $detail, array $context): array
    {
        $service->loadMissing([
            'product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
            'order:id,order_no',
        ]);

        $actorType = trim((string) ($context['actor_type'] ?? 'client')) ?: 'client';
        $actorUserId = isset($context['actor_user_id']) ? (int) ($context['actor_user_id'] ?? 0) : 0;

        if ($actorUserId <= 0 && $actorType === 'client') {
            $actorUserId = (int) $service->user_id;
        }

        $payload = $this->filterDetail(array_merge([
            'service_id' => (int) $service->id,
            'service_name' => trim((string) $service->name),
            'product_name' => trim((string) ($service->product?->name ?? '')),
            'order_no' => trim((string) ($service->order?->order_no ?? '')),
            'actor_type' => $actorType,
            'actor_name' => trim((string) ($context['actor_name'] ?? '')),
            'trace_id' => trim((string) ($context['trace_id'] ?? '')),
        ], $detail));

        $ipAddress = trim((string) ($context['ip_address'] ?? ''));

        return [$actorType, $actorUserId, $payload, $ipAddress];
    }

    /**
     * L4 过渡期辅助写入 activity_logs。
     * 将 operation_logs 语义映射到 activity_logs 字段，满足其 NOT NULL 约束。
     * 写入失败时静默记录错误，不阻断主流程。
     */
    private function writeActivityLog(
        ?int $userId,
        string $userType,
        string $action,
        string $module,
        ?int $targetId,
        array $detail,
        ?string $ipAddress,
        bool $throwOnFailure = false,
    ): void {
        try {
            $actorName = trim((string) ($detail['actor_name'] ?? ''));
            if ($actorName === '') {
                $actorName = match ($userType) {
                    'admin' => 'admin',
                    'client' => 'client',
                    default => 'system',
                };
            }

            $description = $action;
            if ($module !== '' && $module !== $action) {
                $description = "[{$module}] {$action}";
            }
            if ($targetId !== null) {
                $description .= " #{$targetId}";
            }

            ActivityLog::query()->create([
                'actor_type' => $userType,
                'actor_id' => $userId,
                'actor_name' => $actorName,
                'module' => $module,
                'action' => $action,
                'description' => $description,
                'subject_type' => $module ?: null,
                'subject_id' => $targetId,
                'context' => $detail !== [] ? $detail : null,
                'ip_address' => $ipAddress,
            ]);
        } catch (\Throwable $e) {
            if ($throwOnFailure) {
                throw $e;
            }

            // 双写失败不阻断主流程；待 activity_logs 稳定后改为强制抛出
            Log::warning(
                'activity_log double-write failed',
                ['error' => $e->getMessage(), 'action' => $action, 'module' => $module]
            );
        }
    }

    private function filterDetail(array $detail): array
    {
        return collect($detail)
            ->reject(function ($value) {
                if (is_bool($value)) {
                    return false;
                }

                if (is_array($value)) {
                    return $value === [];
                }

                return $value === null || (is_string($value) && trim($value) === '');
            })
            ->all();
    }
}
