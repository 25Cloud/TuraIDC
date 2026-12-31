#!/usr/bin/env bash
#
# 生产前端模板构建与激活脚本 —— 必须在生产机上直接跑，不要本地构建再上传 dist。
#
# 行为：
#   1. 读取 backend/.env 的公开地址，构建注册表内所有端的全部模板（每套独立产物）；
#   2. 把每套模板复制到 frontend-runtime/<端>/<模板>/，互不混装；
#   3. 调 php artisan frontend:templates:sync 按后台全局配置原子切换 current 软链。
#
# Nginx 的 www / console root 指向 frontend-runtime/<端>/current，管理端保持固定 dist。
# 对外域名、路径、SEO 地址均不变；切换模板只是软链原子替换，可随时切回旧模板。
#
# 用法：
#   bash deploy/build-frontends.sh                     # 构建全部模板并按后台配置激活
#   bash deploy/build-frontends.sh console             # 只重建用户控制台各模板
#   bash deploy/build-frontends.sh --target=admin      # 只重建管理端（固定 TDesign）
#
# 兼容旧环境变量（未设置时用 backend/.env 中的 APP_URL / FRONTEND_URL / CLIENT_CONSOLE_URL）：
#   VITE_API_BASE_URL        API 基址，含 /api 后缀（写入 APP_URL 的基址）
#   VITE_PUBLIC_SITE_URL     官网公开地址
#   VITE_CONSOLE_SITE_URL    用户控制台公开地址
#   VITE_SESSION_COOKIE_DOMAIN  会话 Cookie 域
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RUNTIME_DIR="${FRONTEND_RUNTIME_DIR:-$ROOT/frontend-runtime}"
cd "$ROOT"

if [ -n "${VITE_API_BASE_URL:-}" ]; then
  export APP_URL="${VITE_API_BASE_URL%/api}"
fi
if [ -n "${VITE_PUBLIC_SITE_URL:-}" ]; then
  export FRONTEND_URL="$VITE_PUBLIC_SITE_URL"
fi
if [ -n "${VITE_CONSOLE_SITE_URL:-}" ]; then
  export CLIENT_CONSOLE_URL="$VITE_CONSOLE_SITE_URL"
fi
if [ -n "${VITE_SESSION_COOKIE_DOMAIN:-}" ]; then
  export CLIENT_SESSION_COOKIE_DOMAIN="$VITE_SESSION_COOKIE_DOMAIN"
fi

echo "== 构建全部前端模板并发布到 $RUNTIME_DIR"
node backend/scripts/build_frontends.mjs --all-templates --runtime-dir "$RUNTIME_DIR" "$@"

if id www >/dev/null 2>&1; then
  chown -R www:www "$RUNTIME_DIR" 2>/dev/null || true
fi

PHP_BIN="${TURAIDC_PHP:-}"
if [ -z "$PHP_BIN" ]; then
  if [ -x /www/server/php/83/bin/php ]; then
    PHP_BIN=/www/server/php/83/bin/php
  else
    PHP_BIN="$(command -v php)"
  fi
fi

echo "== 按后台全局配置激活模板"
FRONTEND_RUNTIME_DIR="$RUNTIME_DIR" "$PHP_BIN" "$ROOT/backend/artisan" frontend:templates:sync

echo "完成。浏览器强刷（Ctrl+Shift+R）；走 CDN 的域名记得刷新 HTML 缓存。"
