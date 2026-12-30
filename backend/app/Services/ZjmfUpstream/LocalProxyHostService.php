<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\BillingCycle;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Support\Money;
use App\Support\ServiceHostname;

/** 财务本地代理只读主机展示：Header/详情/状态/连接信息/IP。密码不回传，不含控制或监控接口。 */
final class LocalProxyHostService
{
    public function __construct(
        private readonly PluginBindingResolver $bindings,
        private readonly ServiceTransformService $transform,
        private readonly V10ProductOptions $options,
        private readonly LocalProxyRuntime $runtime,
    ) {}

    public function read(Service $service, string $action): array
    {
        $status = $this->domainStatus($service);
        if ($action === 'status') {
            $managed = config('services.zjmf_upstream.local_management_enabled') === true;
            if ($status === 'Pending' && (int) $service->status === ServiceStatus::PENDING) {
                $service = $this->runtime->confirmProvisioning($service);
                $status = $this->domainStatus($service);
            }
            if ($status === 'Active' && $managed) {
                $power = $this->runtime->powerStatus($service);
                // 开通确认和后续状态查询均以本级主表为准，只读取当前期限，不从主控推算。
                $fresh = $service->fresh();
                if (! $fresh || $fresh->user_id !== $service->user_id || $fresh->order_id !== $service->order_id
                    || $fresh->product_id !== $service->product_id || $this->domainStatus($fresh) !== 'Active') {
                    throw new BusinessException('主机状态已变化，请刷新后复查');
                }
                $data = ['domainstatus' => $status];
                $expiresAt = $this->timestamp($fresh->expires_at);
                if ($expiresAt > 0) {
                    $data['nextduedate'] = $expiresAt;
                }

                return $this->success($data + $power);
            }

            // 该响应用于确认原订单是否开通，不能拿电源状态替代履约状态。
            return $status === 'Failed'
                ? ['status' => 400, 'msg' => '账单已支付，开通失败或需人工核实，请勿重复购买']
                : $this->success(['domainstatus' => $status]);
        }

        if ($action === 'real_data') {
            return $status === 'Active'
                ? $this->success($this->runtime->usage($service))
                : ['status' => 400, 'msg' => '当前实例状态不支持获取监控数据'];
        }
        if (! in_array($action, ['detail', 'remote_info', 'ip', 'header'], true)) {
            return ['status' => 400, 'msg' => '接口不存在'];
        }

        // 待开通或已删除的实例不返回旧连接信息。
        $state = in_array($status, ['Active', 'Suspended', 'Expired'], true)
            ? array_replace((array) $service->provision_data, $this->bindings->serviceProvisionProjection($service))
            : [];
        [$primary, $additional] = $this->addresses($state);
        if ($action === 'remote_info' && $status === 'Active' && config('services.zjmf_upstream.local_control_enabled') === true) {
            $snapshot = $this->runtime->snapshot($service, remoteInfo: true);
            if (array_key_exists('rescue', $snapshot) && $snapshot['rescue'] !== null) {
                $state['rescue'] = $snapshot['rescue'];
            }
        }

        return $this->success(match ($action) {
            'detail' => $this->detail($service, $state, $status, $primary),
            'remote_info' => $this->connection($state),
            'ip' => [
                'dedicate_ip' => $primary,
                'assign_ip' => implode(',', $additional),
                'list' => array_map(static fn (string $ip): array => [
                    'ip' => $ip, 'subnet_mask' => '', 'gateway' => '',
                ], $primary === '' ? [] : [$primary, ...$additional]),
                'count' => $primary === '' ? 0 : 1 + count($additional),
            ],
            'header' => ['host_data' => $this->header($service, $state, $status, $primary, $additional)],
        });
    }

    private function domainStatus(Service $service): string
    {
        $order = $service->order;

        return match ((int) $service->status) {
            ServiceStatus::ACTIVE => $order instanceof Order && (int) $order->status === OrderStatus::COMPLETED ? 'Active' : 'Pending',
            ServiceStatus::SUSPENDED => 'Suspended',
            ServiceStatus::EXPIRED => 'Expired',
            ServiceStatus::CANCELLED => 'Deleted',
            default => $this->pendingStatus($service),
        };
    }

    private function pendingStatus(Service $service): string
    {
        $state = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $order = $service->order;
        $invoice = $order instanceof Order ? $order->invoice : null;
        $requiresRefund = $invoice instanceof Invoice && ! empty($invoice->config_snapshot['requires_refund']);
        $failed = trim((string) ($state['provision_error'] ?? '')) !== ''
            || in_array(strtolower(trim((string) ($state['upstream_status'] ?? ''))), ['failed', 'error'], true)
            || ($requiresRefund && $service->suspended_reason !== '待人工开通');

        return $failed ? 'Failed' : 'Pending';
    }

