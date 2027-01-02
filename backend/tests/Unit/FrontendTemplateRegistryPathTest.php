<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\FrontendTemplateRegistry;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * 前端模板注册表定位：源码部署读仓库根，Docker 后端镜像读随镜像放进 backend 根的副本。
 */
class FrontendTemplateRegistryPathTest extends TestCase
{
    private string $originalBasePath;

    private string $canonicalRegistry;

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalBasePath = base_path();
        $this->canonicalRegistry = (string) file_get_contents(
            $this->originalBasePath.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'frontend-templates.json'
        );
        FrontendTemplateRegistry::clearCache();
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBasePath);
        FrontendTemplateRegistry::clearCache();

        foreach ($this->tempDirs as $dir) {
            File::deleteDirectory($dir);
        }

        parent::tearDown();
    }

    /**
     * 构造临时部署布局：<root>/backend 是 Laravel base_path，<root> 相当于仓库根或容器 /var/www。
     *
     * @return array{0: string, 1: string} [backend 目录, 根目录]
     */
    private function fakeDeployment(bool $rootRegistry, bool $bundledRegistry): array
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'turaidc-registry-'.bin2hex(random_bytes(6));
        $backend = $root.DIRECTORY_SEPARATOR.'backend';
        File::ensureDirectoryExists($backend);
        $this->tempDirs[] = $root;

        if ($rootRegistry) {
            File::put($root.DIRECTORY_SEPARATOR.'frontend-templates.json', $this->canonicalRegistry);
        }
        if ($bundledRegistry) {
            File::put($backend.DIRECTORY_SEPARATOR.'frontend-templates.json', $this->canonicalRegistry);
        }

        $this->app->setBasePath($backend);
        FrontendTemplateRegistry::clearCache();

        return [$backend, $root];
    }

    public function test_source_deployment_reads_registry_from_repository_root(): void
    {
        [, $root] = $this->fakeDeployment(rootRegistry: true, bundledRegistry: false);

        $this->assertSame(
            (string) realpath($root.DIRECTORY_SEPARATOR.'frontend-templates.json'),
            (string) realpath(FrontendTemplateRegistry::registryPath()),
        );
        $this->assertSame(['www', 'console', 'admin'], array_keys(FrontendTemplateRegistry::surfaces()));
    }

    public function test_docker_backend_reads_bundled_registry_inside_base_path(): void
    {
        [$backend] = $this->fakeDeployment(rootRegistry: false, bundledRegistry: true);

        $this->assertSame($backend.DIRECTORY_SEPARATOR.'frontend-templates.json', FrontendTemplateRegistry::registryPath());
        $this->assertSame(['www', 'console', 'admin'], array_keys(FrontendTemplateRegistry::surfaces()));
    }

    public function test_missing_registry_fails_loudly_instead_of_falling_back_to_defaults(): void
    {
        $this->fakeDeployment(rootRegistry: false, bundledRegistry: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('缺少前端模板注册表：frontend-templates.json');

        FrontendTemplateRegistry::all();
    }

    public function test_backend_docker_image_copies_registry_into_backend_root(): void
    {
        $dockerfile = (string) file_get_contents(
            $this->originalBasePath.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'deploy'.DIRECTORY_SEPARATOR.'docker'
            .DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'Dockerfile'
        );

        $this->assertMatchesRegularExpression(
            '/^COPY\s+frontend-templates\.json\s+\/opt\/backend-src\/frontend-templates\.json\s*$/m',
            $dockerfile,
            '后端镜像必须把仓库根的 frontend-templates.json 放进 /opt/backend-src/，否则容器内读不到模板注册表',
        );
    }
}
