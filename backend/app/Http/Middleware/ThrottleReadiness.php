<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use App\Support\PrivateFileWriter;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ThrottleReadiness
{
    private const PER_MINUTE = 30;

    // 一个实例最多记录 1024 个来源，满后按 LRU 淘汰最久未活跃来源以防源表耗尽型 DoS。
    private const MAX_SOURCES = 1024;

    private const MAX_STATE_BYTES = 65536;

    public function handle(Request $request, Closure $next): Response
    {
        $remaining = $this->consume((string) $request->ip());

        if ($remaining === null) {
            return response()->json([
                'code' => 50300,
                'message' => '服务未就绪',
                'data' => ['status' => 'not_ready', 'checks' => ['rate_limit' => false]],
                'timestamp' => now()->timestamp,
            ], 503);
        }

        if ($remaining < 0) {
            throw new ThrottleRequestsException('Too Many Attempts.');
        }

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) self::PER_MINUTE);
        $response->headers->set('X-RateLimit-Remaining', (string) $remaining);

        return $response;
    }

    private function consume(string $ip): ?int
    {
        $directory = rtrim((string) config('health.readiness_limiter_path'), DIRECTORY_SEPARATOR);
        if ($directory === '' || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))) {
            return null;
        }

        $permissions = @fileperms($directory);
        if (is_link($directory) || $permissions === false || ($permissions & 0022) !== 0
            || (function_exists('posix_geteuid') && @fileowner($directory) !== posix_geteuid())) {
            return null;
        }

        $path = $directory.DIRECTORY_SEPARATOR.'requests.json';
        $lockPath = $directory.DIRECTORY_SEPARATOR.'requests.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && ! is_file($lockPath))) {
            return null;
        }
        $stream = @fopen($lockPath, 'c+b');
        if ($stream === false) {
            return null;
        }

        try {
            // 同一实例的所有 PHP 工作进程在锁内更新一个有限大小的分钟计数。
            $locked = false;
            for ($attempt = 0; $attempt < 10; $attempt++) {
                if (@flock($stream, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    $locked = true;
                    break;
                }
                if (! $wouldBlock) {
                    break;
                }
                usleep(2000);
            }
            if (! $locked) {
                return null;
            }
            $minute = intdiv(now()->timestamp, 60);
            clearstatcache(true, $path);
            if (is_link($path) || (file_exists($path) && ! is_file($path))) {
                return null;
            }
            $contents = is_file($path) ? @file_get_contents($path, false, null, 0, self::MAX_STATE_BYTES + 1) : '';
            if ($contents === false || strlen($contents) > self::MAX_STATE_BYTES) {
                return null;
            }
            $state = $contents === '' ? ['minute' => $minute, 'counts' => []] : json_decode($contents, true);
            if (! is_array($state) || ! is_int($state['minute'] ?? null) || ! is_array($state['counts'] ?? null)) {
                return null;
            }
            // 时钟回拨时沿用当前窗口，避免通过重新计数放宽额度。
            $minute = max($minute, $state['minute']);
            $counts = $state['minute'] === $minute ? $state['counts'] : [];
            $source = substr(hash('sha256', $ip), 0, 32);
            $count = (int) ($counts[$source] ?? 0);
            if ($count >= self::PER_MINUTE) {
                return -1;
            }

            if ($count === 0 && count($counts) >= self::MAX_SOURCES) {
                unset($counts[array_key_first($counts)]);
            } else {
                unset($counts[$source]);
            }

            $counts[$source] = $count + 1;
            $updated = json_encode(['minute' => $minute, 'counts' => $counts]);
            if ($updated === false) {
                return null;
            }

            // 通过 PrivateFileWriter 原子私有落盘，保留上一次完整计数以便进程中断或写盘失败后恢复。
            try {
                PrivateFileWriter::write($path, $updated);
            } catch (\Throwable) {
                return null;
            }

            return self::PER_MINUTE - $counts[$source];
        } finally {
            fclose($stream);
        }
    }
}
