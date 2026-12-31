<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Unit;

use App\Support\PrivateFileWriter;
use PHPUnit\Framework\TestCase;

final class PrivateFileWriterTest extends TestCase
{
    public function test_configuration_is_private_from_creation_and_links_are_rejected(): void
    {
        $directory = sys_get_temp_dir().'/private-config-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $file = $directory.'/.env';
        $mask = umask(0000);
        try {
            PrivateFileWriter::write($file, 'synthetic-key');
            clearstatcache();
            $this->assertSame(0600, fileperms($file) & 0777);
            PrivateFileWriter::write($file, 'replacement');
            $this->assertSame('replacement', file_get_contents($file));
            symlink($file, $directory.'/link');
            try {
                PrivateFileWriter::write($directory.'/link', 'must-not-write');
                $this->fail('符号链接未拒绝');
            } catch (\RuntimeException) {
                $this->assertSame('replacement', file_get_contents($file));
            }
            $this->assertSame([], glob($directory.'/.private-*'));
        } finally {
            umask($mask);
            @unlink($directory.'/link');
            @unlink($file);
            rmdir($directory);
        }
    }
}
