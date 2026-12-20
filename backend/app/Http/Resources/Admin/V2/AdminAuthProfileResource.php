<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminAuthProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if (is_array($this->resource)) {
            return [
                'id' => (int) ($this->resource['id'] ?? 0),
                'username' => (string) ($this->resource['username'] ?? ''),
                'nickname' => (string) ($this->resource['nickname'] ?? ''),
                'email' => (string) ($this->resource['email'] ?? ''),
                'role' => (string) ($this->resource['role'] ?? 'unknown'),
                'permissions' => array_values((array) ($this->resource['permissions'] ?? [])),
                'created_at' => $this->resource['created_at'] ?? null,
                'last_login_at' => $this->resource['last_login_at'] ?? null,
                'last_login_ip' => $this->resource['last_login_ip'] ?? null,
            ];
        }

        return [
            'id' => (int) $this->resource->id,
            'username' => (string) $this->resource->username,
            'nickname' => (string) ($this->resource->nickname ?? ''),
            'email' => (string) ($this->resource->email ?? ''),
            'role' => (string) ($this->resource->resolvedRoleLabel() ?: 'unknown'),
            'permissions' => $this->resource->resolvedPermissions(),
            // 个人资料页要展示「加入时间 / 最近登录」，此前只下发登录态所需的最小字段
            'created_at' => optional($this->resource->created_at)?->toIso8601String(),
            'last_login_at' => optional($this->resource->last_login_at)?->toIso8601String(),
            'last_login_ip' => (string) ($this->resource->last_login_ip ?? ''),
        ];
    }
}
