<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Exceptions\BusinessException;
use App\Support\FrontendTemplateRegistry;
use RuntimeException;

/**
 * 把后台选择的界面模板同步到运行时软链。
 *
 * 构建产物发布到 frontend-runtime/<端>/<模板>/，Nginx 只认稳定路径
 * frontend-runtime/<端>/current。切换模板即原子替换 current 软链，不改变对外 URL。
 */
class FrontendTemplateRuntimeService
{
    public function root(): string
    {
        $configured = trim((string) config('idc.frontend_runtime.root', ''));

        return rtrim($configured !== '' ? $configured : base_path('../frontend-runtime'), '/\\');
    }

    public function artifactPath(string $surface, string $templateId): string
    {
        return $this->root().DIRECTORY_SEPARATOR.$surface.DIRECTORY_SEPARATOR.$templateId;
    }

    public function currentPath(string $surface): string
    {
        return $this->root().DIRECTORY_SEPARATOR.$surface.DIRECTORY_SEPARATOR.'current';
    }

    public function assertArtifactsAvailable(string $surface, string $templateId): void
    {
        $path = $this->artifactPath($surface, $templateId);
        if (! is_dir($path) || ! is_file($path.DIRECTORY_SEPARATOR.'index.html')) {
            throw new BusinessException(
                "模板 {$surface}:{$templateId} 尚未发布到运行时，请先执行 bash deploy/build-frontends.sh",
                42200
            );
        }
    }

    /**
     * 原子切换某一端的 current 软链到指定模板。
     */
    public function activate(string $surface, string $templateId): void
    {
        FrontendTemplateRegistry::assertSelectable($surface, $templateId);
        $this->assertArtifactsAvailable($surface, $templateId);

        $surfaceDir = dirname($this->currentPath($surface));
        if (! is_dir($surfaceDir) && ! mkdir($surfaceDir, 0775, true) && ! is_dir($surfaceDir)) {
            throw new RuntimeException('无法创建前端运行时目录：'.$surfaceDir);
        }

        $link = $this->currentPath($surface);
        if (is_dir($link) && ! is_link($link) && DIRECTORY_SEPARATOR !== '\\') {
            throw new RuntimeException("运行时 current 是普通目录，拒绝覆盖：{$link}");
        }

        $temp = $surfaceDir.DIRECTORY_SEPARATOR.'.current-next-'.bin2hex(random_bytes(6));
        if ((is_link($temp) || file_exists($temp)) && ! @unlink($temp)) {
            throw new RuntimeException('无法清理临时软链：'.$temp);
        }

        if (! @symlink($templateId, $temp)) {
            // Windows 开发机普通账号没有创建 symlink 的权限；退化为「整目录原子替换」，
            // 生产 Linux 始终走软链。两种方式对外都是同一个 current 路径。
            $this->activateByCopy($surface, $templateId, $surfaceDir, $link);

            return;
        }

        if (! @rename($temp, $link)) {
            // Windows 下 rename 不能直接覆盖已有软链，退化为先删再换；Linux 生产走原子 rename。
            if ((is_link($link) || file_exists($link)) && ! @unlink($link)) {
                @unlink($temp);

                throw new RuntimeException('无法替换运行时软链：'.$link);
            }

            if (! @rename($temp, $link)) {
                @unlink($temp);

                throw new RuntimeException('无法启用运行时软链：'.$link);
            }
        }

        $this->writeActiveMetadata($surface, $templateId);
    }

    private function activateByCopy(string $surface, string $templateId, string $surfaceDir, string $link): void
    {
        $artifact = $this->artifactPath($surface, $templateId);
        $suffix = bin2hex(random_bytes(6));
        $staging = $surfaceDir.DIRECTORY_SEPARATOR.'.current-next-'.$suffix;
        $backup = $surfaceDir.DIRECTORY_SEPARATOR.'.current-prev-'.$suffix;

        try {
            $this->copyDirectory($artifact, $staging);

            $hadPrevious = is_dir($link) && ! is_link($link);
            if ($hadPrevious && ! @rename($link, $backup)) {
                throw new RuntimeException('无法备份当前运行时目录：'.$link);
            }

            if (! @rename($staging, $link)) {
                if ($hadPrevious) {
                    @rename($backup, $link);
                }

                throw new RuntimeException('无法启用运行时目录：'.$link);
            }
        } finally {
            if (is_dir($staging)) {
                $this->removeDirectory($staging);
            }
            if (is_dir($backup)) {
                $this->removeDirectory($backup);
            }
        }

        $this->writeActiveMetadata($surface, $templateId);
    }

    private function copyDirectory(string $source, string $destination): void
    {
        if (! mkdir($destination, 0775, true) && ! is_dir($destination)) {
            throw new RuntimeException('无法创建运行时目录：'.$destination);
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($source) + 1);
            $target = $destination.DIRECTORY_SEPARATOR.$relative;
            if ($item->isDir()) {
                if (! is_dir($target) && ! mkdir($target, 0775, true) && ! is_dir($target)) {
                    throw new RuntimeException('无法创建运行时目录：'.$target);
                }
            } elseif (! copy($item->getPathname(), $target)) {
                throw new RuntimeException('无法复制运行时文件：'.$target);
            }
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir() && ! $item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($directory);
    }

    /**
     * 按后台配置同步所有可切换端；指定 $surface 时只同步该端。
     *
     * @return array<string, string> 端 => 激活模板 id
     */
    public function sync(?string $surface = null): array
    {
        $surfaces = FrontendTemplateRegistry::switchableSurfaces();
        if ($surface !== null) {
            FrontendTemplateRegistry::surface($surface);
            if (! FrontendTemplateRegistry::isSwitchable($surface)) {
                throw new BusinessException("{$surface} 不参与模板切换", 42200);
            }
            $surfaces = [$surface => $surfaces[$surface]];
        }

        $active = [];
        foreach (array_keys($surfaces) as $surfaceKey) {
            $templateId = FrontendTemplateRegistry::activeTemplate($surfaceKey);
            $this->activate($surfaceKey, $templateId);
            $active[$surfaceKey] = $templateId;
        }

        return $active;
    }

    /**
     * 读取 current 当前指向的模板 id（仅用于运维/自检展示）。
     */
    public function currentTemplate(string $surface): ?string
    {
        $link = $this->currentPath($surface);
        if (is_link($link)) {
            $target = readlink($link);

            return $target === false ? null : basename($target);
        }

        $metadataPath = dirname($link).DIRECTORY_SEPARATOR.'active-template.json';
        if (! is_file($metadataPath)) {
            return null;
        }

        $metadata = json_decode((string) file_get_contents($metadataPath), true);
        $template = is_array($metadata) ? trim((string) ($metadata['template'] ?? '')) : '';

        return $template !== '' ? $template : null;
    }

    private function writeActiveMetadata(string $surface, string $templateId): void
    {
        $surfaceDir = dirname($this->currentPath($surface));
        $path = $surfaceDir.DIRECTORY_SEPARATOR.'active-template.json';
        $metadata = [
            'surface' => $surface,
            'template' => $templateId,
            'current' => $templateId,
            'updated_at' => now()->toIso8601String(),
        ];

        $json = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json !== false) {
            @file_put_contents($path, $json.PHP_EOL);
        }
    }
}
