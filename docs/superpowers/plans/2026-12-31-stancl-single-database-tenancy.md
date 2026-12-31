# Single-Database House Tenancy Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Install stancl/tenancy in Single Database mode and make authenticated users operate only in their assigned distribution House context.

**Architecture:** Map each House to a stancl Tenant row in the existing database. Store a nullable `tenant_id` on users (null for central super-admins), initialize tenancy after Sanctum authentication from that stored association, and use `BelongsToTenant` for House-owned Eloquent models. Do not accept a tenant ID from request data as authorization.

**Tech Stack:** Laravel 13.50, PHP 8.5, stancl/tenancy v3.10.x, PostgreSQL 17, PHPUnit 12, SQLite in-memory tests.

**Spec:** `docs/superpowers/specs/2026-12-31-stancl-single-database-tenancy-design.md`

## Global Constraints

- Keep one PostgreSQL database; disable `DatabaseTenancyBootstrapper` and tenant-database provisioning listeners.
- Resolve a user's House from their authenticated `tenant_id`; never trust a client-supplied tenant ID.
- Central `super_admin` accounts remain unassigned and must not enter House routes without an explicit future administrative feature.
- Keep migrations SQLite-compatible, preserve existing users with nullable tenant assignments, and do not modify unrelated worktree changes.
- Do not implement House/Distributor CRUD, membership switching, domain tenancy, or the ERD's business modules in this change.

## Review Focus

- Guest requests to House context must return 401 — cover in `test_guests_receive_401_for_house_context`.
- A member with no assigned House must fail closed with 403 — cover in `test_unassigned_members_receive_403_for_house_context`.
- Central super-admin must not implicitly enter a House — cover in `test_super_admin_receives_403_for_house_context`.
- OTP-blocked members must not reuse an authenticated session for House context — cover in `test_otp_blocked_members_receive_423_for_house_context`.
- A spoofed `X-Tenant` header must not switch the authenticated user's House — cover in `test_client_cannot_switch_house_with_tenant_header`.
- An assigned member must receive only their own House context — cover in `test_house_context_returns_authenticated_users_house`.
- Eloquent user queries during an initialized House context must not include other House users — cover in `test_user_queries_are_scoped_to_the_current_house`.

---

### Task 1: Install and configure stancl/tenancy for one database

**Files:**
- Modify: `backend/composer.json`
- Modify: `backend/composer.lock`
- Create/generated: `backend/config/tenancy.php`
- Create/generated: `backend/app/Providers/TenancyServiceProvider.php`
- Modify/generated: `backend/bootstrap/providers.php`
- Create/generated: `backend/database/migrations/*create_tenants_table.php`
- Delete generated: `backend/database/migrations/*create_domains_table.php` (domains are outside this design)
- Delete generated: `backend/routes/tenant.php` (contains the installer’s domain-based demo route)

**Interfaces:**
- Produces: registered stancl tenancy provider/config and a central `tenants` table with string UUID `id`, JSON `data`, and timestamps; no separate database creation/migration/seed jobs.

- [ ] **Step 1: Add the compatible package**

Run from the backend container: `docker compose exec app composer require stancl/tenancy:^3.10`

Expected: Composer resolves a v3.10.x package that declares Laravel 13 support and updates only the dependency manifest/lockfile as needed.

- [ ] **Step 2: Generate package setup files**

Run: `docker compose exec app php artisan tenancy:install`

Inspect generated config, provider, migrations, routes, and bootstrap registration. Keep the existing Laravel 13 provider conventions; remove the generated domain migration and demo route because domain tenancy is out of scope.

- [ ] **Step 3: Configure Single Database behavior**

Set `tenancy.tenant_model` to `App\Models\House`; disable `DatabaseTenancyBootstrapper` and all tenant database create/migrate/seed listeners. Keep the central PostgreSQL connection, disable package tenant routes, and remove the generated domain-based demo endpoint.

- [ ] **Step 4: Verify the application boots and the package migration is present**

Run: `docker compose exec app php artisan about`

Expected: command exits successfully with no provider/configuration errors. Run `docker compose exec app php artisan migrate:status` to inspect migration status; do not apply database migrations yet.

### Task 2: Model Houses and user ownership

**Files:**
- Create: `backend/app/Models/House.php`
- Modify: `backend/app/Models/User.php`
- Create: `backend/database/migrations/*add_name_to_tenants_table.php`
- Create: `backend/database/migrations/*add_tenant_id_to_users_table.php`
- Test: `backend/tests/Feature/HouseTenancyTest.php`

