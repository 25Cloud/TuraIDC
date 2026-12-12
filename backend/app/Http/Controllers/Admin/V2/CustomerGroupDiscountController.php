<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\AgentDiscount\CustomerGroupDiscountRequest;
use App\Services\Finance\AdminAgentDiscountService;

class CustomerGroupDiscountController extends Controller
{
    public function __construct(private readonly AdminAgentDiscountService $service) {}

    public function index()
    {
        return $this->success(['rows' => $this->service->customerMatrix()]);
    }

    public function update(CustomerGroupDiscountRequest $request)
    {
        return $this->success($this->service->saveCustomerMatrix($request->items()), '客户折扣矩阵保存成功');
    }
}