    private function addresses(array $state): array
    {
        $addresses = [$state['dedicated_ip'] ?? '', ...(array) ($state['assigned_ips'] ?? [])];
        $ips = [];
        foreach ($addresses as $value) {
            $ip = $this->text($value);
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $ips[$ip] = $ip;
            }
        }

        return [array_shift($ips) ?? '', array_values($ips)];
    }

    private function connection(array $state): array
    {
        $cached = $this->transform->readCachedConnection($state);
        $port = filter_var($cached['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        return [
            'username' => $this->text($cached['username'] ?? ''),
            // 原版页面会读取 password.length。保留空字符串，不向财务写回实例密码。
            'password' => '',
            // 默认主题读取 panel_pass.length，旧版读取 password.length。
            'panel_pass' => '',
            'port' => $port === false ? 0 : $port,
            'rescue' => (int) (($state['rescue'] ?? 0) == 1),
            'simulate_physical_machine' => (int) (($state['simulate_physical_machine'] ?? 0) == 1),
        ];
    }

    private function header(Service $service, array $state, string $status, string $primary, array $additional): array
    {
        $connection = $this->connection($state);
        [$image] = $this->image($service, $state);
        $limit = max(0, (int) ($state['bw_limit'] ?? 0));
        $product = $service->product;
        $order = $service->order;

        return [
            'id' => (int) $service->id,
            'productid' => (int) $service->product_id,
            'productname' => $product instanceof Product ? (string) $product->name : '',
            'domain' => ServiceHostname::resolveDisplayDomain($service, $state),
            'domainstatus' => $status,
            'regdate' => $this->timestamp($service->created_at),
            'nextduedate' => $this->timestamp($service->expires_at),
            'billingcycle' => (string) $service->billing_cycle,
            'billingcycle_desc' => BillingCycle::label($service->billing_cycle),
            'amount' => Money::format($service->amount),
            'firstpaymentamount' => Money::format($order instanceof Order ? $order->paid_amount : $service->amount),
            'dedicatedip' => $primary,
            'assignedips' => $additional,
            'username' => $connection['username'],
            'password' => $connection['password'],
            'port' => $connection['port'],
            'os' => $image,
            'bwlimit' => $limit,
            'bwusage' => (float) ($state['bw_usage'] ?? 0),
            'show_traffic_usage' => $limit > 0,
            'suspendreason_type' => $status === 'Suspended' && $service->suspended_reason === Service::SUSPENDED_REASON_EXPIRED
                ? 'overdue' : '',
        ];
    }

    private function detail(Service $service, array $state, string $status, string $primary): array
    {
        $product = $service->product;
        $product = $product instanceof Product ? $product : null;
        $order = $service->order;
        $requested = array_replace(
            $order instanceof Order ? (array) ($order->config_snapshot ?? []) : [],
            (array) ($state['requested_config'] ?? []),
        );
        $specs = array_column($this->transform->buildSpecs(
            [], array_replace($state, ['requested_config' => $requested]),
            $product instanceof Product ? ($product->config_options ?? []) : [],
        ), 'value', 'key');
        [$center, $line, $package, $config, $images] = $this->cloud($product, $requested);
        [$image, $group] = $this->image($service, $state, $specs);
        $imageId = 0;
        $icon = '';
        foreach ($images as $family) {
            foreach ($family['image'] as $row) {
                if (strcasecmp($row['name'], $image) === 0) {
                    $imageId = $row['id'];
                    $group = $family['name'];
                    $icon = $family['icon'];
                    break 2;
                }
            }
        }

        $vpc = ($requested['network_type'] ?? '') === 'vpc';
        $power = LocalProxyRuntime::power($state['runtime_status'] ?? $state['upstream_status'] ?? '');
        $disk = (int) ($specs['system_disk_size'] ?? 0);
        $dataDisk = (int) ($specs['data_disk_size'] ?? 0);

        return [
            // 资源和配置编号均取本级，不返回直接上游节点或底层主控编号。
            'id' => (int) $service->id,
            // 两版同步都从模块详情写回主机名，header 只覆盖状态和到期日。
            'domain' => ServiceHostname::resolveDisplayDomain($service, $state),
            'domainstatus' => $status,
            'power_status' => $status === 'Active' ? $power['status'] : '',
            // 3.8.1 默认主题在初始化标签页前无条件遍历自定义展示字段。
            'custom_show' => [],
            'ip' => $primary,
            'image' => ['id' => $imageId, 'name' => $image, 'image_group_name' => $group, 'icon' => $icon],
            'data_center' => $center,
            'line' => $line,
            'recommend_config' => $package,
            // 这里只声明主机详情可用的操作。保留导入快照与下单时的数据盘选配，避免旧订单摘要失效。
            'config' => [
                'manual_manage' => 0, 'show_panel_password_enable' => 0,
                'allow_flow_upgrade' => 0, 'allow_downgrade' => 0,
            ] + $config,
            'type' => 'host',
            'network_type' => $vpc ? 'vpc' : 'normal',
            'vpc_private_ip' => '',
            'nat_acl_limit' => $status === 'Active' ? max(0, $this->natLimit($service) ?? 0) : 0,
            'cpu' => (int) ($specs['cpu'] ?? 0),
            'memory' => (int) ($specs['memory'] ?? 0),
            'system_disk' => ['size' => $disk],
            'data_disk' => $dataDisk > 0 ? [['size' => $dataDisk]] : [],
            'bw' => (int) ($specs['bw'] ?? 0),
            'duration_id' => BillingCycle::months($service->billing_cycle) ?? 0,
            'billing_cycle_name' => BillingCycle::label($service->billing_cycle),
            'nextduedate' => $this->timestamp($service->expires_at),
        ];
    }

    private function cloud(?Product $product, array $requested): array
    {
        $emptyCenter = ['id' => 0, 'iso' => '', 'country_name' => '', 'city' => ''];
        $emptyLine = ['id' => 0, 'bill_type' => 'bw'];
        if ($product === null) {
            return [$emptyCenter, $emptyLine, [], [], []];
        }
        try {
            $definitions = $this->options->definitions($product);
            $cloud = new V10CloudOptions($product, $definitions);
            $page = $cloud->orderPage(recommend: true);
            if (! $page['config']['only_sale_recommend_config']) {
                $page = $cloud->orderPage(recommend: false);
            }
        } catch (BusinessException) {
            // 商品撤下或可选规格变更后，已购实例仍可读取本地状态。
            return [$emptyCenter, $emptyLine, [], [], []];
        }

        $areaId = (int) $product->id;
        foreach ($definitions as $option) {
            if ($option['option_type'] !== 12 && ! in_array($option['field'], ['area', 'area_id', 'data_center_id'], true)) {
                continue;
            }
            $areaId = 0;
            foreach ($option['sub'] as $sub) {
                if ((string) $sub['value'] === $this->text($requested[$option['field']] ?? '')) {
                    $areaId = $sub['id'];
                    break;
                }
            }
            break;
        }

        $images = $cloud->images()['list'];
        foreach ($page['data_center'] as $country) {
            foreach ($country['city'] as $city) {
                foreach ($city['area'] as $area) {
                    if ($area['id'] !== $areaId || ! isset($area['line'][0])) {
                        continue;
                    }
                    $center = ['id' => $areaId, 'iso' => $country['iso'], 'country_name' => $country['name'], 'city' => $city['name']];
                    // 本地代理商品同步时，已用可用区编号替换 V10 的复合线路编号。
                    $line = array_replace($area['line'][0], ['id' => $areaId]);
                    $package = isset($area['recommend_config'][0])
                        ? array_replace($area['recommend_config'][0], ['id' => $areaId, 'line_id' => $areaId])
                        : [];

                    return [$center, $line, $package, $page['config'], $images];
                }
            }
        }

        return [$emptyCenter, $emptyLine, [], $page['config'], $images];
    }

    private function image(Service $service, array $state, array $specs = []): array
    {
        // 原生镜像使用名称，不把主控镜像编号或历史选择值当作当前镜像名称。
        $image = trim((string) preg_replace('/\.qcow2$/i', '', (string) last(explode('^', $this->text($state['os'] ?? '')))));
        if ($image !== '' && ! ctype_digit($image)) {
            return [$image, ''];
        }
        $name = trim((string) ($service->provision_data['os'] ?? ''));
        if ($name === '' || ctype_digit($name)) {
            $name = (string) ($specs['os']['value'] ?? '');
        }
        $name = trim((string) preg_replace('/\.qcow2$/i', '', last(explode('^', $name))));
        if ($name === '' || ctype_digit($name)) {
            return ['', ''];
        }
        foreach (['Windows', 'CentOS', 'Ubuntu', 'Debian', 'ESXi', 'XenServer', 'FreeBSD', 'Fedora', 'ArchLinux', 'Rocky', 'AlmaLinux', 'OpenEuler', 'RedHat'] as $group) {
            if (stripos(str_replace(' ', '', $name), $group) !== false) {
                return [$name, $group];
            }
        }

        return [$name, '其他'];
    }

    private function natLimit(Service $service): ?int
    {
        $order = $service->order;
        $orderLimit = $order instanceof Order && is_array($order->config_snapshot ?? null)
            ? ($order->config_snapshot['nat_acl_limit'] ?? null) : null;
        $limit = $orderLimit ?? $service->provision_data['requested_config']['nat_acl_limit'] ?? null;

        return filter_var($limit, FILTER_VALIDATE_INT) !== false ? (int) $limit : null;
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function timestamp(mixed $value): int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_string($value) && trim($value) !== '') {
            return strtotime($value) ?: 0;
        }

        return 0;
    }

    private function success(array $data): array
    {
        return ['status' => 200, 'msg' => '请求成功', 'data' => $data];
    }
}
