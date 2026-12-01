import type { RouteRecordRaw } from 'vue-router';

export const productsRoutes: RouteRecordRaw[] = [
  {
    path: 'products',
    name: 'AdminProductCatalog',
    component: () => import('@/pages/products/index.vue'),
    meta: {
      title: {
        zh_CN: '商品目录',
        zh_TW: '商品目錄',
        en_US: 'Catalog',
      },
      productTab: 'catalog',
      permission: 'product.list',
      keepAliveName: 'AdminProducts',
    },
  },
  {
    path: 'specs',
    name: 'AdminSpecs',
    component: () => import('@/pages/products/specs/index.vue'),
    meta: {
      title: {
        zh_CN: '规格管理',
        zh_TW: '規格管理',
        en_US: 'Specs',
      },
      permission: 'product.list',
    },
  },
  {
    path: 'cpu-models',
    name: 'AdminCpuModels',
    component: () => import('@/pages/products/cpu-models/index.vue'),
    meta: {
      title: {
        zh_CN: 'CPU型号管理',
        zh_TW: 'CPU型號管理',
        en_US: 'CPU Models',
      },
      permission: 'product.list',
    },
  },
  {
    path: 'products/create',
    name: 'AdminProductCreate',
    component: () => import('@/pages/products/edit.vue'),
    meta: {
      title: {
        zh_CN: '新增商品',
        zh_TW: '新增商品',
        en_US: 'Create Product',
      },
      permission: 'product.list',
      hidden: true,
      keepAliveName: 'AdminProductEdit',
    },
  },
  {
    path: 'products/:id/edit',
    name: 'AdminProductEdit',
    component: () => import('@/pages/products/edit.vue'),
    meta: {
      title: {
        zh_CN: '编辑商品',
        zh_TW: '編輯商品',
        en_US: 'Edit Product',
      },
      permission: 'product.list',
      hidden: true,
      keepAliveName: 'AdminProductEdit',
    },
  },
  {
    path: 'products/traffic-packages',
    name: 'AdminTrafficPackages',
    component: () => import('@/pages/products/index.vue'),
    meta: {
      title: {
        zh_CN: '流量包管理',
        zh_TW: '流量包管理',
        en_US: 'Traffic',
      },
      productTab: 'traffic-packages',
      permission: 'product.list',
      keepAliveName: 'AdminProducts',
    },
  },
  {
    path: 'products/suppliers',
    name: 'AdminSuppliers',
    component: () => import('@/pages/products/index.vue'),
    meta: {
      title: {
        zh_CN: '供应商',
        zh_TW: '供應商',
        zh_HK: '供應商',
        en_US: 'Suppliers',
      },
      productTab: 'suppliers',
      permission: 'supplier.list',
      keepAliveName: 'AdminProducts',
    },
  },
];
