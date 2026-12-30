<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Services\OpenApi\DebugTicket;
use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use App\Services\OpenApi\OpenApiConfig;
use App\Services\OpenApi\SdkBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 开发者控制台只读目录、五语言 SDK 与在线调试票据。
 * 不提供文档编辑/发布能力（管理端独立权限），不返回草稿。
 */
final class DeveloperController extends Controller
{
    public function __construct(private readonly OpenApiDocumentationService $docs) {}

    public function catalog(Request $request, OpenApiConfig $config): JsonResponse
    {
        $locale = (string) $request->query('locale', '');
        if (! in_array($locale, OpenApiDocumentationService::LOCALES, true)) {
            $locale = match (app()->getLocale()) {
                'en_US' => 'en',
                'zh_TW' => 'zh-TW',
                'zh_HK' => 'zh-HK',
                default => 'zh-CN',
            };
        }
        $release = $this->docs->currentRelease();
        $catalog = $this->docs->publishedCatalog($locale, $release);
        $live = [];
        if ($config->enabled() && $config->debugEnabled()) {
            foreach (DebugTicket::READS as $template => $scope) {
                $operation = $this->docs->publishedOperation('GET', $template, $release);
                $expected = $scope === '' ? '' : $scope.':read';
                if ($operation && (string) ($operation['scope'] ?? '') === $expected) {
                    $live[] = $template;
                }
            }
        }

        return $this->success([
            'catalog' => $catalog,
            'release' => (int) $release->release_no,
            'release_id' => (int) $release->release_id,
            'checksum' => (string) $release->checksum,
            'published' => (string) $release->published_at,
            'live' => $live,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function ticket(Request $request, DebugTicket $tickets): JsonResponse
    {
        $input = $request->validate([
            'key_id' => ['required', 'integer', 'min:1'],
            'path' => ['required', 'string', 'max:250'],
            'release' => ['required', 'integer', 'min:1'],
        ]);
        $ticket = $tickets->issue(
            (int) $request->user()->id,
            (int) $input['key_id'],
            (string) $input['path'],
            (int) $input['release'],
            (string) $request->ip()
        );

        return $this->success(['ticket' => $ticket])->header('Cache-Control', 'private, no-store');
    }

    public function sdk(string $language, SdkBuilder $builder): JsonResponse
    {
        if (! isset(SdkBuilder::FILES[$language])) {
            throw new BusinessException('不支持的 SDK 语言', 40400, 404);
        }
        $release = $this->docs->currentRelease();
        $bundle = $builder->build($release);

        return $this->success([
            'release' => (int) $bundle['release'],
            'checksum' => (string) $bundle['checksum'],
            'operations' => (int) $bundle['operations'],
        ] + $bundle['files'][$language])->header('Cache-Control', 'private, no-store');
    }
}
