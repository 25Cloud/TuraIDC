# 构建与发布

本目录（用户控制台前端）作为独立静态站点发布。

## 构建

在仓库根目录执行：

```bash
pnpm run build:user-v4-console-arco
# 或生产全模板构建与激活
bash deploy/build-frontends.sh
```

构建脚本 `backend/scripts/build_frontends.mjs` 会读取 `backend/.env` 注入构建环境变量，本模板独立产物输出至本目录 `dist/`；生产发布到 `frontend-runtime/console/arco/`，由后台「站点设置 → 界面模板」决定是否激活，切换不改 URL。

## 发布

- 不要手工拷贝 `dist/`；Nginx 的 console root 指向 `frontend-runtime/console/current`，切换与回滚通过后台模板配置完成。SPA 需配置历史路由回退：

```nginx
location / {
    try_files $uri $uri/ /index.html;
}
```

- 详细部署步骤见根目录 [DEPLOYMENT.md](../../docs/guide/deploy/generic.md)。
