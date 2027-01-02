# Admin Access Management — Phase 1: Architecture and Database Audit

Status: Complete
Date: 2027-01-02
Scope: Audit only. No schema or application change was made in Phase 1.

This document covers the six Phase 1 deliverables:

1. Existing implementation audit
2. Current and target ERD
3. Existing vs required gap analysis
4. API architecture plan
5. Migration strategy
6. Authorization strategy

Phase 1 conclusion: the current design already matches the target architecture (single database, `tenants` = Houses, Spatie Teams per House, global permission catalog, super-admin boundary). No rewrite is needed. The gaps are additive changes for later phases. Decisions that need confirmation before Phase 2 are listed in section 7.

---

## 1. Existing implementation audit

Verified from migrations, live PostgreSQL schema, models, controllers, routes, config, seeders, tests, and frontend code on 2027-01-02.

### 1.1 Houses (`tenants` table)

- `App\Models\House` extends `Stancl\Tenancy\Database\Models\Tenant`. The physical table is `tenants`, not `houses`. Stancl single-database tenancy is used.
- Columns: `id` (string UUID, PK), `name` (not null), `code` (not null, unique), `cluster`, `region`, `wh_region`, `district`, `email`, `address`, `lifting_date` (date), `latitude` (numeric 10,7), `longitude` (numeric 10,7), `bts_id`, `is_active` (boolean, default true), `data` (json), `created_at`, `updated_at`.
- Legacy `data` json column stays because Stancl uses it. Business columns were moved out of `data` by migration `2026_12_31_090537_add_house_details_to_tenants_table.php`.
- `code` is required and unique. `name` is required. Other business fields are nullable.
- `is_active` defaults to true.
- All tenant-owned tables (`payment_submissions`, `invoices`, `subscriptions`, `subscription_orders`, `subscription_renewals`, `subscription_plan_changes`, `subscription_auto_renewals`, `gateway_checkouts`, `gateway_payment_tokens`, `notification_deliveries`, `roles`, `house_user`, `model_has_permissions`) reference `tenants.id` with `ON DELETE CASCADE`.
- `users.legacy_tenant_id` references `tenants.id` with `ON DELETE RESTRICT`.

### 1.2 Users (`users` table)

- Global account table. Columns: `id` (bigint), `name`, `email` (unique), `phone` (unique, max 30), `email_verified_at`, `password`, `remember_token`, `avatar_path`, `login_otp_enabled`, `otp_failed_attempts`, `otp_blocked_at`, `legacy_role` (default `member`, indexed), `legacy_tenant_id`, `is_active` (default true), timestamps.
- `legacy_role = 'super_admin'` is the only central privilege marker. `User::isSuperAdmin()` reads only this column.
- `legacy_tenant_id` keeps the old single-House value. The app does not use it for authorization any more.
- `User` uses Spatie `HasRoles` and `#[ScopedBy(UserHouseScope::class)]`. When tenancy is initialized, `User` queries are limited to users with `house_user` membership in the active House.
- Super-admins are excluded from House membership and House context.

### 1.3 Membership and role assignment (`house_user`)

- `house_user` is Spatie's `model_has_roles` table, configured in `backend/config/permission.php`:
  - `model_has_roles` => `house_user`
  - `model_morph_key` => `user_id`
  - `team_foreign_key` => `house_id`
  - `teams` => `true`
  - `team` model => `App\Models\House`
- Columns: `house_id` (string, FK tenants cascade), `role_id` (bigint, FK roles cascade), `user_id` (bigint, FK users cascade), `model_type` (string, `App\Models\User`).
- Primary key: `(house_id, role_id, user_id, model_type)`. Index: `(user_id, model_type, house_id)`.
- `House::members()` joins `house_user` with `wherePivot('model_type', User::class)->distinct()`.
- There is no separate membership record. A user is a House member only when at least one `house_user` row exists. Membership and role assignment are the same rows.
- The app enforces "every member keeps at least one role" in `SyncMemberAccessRequest` (`role_ids` min 1) and in the UI. The database does not enforce this.

### 1.4 Roles and permissions

