<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;
use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * 仅按已发布 release 快照生成五语言最小客户端代码。
 *
 * 不读取草稿、不嵌入密钥/示例响应/私有品牌或用户数据；模板固定、版本 hash，
 * 同一 release/checksum/origin/模板内容缓存一天。
 */
final class SdkBuilder
{
    public const FILES = [
        'python' => 'open_api.py',
        'php' => 'OpenApi.php',
        'node' => 'open-api.mjs',
        'go' => 'open_api.go',
        'java' => 'OpenApi.java',
    ];

    public function __construct(private readonly OpenApiDocumentationService $docs) {}

    /**
     * @return array<string, mixed>
     */
    public function build(object $release, bool $rebuild = false): array
    {
        try {
            $origin = rtrim(PublicUrl::api(), '/');
        } catch (Throwable) {
            throw new BusinessException('API 基础地址尚未正确配置，无法构建 SDK', 50300, 503);
        }
        if (! preg_match('~^https?://[a-zA-Z0-9.:-]+(?:/[a-zA-Z0-9_-]+)*$~D', $origin)) {
            throw new BusinessException('API 基础地址尚未正确配置，无法构建 SDK', 50300, 503);
        }
        $templates = [];
        foreach (self::FILES as $language => $file) {
            $path = resource_path('open-api-sdk/'.$file.'.stub');
            $template = is_file($path) ? file_get_contents($path) : false;
            if (! is_string($template)) {
                throw new BusinessException('SDK 模板缺失，无法构建', 50300, 503);
            }
            $templates[$language] = $template;
        }
        $key = 'open-api:sdk:v1:'.$release->release_id.':'.$release->checksum.':'
            .hash('sha256', $origin.implode('', $templates));
        if (! $rebuild) {
            try {
                $cached = Cache::get($key);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
                // 缓存不可用时直接重建。
            }
        }

        $snapshot = $this->docs->snapshotOfRelease($release);
        $routes = [];
        $postIds = [];
        foreach ((array) ($snapshot['operations'] ?? []) as $operation) {
            $id = (string) ($operation['operation_id'] ?? '');
            $method = strtoupper((string) ($operation['method'] ?? ''));
            $path = (string) ($operation['path'] ?? '');
            if (! preg_match('/\A[a-z0-9][a-z0-9_-]*\z/', $id)
                || ! in_array($method, ['GET', 'POST'], true)
                || ! preg_match('~\A/api/v2/open/[a-zA-Z0-9_{}-]+(?:/[a-zA-Z0-9_{}-]+)*\z~D', $path)) {
                throw new BusinessException('发布版本包含不可生成的 API 操作', 50300, 503);
            }
            $routes[$id] = $method.' '.$path;
            if ($method === 'POST') {
                $postIds[] = $id;
            }
        }
        if ($routes === []) {
            throw new BusinessException('发布版本没有可生成的 API 操作', 50300, 503);
        }

        $bundle = [
            'release' => (int) $release->release_no,
            'checksum' => (string) $release->checksum,
            'operations' => count($routes),
            'files' => [],
        ];
        foreach ($templates as $language => $template) {
            $lines = [];
            foreach ($routes as $id => $route) {
                $lines[] = match ($language) {
                    'java' => '        routes.put("'.$id.'", "'.$route.'");',
                    'php' => '        "'.$id.'" => "'.$route.'",',
                    default => '    "'.$id.'": "'.$route.'",',
                };
            }
            $source = strtr($template, [
                '@idempotent@' => implode(', ', array_map(static fn (string $id): string => '"'.$id.'"', $postIds)),
                '@routes@' => implode("\n", $lines),
                '@url@' => $origin,
                '@release@' => (string) $release->release_no,
            ]);
            $bundle['files'][$language] = [
                'name' => self::FILES[$language],
                'language' => $language,
                'release' => (int) $release->release_no,
                'source' => $source,
                'sha256' => hash('sha256', $source),
            ];
        }
        try {
            Cache::put($key, $bundle, now()->addDay());
        } catch (Throwable) {
            // 缓存失败不影响本次构建结果。
        }

        return $bundle;
    }
}
