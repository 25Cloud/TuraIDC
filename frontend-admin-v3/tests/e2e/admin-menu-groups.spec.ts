import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 后台侧栏菜单结构回归。
 *
 * 这份菜单是 `store/modules/permission.ts` 的 `ADMIN_MENU_GROUPS` 驱动的（不在路由表里），
 * 结构改动不会有类型错误提示，只能靠这里锁住。
 *
 * 历史：`/admin/services` 曾长期挂在「工单与支持」式的杂分组下，先独立成「服务管理」分组，
 * 但那样仍是「实例管理 → 实例」的两层；侧栏里还散着 6 个只有 1 个页面的子分组。
 * 现在顶层直接是业务对象（商品 / 实例 / 用户 / 财务 / 工单 / 营销 / 站点 / 集成与自动化 /
 * 系统设置 / 日志中心 / 数据看板），只有单个页面的域顶层直接作叶子。
 *
 * 第二阶段（本文件新增的第 4 条）：同一页面靠 query/meta 切面板的多入口收成 1 个侧栏入口，
 * 页内改用一条 tab 条。日志 11 入口、插件 7 入口、订单 4 入口、推广 3 入口、通知 3 入口
 * 都收敛为 1 个；被收起的路径仍是合法路由（书签不 404），只是不再占侧栏位置。
 *
 * 这里锁定四件容易退化的事：
 *  1. 实例是顶层叶子，点一次就到，不再套一层分组；
 *  2. 任何二级分组都不许只剩 1 个子节点（单子分组 = 白多一次点击）；
 *  3. 顶层分组各自有图标，且命名不再混「管理 / 配置 / 处理」后缀；
 *  4. 同一页面在侧栏只允许出现 1 个入口（页内 tab 化的成果不许被加回多入口）。
 */

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'menu-group-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

async function mockAdminApi(page: Page) {
  await page.route('**/api/v2/admin/**', async (route) => {
    const pathname = new URL(route.request().url()).pathname;
    const reply = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) {
      return reply({
        admin: { id: 1, username: 'menu-check', nickname: 'menu-check', permissions: ['*'] },
        features: { auto_refund: true },
      });
    }

    return reply({ list: [], total: 0, page: 1, page_size: 20 });
  });
}

interface MenuNode {
  path: string;
  title: string;
  isSubmenu: boolean;
  children: MenuNode[];
}

/** 直接从侧栏 DOM 读层级结构（TDesign 把 li 包在 div 里，需要穿透一层）。 */
async function readSidebarTree(page: Page): Promise<MenuNode[]> {
  return page.evaluate(() => {
    const nav = document.querySelector('nav');
    const rootUl = nav?.querySelector('ul.t-menu');
    if (!rootUl) return [];

    const listItems = (ul: Element): Element[] =>
      Array.from(ul.children).flatMap((el) =>
        el.tagName === 'LI' ? [el] : Array.from(el.children).filter((c) => c.tagName === 'LI'),
      );

    const readItem = (li: Element): MenuNode => {
      const isSubmenu = li.classList.contains('t-submenu');
      const titleRow = isSubmenu ? li.querySelector(':scope > .t-menu__item') : li;
      const content = titleRow?.querySelector('.t-menu__content');
      const title = (content ? content.textContent : titleRow?.textContent || '').trim();
      const childUl = li.querySelector(':scope > ul');
      return {
        path: li.getAttribute('name') || '',
        title,
        isSubmenu,
        children: childUl ? listItems(childUl).map(readItem) : [],
      };
    };

    return listItems(rootUl).map(readItem);
  });
}

