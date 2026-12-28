<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support;

/** 配置从首次写入起私有；失败时保留原文件。 */
final class PrivateFileWriter
{
    public static function write(string $path, string $content): void
    {
        $directory = dirname($path);
        if (realpath($directory) !== $directory) {
            throw new \RuntimeException('配置路径不允许包含符号链接');
        }
        self::rejectSymlink($path);
        $temporary = $directory.'/.private-'.bin2hex(random_bytes(16));
        $mask = umask(0077);
        try {
            $handle = @fopen($temporary, 'xb');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new \RuntimeException('无法私有创建配置临时文件');
        }
        try {
            if (! chmod($temporary, 0600)) {
                throw new \RuntimeException('无法设置配置私有权限');
            }
            $offset = 0;
            while ($offset < strlen($content)) {
                $written = fwrite($handle, substr($content, $offset));
                if ($written === false || $written === 0) {
                    throw new \RuntimeException('配置写入失败');
                }
                $offset += $written;
            }
            if (! fflush($handle) || ! fsync($handle)) {
                throw new \RuntimeException('配置同步失败');
            }
            clearstatcache(true, $path);
            self::rejectSymlink($path);
            if (! rename($temporary, $path)) {
                throw new \RuntimeException('配置原子发布失败');
            }
        } finally {
            fclose($handle);
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function rejectSymlink(string $path): void
    {
        if (is_link($path)) {
            throw new \RuntimeException('配置路径不允许包含符号链接');
        }
    }
}
