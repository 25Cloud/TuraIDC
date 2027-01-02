<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\BusinessException;
use App\Models\Setting;

/**
 * 前端界面模板注册表（仓库根 frontend-templates.json）的 PHP 读取入口。
 *
 * 构建脚本、架构检查和后台配置都从同一份 JSON 解析「端 → 模板」映射，
 * 新增模板只需登记注册表并把源码放进对应 workspace，不在业务代码里写死目录名。
 */
class FrontendTemplateRegistry
{
    public const SETTING_GROUP = 'basic';

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /**
     * 注册表文件位置。
     *
     * 源码部署读仓库根唯一真源；Docker 后端镜像只打包 backend/，构建时会把仓库根
     * 同名文件放进 backend 根目录随镜像发布，因此优先读这份副本，找不到再回落
     * 仓库根。容器内 php-fpm 的 open_basedir 只放行 backend/ 与 /tmp，绝不能先
     * 探测 backend 之外的路径，否则会触发 open_basedir 警告。
     */
    public static function registryPath(): string
    {
        $bundled = base_path('frontend-templates.json');
        if (is_file($bundled)) {
            return $bundled;
        }

        return base_path('../frontend-templates.json');
    }

    public static function clearCache(): void
    {
        self::$cache = null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $path = self::registryPath();
        if (! is_file($path)) {
            throw new \RuntimeException('缺少前端模板注册表：frontend-templates.json');
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded) || ! isset($decoded['surfaces']) || ! is_array($decoded['surfaces'])) {
            throw new \RuntimeException('前端模板注册表必须包含 surfaces 对象');
        }

        foreach ($decoded['surfaces'] as $surface => $config) {
            if (! is_array($config) || ! isset($config['templates']) || ! is_array($config['templates'])) {
                throw new \RuntimeException("前端模板注册表 {$surface} 缺少 templates");
            }

            $default = (string) ($config['default'] ?? '');
            if ($default === '' || ! isset($config['templates'][$default])) {
                throw new \RuntimeException("前端模板注册表 {$surface} 的 default 模板不存在");
            }

            foreach ($config['templates'] as $templateId => $template) {
                if (! is_array($template) || trim((string) ($template['dir'] ?? '')) === '' || trim((string) ($template['workspace'] ?? '')) === '') {
                    throw new \RuntimeException("前端模板注册表 {$surface}/{$templateId} 缺少 dir 或 workspace");
                }
            }
        }

        return self::$cache = $decoded;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function surfaces(): array
    {
        return self::all()['surfaces'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function surface(string $surface): array
    {
        $surfaces = self::surfaces();
        if (! isset($surfaces[$surface])) {
            throw new BusinessException('未知前端端：'.$surface, 42200);
        }

        return $surfaces[$surface];
    }

    public static function isSwitchable(string $surface): bool
    {
        $config = self::surface($surface);

        return ($config['switchable'] ?? true) !== false;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function switchableSurfaces(): array
    {
        return array_filter(
            self::surfaces(),
            static fn (array $config): bool => ($config['switchable'] ?? true) !== false
        );
    }

    public static function settingKey(string $surface): string
    {
        $config = self::surface($surface);
        $explicit = trim((string) ($config['settingKey'] ?? ''));

        return $explicit !== '' ? $explicit : 'frontend_template_'.$surface;
    }

    public static function defaultTemplate(string $surface): string
    {
        return (string) self::surface($surface)['default'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function template(string $surface, string $templateId): array
    {
        $templates = self::surface($surface)['templates'];
        if (! isset($templates[$templateId]) || ! is_array($templates[$templateId])) {
            $available = implode('、', array_keys($templates));

            throw new BusinessException("{$surface} 不支持模板 {$templateId}；可选模板：{$available}", 42200);
        }

        return $templates[$templateId];
    }

    public static function hasTemplate(string $surface, string $templateId): bool
    {
        return isset(self::surface($surface)['templates'][$templateId]);
    }

    public static function assertSelectable(string $surface, string $templateId): void
    {
        $config = self::surface($surface);
        if (($config['switchable'] ?? true) === false) {
            $label = (string) ($config['label'] ?? $surface);

            throw new BusinessException("{$label}不参与模板切换，只能使用默认模板 ".self::defaultTemplate($surface), 42200);
        }

        self::template($surface, $templateId);
    }

    public static function activeTemplate(string $surface): string
    {
        if (! self::isSwitchable($surface)) {
            return self::defaultTemplate($surface);
        }

        $default = self::defaultTemplate($surface);
        $value = trim((string) Setting::getValue(
            self::SETTING_GROUP,
            self::settingKey($surface),
            $default
        ));

        return self::hasTemplate($surface, $value) ? $value : $default;
    }

    /**
     * 后台设置页使用的可选模板清单（只含参与切换的端，管理端固定不暴露）。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function adminPayload(): array
    {
        $surfaces = [];

        foreach (self::switchableSurfaces() as $surface => $config) {
            $templates = [];
            foreach ($config['templates'] as $templateId => $template) {
                $templates[] = [
                    'id' => (string) $templateId,
                    'label' => (string) ($template['label'] ?? $templateId),
                    'description' => (string) ($template['description'] ?? ''),
                    'ui' => (string) ($template['ui'] ?? ''),
                ];
            }

            $surfaces[$surface] = [
                'key' => self::settingKey($surface),
                'label' => (string) ($config['label'] ?? $surface),
                'description' => (string) ($config['description'] ?? ''),
                'default' => self::defaultTemplate($surface),
                'active' => self::activeTemplate($surface),
                'templates' => $templates,
            ];
        }

        return $surfaces;
    }

    /**
     * 公开站点配置里输出的激活模板字段。
     *
     * @return array<string, string>
     */
    public static function publicPayload(): array
    {
        $payload = [];

        foreach (self::switchableSurfaces() as $surface => $config) {
            $payload[self::settingKey($surface)] = self::activeTemplate($surface);
        }

        return $payload;
    }
}