- `roles`: `id`, `house_id` (nullable string, FK tenants cascade), `name`, `guard_name`, timestamps. Unique `(house_id, name, guard_name)`. All roles created by the app are House roles with `guard_name = 'web'`; global roles with `house_id = null` are rejected by validation on member access.
- `permissions`: `id`, `name`, `guard_name`, timestamps. Unique `(name, guard_name)`. This is the global catalog.
- `role_has_permissions`: `(permission_id, role_id)` composite PK, both FKs cascade.
- `model_has_permissions`: `(house_id, permission_id, user_id, model_type)` composite PK, all FKs cascade. Supports direct per-member permissions scoped to a House.
- `AdminRoleController` scopes every role lookup by route House and `guard_name = 'web'`. `member` role cannot be renamed or deleted. A role assigned to any member cannot be deleted (`$role->users()->exists()`). This check relies on role IDs being House-specific; it does not explicitly filter `house_id`. Phase 4 should make the check explicitly House-scoped.
- `AdminPermissionController` allows any Super Admin to create, rename, and delete global permissions. Delete is hard and cascades to all role and member mappings. There is no in-use guard.
- Permission names are free-form strings. Routes check these `can:` permissions today (from `routes/api.php`):
  - `plans.view`
  - `orders.view`
  - `orders.cancel`
  - `payments.view`
  - `payments.submit`
  - `subscriptions.view`
- The live local DB also has `demo.view`, which no route uses.
- There is no permission seeder or migration that inserts the required permissions. Local permissions were created through the admin API. A fresh database would have an empty permissions table and House routes with `can:` would deny access until permissions and role mappings are created by hand.

### 1.5 Spatie Teams and tenancy runtime

- `InitializeHouseTenancy` middleware requires a stateful session, an active non-super-admin user, and an active House from `house_user`.
- Active House comes from session key `active_house_id`, validated against the user's active Houses on each request. A single active House is selected automatically. Multiple Houses with no selection return 409.
- The middleware initializes Stancl tenancy, sets Spatie team ID to the House ID, clears cached `roles`, `permissions`, `teams` relations, and restores both contexts in `finally`.
- `HouseContextController` returns `GET /api/house/context` and switches with `PUT /api/house/context`, checking membership and active status.
- `HouseOwnedModel` / `BelongsToHouse` apply the active House global scope to direct `house_id` models. `UserHouseScope` scopes `User` through `house_user`.
- `HouseContextRunner` runs jobs and services inside a House context and restores the previous context.

### 1.6 API routes and middleware