test('实例是顶层菜单项，点一次就到实例列表', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端侧边栏常驻，才适合断言菜单分组关系');

  await seedAdminSession(page);
  await mockAdminApi(page);
  await page.goto('/admin/services', { waitUntil: 'domcontentloaded' });

  const sidebar = page.getByRole('navigation');
  await expect(sidebar).toBeVisible({ timeout: 15000 });

  // 1) 顶层就有「实例」，且它自己就是指向 /admin/services 的叶子
  const instanceLeaf = sidebar.locator('li.t-menu__item[name="/admin/services"]');
  await expect(instanceLeaf).toHaveCount(1);
  await expect(instanceLeaf.getByText('实例', { exact: true })).toHaveCount(1);

  // 2) 旧的「实例管理」两层结构不再存在：既没有这个分组，也没有这个分组路径
  await expect(sidebar.getByText('实例管理', { exact: true })).toHaveCount(0);
  await expect(sidebar.locator('li.t-submenu[name="/admin/menu/service-management"]')).toHaveCount(0);

  // 3) 实例是顶层节点：父容器就是菜单根，与「工单」同级
  const placement = await page.evaluate(() => {
    const instance = document.querySelector('li[name="/admin/services"]');
    const ticket = document.querySelector('li.t-submenu[name="/admin/menu/ticket-processing"]');
    if (!instance || !ticket) return null;

    const instanceHost = instance.parentElement?.tagName === 'DIV' ? instance.parentElement : instance;
    const ticketHost = ticket.parentElement?.tagName === 'DIV' ? ticket.parentElement : ticket;
    return {
      sameParent: instanceHost.parentElement === ticketHost.parentElement,
      topLevelItems: instanceHost.parentElement?.querySelectorAll(':scope > div > li, :scope > li').length || 0,
    };
  });
  expect(placement).not.toBeNull();
  expect(placement!.sameParent).toBe(true);
  expect(placement!.topLevelItems).toBeGreaterThanOrEqual(8);

  await page.screenshot({
    path: `${process.env.TEMP || '.'}\\turaidc-admin-menu-instance-top-level.png`,
    fullPage: true,
  });
});

test('侧栏不存在只有 1 个叶子的二级分组', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端侧边栏常驻，才适合断言菜单分组关系');

  await seedAdminSession(page);
  await mockAdminApi(page);
  await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });

  const sidebar = page.getByRole('navigation');
  await expect(sidebar).toBeVisible({ timeout: 15000 });

  const tree = await readSidebarTree(page);
  expect(tree.length).toBeGreaterThanOrEqual(8);

  // 收集所有二级及以下分组的子节点数；1 个子节点的分组等于让管理员多点一次。
  const singleChildGroups: string[] = [];
  const walk = (nodes: MenuNode[], depth: number) => {
    for (const node of nodes) {
      if (!node.isSubmenu) continue;
      if (depth >= 1 && node.children.length === 1) {
        singleChildGroups.push(`${node.title}(${node.path})`);
      }
      walk(node.children, depth + 1);
    }
  };
  walk(tree, 0);
  expect(singleChildGroups, `这些二级分组只剩 1 个子节点，应提升到上一层或改为顶层叶子`).toEqual([]);
});

test('顶层分组各有图标，命名统一为业务对象裸名词', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端侧边栏常驻，才适合断言菜单分组关系');

  await seedAdminSession(page);
  await mockAdminApi(page);
  await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });

  const sidebar = page.getByRole('navigation');
  await expect(sidebar).toBeVisible({ timeout: 15000 });

  // 顶层文本顺序（只取顶层，不含子项）
  const topTitles = await page.evaluate(() => {
    const nav = document.querySelector('nav');
    const rootUl = nav?.querySelector('ul.t-menu');
    if (!rootUl) return [];
    return Array.from(rootUl.children)
      .flatMap((el) => (el.tagName === 'LI' ? [el] : Array.from(el.children).filter((c) => c.tagName === 'LI')))
      .map((li) => {
        const isSubmenu = li.classList.contains('t-submenu');
        const titleRow = isSubmenu ? li.querySelector(':scope > .t-menu__item') : li;
        const content = titleRow?.querySelector('.t-menu__content');
        return (content ? content.textContent : titleRow?.textContent || '').trim();
      });
  });

  expect(topTitles).toEqual([
    '数据看板',
    '商品',
    '实例',
    '用户',
    '财务',
    '工单',
    '营销',
    '站点',
    '集成与自动化',
    '系统设置',
    '日志中心',
  ]);

  // 顶层不再混「管理 / 配置 / 处理」后缀
  for (const title of topTitles) {
    expect(title, `顶层「${title}」还带着混用的后缀`).not.toMatch(/(管理|配置|处理)$/);
  }

  // 每个顶层分组都有图标（svg.t-icon），实例虽然在顶层但没有子项也必须带图标
  const iconCount = await page.evaluate(() => {
    const nav = document.querySelector('nav');
    const rootUl = nav?.querySelector('ul.t-menu');
    if (!rootUl) return { tops: 0, withIcon: 0 };
    const topLis = Array.from(rootUl.children).flatMap((el) =>
      el.tagName === 'LI' ? [el] : Array.from(el.children).filter((c) => c.tagName === 'LI'),
    );
    return {
      tops: topLis.length,
      withIcon: topLis.filter((li) => li.querySelector(':scope > .t-icon, :scope > .t-menu__item > .t-icon')).length,
    };
  });
  expect(iconCount.withIcon, '每个顶层分组都要有图标').toBe(iconCount.tops);
});

