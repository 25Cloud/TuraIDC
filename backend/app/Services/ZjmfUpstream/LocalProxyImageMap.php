<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\ZjmfUpstreamBinding;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Support\Facades\Http;

/**
 * 财务本地代理重装镜像来源映射。
 *
 * 只有运维登记且匿名核验通过的财务选配页，才允许把财务本地镜像 ID 映射为主控镜像 ID；
 * 未登记仍由 LocalProxySystemService 按单镜像版本一致处理。抓取目标只来自原购买绑定，
 * 不接受重装请求临时指定 URL，也不把财务本地 ID 直接当主控 os_id 提交。
 */
class LocalProxyImageMap
{
    use ResolvesFinanceEndpoint;

    private const MAX_BYTES = 2097152;

    public function resolve(
        ZjmfUpstreamBinding $binding,
        array $images,
        int $imageId,
        int $version,
        string $hostUid,
        ?array $natUpdate,
    ): ?int {
        $source = $this->sourceFor($binding);
        if ($source === null) {
            return null;
        }
        $context = $this->verifiedContext($binding, $source, $images, $version, $hostUid);
        $page = $context['page'];
        $snapshot = $context['snapshot'];
        $map = $context['map'];
        if (($page['config_version'] ?? null) !== $version || ($page['config_hash'] ?? null) !== ($snapshot['config_hash'] ?? null)) {
            $rawPersisted = $snapshot['previous_nat'] ?? null;
            $persisted = $rawPersisted === null ? null : $this->validPreviousNat($rawPersisted);
            if ($rawPersisted !== null && $persisted === null) {
                throw new BusinessException('原单固定 NAT 镜像备份无效，已停止重装');
            }
            $configured = $source['previous_nat'] ?? null;
            if ($persisted !== null && $configured !== null && $persisted !== $configured) {
                throw new BusinessException('财务镜像来源与原单固定 NAT 备份不一致，已停止重装');
            }
            $previous = $persisted ?? $configured;
            if (! is_array($previous) || $natUpdate === null
                || ! $this->matchesPreviousNat($previous, $binding, $page, $version, $natUpdate, $map)) {
                throw new BusinessException('财务选配页与原单配置不一致，已停止重装');
            }
        }
        if (! isset($map[$imageId])) {
            throw new BusinessException('财务镜像编号或名称无法唯一对应，已停止重装');
        }

        return $map[$imageId];
    }

    /**
     * 购买/结算时从可信登记的财务原站页面捕获旧镜像映射备份。
     * 未登记返回 null，不伪造映射；页面必须与原单当前版本和摘要完全一致。
     *
     * @return array{image_ids: array<int,int>, node_id:int, config_version:int, config_hash:string}|null
     */
    public function capture(ZjmfUpstreamBinding $binding, array $images, int $version, string $hostUid): ?array
    {
        $source = $this->sourceFor($binding);
        if ($source === null) {
            return null;
        }
        $context = $this->verifiedContext($binding, $source, $images, $version, $hostUid);
        $page = $context['page'];
        $snapshot = $context['snapshot'];
        if (($page['config_version'] ?? null) !== $version || ($page['config_hash'] ?? null) !== ($snapshot['config_hash'] ?? null)) {
            throw new BusinessException('财务选配页与原单配置不一致，已停止重装');
        }
        $node = $binding->payload['direct_upstream_node_id'] ?? null;
        $hash = $snapshot['config_hash'] ?? null;
        if (! is_int($node) || $node < 1 || ! is_string($hash) || ! preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            throw new BusinessException('财务选配页与原单配置不一致，已停止重装');
        }
        $map = $context['map'];
        ksort($map);

        return ['image_ids' => $map, 'node_id' => $node, 'config_version' => $version, 'config_hash' => $hash];
    }

    /** @return array{product_id:int, previous_nat:?array}|null */
    private function sourceFor(ZjmfUpstreamBinding $binding): ?array
    {
        $sources = $this->registeredSources();
        $site = (string) $binding->downstream_url;
        $productId = (int) ($binding->payload['item']['product_id'] ?? 0);
        $userId = (int) $binding->user_id;

        return $sources[$userId][$site][$productId] ?? null;
    }

