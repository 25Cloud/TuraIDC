<?php

declare(strict_types=1);

namespace App\Http\Controllers\Site\V2;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;

/**
 * 站长配置的统计代码片段（原样返回）。
 *
 * 独立于 /v2/site/config：片段可能到 20KB，而 config 是首页每次必拉的载荷，
 * 有 50KB 体积断言，塞进去会挤占首屏预算；且只有不经过 SSR 的 SPA 兜底路径
 * 需要运行时拉取，按需一条接口最省。
 *
 * 内容由站长在后台维护（SETTINGS_MANAGE 才能写），写入端不做 strip_tags
 * （UpdateSettingsRequest::RAW_CODE_KEYS），输出端由前端原样插入页面——
 * 这是「入库即净化」不变量的显式例外：统计代码必须可执行，任何转义都会失效，
 * 信任边界是「只有管理员能写这个设置」。未配置时返回空串，前端跳过注入。
 */
class AnalyticsController extends Controller
{
    private const SETTING_GROUP = 'basic';

    private const SETTING_KEY = 'analytics_head_code';

    public function show(): JsonResponse
    {
        $code = (string) Setting::getValue(self::SETTING_GROUP, self::SETTING_KEY, '');

        return $this->success(['code' => $code]);
    }
}
