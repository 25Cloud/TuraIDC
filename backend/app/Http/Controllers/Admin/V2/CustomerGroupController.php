<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\AgentDiscount\CustomerGroupRequest;
use App\Http\Resources\Admin\V2\AdminCustomerGroupListItemResource;
use App\Models\CustomerGroup;
use App\Services\Finance\AdminAgentDiscountService;

class CustomerGroupController extends Controller
{
    public function __construct(private readonly AdminAgentDiscountService $service) {}

    public function index()
    {
        return $this->success(['list' => AdminCustomerGroupListItemResource::collection($this->service->listCustomerGroups())->resolve()]);
    }

    public function store(CustomerGroupRequest $request)
    {
        return $this->success(AdminCustomerGroupListItemResource::make($this->service->saveCustomerGroup(null, $request->payload()))->resolve(), '客户组创建成功');
    }

    public function update(CustomerGroupRequest $request, CustomerGroup $customerGroup)
    {
        return $this->success(AdminCustomerGroupListItemResource::make($this->service->saveCustomerGroup($customerGroup, $request->payload()))->resolve(), '客户组更新成功');
    }

    public function destroy(CustomerGroup $customerGroup)
    {
        $this->service->deleteCustomerGroup($customerGroup);

        return $this->success(null, '客户组删除成功');
    }
}