/**
 * 页内 tab 化的验收：同一页面只允许 1 个侧栏入口。
 *
 * 背景：日志 11、插件 7、订单 4、推广 3、通知 3 这些「同一页面靠 query/meta 切面板」的入口
 * 已经收成 1 个，页内用 tab 条切换。收口很容易被后续改动加回去（加一个侧栏项最简单），
 * 所以这里按组锁死：保留项必须恰好 1 个，被收起的旧路径必须 0 个。
 *
 * 被收起的路径仍是合法路由（书签不 404），由 smoke.spec.ts 的直连用例覆盖。
 */
test('同一页面在侧栏只有一个入口', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端侧边栏常驻，才适合断言菜单分组关系');

  await seedAdminSession(page);
  await mockAdminApi(page);
  await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });

  const sidebar = page.getByRole('navigation');
  await expect(sidebar).toBeVisible({ timeout: 15000 });

  // 每组：kept 是侧栏保留的那一个入口，collapsed 是已被页内 tab 收起的旧路径。
  const groups = [
    {
      name: '日志中心 → 日志查询',
      kept: '/admin/logs/system',
      collapsed: [
        '/admin/logs/runtime',
        '/admin/logs/admin-logins',
        '/admin/logs/api',
        '/admin/logs/sms',
        '/admin/logs/email',
        '/admin/logs/tasks',
        '/admin/logs/gateway',
        '/admin/logs/upstream',
        '/admin/logs/upstream-uploads',
        '/admin/logs/schedules',
      ],
    },
    {
      name: '集成与自动化 → 插件',
      kept: '/admin/integration-plugins/captcha',
      collapsed: [
        '/admin/integration-plugins/verification',
        '/admin/integration-plugins/payment',
        '/admin/integration-plugins/mail',
        '/admin/integration-plugins/sms',
        '/admin/integration-plugins/upstream',
        '/admin/integration-plugins/addons',
      ],
    },
    {
      name: '财务 → 订单',
      kept: '/admin/finance/orders',
      collapsed: ['/admin/finance/orders/normal', '/admin/finance/orders/renewals', '/admin/finance/orders/upgrades'],
    },
    {
      name: '营销 → 推广',
      kept: '/admin/referral',
      collapsed: ['/admin/referral/rewards', '/admin/referral/withdrawals'],
    },
    {
      name: '站点 → 通知与接口',
      kept: '/admin/notifications',
      collapsed: ['/admin/notifications/sms-templates', '/admin/notifications/api-directory'],
    },
  ];

  for (const group of groups) {
    await expect(
      sidebar.locator(`li[name="${group.kept}"]`),
      `${group.name}：保留入口 ${group.kept} 应恰好出现 1 次`,
    ).toHaveCount(1);

    for (const path of group.collapsed) {
      await expect(sidebar.locator(`li[name="${path}"]`), `${group.name}：${path} 应已被页内 tab 收起`).toHaveCount(0);
    }
  }

  // 全局兜底：侧栏里任何路径都不许出现两次（同页多入口的另一种形态）
  const leafPaths = await page.evaluate(() => {
    const nav = document.querySelector('nav');
    return Array.from(nav?.querySelectorAll('li[name]') ?? []).map((li) => li.getAttribute('name') || '');
  });
  const duplicated = leafPaths.filter((path, index) => path && leafPaths.indexOf(path) !== index);
  expect(duplicated, '侧栏里同一路径出现了多次，等于同一页面有多个入口').toEqual([]);
});
