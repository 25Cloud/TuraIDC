<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Exceptions\BusinessException;
use App\Models\CreditRecord;
use App\Models\Invoice;
use App\Models\User;
use App\Models\UserAccount;
use App\Services\Auth\EnterpriseVerificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 信用额度（企业账期）。
 *
 * 此前 `user_accounts.credit_limit` 只是个字段：不参与下单、不参与账单抵扣。
 * 企业客户「先用后付」的诉求无法满足。
 *
 * 四条资金安全约束：
 *
 * 1. **已用额度由流水聚合得出**，不存字段。流水可对账、可审计；
 *    字段式写法一旦某条路径漏更新就永久错账，且查不出是哪笔造成的。
 *
 * 2. **占用额度必须加锁**。并发下单时两个请求各自读到「还剩 100」，
 *    都通过校验，最后超额 200。锁 + 事务内二次校验是唯一可靠做法。
 *
 * 3. **超额一律拒绝，不允许部分占用**。企业账期不是信用卡，
 *    不存在「先付一部分」的语义；部分占用会让账单状态与额度状态互相矛盾。
 *
 * 4. **额度变动必须写流水**。没有流水的额度变动等于凭空改账。
 */
class CreditService
{
    /** 额度操作锁 TTL（秒） */
    private const LOCK_SECONDS = 20;

    /**
     * 用户当前信用状况。
     *
     * 企业账期只对企业客户开放：未完成企业实名时一律视为未开通，
     * 即使管理员误配了 credit_limit 也不会生效。
     * 理由：个人客户的账期追偿成本远高于客单价，风控上不该有。
     *
     * @return array{limit: string, used: string, available: string, enabled: bool, enterprise_verified: bool}
     */
    public function statusFor(User $user): array
    {
        $enterpriseVerified = app(EnterpriseVerificationService::class)
            ->isEnterpriseVerified($user);

        $limitCents = $this->toCents($this->limitFor($user));
        $usedCents = $this->usedCentsFor($user);

        // 未通过企业实名时额度按 0 处理，可用额度也归零
        if (! $enterpriseVerified) {
            return [
                'limit' => '0.00',
                'used' => $this->fromCents($usedCents),
                'available' => '0.00',
                'enabled' => false,
                'enterprise_verified' => false,
            ];
        }

        $availableCents = max($limitCents - $usedCents, 0);

        return [
            'limit' => $this->fromCents($limitCents),
            'used' => $this->fromCents($usedCents),
            'available' => $this->fromCents($availableCents),
            // 额度为 0 视为未开通信用支付：不能让所有用户默认都能赊账
            'enabled' => $limitCents > 0,
            'enterprise_verified' => true,
        ];
    }

    /**
     * 授信额度（来自 user_accounts.credit_limit）。
     */
    public function limitFor(User $user): string
    {
        $value = UserAccount::query()
            ->where('user_id', (int) $user->id)
            ->value('credit_limit');

        return $this->fromCents($this->toCents($value));
    }

    /**
     * 已用额度 = 消费与还款流水求和。
     *
     * 必须排除 adjust（额度调整）：它记录的是「授信上限改成多少」，
     * 不是「已用掉多少」。把调整额算进已用额度会直接错账——
     * 管理员把上限从 1000 调到 2000，用户会突然「已用 2000」。
     */
    public function usedCentsFor(User $user): int
    {
        $sum = CreditRecord::query()
            ->where('user_id', (int) $user->id)
            ->whereIn('type', [CreditRecord::TYPE_CONSUME, CreditRecord::TYPE_REPAY])
            ->sum('amount');

        return $this->toCents($sum);
    }

    /**
     * 检查某笔金额能否用信用额度支付（不占用）。
     *
     * 供下单前的提示与报价使用；真正占用走 consume()。
     */
    public function canAfford(User $user, string $amount): bool
    {
        $status = $this->statusFor($user);

        return $this->toCents($amount) <= $this->toCents($status['available']);
    }

