<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\Seo\Lib\IndexNowClient;

require_once dirname(__DIR__, 2).'/plugins/addons/seo/lib/IndexNowClient.php';

/**
 * IndexNow 提交客户端。
 *
 * 关注点不是「HTTP 能不能发出去」，而是四个会静默出错的边界：
 * 非本站地址必须被剔掉（否则整批 422）、批次上限、钥匙文件地址、状态码语义。
 */
final class PluginSeoIndexNowClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['idc.seo.site_url' => 'https://idc.25y.cn']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function config(array $overrides = []): array
    {
        return array_replace([
            'enabled' => true,
            'key' => '6ebfd90b89672e322e4b2aae61ff854a',
            'endpoint' => 'https://api.indexnow.org/indexnow',
            'batch_size' => 2,
            'max_urls_per_run' => 500,
        ], $overrides);
    }

    public function test_key_location_points_to_core_served_key_file(): void
    {
        $client = new IndexNowClient($this->config());

        $this->assertSame('https://idc.25y.cn/indexnow-key.txt', $client->keyLocation());
        $this->assertSame('idc.25y.cn', $client->host());
        $this->assertTrue($client->enabled());
    }

    public function test_missing_key_disables_submission_without_http_call(): void
    {
        Http::fake();

        $result = (new IndexNowClient($this->config(['key' => ''])))->submit(['https://idc.25y.cn/products']);

        $this->assertSame(0, $result['submitted']);
        $this->assertFalse($result['ok']);
        $this->assertNotSame('', $result['skipped']);
        Http::assertNothingSent();
    }

    public function test_foreign_host_urls_are_dropped_before_submitting(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 200)]);

        $result = (new IndexNowClient($this->config()))->submit([
            'https://idc.25y.cn/products',
            'https://evil.example.com/injected',
            'https://idc.25y.cn/products',
        ]);

        $this->assertSame(1, $result['submitted']);
        $this->assertTrue($result['ok']);

        Http::assertSent(static function (Request $request): bool {
            $urlList = $request->data()['urlList'] ?? [];

            return $urlList === ['https://idc.25y.cn/products'];
        });
    }

    public function test_urls_are_chunked_by_batch_size(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 200)]);

        $urls = [];
        for ($index = 1; $index <= 5; $index++) {
            $urls[] = "https://idc.25y.cn/products/2026/{$index}";
        }

        $result = (new IndexNowClient($this->config(['batch_size' => 2])))->submit($urls);

        $this->assertSame(5, $result['submitted']);
        $this->assertCount(3, $result['batches']);
        $this->assertSame([2, 2, 1], array_column($result['batches'], 'count'));
    }

    public function test_forbidden_status_is_reported_as_key_file_failure(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 403)]);

        $result = (new IndexNowClient($this->config()))->submit(['https://idc.25y.cn/products']);

        $this->assertFalse($result['ok']);
        $this->assertSame(403, $result['batches'][0]['status']);
        $this->assertStringContainsString('钥匙文件', (string) $result['batches'][0]['message']);
    }

    public function test_accepted_status_202_counts_as_success(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 202)]);

        $result = (new IndexNowClient($this->config()))->submit(['https://idc.25y.cn/products']);

        $this->assertTrue($result['ok']);
    }
}