- All access-management routes are under `/api/admin` with: `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `EnsureSuperAdmin`, `throttle:60,1,admin`.
- Existing admin access-management endpoints:

| Method | Path | Controller action |
| --- | --- | --- |
| GET | `/api/admin/houses` | `AdminHouseController@index` |
| POST | `/api/admin/houses` | `AdminHouseController@store` |
| GET | `/api/admin/houses/{house}` | `AdminHouseController@show` |
| PATCH | `/api/admin/houses/{house}` | `AdminHouseController@update` |
| GET | `/api/admin/houses/{house}/members` | `AdminHouseMemberController@index` |
| PUT | `/api/admin/houses/{house}/members/{user}` | `AdminHouseMemberController@store` |
| DELETE | `/api/admin/houses/{house}/members/{user}` | `AdminHouseMemberController@destroy` |
| PUT | `/api/admin/houses/{house}/members/{user}/access` | `AdminHouseMemberController@syncAccess` |
| GET | `/api/admin/houses/{house}/roles` | `AdminRoleController@index` |
| POST | `/api/admin/houses/{house}/roles` | `AdminRoleController@store` |
| PATCH | `/api/admin/houses/{house}/roles/{role}` | `AdminRoleController@update` |
| PUT | `/api/admin/houses/{house}/roles/{role}/permissions` | `AdminRoleController@syncPermissions` |
| DELETE | `/api/admin/houses/{house}/roles/{role}` | `AdminRoleController@destroy` |
| GET | `/api/admin/permissions` | `AdminPermissionController@index` |
| POST | `/api/admin/permissions` | `AdminPermissionController@store` |
| PATCH | `/api/admin/permissions/{permission}` | `AdminPermissionController@update` |
| DELETE | `/api/admin/permissions/{permission}` | `AdminPermissionController@destroy` |
| GET | `/api/admin/users` | `AdminUserController@index` |
| POST | `/api/admin/users` | `AdminUserController@store` (optional House + Role) |
| PATCH | `/api/admin/users/{user}` | `AdminUserController@update` |
| DELETE | `/api/admin/users/{user}` | `AdminUserController@destroy` |

- `StoreUserRequest` validates optional `house_id` (active House) and `role_id` (required when House is set, must belong to that House). `AdminUserController@store` runs user + membership + role in one DB transaction.
- There is no `DELETE /api/admin/houses/{house}` endpoint. Houses can only be created, viewed, and updated (including `is_active`).

### 1.7 Frontend components

- `/admin/houses` (`frontend/src/app/admin/houses/page.tsx`, about 1,487 lines) is a single page with four areas:
  1. House list with search and active/inactive filter, plus create/edit House form.
  2. Members of the selected House: assign user, remove member, edit roles and direct permissions.
  3. House roles: create, edit name/permissions, delete.
  4. Global permission catalog: create, rename, delete.
- `/admin/users` is a full-width table with Create user and Edit user in one modal. Create modal includes optional House + Role assignment. There is no member-role editor here; that lives on `/admin/houses`.
- `frontend/src/lib/house-management.ts` holds the API client for Houses, members, roles, permissions, and House context.
- Navigation currently has a single "Houses" link for the admin section. There are no separate `/admin/members`, `/admin/roles`, or `/admin/permissions` routes.

### 1.8 Audit logging

- `activity_logs` table exists with `user_id` (FK users set null), `event`, `auditable_type`, `auditable_id`, `old_values`, `new_values`, `ip_address`, timestamps.
- `AuditLogService::record()` is used by billing, feature, invoice, auto-renewal, grace, subscription order, plan, and payment services.
- House create/update, member add/remove/access sync, role create/update/delete, permission create/update/delete, and user create/update/delete are **not** audited. The access-management controllers do not call `AuditLogService`.

### 1.9 Distributor

- There is no `distributors` table, model, or API. Search finds `distributor_name` only as an invoice display field (default `OrangeFlow` from `app.name`).
- The expected ERD has `Distributor 1:N House`. This is a real gap if Distributor is a future business entity.

### 1.10 Existing test coverage for this area

Feature tests exist and pass as of the last full run (287 tests total, run before this document):

- `HouseManagementTest`: list without internal `data`, create with details, show/update, duplicate code rejection, validation, Super Admin-only access.
- `HouseTenancyTest`: context endpoints, membership checks, inactive House/user fail-closed, header cannot switch House, middleware context restore, `HouseOwnedModel` scope and write guards.
- `HouseMembershipMigrationTest`, `HouseDetailsMigrationTest`, `LegacyUserRoleMigrationTest`, `PermissionPivotIntegrityTest`: legacy data migration and FK cascade/deletion integrity.
- `HouseRolePermissionTest`: same role names isolated between Houses, role CRUD, permission sync, multiple House roles + direct permissions, cross-House role rejection, at-least-one-role rule, default `member` role protection, non-admin denial.
- `AdminUserManagementTest`: user CRUD, optional House + Role creation, invalid combinations.

### 1.11 Live local database snapshot (2027-01-02)

- Houses: 1 (`Patwary Telecom`)
- Users: 3
- Roles: 6, all in one House (`Rso`, `Supervisor`, `Bp`, `Manager`, `Demo`, `member`)
- Permissions: 7
- `house_user` rows: 2
- `activity_logs` rows: 56
- Distributors: none

---

## 2. ERD

### 2.1 Current ERD

```text
tenants (House) 1 ──── N role
   │ id (uuid, PK)         │ house_id FK CASCADE
   │ code (unique)         │ name, guard_name
   │ name, is_active,      │ unique (house_id, name, guard_name)
   │ business fields       │
   │                       │ role_has_permissions (role_id, permission_id)
   │                       │        │
   │                       │        N
   │                       │    permissions (global catalog)
   │                       │        id, name, guard_name (unique)
   │
   ├──< house_user >── users
   │    (Spatie model_has_roles)
   │    house_id, role_id, user_id, model_type
   │    PK (house_id, role_id, user_id, model_type)
   │
   ├──< model_has_permissions >── users + permissions
   │    (direct per-House permission)
   │    house_id, permission_id, user_id, model_type
   │
   └── 1 ──── N House-owned business tables
        subscriptions, orders, payments, invoices, gateways, notifications, ...

users
  id, name, email (unique), phone (unique), password
  legacy_role ('super_admin' marker)
  legacy_tenant_id (unused legacy FK)
  is_active, login_otp_enabled, otp fields
