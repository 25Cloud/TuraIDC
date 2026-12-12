<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Supplier extends Model
{
    protected $hidden = [];

    protected $fillable = [
        'name',
        'code',
        'contact_name',
        'contact_phone',
        'contact_email',
        'website',
        'status',
        'sort_order',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function scopeEnabled($query)
    {
        return $query->where('status', 1);
    }

    public function pluginBindings(): HasMany
    {
        return $this->hasMany(SupplierPluginBinding::class, 'supplier_id');
    }

    /**
     * 上游接口地址：以插件绑定为准，`api_url` 只作老库兜底。
     *
     * 新版把连接信息迁到 supplier_plugin_bindings 之后，suppliers 表已没有 api_url 列，
     * 直接读 `$supplier->api_url` 永远拿到空串——凡是拼上游 URL 的路径（配置项、下单、
     * 执行对接）都会报「供应商接口地址未配置」。统一收口到这里，避免各写一份再漂移。
     */
    public function upstreamBaseUrl(): string
    {
        $binding = $this->relationLoaded('pluginBindings')
            ? $this->getRelation('pluginBindings')->first()
            : $this->pluginBindings()->first();

        $bindingUrl = trim((string) ($binding->base_url ?? ''));
        if ($bindingUrl !== '') {
            return $bindingUrl;
        }

        return trim((string) ($this->api_url ?? ''));
    }

    /**
     * 上游余额台账（每供应商至多一行），供列表接口预加载以避免 N+1。
     */
    public function balanceRecord(): HasOne
    {
        return $this->hasOne(SupplierBalance::class, 'supplier_id');
    }
}
