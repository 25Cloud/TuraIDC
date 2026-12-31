import type { MenuRoute } from '@/types/interface';

export type ConsoleNavigationView = 'all' | 'resources' | 'recent' | 'favorites';

export function visibleMenuRoutes(routes: readonly MenuRoute[], features: Record<string, boolean>, basePath = '') {
  const visible: MenuRoute[] = [];
  for (const route of [...routes].sort((left, right) => (left.meta.orderNo || 0) - (right.meta.orderNo || 0))) {
    const feature = route.meta.requiresFeature;
    if (route.meta.hidden || (feature && features[feature] !== true)) continue;

    const rawPath = String(route.path);
    const path = basePath && !rawPath.startsWith('/') ? `${basePath}/${rawPath}` : rawPath;
    visible.push({ ...route, path, children: visibleMenuRoutes(route.children, features, path) });
  }
  return visible;
}