    /**
     * 用信用额度支付账单。
     *
     * 加锁 → 事务内重算已用额度 → 校验 → 写流水。
     *
     * @param  array<string, mixed>  $context
     */
    public function consumeForInvoice(User $user, Invoice $invoice, array $context = []): CreditRecord
    {
        $invoiceId = (int) $invoice->id;

        return Cache::lock('lock:credit:'.$user->id, self::LOCK_SECONDS)->block(10, function () use (
            $user,
            $invoice,
            $invoiceId,
            $context
        ): CreditRecord {
            return DB::transaction(function () use ($user, $invoice, $invoiceId, $context): CreditRecord {
                // 幂等：同一账单不能重复占用额度，否则重试会把额度扣两次
                $existing = CreditRecord::query()
                    ->where('user_id', (int) $user->id)
                    ->where('invoice_id', $invoiceId)
                    ->where('type', CreditRecord::TYPE_CONSUME)
                    ->first();

                throw_if(
                    $existing !== null,
                    new BusinessException('该账单已使用信用额度支付，请勿重复操作')
                );

                $amountCents = $this->toCents($invoice->amount);
                throw_if($amountCents <= 0, new BusinessException('账单金额无效'));

                // 企业账期只对企业客户开放：这里必须再校验一次，
                // 不能只依赖 statusFor（调用方可能绕过它直接消费额度）。
                throw_if(
                    ! app(EnterpriseVerificationService::class)->isEnterpriseVerified($user),
                    new BusinessException('信用额度仅对企业客户开放，请先完成企业实名认证')
                );

                $limitCents = $this->toCents($this->limitFor($user));
                throw_if($limitCents <= 0, new BusinessException('当前账号未开通信用额度'));

                // 锁内重算：外面的检查可能在等锁期间失效
                $usedCents = $this->usedCentsFor($user);
                $availableCents = $limitCents - $usedCents;

                throw_if(
                    $amountCents > $availableCents,
                    new BusinessException(
                        '信用额度不足：本单需要 '.$this->fromCents($amountCents)
                        .'，当前可用 '.$this->fromCents(max($availableCents, 0))
                    )
                );

                $usedAfter = $this->fromCents($usedCents + $amountCents);

                $record = CreditRecord::query()->create([
                    'user_id' => (int) $user->id,
                    'type' => CreditRecord::TYPE_CONSUME,
                    'amount' => $this->fromCents($amountCents),
                    'used_after' => $usedAfter,
                    'invoice_id' => $invoiceId,
                    'remark' => '账单 '.$invoice->invoice_no.' 使用信用额度支付',
                    'trace_id' => (string) ($context['trace_id'] ?? ''),
                    'operator' => '',
                ]);

                Log::info('[信用额度] 账单占用额度', [
                    'user_id' => (int) $user->id,
                    'invoice_id' => $invoiceId,
                    'amount' => $this->fromCents($amountCents),
                    'used_after' => $usedAfter,
                ]);

                return $record;
            });
        });
    }

    /**
     * 还款：归还已用额度。
     *
     * 传入账单 ID 时优先冲抵该账单占用的额度；
     * 不传则按「先欠先还」顺序冲抵最早未还的记录。
     */
    public function repay(User $user, string $amount, ?int $invoiceId = null, array $context = []): CreditRecord
    {
        $amountCents = $this->toCents($amount);
        throw_if($amountCents <= 0, new BusinessException('还款金额必须大于零'));

        return Cache::lock('lock:credit:'.$user->id, self::LOCK_SECONDS)->block(10, function () use (
            $user,
            $amountCents,
            $invoiceId,
            $context
        ): CreditRecord {
            return DB::transaction(function () use ($user, $amountCents, $invoiceId, $context): CreditRecord {
                $usedCents = $this->usedCentsFor($user);
                throw_if($usedCents <= 0, new BusinessException('当前没有待还的信用额度'));

                // 不允许超额还款：还的比欠的多会让已用额度变成负数，
                // 等价于凭空生成可用额度，是资金漏洞。
                throw_if(
                    $amountCents > $usedCents,
                    new BusinessException(
                        '还款金额超过待还额度：待还 '.$this->fromCents($usedCents)
                    )
                );

                $usedAfter = $this->fromCents($usedCents - $amountCents);

                $record = CreditRecord::query()->create([
                    'user_id' => (int) $user->id,
                    'type' => CreditRecord::TYPE_REPAY,
                    'amount' => $this->fromCents(-$amountCents),
                    'used_after' => $usedAfter,
                    'invoice_id' => $invoiceId,
                    'remark' => $invoiceId !== null ? '账单信用额度还款' : '信用额度还款',
                    'trace_id' => (string) ($context['trace_id'] ?? ''),
                    'operator' => '',
                ]);

                Log::info('[信用额度] 还款', [
                    'user_id' => (int) $user->id,
                    'amount' => $this->fromCents($amountCents),
                    'used_after' => $usedAfter,
                ]);

                return $record;
            });
        });
    }

