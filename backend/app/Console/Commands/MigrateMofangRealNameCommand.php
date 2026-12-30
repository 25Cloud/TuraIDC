<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\VerificationHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 从隔离的魔方源库迁移实名认证资料。
 *
 * 源库只读；默认只补齐目标用户为空（未认证）的实名资料，遇到已有资料时跳过并报告冲突，
 * 必须显式传入 --overwrite-existing 才允许覆盖。认证历史按旧记录 ID 幂等写入，已存在即跳过。
 */
class MigrateMofangRealNameCommand extends Command
{
    protected $signature = 'app:migrate-real-name
        {--source-connection=mysql : 只读源库的 Laravel 连接名}
        {--source-db= : 已导入魔方 SQL 的隔离源库名/连接目标}
        {--dry-run : 只统计，不写入目标库}
        {--json : 以 JSON 输出结果}
        {--overwrite-existing : 明确允许覆盖目标用户已有的人工实名资料（默认跳过并报告冲突）}';

    protected $description = '迁移魔方个人/企业实名认证资料（源库只读，默认不覆盖已有目标资料）';

    public function handle(): int
    {
        $sourceDatabase = trim((string) $this->option('source-db'));
        if ($sourceDatabase === '') {
            $this->error('必须传入 --source-db，且该库应为隔离的魔方源库');

            return self::INVALID;
        }

        $targetDatabase = trim((string) DB::connection()->getDatabaseName());
        if ($targetDatabase !== '' && $sourceDatabase === $targetDatabase) {
            $this->error('源库不能与目标库相同：请在隔离库中导入魔方源数据后再指定 --source-db');

            return self::INVALID;
        }

        $sourceConnection = trim((string) $this->option('source-connection'));
        $source = config("database.connections.{$sourceConnection}");
        if (! is_array($source)) {
            $this->error('只读源库连接配置不可用');

            return self::FAILURE;
        }
        $source['database'] = $sourceDatabase;
        config(['database.connections.mofang_migration' => $source]);
        DB::purge('mofang_migration');

        $connection = DB::connection('mofang_migration');
        try {
            $driver = $connection->getDriverName();
            if ($driver === 'mysql') {
                // 低版本 MySQL 可能不支持该语句，失败时仍只有本命令的只读 SELECT。
                $connection->statement('SET SESSION TRANSACTION READ ONLY');
            } elseif ($driver === 'sqlite') {
                $connection->statement('PRAGMA query_only = ON');
            }
        } catch (Throwable) {
            // 源库只读约束失败不阻断只读查询；命令代码路径不包含任何源库写入。
        }
        foreach (['shd_certifi_person', 'shd_certifi_company'] as $table) {
            if (! $connection->getSchemaBuilder()->hasTable($table)) {
                $this->error("源库缺少 {$table}");

                return self::FAILURE;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $overwriteExisting = (bool) $this->option('overwrite-existing');
        $records = $this->readRecords($connection);

        $latestByUser = [];
        foreach ($records as $record) {
            $current = $latestByUser[$record['user_id']] ?? null;
            if ($current === null || ($record['updated_at'] ?? '') >= ($current['updated_at'] ?? '')) {
                $latestByUser[$record['user_id']] = $record;
            }
        }

        $sourceUserIds = array_values(array_unique(array_column($records, 'user_id')));
        $users = User::query()->whereIn('id', $sourceUserIds)->get()->keyBy('id');
        $missingUsers = count(array_diff($sourceUserIds, $users->keys()->map(static fn (mixed $id): int => (int) $id)->all()));

        $bizCodes = array_column($records, 'verification_biz_code');
        $existingHistories = VerificationHistory::query()
            ->whereIn('verification_biz_code', $bizCodes)
            ->get()
            ->keyBy('verification_biz_code');

        $result = [
            'records' => count($records),
            'users' => $latestByUser === [] ? 0 : count(array_intersect(array_keys($latestByUser), $users->keys()->all())),
            'missing_users' => $missingUsers,
            'histories' => count($records),
            'histories_new' => 0,
            'histories_existing' => 0,
            'history_conflicts' => 0,
            'users_updated' => 0,
            'users_unchanged' => 0,
            'users_conflicts' => 0,
            'users_skipped_conflicts' => 0,
            'users_overwritten' => 0,
            'users_failed' => 0,
            'dry_run' => $dryRun,
            'overwrite_existing' => $overwriteExisting,
        ];

        foreach ($records as $record) {
            if (! isset($latestByUser[$record['user_id']]) || ! $users->has($record['user_id'])) {
                continue;
            }

            $payload = $this->historyPayload($record);
            $existing = $existingHistories->get($record['verification_biz_code']);
            if ($existing instanceof VerificationHistory) {
                if ($this->sameHistory($existing, $payload)) {
                    $result['histories_existing']++;
                } else {
                    // 认证历史是审计记录：即使 --overwrite-existing 也不改旧历史，只报告冲突。
                    $result['history_conflicts']++;
                }

                continue;
            }

            $result['histories_new']++;
            if ($dryRun) {
                continue;
            }
            try {
                VerificationHistory::query()->create($payload);
            } catch (Throwable $exception) {
                Log::warning('[实名迁移] 认证历史写入失败', [
                    'user_id' => (int) $record['user_id'],
                    'source_type' => (string) $record['source_type'],
                    'source_id' => (int) $record['source_id'],
                    'exception' => $exception::class,
                ]);
                $result['users_failed']++;
            }
        }

        foreach ($latestByUser as $userId => $record) {
            $user = $users->get($userId);
            if (! $user instanceof User) {
                continue;
            }

            $payload = $this->userPayload($record);
            $comparison = $this->compareUser($user, $payload);
            if ($comparison['same']) {
                $result['users_unchanged']++;

                continue;
            }
            if ($comparison['has_existing']) {
                $result['users_conflicts']++;
                if (! $overwriteExisting) {
                    $result['users_skipped_conflicts']++;

                    continue;
                }
            }

            $result['users_updated']++;
            if ($overwriteExisting && $comparison['has_existing']) {
                $result['users_overwritten']++;
            }
            if ($dryRun) {
                continue;
            }
            try {
                $user->forceFill($payload)->saveQuietly();
            } catch (Throwable $exception) {
                Log::warning('[实名迁移] 目标用户写入失败', [
                    'user_id' => (int) $userId,
                    'exception' => $exception::class,
                ]);
                $result['users_updated']--;
                if ($overwriteExisting && $comparison['has_existing']) {
                    $result['users_overwritten']--;
                }
                $result['users_failed']++;
            }
        }

        if ((bool) $this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $this->info($dryRun ? '=== 实名迁移预检 ===' : '=== 实名迁移完成 ===');
            $this->line('源认证记录: '.$result['records']);
            $this->line('可关联用户: '.$result['users']);
            $this->line('缺失用户: '.$result['missing_users']);
            $this->line('历史新增: '.$result['histories_new'].'，已存在: '.$result['histories_existing'].'，冲突跳过: '.$result['history_conflicts']);
            $this->line('用户更新: '.$result['users_updated'].'，未变化: '.$result['users_unchanged'].'，冲突: '.$result['users_conflicts'].'，因冲突跳过: '.$result['users_skipped_conflicts'].'，覆盖已有: '.$result['users_overwritten'].'，写入失败: '.$result['users_failed']);
        }

        return $result['users_failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readRecords(mixed $connection): array
    {
        $records = [];
        foreach ([
            'shd_certifi_person' => ['source_type' => 'person', 'verification_type' => 'personal'],
            'shd_certifi_company' => ['source_type' => 'company', 'verification_type' => 'company'],
        ] as $table => $types) {
            foreach ($connection->table($table)->orderBy('id')->get() as $row) {
                $userId = (int) ($row->auth_user_id ?? 0);
                $sourceId = (int) ($row->id ?? 0);
                if ($userId <= 0 || $sourceId <= 0) {
                    continue;
                }
                $bizCode = "mofang_{$types['source_type']}_{$sourceId}";
                if (mb_strlen($bizCode) > 30) {
                    continue;
                }
                $isCompany = $types['source_type'] === 'company';
                $records[] = [
                    'source_id' => $sourceId,
                    'source_type' => $types['source_type'],
                    'user_id' => $userId,
                    'verification_type' => $types['verification_type'],
                    'verification_biz_code' => $bizCode,
                    'real_name' => mb_substr(trim((string) ($isCompany ? ($row->company_name ?? '') : ($row->auth_real_name ?? ''))), 0, 50),
                    'id_card' => trim((string) ($isCompany ? ($row->company_organ_code ?? '') : ($row->auth_card_number ?? ''))),
                    'status' => $this->mapStatus((int) ($row->status ?? 0)),
                    'message' => mb_substr(trim((string) ($row->auth_fail ?? '')), 0, 255),
                    'certify_id' => mb_substr(trim((string) ($row->certify_id ?? '')), 0, 100),
                    'created_at' => $this->timestamp($row->create_time ?? 0),
                    'updated_at' => $this->timestamp($row->update_time ?? 0),
                ];
            }
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function historyPayload(array $record): array
    {
        $createdAt = $record['created_at'] ?: now()->format('Y-m-d H:i:s');

        return [
            'user_id' => (int) $record['user_id'],
            'real_name' => (string) $record['real_name'],
            'id_card' => (string) $record['id_card'],
            'verification_status' => (int) $record['status'],
            'verification_message' => (string) $record['message'],
            'verification_certify_id' => $record['certify_id'] !== '' ? $record['certify_id'] : null,
            'verification_biz_code' => (string) $record['verification_biz_code'],
            'verification_type' => (string) $record['verification_type'],
            'submitted_at' => $createdAt,
            'completed_at' => in_array((int) $record['status'], [2, 3], true)
                ? ($record['updated_at'] ?: $createdAt)
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function userPayload(array $record): array
    {
        $status = (int) $record['status'];
        $payload = [
            'real_name' => (string) $record['real_name'],
            'verification_status' => $status,
            'is_verified' => $status === 2 ? 1 : 0,
            'verification_message' => (string) $record['message'],
            'verification_certify_id' => $record['certify_id'] !== '' ? $record['certify_id'] : null,
            'verified_at' => $status === 2
                ? ($record['updated_at'] ?: $record['created_at'])
                : null,
        ];
        if ($record['id_card'] !== '') {
            $payload['id_card'] = (string) $record['id_card'];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sameHistory(VerificationHistory $history, array $payload): bool
    {
        try {
            $idCard = trim((string) $history->id_card);
        } catch (Throwable) {
            $idCard = '__unreadable__';
        }

        return trim((string) $history->real_name) === trim((string) $payload['real_name'])
            && $idCard === trim((string) $payload['id_card'])
            && (int) $history->verification_status === (int) $payload['verification_status']
            && trim((string) $history->verification_message) === trim((string) $payload['verification_message'])
            && trim((string) ($history->verification_certify_id ?? '')) === trim((string) ($payload['verification_certify_id'] ?? ''))
            && trim((string) $history->verification_type) === trim((string) $payload['verification_type']);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{has_existing: bool, same: bool}
     */
    private function compareUser(User $user, array $payload): array
    {
        try {
            $idCard = trim((string) $user->id_card);
        } catch (Throwable) {
            $idCard = '__unreadable__';
        }
        $realName = trim((string) $user->real_name);
        $status = (int) $user->verification_status;
        $isVerified = (int) $user->is_verified;
        $message = trim((string) $user->verification_message);
        $certifyId = trim((string) ($user->verification_certify_id ?? ''));
        $hasExisting = $realName !== ''
            || $idCard !== ''
            || $status !== 0
            || $isVerified === 1
            || $message !== ''
            || $certifyId !== ''
            || $user->verified_at !== null;

        $same = $realName === trim((string) $payload['real_name'])
            && $idCard === trim((string) ($payload['id_card'] ?? ''))
            && $status === (int) $payload['verification_status']
            && $isVerified === (int) $payload['is_verified']
            && $message === trim((string) $payload['verification_message'])
            && $certifyId === trim((string) ($payload['verification_certify_id'] ?? ''));

        return ['has_existing' => $hasExisting, 'same' => $same];
    }

    private function mapStatus(int $status): int
    {
        return match ($status) {
            1 => 2,
            2 => 1,
            3, 4 => 3,
            default => 1,
        };
    }

    private function timestamp(mixed $value): ?string
    {
        $timestamp = (int) $value;
        if ($timestamp <= 0) {
            return null;
        }

        try {
            return Carbon::createFromTimestampUTC($timestamp)->toDateTimeString();
        } catch (Throwable) {
            return null;
        }
    }
}
