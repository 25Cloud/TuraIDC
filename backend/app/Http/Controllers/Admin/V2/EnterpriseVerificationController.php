<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\EnterpriseVerification\ListEnterpriseVerificationsRequest;
use App\Http\Requests\Admin\V2\EnterpriseVerification\RejectEnterpriseVerificationRequest;
use App\Models\EnterpriseVerification;
use App\Models\User;
use App\Services\Auth\EnterpriseVerificationService;
use App\Support\AdminPrivacy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端企业实名认证审核。
 *
 * 权限用 user.verification：与企业认证审核同级的既有码，
 * 不新增权限码可避免上线后已有角色默认无权。
 */
class EnterpriseVerificationController extends Controller
{
    public function __construct(
        private readonly EnterpriseVerificationService $service,
    ) {}

    /**
     * 审核列表。
     */
    public function index(ListEnterpriseVerificationsRequest $request): JsonResponse
    {
        $paginator = $this->service->paginate(
            $request->validated(),
            (int) ($request->validated()['page_size'] ?? 20)
        );

        $list = array_map(
            fn (EnterpriseVerification $record): array => $this->summaryPayload($record),
            $paginator->items()
        );

        return $this->success([
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }

    /**
     * 详情。
     */
    public function show(Request $request, int $enterpriseVerification): JsonResponse
    {
        // 联系方式属隐私字段：审核需要看，但要走 privacy.view_raw。
        // 路由挂在 verification.unbind 下，那个权限是「能解绑实名」，
        // 不等于「能读用户手机号」——两者必须分开。
        $privacy = AdminPrivacy::fromRequest($request);
        $record = EnterpriseVerification::query()
            ->with(['user:id,email,nickname,phone'])
            ->find($enterpriseVerification);

        abort_if($record === null, 404, '企业认证记录不存在');

        $owner = $record->user;

        return $this->success([
            'record' => $this->summaryPayload($record) + [
                'contact_name' => $privacy->name((string) $record->contact_name),
                'contact_phone' => $privacy->phone((string) $record->contact_phone),
                'license_path' => (string) $record->license_path,
                'reviewed_at' => optional($record->reviewed_at)->format('Y-m-d H:i:s'),
                'verified_at' => optional($record->verified_at)->format('Y-m-d H:i:s'),
                'user' => [
                    'id' => $owner instanceof User ? (int) $owner->id : 0,
                    'email' => $owner instanceof User ? $privacy->email((string) $owner->email) : '',
                    'nickname' => $owner instanceof User ? (string) $owner->nickname : '',
                    'phone' => $owner instanceof User ? $privacy->phone((string) $owner->phone) : '',
                ],
            ],
        ]);
    }

    /**
     * 审核通过。
     */
    public function approve(Request $request, int $enterpriseVerification): JsonResponse
    {
        $record = $this->service->approve($enterpriseVerification, (int) $request->user()->id);

        return $this->success([
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
        ], '企业认证已通过');
    }

    /**
     * 驳回。
     */
    public function reject(RejectEnterpriseVerificationRequest $request, int $enterpriseVerification): JsonResponse
    {
        $record = $this->service->reject(
            $enterpriseVerification,
            (int) $request->user()->id,
            (string) $request->validated()['reason']
        );

        return $this->success([
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
        ], '企业认证已驳回');
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryPayload(EnterpriseVerification $record): array
    {
        return [
            'id' => (int) $record->id,
            'user_id' => (int) $record->user_id,
            'company_name' => (string) $record->company_name,
            'credit_code' => (string) $record->credit_code,
            'legal_person' => (string) $record->legal_person,
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
            'reject_reason' => (string) $record->reject_reason,
            'created_at' => optional($record->created_at)->format('Y-m-d H:i:s'),
        ];
    }
}
