<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\BusinessException;
use App\Models\EnterpriseVerification;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 企业实名认证服务。
 *
 * 与 VerificationService（个人认证）分开：企业认证是「提交资料 + 人工审核」，
 * 个人认证是「调第三方接口实时核验」，两条链路的驱动、状态与失败语义完全不同。
 *
 * 三条约束：
 *
 * 1. **信用代码全局唯一**。同一企业不能挂在两个账号下，否则企业客户的账期、
 *    发票抬头与合同主体会分散，财务无法归集。数据库唯一键兜底，服务层给可读提示。
 *
 * 2. **驳回后复用原记录**。因为 credit_code 有唯一键，驳回后重新提交若插新行会撞键。
 *    按 user_id 找最新记录做 update，保持一账号一条主记录。
 *
 * 3. **法人身份证号加密存储**。走 LegacyEncrypted cast，明文只在内存里出现。
 */
class EnterpriseVerificationService
{
    /** 提交锁 TTL（秒） */
    private const SUBMIT_LOCK_SECONDS = 20;

    /**
     * 提交企业认证。
     *
     * @param  array<string, mixed>  $payload
     */
    public function submit(User $user, array $payload): EnterpriseVerification
    {
        $companyName = trim((string) ($payload['company_name'] ?? ''));
        $creditCode = strtoupper(trim((string) ($payload['credit_code'] ?? '')));
        $legalPerson = trim((string) ($payload['legal_person'] ?? ''));
        $legalPersonId = strtoupper(trim((string) ($payload['legal_person_id'] ?? '')));

        throw_if($companyName === '', new BusinessException('请填写企业名称'));
        throw_if($creditCode === '', new BusinessException('请填写统一社会信用代码'));
        throw_if($legalPerson === '', new BusinessException('请填写法定代表人姓名'));
        throw_if($legalPersonId === '', new BusinessException('请填写法定代表人身份证号'));

        $lockKey = 'lock:enterprise-verification:'.$user->id;

        return Cache::lock($lockKey, self::SUBMIT_LOCK_SECONDS)->block(5, function () use (
            $user,
            $payload,
            $companyName,
            $creditCode,
            $legalPerson,
            $legalPersonId
        ): EnterpriseVerification {
            return DB::transaction(function () use (
                $user,
                $payload,
                $companyName,
                $creditCode,
                $legalPerson,
                $legalPersonId
            ): EnterpriseVerification {
                $existing = EnterpriseVerification::query()
                    ->where('user_id', (int) $user->id)
                    ->lockForUpdate()
                    ->latest('id')
                    ->first();

                // 已通过的不允许重复提交：企业信息变更应走管理员修改流程，
                // 否则用户可以先通过认证拿到账期，再改成另一家企业。
                throw_if(
                    $existing instanceof EnterpriseVerification && $existing->isApproved(),
                    new BusinessException('企业认证已通过，如需变更请联系客服')
                );

                // 审核中的也不允许重复提交，避免管理员看到两条互相矛盾的待审记录
                throw_if(
                    $existing instanceof EnterpriseVerification
                        && (string) $existing->status === EnterpriseVerification::STATUS_PENDING,
                    new BusinessException('企业认证正在审核中，请耐心等待')
                );

                // 信用代码占用检查：排除自己这条记录，其余任何记录（含被驳回的）
                // 只要占着同一信用代码就拒绝，否则会撞数据库唯一键。
                $occupied = EnterpriseVerification::query()
                    ->where('credit_code', $creditCode)
                    ->when($existing !== null, fn ($q) => $q->where('id', '!=', (int) $existing->id))
                    ->exists();

                throw_if($occupied, new BusinessException('该统一社会信用代码已被其他账号认证'));

                $data = [
                    'user_id' => (int) $user->id,
                    'company_name' => $companyName,
                    'credit_code' => $creditCode,
                    'legal_person' => $legalPerson,
                    'legal_person_id_cipher' => $legalPersonId,
                    'contact_name' => trim((string) ($payload['contact_name'] ?? '')),
                    'contact_phone' => trim((string) ($payload['contact_phone'] ?? '')),
                    'license_path' => trim((string) ($payload['license_path'] ?? '')),
                    'status' => EnterpriseVerification::STATUS_PENDING,
                    'reject_reason' => '',
                ];

                if ($existing instanceof EnterpriseVerification) {
                    // 复用原记录：credit_code 有唯一键，插新行会撞。
                    $existing->forceFill($data)->save();

                    return $existing;
                }

                return EnterpriseVerification::query()->create($data);
            });
        });
    }