    /**
     * 管理员调整授信额度。
     *
     * 直接改 user_accounts.credit_limit，并写一条 adjust 流水留痕。
     */
    public function adjustLimit(User $user, string $newLimit, string $operator, string $remark = ''): UserAccount
    {
        $newLimitCents = $this->toCents($newLimit);
        throw_if($newLimitCents < 0, new BusinessException('授信额度不能为负数'));

        return Cache::lock('lock:credit:'.$user->id, self::LOCK_SECONDS)->block(10, function () use (
            $user,
            $newLimitCents,
            $operator,
            $remark
        ): UserAccount {
            return DB::transaction(function () use ($user, $newLimitCents, $operator, $remark): UserAccount {
                $account = UserAccount::query()
                    ->where('user_id', (int) $user->id)
                    ->lockForUpdate()
                    ->first();

                throw_if($account === null, new BusinessException('用户账户不存在'));

                $oldCents = $this->toCents($account->credit_limit);
                $usedCents = $this->usedCentsFor($user);

                // 新额度不能低于已用额度：否则用户会立刻变成「超额」状态，
                // 后续任何操作都被拒，且界面上显示为负数可用额度。
                throw_if(
                    $newLimitCents < $usedCents,
                    new BusinessException(
                        '新额度不能低于已用额度：已用 '.$this->fromCents($usedCents)
                    )
                );

                $account->forceFill(['credit_limit' => $this->fromCents($newLimitCents)])->save();

                CreditRecord::query()->create([
                    'user_id' => (int) $user->id,
                    'type' => CreditRecord::TYPE_ADJUST,
                    'amount' => $this->fromCents($newLimitCents - $oldCents),
                    'used_after' => $this->fromCents($usedCents),
                    'invoice_id' => null,
                    'remark' => $remark !== '' ? $remark : '授信额度由 '.$this->fromCents($oldCents).' 调整为 '.$this->fromCents($newLimitCents),
                    'trace_id' => '',
                    'operator' => $operator,
                ]);

                Log::info('[信用额度] 管理员调整授信额度', [
                    'user_id' => (int) $user->id,
                    'old_limit' => $this->fromCents($oldCents),
                    'new_limit' => $this->fromCents($newLimitCents),
                    'operator' => $operator,
                ]);

                return $account;
            });
        });
    }

    /**
     * 流水列表。
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateRecords(User $user, array $filters = [], int $perPage = 20)
    {
        $query = CreditRecord::query()
            ->where('user_id', (int) $user->id)
            ->orderByDesc('id');

        $type = trim((string) ($filters['type'] ?? ''));
        if ($type !== '' && array_key_exists($type, CreditRecord::TYPE_LABELS)) {
            $query->where('type', $type);
        }

        return $query->paginate($perPage);
    }

    /**
     * 金额转整数分。与 TaxInvoiceService 同一套口径：走字符串切分，不进 float。
     */
    private function toCents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $string = (string) $value;
        $negative = str_starts_with($string, '-');
        $string = ltrim($string, '-+');

        $parts = explode('.', $string, 2);
        $integer = (int) ($parts[0] === '' ? '0' : $parts[0]);
        $fraction = str_pad(substr(($parts[1] ?? '').'000', 0, 3), 3, '0');

        $cents = $integer * 100 + (int) substr($fraction, 0, 2);
        if ((int) substr($fraction, 2, 1) >= 5) {
            $cents++;
        }

        return $negative ? -$cents : $cents;
    }

    private function fromCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
