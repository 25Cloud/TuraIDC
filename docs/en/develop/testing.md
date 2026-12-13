---
status: current
updated: 2026-09-13
owner: backend-platform
source: develop/testing.md
sourceHash: 4225a6536c4412e75233e5e273c2d72355eff341535e5dcf545f97f3fd765105
translatedAt: 2026-12-13
---

# Testing Guide

Run tests according to what changed — **targeted first, full suite last**. The single entry point is `pnpm run verify:changed`, which picks the right checks from the diff; see chapter 2 for the underlying commands.

Testing layers serve two purposes only: **smoke** (confirm immediately after a change that the basics still work) and **pre-release full suite** (complete coverage before a release). There is no separate "regression testing" action in between — regression means running the tests for the affected scope, and `verify:changed` decides that scope from the diff.

## 1. Environment

- Backend test database `idc_test`: import `database/schema/mysql-schema.sql` first, then run `php artisan migrate --env=testing --force`.
- Without a local Redis, `phpunit.xml.dist` already switches `redis_volatile` to the `array` store; no real Redis needed.
- Local test database tuning (measured 2026-11-08, 64-case subset 31.8s → 28.0s): keep `innodb_buffer_pool_size` above 64M, set `innodb_flush_log_at_trx_commit=2`.
- The full suite of 2400+ tests takes about 7.5 minutes locally; it is a pre-release action, not something to run after every change.

## 2. Automated Test Entry Points

### 2.1 Backend

Full backend suite:

```bash
cd backend
php artisan test
```

List tests:

```bash
cd backend
php artisan test --list-tests
```

**Local incremental verification (measured 2026-11-08)**: the slow part is the entry point, not the tests. `php artisan test` boots against the dev database in `.env`, and a dev-database connection takes tens of seconds — for the same 7-test file, `php artisan test` took 48.1s versus 5.2s with `vendor/bin/phpunit`. The same applies to `phpstan`: 90.3s for one file without an explicit environment versus 6.3s with `APP_ENV=testing` (`checkModelProperties` needs the database; without it column types are all treated as strings and produce false errors such as `paid_at`). The root cause is that `phpunit.xml.dist` uses `APP_ENV=testing` against the local test database while artisan and phpstan default to `.env`.

One command to run "whatever this change needs":

```bash
pnpm run verify:changed
pnpm run verify:changed -- --dry-run
pnpm run verify:changed -- --only=test
pnpm run verify:changed -- --base=origin/main
TURAIDC_PHP=e:/php83/php.exe pnpm run verify:changed
```

When you need the underlying commands directly:

```bash
cd backend
php vendor/bin/phpunit tests/Feature/TargetTest.php
php vendor/bin/phpunit --filter="TestClassA|TestClassB"
APP_ENV=testing php vendor/bin/phpstan analyse app/...
```

Local test-database parameters also dominate full-suite speed. Full suite of 2400+ tests takes about 7.5 minutes locally.

Dependencies: the `idc_test` database (baseline imported from `database/schema/mysql-schema.sql`, then `php artisan migrate --env=testing --force`); without a local Redis, `phpunit.xml.dist` already sets the `redis_volatile` store to `array` (`CACHE_VOLATILE_DRIVER`).

### 2.2 Backend tests on CI

The `backend-tests` job in `.github/workflows/ci.yml` runs on every push to `main` and on pull requests, with the same steps as local:

1. Start a MySQL 8 service.
2. Create the `idc_test` database and import `database/schema/mysql-schema.sql`.
3. Run `php artisan migrate --force`.
4. Run `php artisan test --testsuite=Plugins --testsuite=Unit` (about 500 tests, under a minute).
5. Run `php artisan test --testsuite=Feature` (1600+ tests, about 8 minutes locally).

Step 2 cannot be skipped: this repository's install baseline is that schema snapshot and migrations only add increments — **running `migrate` on an empty database fails at an early migration**. After adding a table or changing structure, besides migrating locally, confirm `db:audit-foreign-keys` reports no unclassified `*_id` columns (the command maps every id column to either "logical foreign key" or "snapshot"; undeclared ones exit 1 and fail `DatabaseEngineeringCommandTest` in CI).

