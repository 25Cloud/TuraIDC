<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Sms\Btr\Lib;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * BTR(云信) 短信接口客户端。
 *
 * 接口按「平台报备的模板 ID + 变量表」发信：POST /api/v1/sms/yx，请求头 x-api-key 认证，
 * 请求体 {mobile, templateId, paramMap, code?}，HTTP 200 且返回 code === 0 才算受理成功。
 * 以上依据旧版魔方财务 BTR 插件的调用方式；BTR 官方文档未能核对，
 * 因此错误码只原样透出，不做自行解释。
 */
class BtrSmsClient
{
    private const ENDPOINT = 'https://api.btr.cc/api/v1/sms/yx';

    private const TIMEOUT_SECONDS = 15;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
    ) {}

    /**
     * 系统通知与验证码的统一发信入口。
     *
     * @param  array<string, mixed>  $templateParams  系统模板变量（键为系统变量名）
     * @return array<string, mixed>
     */
    public function send(string $phone, string $templateId, array $templateParams, bool $isFallbackTemplateId = false): array
    {
        $apiKey = $this->configString('api_key');
        if ($apiKey === '') {
            return $this->failure('短信接口配置不完整：缺少 API Key');
        }

        $normalizedPhone = $this->normalizePhone($phone);
        if ($normalizedPhone === null) {
            return $this->failure('BTR 仅支持国内手机号，手机号格式不正确');
        }

        $templateId = trim($templateId);
        if ($templateId === '') {
            return $this->failure('未配置服务商模板 ID（BTR 模板 ID）');
        }

        $paramMap = $this->buildParamMap($templateParams);
        $body = [
            'mobile' => $normalizedPhone,
            'templateId' => $templateId,
            // 必须是 JSON 对象：没有变量时也要发 {} 而不是 []
            'paramMap' => (object) $paramMap,
        ];
        if (array_key_exists('code', $paramMap)) {
            $body['code'] = (string) $paramMap['code'];
        }

        $response = $this->post($body, $normalizedPhone, $templateId);
        if ($response === null) {
            return $this->failure('短信接口请求失败，请稍后重试');
        }

        [$httpStatus, $json] = $response;
        $code = is_array($json) && array_key_exists('code', $json) ? $json['code'] : null;

        if ($httpStatus === 200 && is_numeric($code) && (int) $code === 0) {
            return [
                'success' => true,
                'status' => 'success',
                'request_id' => null,
                'template_code' => $templateId,
                'template_params' => $paramMap,
                'raw' => $this->sanitizeRaw($json),
            ];
        }

        $message = $this->failureMessage($json, $httpStatus);
        if ($isFallbackTemplateId) {
            $message .= '（该通知模板尚未配置服务商模板 ID，当前回退使用了系统模板编号）';
        }

        Log::warning('[短信] BTR 短信发送失败', [
            'phone' => $normalizedPhone,
            'template_id' => $templateId,
            'http_status' => $httpStatus,
            'code' => $code,
            'message' => $message,
        ]);

        return $this->failure($message, $this->sanitizeRaw($json));
    }

    /**
     * 按「变量映射」配置得到发给 BTR 的变量表。
     *
     * 映射为空：原样传全部变量。映射非空：只传映射里列出的变量，并按映射改名。
     *
     * @param  array<string, mixed>  $templateParams
     * @return array<string, string>
     */
    private function buildParamMap(array $templateParams): array
    {
        $params = [];
        foreach ($templateParams as $key => $value) {
            if (trim($key) === '' || is_array($value) || is_object($value)) {
                continue;
            }
            $params[trim($key)] = (string) $value;
        }

        $mapping = $this->paramMapping();
        if ($mapping === []) {
            return $params;
        }

        $mapped = [];
        foreach ($mapping as $systemName => $btrName) {
            if (array_key_exists($systemName, $params)) {
                $mapped[$btrName] = $params[$systemName];
            }
        }

        return $mapped;
    }

    /**
     * @return array<string, string>
     */
    private function paramMapping(): array
    {
        $raw = $this->config['param_map'] ?? null;
        if (is_string($raw)) {
            $decoded = json_decode(trim($raw), true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $mapping = [];
        foreach ($raw as $systemName => $btrName) {
            if (! is_string($systemName) || trim($systemName) === '' || ! is_scalar($btrName) || trim((string) $btrName) === '') {
                continue;
            }
            $mapping[trim($systemName)] = trim((string) $btrName);
        }

        return $mapping;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: mixed}|null
     */
    private function post(array $body, string $phone, string $templateId): ?array
    {
        try {
            $response = $this->http()->post(self::ENDPOINT, $body);
        } catch (ConnectionException $exception) {
            Log::warning('[短信] BTR 短信接口连接失败', [
                'phone' => $phone,
                'template_id' => $templateId,
                'message' => $exception->getMessage(),
            ]);

            return null;
        } catch (\Throwable $exception) {
            Log::warning('[短信] BTR 短信接口请求异常', [
                'phone' => $phone,
                'template_id' => $templateId,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }

        return [$response->status(), $response->json()];
    }

    private function http(): PendingRequest
    {
        // 不设置 verify：项目硬规则要求插件不提供 SSL 与 CA 配置，统一依赖系统 CA。
        return Http::asJson()
            ->acceptJson()
            ->withHeaders(['x-api-key' => $this->configString('api_key')])
            ->timeout(self::TIMEOUT_SECONDS);
    }

    /**
     * 只接受国内 11 位手机号；兼容 +86 / 86 前缀与空格、短横线。
     */
    private function normalizePhone(string $phone): ?string
    {
        $digits = preg_replace('/[\s\-]+/', '', trim($phone)) ?? '';
        $digits = preg_replace('/^(\+86|0086|86)(?=1\d{10}$)/', '', $digits) ?? $digits;

        return preg_match('/^1[3-9]\d{9}$/', $digits) === 1 ? $digits : null;
    }

    private function failureMessage(mixed $json, int $httpStatus): string
    {
        if (! is_array($json)) {
            return $httpStatus === 200 ? '短信接口返回了无法识别的内容' : '短信接口 HTTP 状态异常：'.$httpStatus;
        }

        $message = trim((string) ($json['message'] ?? ''));
        if ($message === '' || $this->looksLikeSecret($message)) {
            $message = '未知发信错误';
        }
        $message = mb_substr($message, 0, 120);

        return isset($json['code']) && is_scalar($json['code'])
            ? $message.' [Code: '.$json['code'].']'
            : $message;
    }

    /**
     * 原始响应会随结果返回给后台、也可能进日志：其中任何出现 API Key 的字符串都要替换掉。
     * 只处理 API Key 本身，其余内容原样保留（管理端需要看到真实响应，不做脱敏）。
     *
     * @return array<string, mixed>
     */
    private function sanitizeRaw(mixed $json): array
    {
        if (! is_array($json)) {
            return [];
        }

        $apiKey = $this->configString('api_key');
        if ($apiKey === '') {
            return $json;
        }

        $scrub = function (mixed $value) use (&$scrub, $apiKey): mixed {
            if (is_array($value)) {
                return array_map($scrub, $value);
            }

            return is_string($value) ? str_replace($apiKey, '[API Key]', $value) : $value;
        };

        return $scrub($json);
    }

    /**
     * 接口回显里若混入疑似密钥的长串，宁可丢掉文案也不把它透传给后台与日志。
     */
    private function looksLikeSecret(string $text): bool
    {
        $apiKey = $this->configString('api_key');
        if ($apiKey !== '' && str_contains($text, $apiKey)) {
            return true;
        }

        return preg_match('/[A-Za-z0-9_\-]{32,}/', $text) === 1;
    }

    private function configString(string $key, string $default = ''): string
    {
        $value = $this->config[$key] ?? null;

        return trim((string) (($value !== null && $value !== '') ? $value : $default));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function failure(string $message, array $raw = []): array
    {
        return [
            'success' => false,
            'message' => $message !== '' ? $message : '短信发送失败，请稍后重试',
            'raw' => $raw,
        ];
    }
}
