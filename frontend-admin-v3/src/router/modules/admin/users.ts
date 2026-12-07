import type { RouteRecordRaw } from 'vue-router';

export const usersRoutes: RouteRecordRaw[] = [
  {
    path: 'users',
    name: 'AdminUsers',
    component: () => import('@/pages/users/index.vue'),
    meta: {
      title: {
        zh_CN: '用户列表',
        zh_TW: '使用者列表',
        en_US: 'User List',
      },
      permission: 'user.list',
      keepAlive: false,
    },
  },
  {
    path: 'users/verification',
    name: 'AdminUserVerification',
    component: () => import('@/pages/users/verification/index.vue'),
    meta: {
      title: {
        zh_CN: '实名认证',
        zh_TW: '實名認證',
        en_US: 'Verification',
      },
      permission: 'verification.list',
      verificationPane: 'list',
    },
  },
  {
    path: 'users/verification/manage',
    name: 'AdminUserVerificationManage',
    component: () => import('@/pages/users/verification/index.vue'),
    meta: {
      title: {
        zh_CN: '实名设置',
        zh_TW: '實名設定',
        en_US: 'Verification Setup',
      },
      permission: 'verification.list',
      verificationPane: 'manage',
      keepAliveName: 'AdminUserVerification',
    },
  },
  {
    path: 'users/:id',
    name: 'AdminUserDetail',
    component: () => import('@/pages/users/detail/index.vue'),
    meta: {
      title: {
        zh_CN: '用户详情',
        zh_TW: '使用者詳情',
        en_US: 'User Detail',
      },
      permission: 'user.detail',
      hidden: true,
    },
  },
];
