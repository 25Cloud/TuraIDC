<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\KuaikuaiEcs\Lib;

use App\Exceptions\BusinessException;
use App\Exceptions\UpstreamStockShortageException;
use App\Models\Supplier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class KuaikuaiEcsClient
{
    public const BASE_URL = 'https://ecs-agent-api.kkidc.com';

    public function assertConfigured(Supplier $supplier): void
    {
        $this->credentials($supplier);
    }

    public function request(Supplier $supplier, string $path, array $body = []): array
    {
        [$identity, $secret] = $this->credentials($supplier);

        try {
            $response = $this->configure(Http::asJson(), $identity)->post(
                self::BASE_URL.'/api/v1/'.$path,
                $this->signedBody($body, $secret)
            );
        } catch (ConnectionException) {
            throw new BusinessException('快快接口未返回结果，请核对上游状态');
        }

        return $this->readResponse($response);
    }

    /**
     * @param  list<int>  $lineIds
     * @return array<int, array>
     */
    public function listFixedPlansByLine(Supplier $supplier, array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }
        [$identity, $secret] = $this->credentials($supplier);
        $responses = Http::pool(function (Pool $pool) use ($lineIds, $identity, $secret): void {
            foreach ($lineIds as $lineId) {
                $this->configure($pool->as((string) $lineId), $identity)->post(
                    self::BASE_URL.'/api/v1/config/plan_list',
                    $this->signedBody(['line_id' => $lineId, 'bill_method' => 1, 'include_sell_out' => 1], $secret)
                );
            }
        }, concurrency: 6);

        $catalogs = [];
        foreach ($responses as $lineId => $response) {
            throw_if(! $response instanceof Response, new BusinessException('快快线路套餐查询未返回结果，请重试'));
            $catalogs[$lineId] = $this->readResponse($response);
        }

        return $catalogs;
    }

    private function configure(PendingRequest $request, string $identity): PendingRequest
    {
        return $request->asJson()->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(9)
            ->withHeaders(['Identity' => $identity]);
    }

    private function signedBody(array $body, string $secret): array
    {
        $body['request_time'] = now('Asia/Shanghai')->format('Y-m-d H:i:s');
        $body['sign_type'] = 1;
        $body['sign'] = $this->sign($body, $secret);

        return $body;
    }

    private function readResponse(Response $response): array
    {
        $result = $response->json();
        $code = is_array($result) ? filter_var($result['code'] ?? null, FILTER_VALIDATE_INT) : false;
        if (! $response->successful() || $code === false) {
            throw new BusinessException('快快接口响应异常，请核对上游状态');
        }
        if ($code !== 200) {
            $message = $result['msg'] ?? $result['message'] ?? '';
            if ($code === 400 && is_string($message) && UpstreamStockShortageException::matches($message)) {
                throw new UpstreamStockShortageException('快快套餐已售罄或库存不足');
            }

            throw new BusinessException(match ($code) {
                400 => '快快拒绝了请求参数，请核对套餐配置或签名',
                402 => '快快代理账号无此接口权限，请联系商务确认',
                404 => '快快未找到对应资源',
                default => "快快接口未确认操作成功（业务码 {$code}）",
            });
        }

        $data = $result['data'] ?? [];
        throw_if(! is_array($data), new BusinessException('快快接口数据格式异常'));

        return $data;
    }

    public function encryptPassword(Supplier $supplier, string $password): string
    {
        [, $secret] = $this->credentials($supplier);
        $groups = preg_match('/[A-Z]/', $password) + preg_match('/[a-z]/', $password)
            + preg_match('/[0-9]/', $password) + preg_match('~[!@#%^*_+=\[\]{},./?\-]~', $password);
        throw_if(
            $groups < 3 || preg_match('~^[A-Za-z0-9!@#%^*_+=\[\]{},./?\-]{8,30}$~D', $password) !== 1,
            new BusinessException('快快实例密码须为 8 至 30 位，包含大小写字母、数字和允许符号中的至少三类')
        );

        $encrypted = openssl_encrypt($password, 'AES-256-ECB', $secret, OPENSSL_RAW_DATA);
        throw_if($encrypted === false, new BusinessException('快快实例密码加密失败'));

        return urlencode(base64_encode($encrypted));
    }

    public function decryptPassword(Supplier $supplier, string $encoded): ?string
    {
        [, $secret] = $this->credentials($supplier);
        $cipher = base64_decode(urldecode($encoded), true);
        if ($cipher === false || $cipher === '' || strlen($cipher) % 16 !== 0) {
            return null;
        }
        $password = openssl_decrypt($cipher, 'AES-256-ECB', $secret, OPENSSL_RAW_DATA);

        return is_string($password) && preg_match('/^[\x21-\x7e]{8,30}$/D', $password) === 1 ? $password : null;
    }

    public static function instanceId(mixed $value): string
    {
        throw_if(! is_string($value) || preg_match('/^kk-[A-Za-z0-9_-]{1,117}$/D', $value) !== 1,
            new BusinessException('快快实例编号无效'));

        return $value;
    }

    private function credentials(Supplier $supplier): array
    {
        $identity = trim((string) data_get($supplier->getAttribute('provider_config'), 'access_key', ''));
        $secret = trim((string) $supplier->getAttribute('api_key'));
        throw_if(
            $identity === '' || $secret === '' || preg_match('/[\r\n]/', $identity) === 1,
            new BusinessException('请填写有效的快快访问密钥和签名密钥')
        );

        return [$identity, $secret];
    }

    private function sign(array $body, string $secret): string
    {
        // 数值 0 是有效配置；镜像和磁盘 JSON 字符串参与签名时不能再做 URL 编码。
        unset($body['sign_type'], $body['sign']);
        ksort($body, SORT_STRING);
        $pairs = [];
        foreach ($body as $name => $value) {
            if ($value !== null && $value !== '') {
                $pairs[] = $name.'='.htmlspecialchars_decode((string) $value);
            }
        }

        return md5(implode('&', $pairs).'&key='.$secret);
    }
}
