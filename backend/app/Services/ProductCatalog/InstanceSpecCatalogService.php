<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog;

use App\Exceptions\BusinessException;
use App\Services\ProductCatalog\Concerns\HandlesProductBindings;

class InstanceSpecCatalogService
{
    use HandlesProductBindings;

    public const SETTING_GROUP = 'product';

    public const SETTING_KEY = 'instance_spec_catalog';

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getCatalog(string $keyword = '', string $bindingStatus = ''): array
    {
        return $this->filterCatalog(
            $this->normalizeCatalog($this->readStoredCatalog()),
            $keyword,
            $bindingStatus
        );
    }

    /**
     * @param  array<int, int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    public function resolveProductSpecMap(array $productIds): array
    {
        $normalizedProductIds = collect($productIds)
            ->map(fn ($productId) => (int) $productId)
            ->filter(fn (int $productId) => $productId > 0)
            ->unique()
            ->values()
            ->all();

        if ($normalizedProductIds === []) {
            return [];
        }

        $targetProductIds = array_fill_keys($normalizedProductIds, true);
        $resolved = [];

        foreach ($this->readStoredCatalog() as $spec) {
            // readStoredCatalog() 已保证元素是数组，这里的 is_array 是多余的防御
            // （PHPStan 报 function.alreadyNarrowedType），去掉。
            if ($this->isSpecHidden($spec)) {
                continue;
            }

            $specText = trim((string) ($spec['text'] ?? $spec['name'] ?? ''));
            if ($specText === '') {
                continue;
            }

            $bindings = is_array($spec['bindings'] ?? null) ? $spec['bindings'] : [];

            foreach ($bindings as $binding) {
                if (! is_array($binding)) {
                    continue;
                }

                $productId = (int) ($binding['product_id'] ?? 0);
                if ($productId <= 0 || ! isset($targetProductIds[$productId])) {
                    continue;
                }

                if (isset($resolved[$productId])) {
                    continue;
                }

                if (! $this->isBindingEnabled($binding)) {
                    continue;
                }

                $resolved[$productId] = [
                    'instance_spec_id' => trim((string) ($spec['id'] ?? '')),
                    'instance_spec_value' => trim((string) ($spec['value'] ?? '')),
                    'instance_spec_text' => $specText,
                    'instance_spec_alias' => trim((string) ($spec['alias'] ?? '')),
                    'instance_spec_note' => trim((string) ($spec['note'] ?? '')),
                    'instance_spec_status' => trim((string) ($spec['status'] ?? '')),
                ];
            }
        }

        return $resolved;
    }

    /**
     * @param  array<int, mixed>  $catalog
     * @return array<int, array<string, mixed>>
     */
    private function normalizeCatalog(array $catalog, bool $strict = false): array
    {
        $displays = $this->bindingDisplays(array_column($catalog, 'bindings'));
        $normalizedItems = [];
        $seenValues = [];

        foreach ($catalog as $index => $item) {
            if (! is_array($item)) {
                if ($strict) {
                    throw new BusinessException('实例规格数据格式不正确');
                }

                continue;
            }

            $text = $this->normalizeLabel((string) ($item['text'] ?? $item['name'] ?? ''), '实例规格文本不能为空');
            $value = $this->normalizeValue((string) ($item['value'] ?? $text), 'spec', $seenValues);

            if (isset($seenValues[$value])) {
                throw new BusinessException('实例规格文本标识重复，请检查后重试');
            }

            $seenValues[$value] = true;

            $normalizedItems[] = [
                'id' => $this->normalizeId($item['id'] ?? null, 'spec', $index),
                'value' => $value,
                'text' => $text,
                'alias' => $this->limitText((string) ($item['alias'] ?? ''), 80),
                'note' => $this->limitText((string) ($item['note'] ?? ''), 255),
                'status' => $this->normalizeStatus($item['status'] ?? '仅文本'),
                'sort_order' => $index + 1,
                'bindings' => $this->normalizeBindings(
                    $item['bindings'] ?? [],
                    "实例规格「{$text}」",
                    '的绑定商品格式不正确',
                    $strict,
                    $displays
                ),
            ];
        }

        return $normalizedItems;
    }

    private function normalizeBinaryStatus(mixed $status): int
    {
        $text = trim((string) $status);
        if (in_array($text, ['1', '启用', '启用中', '已启用', 'active', 'open'], true)) {
            return 1;
        }

        return 0;
    }

    private function isBindingEnabled(array $binding): bool
    {
        return $this->normalizeBinaryStatus($binding['status'] ?? 0) === 1;
    }

    private function normalizeStatus(mixed $status): string
    {
        $text = trim((string) $status);

        return $text !== '' ? mb_substr($text, 0, 30) : '仅文本';
    }

    private function isSpecHidden(array $spec): bool
    {
        return $this->normalizeStatus($spec['status'] ?? '仅文本') === '隐藏';
    }

    /**
     * @param  array<int, array<string, mixed>>  $catalog
     * @return array<int, array<string, mixed>>
     */
    private function filterCatalog(array $catalog, string $keyword, string $bindingStatus): array
    {
        $normalizedKeyword = mb_strtolower(trim($keyword));
        $normalizedBindingStatus = trim($bindingStatus);

        return array_values(array_filter($catalog, function (array $item) use ($normalizedKeyword, $normalizedBindingStatus) {
            if ($normalizedBindingStatus === 'bound' && empty($item['bindings'])) {
                return false;
            }

            if ($normalizedBindingStatus === 'unbound' && ! empty($item['bindings'])) {
                return false;
            }

            if ($normalizedKeyword === '') {
                return true;
            }

            $haystacks = [
                (string) ($item['text'] ?? ''),
                (string) ($item['alias'] ?? ''),
                (string) ($item['note'] ?? ''),
                (string) ($item['value'] ?? ''),
            ];

            foreach (($item['bindings'] ?? []) as $binding) {
                if (! is_array($binding)) {
                    continue;
                }

                $haystacks[] = (string) ($binding['display_name'] ?? '');
                $haystacks[] = (string) ($binding['custom_display_name'] ?? '');
                $haystacks[] = (string) ($binding['cpu_memory_display'] ?? '');
                $haystacks[] = (string) ($binding['product_spec_display'] ?? '');
                $haystacks[] = (string) ($binding['category_full_name'] ?? '');
            }

            foreach ($haystacks as $haystack) {
                if (str_contains(mb_strtolower($haystack), $normalizedKeyword)) {
                    return true;
                }
            }

            return false;
        }));
    }
}
