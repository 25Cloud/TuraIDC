<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\EnterpriseVerification\SubmitEnterpriseVerificationRequest;
use App\Models\EnterpriseVerification;
use App\Services\Auth\EnterpriseVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 用户端企业实名认证。
 *
 * 与 VerificationController（个人实名）分开：企业认证是提交资料 + 人工审核，
 * 个人认证是第三方实时核验，两条链路的状态与失败语义不同。
 */
class EnterpriseVerificationController extends Controller
{
    public function __construct(
        private readonly EnterpriseVerificationService $service,
    ) {}

    /**
     * 当前认证状态。
     */
    public function current(Request $request): JsonResponse
    {
        $record = $this->service->currentFor($request->user());

        if ($record === null) {
            return $this->success([
                'submitted' => false,
                'is_enterprise' => false,
            ]);
        }

        return $this->success([
            'submitted' => true,
            'is_enterprise' => $record->isApproved(),
            'record' => $this->payload($record),
        ]);
    }

    /**
     * 提交企业认证。
     */
    public function submit(SubmitEnterpriseVerificationRequest $request): JsonResponse
    {
        $record = $this->service->submit($request->user(), $request->validated());

        return $this->success([
            'id' => (int) $record->id,
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
        ], '企业认证资料已提交，请等待审核');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(EnterpriseVerification $record): array
    {
        return [
            'id' => (int) $record->id,
            'company_name' => (string) $record->company_name,
            'credit_code' => (string) $record->credit_code,
            'legal_person' => (string) $record->legal_person,
            'contact_name' => (string) $record->contact_name,
            'contact_phone' => (string) $record->contact_phone,
            'license_path' => (string) $record->license_path,
            'status' => (string) $record->status,
            'status_label' => $record->statusLabel(),
            'reject_reason' => (string) $record->reject_reason,
            'submitted_at' => optional($record->created_at)->format('Y-m-d H:i:s'),
            'verified_at' => optional($record->verified_at)->format('Y-m-d H:i:s'),
        ];
    }
}
