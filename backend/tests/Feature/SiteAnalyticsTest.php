<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\Setting;
use App\Services\Site\SeoRenderService;
use App\Support\AdminPermissions;
use App\Support\ContentPublishedCacheVersion;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 站长统计代码（analytics_head_code）的端到端契约。
 *
 * 这是「入库即净化」不变量的显式例外：写入端原样落库（RAW_CODE_KEYS），
 * SSR 与三端运行时原样注入。锁住四件事：
 *  1. 管理员粘贴的 <script> 片段不会被 strip_tags 清空；
 *  2. 公开只读接口返回该片段；
 *  3. SEO 渲染的 HTML 里出现片段原文与「已注入」meta 标记；
 *  4. 未配置时页面里不出现标记（运行时通道据此跳过）。
 */
class SiteAnalyticsTest extends TestCase
{
    private string $originalValue = '';

    private bool $originalExists = false;

    private string $shellPath = '';

    /** @var list<array{admin: int, role: int}> */
    private array $createdAdmins = [];

    protected function setUp(): void
    {
        parent::setUp();

        // render() 需要一个前端 shell 模板作底：CI 里没有 frontends 容器，
        // 指向 http 地址会抛 ConnectionException，所以和 SeoRenderServiceTest
        // 一样用系统临时目录里的 file:// 模板。
        $this->shellPath = (string) tempnam(sys_get_temp_dir(), 'seo-shell-analytics-');
        file_put_contents($this->shellPath, <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title>默认标题</title>
</head>
<body><div id="app"></div></body>
</html>
HTML);
        config(['idc.seo.frontend_shell_url' => 'file://'.$this->shellPath]);

        $row = DB::table('settings')
            ->where('group_key', 'basic')
            ->where('item_key', 'analytics_head_code')
            ->first(['item_value']);
        $this->originalExists = $row !== null;
        $this->originalValue = (string) ($row?->item_value ?? '');
    }

    protected function tearDown(): void
    {
        if ($this->shellPath !== '' && is_file($this->shellPath)) {
            @unlink($this->shellPath);
        }

        $query = DB::table('settings')
            ->where('group_key', 'basic')
            ->where('item_key', 'analytics_head_code');
        $this->originalExists
            ? $query->update(['item_value' => $this->originalValue])
            : $query->delete();

        foreach ($this->createdAdmins as $created) {
            DB::table('admin_users')->where('id', $created['admin'])->delete();
            DB::table('roles')->where('id', $created['role'])->delete();
        }

        parent::tearDown();
    }

    public function test_analytics_head_code_is_stored_raw_without_stripping_tags(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::SETTINGS_MANAGE]));

        $snippet = "<script>\n  var _hmt = _hmt || [];\n  (function() {var hm = document.createElement('script');})();\n</script>";
        $this->postJson('/api/v2/admin/settings', [
            'group' => 'basic',
            'settings' => ['analytics_head_code' => $snippet],
        ])->assertOk();

        // strip_tags 会把 <script> 连内容一起删（表现为「保存成功但内容消失」），
        // html_entity_decode 还会改写 JS 字符串里的实体——这个键必须原样落库。
        $stored = (string) Setting::getValue('basic', 'analytics_head_code');
        $this->assertSame($snippet, $stored);
    }

    public function test_site_analytics_endpoint_returns_configured_code(): void
    {
        Setting::setValue('basic', 'analytics_head_code', '<script>window.__MARK__=1;</script>');

        $this->getJson('/api/v2/site/analytics')
            ->assertOk()
            ->assertJsonPath('data.code', '<script>window.__MARK__=1;</script>');
    }

    public function test_seo_render_injects_analytics_code_and_marker(): void
    {
        Setting::setValue('basic', 'analytics_head_code', '<script>window.__ANALYTICS_MARK__=42;</script>');
        // basic 组写入会 bump 内容版本；这里显式再 bump 一次，防设置直写绕过 bump。
        ContentPublishedCacheVersion::bump();

        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('about');
        $html = (string) $rendered['html'];

        // 片段原样出现（不转义），且带「已注入」标记：运行时通道看到标记就跳过。
        $this->assertStringContainsString('window.__ANALYTICS_MARK__=42;', $html);
        $this->assertStringContainsString('<meta name="site-analytics" content="1">', $html);
        $this->assertSame(1, substr_count($html, 'window.__ANALYTICS_MARK__=42;'));
    }

    public function test_seo_render_omits_marker_when_code_empty(): void
    {
        DB::table('settings')
            ->where('group_key', 'basic')
            ->where('item_key', 'analytics_head_code')
            ->delete();
        ContentPublishedCacheVersion::bump();

        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('about');
        $html = (string) $rendered['html'];

        $this->assertStringNotContainsString('site-analytics', $html);
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'site-analytics-'.$suffix,
            'label' => 'Site Analytics',
            'permissions' => $permissions,
        ]);

        $admin = AdminUser::query()->create([
            'username' => 'site-analytics-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Site Analytics',
            'email' => 'site-analytics-'.$suffix.'@example.com',
            'status' => 1,
        ]);

        $this->createdAdmins[] = ['admin' => (int) $admin->id, 'role' => (int) $role->id];

        return $admin;
    }
}
