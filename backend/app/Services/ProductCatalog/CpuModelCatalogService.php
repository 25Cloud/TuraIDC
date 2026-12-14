<?php

namespace App\Services\ProductCatalog;

use App\Exceptions\BusinessException;
use App\Services\ProductCatalog\Concerns\HandlesProductBindings;

class CpuModelCatalogService
{
    use HandlesProductBindings;

    public const SETTING_GROUP = 'product';

    public const SETTING_KEY = 'cpu_model_catalog';

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getCatalog(bool $withBindingDisplays = true): array
    {
        return $this->normalizeCatalog($this->readStoredCatalog(), withBindingDisplays: $withBindingDisplays);
    }

    /**
     * @param  array<int, mixed>  $catalog
     * @return array<int, array<string, mixed>>
     */
    private function normalizeCatalog(array $catalog, bool $strict = false, bool $withBindingDisplays = true): array
    {
        $displays = $withBindingDisplays ? $this->bindingDisplays(data_get($catalog, '*.models.*.bindings')) : null;
        $normalizedGroups = [];
        $seenGroupValues = [];

        foreach ($catalog as $groupIndex => $group) {
            if (! is_array($group)) {
                if ($strict) {
                    throw new BusinessException('CPU 分组数据格式不正确');
                }

                continue;
            }

            $groupName = $this->normalizeLabel((string) ($group['name'] ?? ''), 'CPU 分组名称不能为空');
            $groupValue = $this->normalizeValue(
                (string) ($group['value'] ?? $groupName),
                'cpu_group',
                $seenGroupValues
            );

            if (isset($seenGroupValues[$groupValue])) {
                throw new BusinessException('CPU 分组标识重复，请检查后重试');
            }

            $seenGroupValues[$groupValue] = true;
            $models = $group['models'] ?? [];

            if (! is_array($models)) {
                throw new BusinessException("CPU 分组「{$groupName}」的型号列表格式不正确");
            }

            $normalizedModels = [];
            $seenModelValues = [];

            foreach ($models as $modelIndex => $model) {
                if (! is_array($model)) {
                    if ($strict) {
                        throw new BusinessException("CPU 分组「{$groupName}」存在无效型号数据");
                    }

                    continue;
                }

                $modelName = $this->normalizeLabel((string) ($model['name'] ?? ''), "CPU 分组「{$groupName}」下的型号名称不能为空");
                $modelValue = $this->normalizeValue(
                    (string) ($model['value'] ?? $modelName),
                    'cpu_model',
                    $seenModelValues
                );

                if (isset($seenModelValues[$modelValue])) {
                    throw new BusinessException("CPU 分组「{$groupName}」下存在重复型号");
                }

                $seenModelValues[$modelValue] = true;
                $normalizedBindings = $this->normalizeBindings(
                    $model['bindings'] ?? [],
                    "CPU 分组「{$groupName}」下的型号「{$modelName}」",
                    '绑定商品格式不正确',
                    $strict,
                    $displays
                );

                $normalizedModels[] = [
                    'id' => $this->normalizeId($model['id'] ?? null, 'model', $groupIndex, $modelIndex),
                    'value' => $modelValue,
                    'name' => $modelName,
                    'base_frequency' => $this->normalizeFrequency($model['base_frequency'] ?? ''),
                    'turbo_frequency' => $this->normalizeFrequency($model['turbo_frequency'] ?? ''),
                    'sort_order' => $modelIndex + 1,
                    'bindings' => $normalizedBindings,
                ];
            }

            $normalizedGroups[] = [
                'id' => $this->normalizeId($group['id'] ?? null, 'group', $groupIndex, null),
                'value' => $groupValue,
                'name' => $groupName,
                'sort_order' => $groupIndex + 1,
                'model_count' => count($normalizedModels),
                'models' => $normalizedModels,
            ];
        }

        return $normalizedGroups;
    }

    private function normalizeBinaryStatus(mixed $status): int
    {
        return (int) ((int) $status === 1 ? 1 : 0);
    }

    private function normalizeFrequency(mixed $value): string
    {
        return $this->limitText((string) $value, 40);
    }
}
