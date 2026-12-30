<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * 原版财务的加购不带绑定，结算只回传位置 0。同一次登录只接受一个未结算的绑定。
 * 每次进入临界区只读写缓存。耗时的报价在锁外执行，写回前复核本轮随机编号。
 */
final class V10CloudCart
{
    private const TTL = 120;

    private function key(string $session): string
    {
        if ($session === '') {
            throw new BusinessException('请在上游 API 白名单中填写财务服务器的独立出口 IP 后重新登录');
        }

        return 'zjmf:mf-cloud:'.hash('sha256', $session);
    }

    private function update(string $session, Closure $change): mixed
    {
        $key = $this->key($session);
        $cache = Cache::store('redis_volatile');

        return Cache::lock($key.':lock', 5)->block(2, static function () use ($cache, $key, $change) {
            return $change($cache, $key, $cache->get($key));
        });
    }

    public function begin(string $session, string $identity): void
    {
        $this->update($session, static function ($cache, $key, $current) use ($identity) {
            if ($current !== null) {
                throw new BusinessException('该登录会话正在处理另一笔加购，请稍后重试');
            }
            $cache->put($key, ['identity' => $identity, 'attempt' => bin2hex(random_bytes(16))], self::TTL);
        });
    }

    /** 未发起绑定查单时仍走原来的试算，不能通过普通加购获得下单权限。 */
    public function add(string $session, Closure $quote): bool
    {
        if ($session === '') {
            return false;
        }
        $slot = $this->update($session, static function ($cache, $key, $current) {
            if ($current === null) {
                return null;
            }
            if (isset($current['adding']) || isset($current['item'])) {
                $cache->forget($key);
                throw new BusinessException('存在交错加购，请重新查单');
            }
            $cache->put($key, $current + ['adding' => true], self::TTL);

            return $current;
        });
        if ($slot === null) {
            return false;
        }

        try {
            $item = $quote();
        } catch (\Throwable $error) {
            $this->update($session, static function ($cache, $key, $current) use ($slot) {
                if (($current['attempt'] ?? null) === $slot['attempt']) {
                    $cache->forget($key);
                }
            });
            throw $error;
        }
        $this->update($session, static function ($cache, $key, $current) use ($slot, $item) {
            if (($current['attempt'] ?? null) !== $slot['attempt']) {
                throw new BusinessException('本次加购已失效，请重新查单');
            }
            $cache->put($key, $slot + ['item' => $item], self::TTL);
        });

        return true;
    }

    public function take(string $session, string $identity, bool $replay): ?array
    {
        return $this->update($session, static function ($cache, $key, $current) use ($identity, $replay) {
            if ($replay && $current === null) {
                return null;
            }
            if (! isset($current['item']) || ! hash_equals($current['identity'], $identity)) {
                throw new BusinessException('加购已失效或下游绑定不一致，请重新查单');
            }
            $cache->forget($key);

            return $current['item'];
        });
    }

    /** 支付只带订单号。必须先在本次登录中用完整绑定查到或结算出该订单。 */
    public function allowPayment(string $session, int $orderId, string $identity): void
    {
        Cache::store('redis_volatile')->put($this->key($session).':pay:'.$orderId, $identity, 600);
    }

    public function paymentIdentity(string $session, int $orderId): string
    {
        return Cache::store('redis_volatile')->get($this->key($session).':pay:'.$orderId)
            ?? throw new BusinessException('请先用原绑定查询待付订单');
    }
}
