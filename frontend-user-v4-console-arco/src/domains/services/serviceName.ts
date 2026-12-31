import { t } from '@/locales';
import type { ServiceInstance } from '@/types/client';

export function resolveServiceName(item: Partial<ServiceInstance> | null | undefined) {
  return (
    item?.custom_service_name ||
    item?.name ||
    item?.product_spec_display ||
    item?.product_display_name ||
    item?.product?.display_name ||
    t('service.center.serviceHash', { id: item?.id || 0 })
  );
}
