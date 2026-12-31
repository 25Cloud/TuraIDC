---
status: current
updated: 2026-12-31
owner: frontend
source: develop/frontend.md
sourceHash: 07d39921105c420c6688f6bb6f94350230c7a13dc9857d455cbc8346c5be0272
translatedAt: 2026-10-26
---

# Frontend Project Conventions

This document is the current specification for the frontend templates and the `shared` package, written for the developers and agents who maintain these projects. UI frameworks must not be mixed within a template: a template may use only one UI library. The official website default template uses Element Plus, the user console default uses TDesign and its second template uses Arco Design, and the admin side is fixed to TDesign.

## 1. Current Frontend Projects

- `frontend-admin-v3`: admin side, Vue 3 + Vite + TypeScript + TDesign Vue Next; fixed and not switchable.
- `frontend-user-v3-www`: default Element Plus template for the official website and user entry (the www surface reserves the template mechanism; a second template only needs to be registered in the registry).
- `frontend-user-v4-console`: user console TDesign default template, Vue 3 + Vite + TypeScript + TDesign Vue Next.
- `frontend-user-v4-console-arco`: user console Arco Design template (Vue 3 + Vite + TypeScript + `@arco-design/web-vue`), migrated from fork `0f3c86700` and aligned with the current main business/permission/routes, without fork-private features such as the AI assistant.
- `shared`: cross-app shared package that exports status, runtime, content, and the base components of the user console; a new template may reuse only the pure-logic layer and does not need the TDesign UI from `shared/user-v3`.

### 1.1 Template registry and selection mechanism