    /**
     * @param  array{product_id:int, previous_nat:?array}  $source
     * @return array{page:array, map:array<int,int>, snapshot:array}
     */
    private function verifiedContext(
        ZjmfUpstreamBinding $binding,
        array $source,
        array $images,
        int $version,
        string $hostUid,
    ): array {
        $site = (string) $binding->downstream_url;
        $productId = (int) ($binding->payload['item']['product_id'] ?? 0);

        if ($productId < 1 || ! $binding->isFinanceLocal() || (int) $binding->downstream_id < 1
            || $hostUid !== hash('sha256', 'finance:mf_cloud:host:'.$binding->downstream_id)
            || $version < 1 || ! $this->validFinanceSite($site)) {
            throw new BusinessException('财务镜像来源与主机绑定不一致，已停止重装');
        }
        $localProductId = (int) $source['product_id'];
        $page = $this->orderPage($site, $localProductId);
        $product = is_array($page['product'] ?? null) ? $page['product'] : [];
        $snapshot = is_array($binding->payload['snapshot'] ?? null) ? $binding->payload['snapshot'] : [];
        $node = $binding->payload['direct_upstream_node_id'] ?? null;
        if (($page['kind'] ?? null) !== 'v10_cloud' || ($page['source'] ?? null) !== 'finance_local_mf_cloud'
            || ($page['product_id'] ?? null) !== $localProductId || ($product['id'] ?? null) !== $localProductId
            || ($product['server_type'] ?? null) !== 'mf_cloud' || ($product['upstream_pid'] ?? null) !== $productId
            || ! is_int($node) || $node <= 0 || ($product['zjmf_api_id'] ?? null) !== $node
            || ! is_string($snapshot['config_hash'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $snapshot['config_hash'])) {
            throw new BusinessException('财务选配页与原单配置不一致，已停止重装');
        }

        $map = $this->imageMap($images, $page['image'] ?? null, $localProductId);

        return ['page' => $page, 'map' => $map, 'snapshot' => $snapshot];
    }

    /** @return array<int, array<string, array<int, mixed>>> */
    private function registeredSources(): array
    {
        $raw = config('services.zjmf_upstream.local_image_sources', '');
        if ($raw === null || $raw === '') {
            return [];
        }
        if (! is_string($raw)) {
            throw new BusinessException('财务镜像来源配置无效，已停止重装');
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            throw new BusinessException('财务镜像来源配置无效，已停止重装');
        }
        if ($decoded === []) {
            if (trim($raw) === '{}') {
                return [];
            }

            throw new BusinessException('财务镜像来源配置无效，已停止重装');
        }
        if (array_is_list($decoded)) {
            throw new BusinessException('财务镜像来源配置无效，已停止重装');
        }
        $sources = [];
        foreach ($decoded as $userId => $sites) {
            if ((int) $userId < 1 || (string) (int) $userId !== (string) $userId
                || ! is_array($sites) || $sites === [] || array_is_list($sites)) {
                throw new BusinessException('财务镜像来源配置无效，已停止重装');
            }
            foreach ($sites as $site => $products) {
                if (! is_string($site) || ! $this->validFinanceSite($site)
                    || ! is_array($products) || $products === [] || array_is_list($products)) {
                    throw new BusinessException('财务镜像来源配置无效，已停止重装');
                }
                foreach ($products as $productId => $source) {
                    if ((int) $productId < 1
                        || (string) (int) $productId !== (string) $productId) {
                        throw new BusinessException('财务镜像来源配置无效，已停止重装');
                    }
                    $normalized = ['product_id' => null, 'previous_nat' => null];
                    if (is_int($source)) {
                        $normalized['product_id'] = $source;
                    } elseif (is_array($source) && ! array_is_list($source)
                        && array_diff(array_keys($source), ['product_id', 'previous_nat']) === []) {
                        $normalized['product_id'] = $source['product_id'] ?? null;
                        if (array_key_exists('previous_nat', $source)) {
                            $normalized['previous_nat'] = $this->validPreviousNat($source['previous_nat']);
                        }
                    } else {
                        throw new BusinessException('财务镜像来源配置无效，已停止重装');
                    }
                    if (! is_int($normalized['product_id']) || $normalized['product_id'] < 1
                        || (is_array($source) && array_key_exists('previous_nat', $source) && $normalized['previous_nat'] === null)) {
                        throw new BusinessException('财务镜像来源配置无效，已停止重装');
                    }
                    $sources[(int) $userId][$site][(int) $productId] = $normalized;
                }
            }
        }

        return $sources;
    }

    /** @return array{image_ids: array<int,int>, node_id:int, config_version:int, config_hash:string} */
    private function validPreviousNat(mixed $value): ?array
    {
        if (! is_array($value) || array_is_list($value)
            || array_diff(array_keys($value), ['image_ids', 'node_id', 'config_version', 'config_hash']) !== []) {
            return null;
        }
        $images = $value['image_ids'] ?? null;
        $node = $value['node_id'] ?? null;
        $version = $value['config_version'] ?? null;
        $hash = $value['config_hash'] ?? null;
        if (! is_array($images) || $images === [] || array_is_list($images) || ! is_int($node) || $node < 1
            || ! is_int($version) || $version < 1 || ! is_string($hash) || ! preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            return null;
        }
        $map = [];
        foreach ($images as $local => $upstream) {
            if (! is_int($local) || $local < 1 || ! is_int($upstream) || $upstream < 1) {
                return null;
            }
            $map[$local] = $upstream;
        }
        ksort($map);

        return ['image_ids' => $map, 'node_id' => $node, 'config_version' => $version, 'config_hash' => $hash];
    }

    private function validFinanceSite(string $site): bool
    {
        if (! str_starts_with($site, 'https://') || DownstreamOrderIdentity::normalizeSite($site) !== $site
            || filter_var($site, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($site);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
            || isset($parts['fragment']) || ! in_array($parts['scheme'] ?? '', ['https'], true)
            || empty($parts['host']) || ! preg_match('~\A(?:/[a-zA-Z0-9_-]+)*\z~', (string) ($parts['path'] ?? ''))) {
            return false;
        }

        return true;
    }

    /** 只允许已核实的固定 NAT 展示变更。旧版财务编号必须来自同步前的原站备份。 */
    private function matchesPreviousNat(
        array $previous,
        ZjmfUpstreamBinding $binding,
        array $page,
        int $version,
        array $update,
        array $map,
    ): bool {
        $original = $binding->payload;
        $previous = $this->validPreviousNat($previous);
        if ($previous === null) {
            return false;
        }
        $oldHash = $original['snapshot']['config_hash'] ?? null;
        $snapshotVersion = $original['snapshot']['config_version'] ?? null;
        $archived = $previous['image_ids'];
        if ($map === [] || count($map) !== count($archived)) {
            return false;
        }
        ksort($archived);
        ksort($map);

        return is_int($snapshotVersion) && $snapshotVersion > 0
            && $archived === $map
            && $previous['node_id'] === ($original['direct_upstream_node_id'] ?? null)
            && $previous['config_version'] === $snapshotVersion
            && $version === $snapshotVersion
            && $previous['config_hash'] === $oldHash
            && $oldHash === ($original['item']['export_hash'] ?? null)
            && $oldHash !== ($update['config_hash'] ?? null)
            && ($page['config_hash'] ?? null) === ($update['config_hash'] ?? null)
            && ($page['config_version'] ?? null) === ($update['config_version'] ?? null)
            && $version < (int) ($update['config_version'] ?? 0)
            && ($page['config']['nat_acl_limit_enable'] ?? null) === 1
            && ($page['config']['default_nat_acl'] ?? null) === 1
            && ($page['config']['nat_acl_limit'] ?? null) === ($update['limit'] ?? null);
    }

    private function orderPage(string $site, int $localProductId): array
    {
        $failed = new BusinessException('无法核实财务选配页，已停止重装');
        try {
            $options = $this->financeCurlOptions($site, '财务选配页');
            if ($options === null) {
                throw $failed;
            }
            // 匿名访问原版路径；不带转发头、令牌、客户或主机信息，禁止代理与重定向。
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->setHandler(new CurlHandler)->withOptions([
                    'verify' => true, 'proxy' => '', 'curl' => $options,
                    'progress' => static function ($total, $downloaded) use ($failed): void {
                        if ($total > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
                            throw $failed;
                        }
                    },
                ])->get($site.'/local_proxy/product/'.$localProductId.'/mf_cloud/order_page', ['id' => $localProductId]);
            $body = $response->body();
            if (! $response->ok() || strlen($body) > self::MAX_BYTES) {
                throw $failed;
            }
            $result = $response->json();
            if (! is_array($result) || ($result['status'] ?? null) !== 200 || ! is_array($result['data'] ?? null)) {
                throw $failed;
            }

            return $result['data'];
        } catch (\Throwable) {
            throw $failed;
        }
    }

    /** @return array<int, int> 财务本地镜像编号到直接上游镜像编号 */
    private function imageMap(array $images, mixed $rows, int $productId): array
    {
        $failed = new BusinessException('财务镜像编号或名称无法唯一对应，已停止重装');
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) !== count($images) || $images === []) {
            throw $failed;
        }
        $names = array_column($images, 'name', 'id');
        if (count($names) !== count($images)) {
            throw $failed;
        }
        $map = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw $failed;
            }
            $local = $row['id'] ?? null;
            $upstream = $row['upstream_id'] ?? null;
            if (! is_int($local) || $local < 1 || isset($map[$local])
                || ! is_int($upstream) || $upstream < 1 || ! isset($names[$upstream])
                || ($row['product_id'] ?? null) !== $productId || ($row['enable'] ?? null) !== 1
                || ($row['charge'] ?? null) !== 0 || ($row['is_market'] ?? null) !== 0
                || ! empty($row['hidden']) || ! empty($row['is_hidden'])
                || (array_key_exists('status', $row) && (int) $row['status'] !== 1)
                || ! in_array($row['price'] ?? null, [0, 0.0, '0', '0.00'], true)
                || ($row['name'] ?? null) !== $names[$upstream] || trim($names[$upstream]) === '') {
                throw $failed;
            }
            $map[$local] = $upstream;
            unset($names[$upstream]);
        }
        if ($names !== []) {
            throw $failed;
        }

        return $map;
    }
}
