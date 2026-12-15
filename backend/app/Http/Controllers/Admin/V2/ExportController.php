<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Services\System\CsvExporter;
use App\Support\AdminPrivacy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 管理端 CSV 导出。
 *
 * 财务、订单、用户三类数据的导出。三处都走同一个 CsvExporter，
 * 保证 BOM、注入防护、流式输出三件事在各处口径一致。
 *
 * 权限各自沿用对应列表页的权限码，不新增：
 * 能看到列表的人就能导出，否则会出现「列表能看但导不出」的割裂。
 */
class ExportController extends Controller
{
    /** 单次导出上限：防止有人一次导出全表把数据库拖垮 */
    private const MAX_ROWS = 50000;

    public function __construct(
        private readonly CsvExporter $exporter,
    ) {}

    /**
     * 导出账单。
     */
    public function invoices(Request $request): StreamedResponse
    {
        $query = Invoice::query()
            ->with(['user:id,email,nickname'])
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS);

        $this->applyInvoiceFilters($query, $request);

        $columns = [
            ['key' => 'invoice_no', 'title' => '账单号'],
            ['key' => 'user.email', 'title' => '用户邮箱'],
            ['key' => 'user.nickname', 'title' => '用户昵称'],
            ['key' => 'type', 'title' => '账单类型'],
            ['key' => 'product_spec_snapshot', 'title' => '商品规格'],
            ['key' => 'amount', 'title' => '应收金额'],
            ['key' => 'discount', 'title' => '优惠金额'],
            ['key' => 'paid_amount', 'title' => '实付金额'],
            ['key' => 'status', 'title' => '状态'],
            ['key' => 'paid_at', 'title' => '支付时间'],
            ['key' => 'created_at', 'title' => '创建时间'],
        ];

        // 逐条游标遍历：几万行也不会一次性进内存
        $rows = $query->cursor();

        return $this->exporter->stream('账单导出_'.now()->format('YmdHis'), $columns, $rows);
    }

    /**
     * 导出订单。
     */
    public function orders(Request $request): StreamedResponse
    {
        $query = Order::query()
            ->with(['user:id,email,nickname'])
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS);

        $status = $request->query('status');
        if ($status !== null && $status !== '') {
            $query->where('status', (int) $status);
        }

        $type = trim((string) $request->query('type', ''));
        if ($type !== '') {
            $query->where('type', $type);
        }

        $columns = [
            ['key' => 'order_no', 'title' => '订单号'],
            ['key' => 'user.email', 'title' => '用户邮箱'],
            ['key' => 'user.nickname', 'title' => '用户昵称'],
            ['key' => 'type', 'title' => '订单类型'],
            ['key' => 'amount', 'title' => '订单金额'],
            ['key' => 'paid_amount', 'title' => '实付金额'],
            ['key' => 'status', 'title' => '状态'],
            ['key' => 'paid_at', 'title' => '支付时间'],
            ['key' => 'created_at', 'title' => '创建时间'],
        ];

        return $this->exporter->stream('订单导出_'.now()->format('YmdHis'), $columns, $query->cursor());
    }

    /**
     * 导出用户。
     *
     * 只导出运营需要的字段。**绝不包含 password / id_card / api 密钥**
     * —— 这类数据一旦进了 Excel 再被转发，等于泄露。
     */
    public function users(Request $request): StreamedResponse
    {
        $query = User::query()
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS);

        $keyword = trim((string) $request->query('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($sub) use ($keyword): void {
                $sub->where('email', 'like', '%'.$keyword.'%')
                    ->orWhere('nickname', 'like', '%'.$keyword.'%')
                    ->orWhere('phone', 'like', '%'.$keyword.'%');
            });
        }

        // 导出含邮箱/手机号/真实姓名，全是隐私字段。
        // 路由只要求 user.list（能看列表就行），不加这道判断等于
        // 用「能看脱敏列表」的权限拿到一份明文全量用户表。
        $privacy = AdminPrivacy::fromRequest($request);
        $canViewRaw = $privacy->allowsRaw();

        $columns = [
            ['key' => 'id', 'title' => '用户ID'],
            ['key' => 'email', 'title' => '邮箱'],
            ['key' => 'nickname', 'title' => '昵称'],
            ['key' => 'phone', 'title' => '手机号'],
            ['key' => 'company', 'title' => '公司'],
            ['key' => 'real_name', 'title' => '真实姓名'],
            ['key' => 'verification_status', 'title' => '实名状态'],
            ['key' => 'status', 'title' => '账号状态'],
            ['key' => 'last_login_at', 'title' => '最近登录'],
            ['key' => 'created_at', 'title' => '注册时间'],
        ];

        // 无 privacy.view_raw 的角色导出脱敏版本：
        // 列结构与行数不变，只是邮箱/手机号/真实姓名被打码，
        // 与列表页看到的一致。
        $rows = $canViewRaw
            ? $query->cursor()
            : $query->cursor()->map(static fn (User $user): array => [
                'id' => (int) $user->id,
                'email' => $privacy->email((string) $user->email),
                'nickname' => (string) $user->nickname,
                'phone' => $privacy->phone((string) ($user->phone ?? '')),
                'company' => (string) ($user->company ?? ''),
                'real_name' => $privacy->name((string) ($user->real_name ?? '')),
                'verification_status' => $user->verification_status,
                'status' => $user->status,
                'last_login_at' => $user->last_login_at,
                'created_at' => $user->created_at,
            ]);

        return $this->exporter->stream('用户导出_'.now()->format('YmdHis'), $columns, $rows);
    }

    /**
     * @param  Builder<Invoice>  $query
     */
    private function applyInvoiceFilters($query, Request $request): void
    {
        $status = $request->query('status');
        if ($status !== null && $status !== '') {
            $query->where('status', (int) $status);
        }

        $type = trim((string) $request->query('type', ''));
        if ($type !== '') {
            $query->where('type', $type);
        }

        $startDate = trim((string) $request->query('start_date', ''));
        if ($startDate !== '') {
            $query->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
        }

        $endDate = trim((string) $request->query('end_date', ''));
        if ($endDate !== '') {
            $query->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
        }

        // 关键词与列表页保持一致：账单号 + 所属用户邮箱/昵称。
        // 不加这一段的话，运营在列表里筛出 3 条再导出，拿到的是全量——
        // 「导出当前筛选结果」是最基本的预期。
        $keyword = trim((string) $request->query('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($sub) use ($keyword): void {
                $sub->where('invoice_no', 'like', '%'.$keyword.'%')
                    ->orWhereIn('user_id', function ($inner) use ($keyword): void {
                        $inner->select('id')
                            ->from('users')
                            ->where(function ($u) use ($keyword): void {
                                $u->where('email', 'like', '%'.$keyword.'%')
                                    ->orWhere('nickname', 'like', '%'.$keyword.'%');
                            });
                    });
            });
        }
    }
}
