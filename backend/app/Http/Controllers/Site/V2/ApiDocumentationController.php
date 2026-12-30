<?php

declare(strict_types=1);

namespace App\Http\Controllers\Site\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 公开只读 API 文档：仅暴露当前已发布 release 快照，不读取草稿/管理字段。
 */
final class ApiDocumentationController extends Controller
{
    public function download(Request $request, OpenApiDocumentationService $docs): Response
    {
        $release = $docs->currentRelease();
        $body = $docs->publishedSpec($release);

        $response = $this->respond(
            $request,
            $release,
            'spec',
            $body,
            'application/json; charset=UTF-8'
        );
        $response->headers->set('Content-Disposition', 'inline; filename="openapi.json"');

        return $response;
    }

    public function catalog(Request $request, OpenApiDocumentationService $docs): Response
    {
        $release = $docs->currentRelease();
        $locale = (string) ($request->route('locale') ?: $request->query('locale', 'zh-CN'));
        if (! in_array($locale, OpenApiDocumentationService::LOCALES, true)) {
            throw new BusinessException('不支持的文档语言');
        }
        $body = (string) json_encode(
            $docs->publishedCatalog($locale, $release),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        return $this->respond($request, $release, 'catalog:'.$locale, $body, 'application/json; charset=UTF-8');
    }

    private function respond(
        Request $request,
        object $release,
        string $variant,
        string $body,
        string $contentType
    ): Response {
        $response = response($body, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=300, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'X-API-Docs-Release' => (string) $release->release_no,
            'X-API-Docs-Checksum' => (string) $release->checksum,
        ]);
        $response->setEtag(hash('sha256', $release->checksum.'|'.$variant.'|'.$body));
        $response->isNotModified($request);

        return $response;
    }
}