Current backend test composition:

- `tests/Feature/`: extensive business regression tests covering login, users, products, site, payments, bills, tickets, referral, scheduling, service console, VNC, security, and blackhole queries.
- `tests/Unit/`: rules, numbering, snapshots, drivers, risk control, and similar unit tests.

### 2.3 Admin frontend

```bash
cd frontend-admin-v3
pnpm run build
pnpm run test
```

### 2.4 User frontends

```bash
cd frontend-user-v3-www
pnpm run build
pnpm run test:e2e
# add for structural refactors or major page rewrites
pnpm run verify:refactor
```

```bash
cd frontend-user-v4-console
pnpm run build
pnpm run test:e2e
# add for structural refactors or major page rewrites
pnpm run verify:refactor
```

## 3. Suggested Execution Order

### 3.1 Development self-test

1. Targeted backend tests
2. Build the affected frontend
3. Local integration smoke test
4. Manual regression of the affected business area

### 3.2 Before handing off to QA

1. Full `backend` suite
2. `frontend-admin-v3` build
3. `frontend-user-v3-www` build
4. `frontend-user-v4-console` build
5. Key-path integration between user and admin frontends
6. Submit the test record

### 3.3 Before release

1. Empty-database install verification
2. Full backend suite
3. Build both user frontends and the admin frontend
4. Full-chain manual regression
5. Scheduling and async behaviour verification
6. Sign the release acceptance form

## 4. Full Test Scope

### 4.1 Install and basic availability

### 4.2 Authentication and permissions

### 4.3 Site and public products

### 4.4 Admin products and catalog

### 4.5 User ordering and billing

### 4.6 Payments and top-ups

### 4.7 Service lifecycle

### 4.8 Service console

### 4.9 Users and real-name verification

### 4.10 Coupons, referral, membership

### 4.11 Tickets and content

### 4.12 Settings, logs, notifications

### 4.13 Scheduling and async

### 4.14 Database engineering and compatibility

## 5. Backend Test Checklist

### 5.1 Required

See 2.1. Run `pnpm run verify:changed` before a change and the full `php artisan test` before a release.

### 5.2 Additional targeted tests for high-risk changes

```bash
cd backend
php artisan test --filter=UploadSecurityTest
php artisan test --filter=ZjmfFinanceTransportTest
php artisan test --filter=ServiceProvisionDataTokenSanitizationTest
```

### 5.3 Empty-database initialization chain

```bash
python backend/scripts/install_db.py --reset
```

### 5.4 Backend baseline recording principles

- `php artisan test` results.

## 6. Frontend Test Checklist

### 6.1 Admin frontend

```bash
cd frontend-admin-v3
pnpm run build
pnpm run test
```

### 6.2 User frontends and marketing site

```bash
cd frontend-user-v3-www
pnpm run build
pnpm run test:e2e
# add for structural changes
pnpm run verify:refactor
```

## 7. Integration Test Checklist

### 7.1 Basic integration

### 7.2 Cross-frontend chains

### 7.3 Scheduling interactions

## 8. Manual Test Case Design Method

## 9. Defect Severity Standard

## 10. Test Record Requirements

## 11. Pre-release Acceptance Checklist

- Backend `php artisan test` passes

## 12. Current Known Limitations

- `frontend-user-v3-www` has Playwright (`pnpm run test:e2e`) but currently covers only the top-bar dropdown; product purchase, content pages, and other marketing-site blocks still rely on build-only checks.

## 13. Extra Pre-release Steps

Commands are in chapter 2; empty-database install verification is in 5.3. Only the manual checks below are not covered there:

Manual supplementary checks (what automation cannot reach):

- Admin login, user login
- Admin product list, detail, category tree
- Site home page, public product reads, quotes
- Ordering, bills, balance payment, zero-amount payment
- Service console detail, VNC, NAT, security groups
- Tickets, referral, scheduled tasks
- Database engineering commands and key Job injection parsing

## Related Documentation

- [Startup Guide](local-development.md): local environment and build commands.
- [Deployment and Scheduling Guide](../guide/deploy/scheduling.md): production scheduling and queue rules.