**Interfaces:**
- Produces: `House extends Stancl\Tenancy\Database\Models\Tenant`; `User` has `BelongsToTenant` and a nullable `tenant_id`; central super-admins may remain unassigned.

- [ ] **Step 1: Add the House query-scope test**

Add `test_user_queries_are_scoped_to_the_current_house`: create two Houses; create one member under each House with `$house->run(...)`; query `User::query()` under the first House and assert it returns only that House's member.

- [ ] **Step 2: Run the focused test and confirm the expected failure**

Run: `docker compose exec app php artisan test --filter=test_user_queries_are_scoped_to_the_current_house`

Expected: FAIL because the House model, tenant migration, user relation/column, or tenancy scope has not been implemented.

- [ ] **Step 3: Implement the House and User mapping**

Configure House's package custom columns as `id` and `name`; use the package UUID generation. Add a dedicated `name` column in an additive migration. Add `BelongsToTenant` to User. Add nullable string `tenant_id`, index, and foreign key to `tenants.id`; preserve existing unassigned rows and restrict deleting a House while users still reference it.

- [ ] **Step 4: Run the focused test**

Run: `docker compose exec app php artisan test --filter=test_user_queries_are_scoped_to_the_current_house`

Expected: PASS; members created inside a House context receive that House ID and queries in that context exclude the other House's user.

### Task 3: Initialize authorized House context on tenant routes

**Files:**
- Create: `backend/app/Http/Middleware/InitializeHouseTenancy.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/HouseTenancyTest.php`
- Modify: `docs/architecture.md`
- Modify: `docs/security-policy.md`

**Interfaces:**
- Consumes: `App\Models\House`, `User::$tenant_id`, and stancl's `tenancy()->initialize($house)` / `tenancy()->end()`.
- Produces: middleware that requires an authenticated, assigned non-super-admin user; initializes the House derived from that user; ends tenancy in `finally`. `GET /api/house/context` returns `{ "house": { "id": string, "name": string } }`.

- [ ] **Step 1: Add route behavior tests**

Add `test_guests_receive_401_for_house_context`, `test_unassigned_members_receive_403_for_house_context`, `test_super_admin_receives_403_for_house_context`, `test_otp_blocked_members_receive_423_for_house_context`, `test_client_cannot_switch_house_with_tenant_header`, and `test_house_context_returns_authenticated_users_house`. For the allowed response assert the authenticated member's House ID/name. For the spoof-header test send another valid House UUID in `X-Tenant` and assert the response still contains only the member's assigned House.

- [ ] **Step 2: Run the focused tests and confirm the expected failures**

Run: `docker compose exec app php artisan test --filter=HouseTenancyTest`

Expected: FAIL because `/api/house/context` and its tenant initialization middleware are not registered yet.

- [ ] **Step 3: Implement the middleware and protected endpoint**

Register `GET /api/house/context` under `auth:sanctum`, `EnsureOtpAccountNotBlocked`, and `InitializeHouseTenancy`. Reject missing assignments, missing House rows, and `super_admin` users with JSON 403. Initialize only the authenticated user's House, call the next middleware/controller, and always end tenancy in a `finally` block.

- [ ] **Step 4: Update directly related architecture/security documentation**

Document House-as-tenant mapping, auth-derived context, protected route requirements, tenant scoping requirements for future primary models, and the fact that low-level DB queries need explicit tenant predicates.

- [ ] **Step 5: Run the focused tests**

Run: `docker compose exec app php artisan test --filter=HouseTenancyTest`

Expected: all House tenancy behavior tests PASS, including guest rejection, unassigned/central-user rejection, header spoof resistance, and query isolation.

### Task 4: Verify migrations and existing backend behavior

**Files:**
- Test: `backend/tests/Feature/HouseTenancyTest.php`
- Verify: all changed backend files

- [ ] **Step 1: Run the full Laravel test suite**

Run: `docker compose exec app php artisan test`

Expected: all existing and new tests PASS under SQLite in-memory migrations.

- [ ] **Step 2: Format changed PHP files**

Run: `php backend/vendor/bin/pint --dirty --format agent`

Expected: Pint completes with no remaining formatting changes.

- [ ] **Step 3: Review the diff**

Run: `git diff --check` and inspect the full scoped diff.

Expected: no whitespace errors, no unrelated files staged or modified, and no database-switching configuration left enabled.

- [ ] **Step 4: Apply additive migrations to the configured development database**

After tests and diff review, run: `docker compose exec app php artisan migrate` followed by `docker compose exec app php artisan migrate:status`.

Expected: tenant and user-assignment migrations apply without dropping or rewriting existing user data.