    /**
     * 当前用户的企业认证状态。
     */
    public function currentFor(User $user): ?EnterpriseVerification
    {
        return EnterpriseVerification::query()
            ->where('user_id', (int) $user->id)
            ->latest('id')
            ->first();
    }

    /**
     * 用户是否已完成企业认证。
     *
     * 供下单/开票等链路判断「是否企业客户」，不缓存：认证状态变化后
     * 必须立即生效，缓存会造成刚通过认证却仍按个人客户处理。
     */
    public function isEnterpriseVerified(User $user): bool
    {
        return EnterpriseVerification::query()
            ->where('user_id', (int) $user->id)
            ->where('status', EnterpriseVerification::STATUS_APPROVED)
            ->exists();
    }

    /**
     * 管理端列表。
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = EnterpriseVerification::query()
            ->with(['user:id,email,nickname,phone'])
            ->orderByDesc('id');

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && array_key_exists($status, EnterpriseVerification::STATUS_LABELS)) {
            $query->where('status', $status);
        }

        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($sub) use ($keyword): void {
                $sub->where('company_name', 'like', '%'.$keyword.'%')
                    ->orWhere('credit_code', 'like', '%'.$keyword.'%')
                    ->orWhere('legal_person', 'like', '%'.$keyword.'%');
            });
        }

        $startDate = trim((string) ($filters['start_date'] ?? ''));
        if ($startDate !== '') {
            $query->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
        }

        $endDate = trim((string) ($filters['end_date'] ?? ''));
        if ($endDate !== '') {
            $query->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
        }

        return $query->paginate($perPage);
    }

    /**
     * 审核通过。
     *
     * 通过后把 users.verification_status 置为已认证（复用既有字段），
     * 使既有的「需实名才能下单/充值」校验自动对企业客户生效。
     */
    public function approve(int $id, int $adminId): EnterpriseVerification
    {
        return DB::transaction(function () use ($id, $adminId): EnterpriseVerification {
            $record = EnterpriseVerification::query()->lockForUpdate()->find($id);

            throw_if($record === null, new BusinessException('企业认证记录不存在'));
            throw_if(
                (string) $record->status === EnterpriseVerification::STATUS_APPROVED,
                new BusinessException('该企业认证已通过，不能重复审核')
            );

            $record->forceFill([
                'status' => EnterpriseVerification::STATUS_APPROVED,
                'reject_reason' => '',
                'reviewed_by' => $adminId,
                'reviewed_at' => now(),
                'verified_at' => now(),
            ])->save();

            // 同步用户实名状态：既有链路（下单、充值、开票）都看这个字段，
            // 不同步的话企业客户通过认证后仍会被拦。
            // 2 = 已认证（见 users.verification_status 注释：0未认证 1认证中 2已认证 3失败），
            // 同时置 is_verified = 1，因为 User::isVerified() 要求两者同时满足。
            $user = User::query()->find((int) $record->user_id);
            if ($user instanceof User) {
                $user->forceFill([
                    'is_verified' => 1,
                    'verification_status' => 2,
                    'verification_message' => '',
                    'verified_at' => now(),
                ])->save();
            }

            Log::info('[企业认证] 审核通过', [
                'enterprise_verification_id' => (int) $record->id,
                'user_id' => (int) $record->user_id,
                'company_name' => (string) $record->company_name,
                'admin_id' => $adminId,
            ]);

            return $record;
        });
    }

    /**
     * 驳回。
     */
    public function reject(int $id, int $adminId, string $reason): EnterpriseVerification
    {
        $reason = trim($reason);
        throw_if($reason === '', new BusinessException('请填写驳回原因'));

        return DB::transaction(function () use ($id, $adminId, $reason): EnterpriseVerification {
            $record = EnterpriseVerification::query()->lockForUpdate()->find($id);

            throw_if($record === null, new BusinessException('企业认证记录不存在'));
            throw_if(
                (string) $record->status === EnterpriseVerification::STATUS_APPROVED,
                new BusinessException('该企业认证已通过，请先撤销认证再驳回')
            );

            $record->forceFill([
                'status' => EnterpriseVerification::STATUS_REJECTED,
                'reject_reason' => mb_substr($reason, 0, 255),
                'reviewed_by' => $adminId,
                'reviewed_at' => now(),
            ])->save();

            Log::info('[企业认证] 审核驳回', [
                'enterprise_verification_id' => (int) $record->id,
                'user_id' => (int) $record->user_id,
                'admin_id' => $adminId,
                'reason' => $reason,
            ]);

            return $record;
        });
    }
}