- The single manifest is [frontend-templates.json](https://github.com/25Cloud/TuraIDC/blob/main/frontend-templates.json) at the repository root: it registers each outward surface (`www`, `console`, `admin`) with its default template, optional templates, `dir`, `workspace`, `ui`, and `switchable`. To add a template, only update the registry and place the source in its own workspace; do not hardcode directory names everywhere. Build scripts, architecture checks, backend option endpoints, and deployment scripts all read from it.
- Admin "Site settings → Frontend templates" manages `frontend_template_www` / `frontend_template_console` in the `basic` group; options are returned dynamically by the backend from the registry. Regular users have no write access; the admin surface has `switchable: false`, is fixed to TDesign, and does not participate in switching.
- Switching only changes the runtime symlink `frontend-runtime/<surface>/current`, pointing to `frontend-runtime/<surface>/<template>/`. The www / console Nginx roots point to the stable `current`, so domain, paths, and SEO stay unchanged; the admin root stays `frontend-admin-v3/dist`.
- Each template is an independent workspace with its own build and artifact directory; two UI libraries are never bundled into one runtime artifact. `verifyDist` in `build_frontends.mjs` checks that each artifact contains only its own UI dependency; `check:architecture` checks each template's `package.json` against the registry `ui` so no other UI library is mixed in.
- Build and publish:

```bash
node backend/scripts/build_frontends.mjs --list-templates
node backend/scripts/build_frontends.mjs --dry-run --target console --template arco
node backend/scripts/build_frontends.mjs --all-templates --runtime-dir frontend-runtime
php artisan frontend:templates:sync            # switch current from admin config; pass www or console to sync one surface
bash deploy/build-frontends.sh                 # production: build all templates, publish, activate
```

- Rollback: choosing the previous template in admin settings and saving switches back immediately; the old template artifacts remain in `frontend-runtime/<surface>/<template>/`, with no rebuild or URL change. Artifacts remain excluded by the respective `.gitignore` and `frontend-runtime/` rules; never commit build artifacts.

The legacy paths `frontend-admin`, `frontend-client`, `frontend-user-v3-console`, `frontend-www-v2`, and `frontend-console-v2` do not exist at present; do not add new references to them. Do not create a mega-app that combines multiple UI libraries; a template is an independent workspace.

## 2. General Rules

- Use Vue 3 `script setup` + Composition API.
- Send HTTP requests through each app's existing `src/api/*` and request/runtime utilities; do not create axios instances directly.
- Read and write tokens, sessions, and site information through the existing auth/runtime/store; do not access localStorage keys directly.
- Move complex page logic down into `composables`, `domains`, `features`, `services`, or `utils` in the same directory.
- User-visible copy is written in Simplified Chinese; for error messages prefer the backend `message` and `data.errors`, and do not display English exceptions or raw third-party errors.
- Reuse `@turaidc/shared` first for status display.

## 3. `frontend-admin-v3`

Directory conventions:

- `src/main.ts`: application entry.
- `src/permission.ts`: route guard.
- `src/router/modules/`: routes split by business domain.
- `src/store/modules/`: Pinia state.
- `src/pages/`: pages, organized by business domain.
- `src/api/`: admin-side API wrappers.
- `src/style/`: Less styles and theme variables.
- `src/layouts/`: admin-side layouts.

Implementation constraints:

- Use only TDesign Vue Next for the UI.
- Use only `tdesign-icons-vue-next` for icons.
- Permission codes stay aligned with the backend `App\Support\AdminPermissions`.
- Do not add Element Plus components, styles, or icons to pages.
- Admin list pages do not use a large explanatory header card; prefer a filter area, a metric area, a toolbar, and a table card.
- Admin-side pages must not add a separate "header description card".

Verification:

```bash
cd frontend-admin-v3
pnpm run build
```

## 4. `frontend-user-v3-www`

Directory conventions:

- `src/main.js`: application entry.
- `src/app/`: core capabilities such as bootstrap, router, runtime, and stores.
- `src/api/`: site and user APIs.
- `src/pages/website/`: route entry points for official website pages; the main implementation lives in `src/views/website/`, and most files under `pages` are thin forwarding shells.
- `src/pages/common/`: common pages (currently `NotFound.vue`).
- `src/views/website/`: main implementation of official website pages (home, products, product detail, content, SEO landing pages).
- `src/domains/`: domain logic (currently only `products`).
- `src/assets/styles/`: Sass tokens, global styles, and the Element Plus style entry.

Implementation constraints:

- Use Element Plus and `@element-plus/icons-vue` for the UI.
- This application is a pure official website portal with no sign-in, sign-up, or user center; authentication and console pages live in `frontend-user-v4-console`.
- The official website home page and product pages may have a stronger visual presentation.
- Reuse `src/domains/products/*` and existing composables first for purchase, checkout, coupons, and order resumption.
- SEO is rendered dynamically by the Laravel backend (`backend/app/Services/Site/SeoRenderService.php`): head meta, JSON-LD, and body snapshots for public pages are generated by the backend from the database, and the frontend build no longer performs static prerender/sitemap/robots generation (the `scripts/generate-sitemap.mjs` and `scripts/prerender-www.mjs` files have been removed); page route meta is still used for frontend synchronization such as `document.title` at SPA runtime.
- When adding a new public page, register the path and meta in the backend `SeoRenderService::resolvePage()` at the same time, so that frontend routing and SEO rendering stay consistent.

Verification:

```bash
cd frontend-user-v3-www
pnpm run build
pnpm run test:e2e
pnpm run verify:refactor
```

For small changes, run at least `pnpm run build`; add `verify:refactor` when refactoring or touching shared logic; add `test:e2e` when changing regression-testable behavior such as the top-bar dropdown, loading states, or keyboard interaction (Playwright; the test cases stub the API themselves and do not depend on the backend or the database).

## 5. `frontend-user-v4-console` (console TDesign default template)

Directory conventions:

- `src/main.ts`: application entry.
- `src/permission.ts`: route guard.
- `src/router/`: console routes.
- `src/store/`: Pinia state.
- `src/pages/client/`: console pages.
- `src/domains/`: domain logic for account, finance, services, tickets, content, marketing, and tools.
- `src/composables/`: console composable logic.
- `src/api/`: client-side API wrappers.
- `src/style/`: Less styles and TDesign tokens.

Implementation constraints:

- Use only TDesign Vue Next for the UI.
- Use only `tdesign-icons-vue-next` for icons.
- Reuse `PageScaffold`, `DataState`, `StatusTag`, and the modal/drawer/layout components from `shared/user-v3` first.
- Console pages prioritize a stable information architecture; do not use website-style hero sections, dark full-screen displays, or decoration-first layouts.
- Console business capabilities under `/client/*` align with the backend `/api/v2/client/*`.
- Finance record pages (list and detail pages for bills, orders, and top-ups) must not use statistics/metric cards.
- The page root element uses `padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l)`; on mobile all pages use a uniform padding of 12px, and `paddingLR-s` or `paddingTB-m` must not be used.

Verification:

```bash
cd frontend-user-v4-console
pnpm run build
pnpm run verify:refactor
```

For small changes, run at least `pnpm run build`; add `verify:refactor` when refactoring or touching shared logic.

### 5.1 `frontend-user-v4-console-arco` (console Arco Design template)

- The directory conventions mirror the default template: `src/api`, `src/domains`, `src/pages`, `src/layouts`, `src/locales`, and so on are packaged independently; do not reuse the TDesign UI components from `shared/user-v3`.
- Use only `@arco-design/web-vue`, `@arco-design/web-vue/es/icon`, and `@arco-design/color` for UI and icons; never introduce `tdesign-vue-next`, `tdesign-icons-vue-next`, `tvision-color`, `<t-*>` tags, or `--td-*` style variables.
- Business logic, permissions, routes, and APIs stay on the same `/api/v2/client/*` surface as the default template: main features such as Passkey, two-factor authentication, third-party bindings, the account overview, multi-IP service list, payment method catalog, printing, and rich-text tickets must stay in sync; do not bring in fork-private features such as the AI assistant.
- Verification:

```bash
cd frontend-user-v4-console-arco
pnpm run lint
pnpm run build:type
pnpm run build
pnpm run verify:refactor
```

## 6. `shared`

Main exports:

- `@turaidc/shared/statusConfig` (the single source of truth for status labels, colors and tags)
- `@turaidc/shared/runtime`
- `@turaidc/shared/content`
- `@turaidc/shared/user-v3` (contains shared components such as `StatusTag.vue`)

Rules:

- Do not write a separate set of status copy, colors, and tags inside pages.
- Wire runtime capabilities in from `shared/runtime` or each app's existing runtime wrapper first.
- After changing `shared`, run at least:

```bash
pnpm run typecheck:shared
pnpm run test:shared
```

Then run the corresponding frontend build according to the affected scope.

## 7. Root Workspace Commands

```bash
pnpm run dev:admin-v3
pnpm run dev:user-v3-www
pnpm run dev:user-v4-console
pnpm run dev:user-v4-console-arco

pnpm run build:frontends              # build one selected template per surface from env/default
pnpm run build:user-v4-console-arco    # build only the Arco console
pnpm run build:frontends:all          # build every registered template (independent dist each)
pnpm run build:frontends:runtime      # build all templates and publish to frontend-runtime/
pnpm run test:frontend-templates      # registry and build configuration tests
pnpm run typecheck:frontends
pnpm run lint:frontends
pnpm run test:frontends
pnpm run verify:frontends
```

The root `package.json` keeps only workspaces that actually exist; `pnpm-workspace.yaml` must include every template directory. When adding a frontend template, you must update `frontend-templates.json`, `pnpm-workspace.yaml`, `package.json`, `pnpm-lock.yaml`, `AGENTS.md`, `docs/develop/local-development.md`, and this specification at the same time.

## Related Documentation

- [Visual and Interaction Conventions](design.md): visual tokens and interaction boundaries across the three apps.
- [Architecture Overview](architecture.md): where the frontend sits in the system and how it runs.
- [Local Development Guide](local-development.md): development and build commands.