```

### 2.2 Target ERD from the roadmap

```text
Distributor 1 ──── N House (tenant)
House       M ──── N User   (membership)
User        M ──── N Role
Role        M ──── N Permission
```

Recommended physical mapping that keeps the current implementation and avoids duplicate data:

| Roadmap table | Current physical table | Status |
| --- | --- | --- |
| `distributors` | none | Missing |
| `houses` | `tenants` (Stancl `House` model) | Present, keep name |
| `users` | `users` | Present |
| `house_user` (membership) | `house_user` (Spatie model_has_roles) | Present as combined membership + role rows; no role-less membership |
| `roles` | `roles` with `house_id` team key | Present |
| `permissions` | `permissions` | Present (global catalog, not seeded) |
| `model_has_roles` | merged into `house_user` | By design; no duplicate pivot |
| `role_has_permissions` | `role_has_permissions` | Present |
| `model_has_permissions` | `model_has_permissions` with `house_id` | Present |

Target tenant-isolation chain (already implemented):

```text
User session active_house_id
  -> validated in house_user + active House
  -> Stancl tenancy initialized + Spatie team ID = House ID
  -> HouseOwnedModel global scope / UserHouseScope
  -> Spatie can:<permission> checks team-scoped roles and direct permissions
```

---

## 3. Gap analysis

Priority: P0 = must fix before later phases, P1 = needed for production standard, P2 = improvement.

| ID | Gap | Current state | Risk | Phase | Action |
| --- | --- | --- | --- | --- | --- |
| G1 | Distributor entity missing | No `distributors` table; invoice uses config app name | Roadmap ERD cannot be met; House has no owner grouping | Phase 2 (needs decision) | Decide: add `distributors` + `tenants.distributor_id`, or drop Distributor from scope |
| G2 | No distinct membership record | Membership exists only as `house_user` role rows; no joined/assigned timestamps or status | Cannot represent member without a role, cannot track when/why membership started | Phase 3 (needs decision) | Keep combined pivot and enforce ">= 1 role", or add membership metadata separately without duplicating role rows |
| G3 | No audit log for access management | `AuditLogService` not called from house, member, role, permission, or user admin controllers | No trace of who changed access for a House | Phase 6 (or add per phase) | Record create/update/delete and access changes with actor, target, old/new values |
| G4 | Permission catalog not seeded | No seeder/migration creates `plans.view`, `orders.view`, `orders.cancel`, `payments.view`, `payments.submit`, `subscriptions.view`; local DB has them from manual API use | Fresh install has empty catalog; all `can:` House routes deny by default | Phase 5 (P0 for deploy) | Add idempotent permission catalog seeder/sync; keep admin-created custom permissions |
| G5 | Permission catalog is free-form | Only string + unique + max 255; delete has no in-use guard and cascades everywhere | Typos break authorization silently; deleting a used permission removes access without warning | Phase 5 | Add naming rules, optional module/description metadata, and in-use/usage reporting before delete |
| G6 | No House delete/archive endpoint | Houses can only be created and updated; `is_active = false` is supported | Hard delete would cascade billing history, so delete is intentionally absent; still no explicit archive flow or prevent-use rules | Phase 2 | Define archive/deactivate policy; add explicit endpoint and UI. Do not hard delete Houses with billing data |
| G7 | `roles.house_id` is nullable at DB level | App always writes `house_id` and rejects global roles, but schema allows null | Accidental global role can be created outside admin API | Phase 4 | Add NOT NULL check/migration after confirming no global roles exist (`SELECT count(*) FROM roles WHERE house_id IS NULL` = 0 locally) |
| G8 | Role usage check is not explicitly House-scoped | `AdminRoleController@destroy` uses `$role->users()->exists()` relying on House-specific role IDs | Low; role IDs are unique per House, but explicit constraint is safer | Phase 4 | Query `house_user` with explicit `house_id` + `role_id` before delete |
| G9 | Monolithic admin Houses page | One 1,487-line page covers Houses, Members, Roles, Permissions | Hard to maintain; roadmap wants separate member/role/permission phases and pages | Phases 2–5 | Split into focused pages/components without changing backend contracts where possible |
| G10 | No separate admin pages for members/roles/permissions | Only `/admin/houses` and `/admin/users` | Navigation and UX do not match the roadmap | Phases 3–5 | Add routes while keeping `/admin/houses` for House details |
| G11 | Direct permissions are allowed | `house_user` + `model_has_permissions` allow per-member direct permissions | By design; exceptions are harder to audit and can drift from roles | Phase 4/5 (review) | Keep as designed or restrict in UI; document intended standard |
| G12 | Legacy columns remain | `users.legacy_role` (still used for super_admin), `users.legacy_tenant_id` (unused), `tenants.data` (Stancl needs it) | Confusing data model; legacy_tenant_id may drift from real membership | Phase 6 | Do not drop `legacy_role` or `data` now. Plan safe removal of `legacy_tenant_id` only after verification |
| G13 | House deactivation does not automatically drop member sessions/access | House routes check active House on every request, so access fails closed | Low for HTTP routes; background jobs and session display may still reference inactive House | Phase 6 | Verify jobs and UI; clean session context for inactive House |
| G14 | No API resource/DTO layer | Controllers build payload arrays inline | Repeated payload code across house/member/role/permission endpoints | Later refactor | Extract only if duplication grows; avoid layering for its own sake |

### 3.1 Decisions that need confirmation before Phase 2

1. **Distributor:** add a real `distributors` table and link Houses to it, or treat Distributor as out of scope for now?
2. **Membership model:** keep `house_user` as membership + role, or add membership metadata (assigned_at, assigned_by) in a separate column/table?
3. **House deletion:** confirm "deactivate only" (recommended, protects billing history) or define an archive/delete policy.
4. **Direct permissions:** keep per-member direct permissions, or make access role-only?
5. **Permission catalog source:** should required permissions be seeded by an idempotent seeder and protected from deletion?

---

## 4. API architecture plan

### 4.1 Authorization planes

| Plane | Middleware | Who | Scope |
| --- | --- | --- | --- |
| Central admin | `auth:sanctum`, active, OTP, `EnsureSuperAdmin`, throttle | `legacy_role = super_admin` | All Houses, all users, global permission catalog |
| House member | `auth:sanctum`, active, OTP, `InitializeHouseTenancy` | User with `house_user` membership in active House | Active House only, via `can:<permission>` and House-scoped queries |
| Guest | none | — | 401 on protected routes |

### 4.2 Reuse strategy

- Keep existing `/api/admin/*` contracts for Houses, members, roles, permissions, users. They already enforce House scoping in validation and queries.
- Phase 2–5 frontend pages can call the same endpoints. No new API is required for splitting UI pages, except:
  - Phase 2: add House archive/deactivate endpoint and optional Distributor endpoints if approved.
  - Phase 3: add membership history/timestamps only if the membership decision needs it.
  - Phase 4: add explicit House-scoped role usage check (backend fix, same route).
  - Phase 5: add catalog sync endpoint or seeder, permission metadata fields if approved, and in-use info in list/delete responses.
  - Phase 6: add admin audit-log read endpoint if the UI must show access history.
- House-owned member routes keep `InitializeHouseTenancy`; no admin endpoint should trust a House ID from headers, query, or body except `PUT /api/house/context` and the explicit route-bound admin House.

### 4.3 Planned endpoint changes by phase

| Phase | Endpoint | Change |
| --- | --- | --- |
| 2 | `DELETE /api/admin/houses/{house}` or `POST /api/admin/houses/{house}/archive` | Add only after deletion policy is confirmed (recommend archive/deactivate, not hard delete) |
| 2 | Distributor routes (if approved) | CRUD under `/api/admin/distributors`, House link field |
| 3 | Existing member endpoints | Add pagination/filters if member lists grow; optional `assigned_at` |
| 4 | Existing role endpoints | Enforce House-scoped usage check; block deleting a role with explicit `house_id` predicate |
| 5 | Existing permission endpoints | Add in-use guard / usage details; optional metadata fields |
| 6 | `/api/admin/audit-logs` | Read access-management activity for Super Admin |

---

## 5. Migration strategy

### 5.1 Rules

- Never edit already-applied migrations. Add new forward migrations only.
- Make each migration additive and backward compatible. Deploy code that works before and after the migration.
- Backfill in chunked, idempotent steps (`chunkById`, `insertOrIgnore`) and keep data migrations separate from schema migrations when large.
- Keep SQLite test compatibility. Test both `php artisan migrate:fresh` and targeted migration tests.
- Keep `tenants` as the physical House table. Do not rename it to `houses`; Stancl and live FKs depend on it. `House` remains the API/model name.
- Never hard delete Houses that have billing history. Existing FKs use `ON DELETE CASCADE`; this is safe for tests but not for production retention. Prefer `is_active = false`.
- Do not drop `users.legacy_role`, `users.legacy_tenant_id`, or `tenants.data` in Phase 2–5. Plan removal only after full verification in Phase 6.

### 5.2 Migration plan by phase

| Phase | Migration | Notes |
| --- | --- | --- |
| 2 | Optional `create_distributors_table` + `add_distributor_id_to_tenants_table` | Only if confirmed. Nullable FK first, backfill, then decide NOT NULL. No cascade delete of Houses when a Distributor is removed (use restrict) |
| 3 | Optional membership metadata (`created_at`, `assigned_by` on `house_user`) or separate membership table | Only if confirmed. If adding columns to `house_user`, backfill timestamps and keep existing role rows |
| 4 | `roles.house_id` NOT NULL constraint; explicit House-scoped role usage check (code) | Verify no `house_id IS NULL` rows first. Keep Spatie `guard_name` `web` |
| 5 | Idempotent permission catalog seeder / data migration | Insert missing required permissions; do not rename or delete custom permissions. Cache clear after sync |
| 6 | `activity_logs` usage for access events; optional `legacy_tenant_id` cleanup | Audit logging needs no schema change; cleanup needs a verified backup plan |

### 5.3 Verification for each future migration

- Run `docker compose exec app php artisan migrate` on the local DB.
- Run `docker compose exec app php artisan migrate:fresh --seed` in tests or a scratch DB.
- Run full `docker compose exec app php artisan test`.
- Check live schema with `psql \d <table>` and confirm FKs and indexes.
- Keep rollback (`down()`) safe: reverse only what the migration added; never drop data that cannot be restored.

---

## 6. Authorization strategy

### 6.1 Central Super Admin

- `auth:sanctum` + active user + OTP not blocked + `EnsureSuperAdmin` + throttle.
- Only Super Admin can create/edit Houses, assign members, manage roles, manage global permissions, create/edit/delete non-super-admin users, and pass optional House + Role at user creation.
- Super Admin cannot be assigned as a House member and receives 403 on House context routes.
- `AdminUserController` excludes `super_admin` accounts from manage and list queries.
- Form Request `authorize()` re-checks `isSuperAdmin()` in addition to route middleware.

### 6.2 House Member

- Session-selected active House must be in the user's active `house_user` memberships.
- `InitializeHouseTenancy` initializes Stancl tenancy, sets Spatie team ID to the House ID, and restores context after the request.
- Authorization uses `can:<permission>` checks with House-scoped Spatie roles and direct permissions.
- Inactive user -> logout + 403. Inactive or unselected House -> 403/409. Missing membership -> 403.
- Never trust `X-Tenant`, query, or body House IDs for House access. Only `PUT /api/house/context` changes selection after membership validation.

### 6.3 Tenant isolation

- House-owned models extend `HouseOwnedModel` and fail closed without House context.
- `User` is scoped by `UserHouseScope` through `house_user`.
- Eloquent global scopes do not cover query builder/raw SQL: every admin and House query includes an explicit `house_id` predicate.
- Admin cross-House queries bypass global scopes only after `EnsureSuperAdmin` and Form Request authorization, and always scope role/permission lookups to the route House.

### 6.4 Access-management invariants

- House roles are private to one House: unique `(house_id, name, guard_name)`; same role names can exist in different Houses with different permissions.
- Member roles must come from the route House. Permissions must have `guard_name = web`.
- Every member keeps at least one role. Default `member` role cannot be renamed or deleted.
- A role with assigned members cannot be deleted (make this check explicitly House-scoped in Phase 4).
- Permissions are global; deleting a permission removes it from all roles and direct member permissions. Add a usage warning/guard in Phase 5.
- User create with House access is atomic: user + membership + role assignment in one DB transaction.
- Deleting a user cascades `house_user` and `model_has_permissions` rows via FK; the app cleans OTP and avatar files first.

### 6.5 Security and quality checks for later phases

- Add audit records for every access-management mutation.
- Add feature tests for every new guard (use existing tests as patterns).
- Keep rate limiting on admin and House mutation routes.
- Keep all responses free of internal tenant `data` and sensitive user fields.
- Run Pint on changed PHP files, backend tests, frontend lint/build, and Playwright for browser-reachable flows.

---

## 7. Phase 1 sign-off

- Baseline verified on 2027-01-02: Docker services running; API `http://localhost:8002`; live schema inspected; local DB has 1 House, 3 users, 6 roles, 7 permissions, 2 memberships.
- No schema, backend, or frontend code changed in Phase 1. No migration was applied.
- Last known full backend suite: 287 passed before this document.
- Wait for answers to section 3.1 decisions and for the Phase 2 task.
