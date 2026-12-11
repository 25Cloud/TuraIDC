<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Addons\AutoRefundPluginResolver;
use Illuminate\Console\Command;

/**
 * 自助退款：复查已提交到上游的申请在上游是否仍可见。
 *
 * 为什么需要它：`bridge` / `api_ticket` 提交之后没有任何回流通道（上游 `api.php`
 * 只有 query/submit/cancel，没有按申请查状态的接口），台账会一直停在
 * `pending_review` / `uncertain`，管理员根本不知道上游已经处理完了。
 *
 * 本命令用唯一可得的信号做复查：上游退款成立会销毁实例，该 hostid 从 query 列表消失。
 * **这是推断，只写标记不动钱**——实例也可能因到期或人工删除而消失，
 * 据此自动结算会出事故。标记出来后由人工确认，再走既有的结算/驳回。
 *
 * 用法：
 *   php artisan auto-refund:sync-upstream --dry-run
 *   php artisan auto-refund:sync-upstream --older-than=180 --limit=100
 */
class SyncAutoRefundUpstreamCommand extends Command
{
    protected $signature = 'auto-refund:sync-upstream
        {--older-than=120 : 只复查提交时间早于该分钟数的申请，避免刚提交就被误判}
        {--limit=200 : 单次最多复查多少条}
        {--apply : 真正写入可见性标记（不加则等同 dry-run，默认只读）}
        {--dry-run : 与不加 --apply 等价，显式写明只读}
        {--json : 以 JSON 输出结果}';

    protected $description = '复查自助退款申请在上游是否仍可见，为人工确认提供信号（不自动退款）';

    public function handle(AutoRefundPluginResolver $resolver): int
    {
        $sync = $resolver->resolve();

        if ($sync === null) {
            $this->warn('自助退款插件未安装、已停用或版本过旧（缺少上游复查能力），跳过。');

            return self::SUCCESS;
        }

        if (! $sync->syncable()) {
            $this->warn('自助退款未启用，或上游 api.php / api_key 未配置，跳过（无数据来源可用）。');

            return self::SUCCESS;
        }

        $olderThan = max(0, (int) $this->option('older-than'));
        $limit = max(1, (int) $this->option('limit'));
        // 默认只读：写台账需要显式 --apply；--dry-run 是同一件事的显式写法
        $apply = (bool) $this->option('apply') && ! (bool) $this->option('dry-run');

        $result = $sync->recheckUpstreamPresence($olderThan, $limit, $apply);

        if ((bool) $this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info('复查条件：提交早于 '.$olderThan.' 分钟，上限 '.$limit.' 条');
        $this->line('复查：'.$result['checked'].' 条 ｜ 上游仍可见：'.$result['present'].' ｜ 上游已不可见：'.$result['absent']);

        if ($result['absent'] > 0) {
            $this->newLine();
            $this->warn('以下申请的上游实例已从可见列表消失，**疑似上游退款已成立**，请人工核实后结算：');
            foreach ($result['absent_applications'] as $item) {
                $this->line(sprintf(
                    '  #%d %s（服务 #%d，上游产品 %s）',
                    $item['id'],
                    $item['application_no'],
                    $item['service_id'],
                    $item['upstream_product_id']
                ));
            }
        }

        $this->newLine();
        $this->comment($result['message']);

        if (! $apply) {
            $this->comment('未加 --apply，本次未写入任何标记。');
        }

        return self::SUCCESS;
    }
}
