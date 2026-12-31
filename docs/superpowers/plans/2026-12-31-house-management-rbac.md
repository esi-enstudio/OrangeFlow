# House Management and Dynamic RBAC Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let super-admins manage distribution Houses and members, while House-local roles, permissions, and data access are enforced through validated House membership.

**Architecture:** Extend stancl's existing `tenants` table and use Spatie Teams with its `model_has_roles` pivot configured as `house_user` (`user_id`, `house_id`, `role_id`, and required `model_type`). The authenticated session selects a House only after membership validation; a shared Eloquent base model and a User-specific scope isolate House data automatically.

**Tech Stack:** Laravel 13.50.0 (installed), PHP 8.5, stancl/tenancy 3.10.1, Spatie Laravel Permission 8.x, PostgreSQL 17, SQLite in-memory tests, Next.js 16.5.3, React 19, TypeScript.

**Spec:** `docs/superpowers/specs/2026-12-31-house-management-rbac-design.md`

## Global Constraints

- Extend the existing `tenants` table; do not create a second House table.
- House `code` and `name` are required; `code` is unique; `is_active` defaults to true; other supplied business fields are nullable.
- Configure Spatie Teams with `house_id` as a string UUID team key and `house_user` as its `model_has_roles` table; `user_id` is the morph key and `model_type` is required.
- Preserve existing accounts and OTP data; backfill `users.tenant_id` into `house_user`, then rename it to `legacy_tenant_id` when Task 2 switches User off Stancl's old one-House trait. Preserve `users.role` as `legacy_role`.
- Active House context comes only from the authenticated session after membership validation; headers and arbitrary House IDs cannot select a House.
- Multiple House memberships are allowed. A sole membership may be selected automatically; multiple memberships require an explicit selection.
- House access fails closed for non-members and inactive Houses.
- `HouseOwnedModel` / `BelongsToHouse` scopes future House-owned Eloquent models and fails closed when no House is active; authorized central queries must explicitly bypass the scope. Low-level/raw queries must still include an explicit House predicate.
- Do not commit or push unless explicitly asked.

## Review Focus

- A non-member cannot select or initialize another House — test in Task 2.
- A House-owned model query/create is scoped to the active House, fails closed without active context, and cannot override `house_id` — test in Task 2.
- Existing `tenant_id` memberships are preserved exactly once in `house_user` during migration — test in Task 1.
- Same-named roles in different Houses cannot share permissions — test in Task 3.
- Inactive Houses, invalid House selections, and non-super-admin administration requests fail closed — cover in Tasks 2, 4, and 5.

---

### Task 1: Configure Spatie Teams and create the `house_user` role pivot

**Files:**
- Modify: `backend/composer.json`
- Modify: `backend/composer.lock`
- Create: `backend/config/permission.php`
- Create: `backend/database/migrations/*create_permission_tables.php`
- Create: `backend/database/migrations/*backfill_house_user_memberships.php`
- Test: `backend/tests/Feature/HouseTenancyTest.php`

**Interfaces:**
- Produces: Spatie v8 Teams configuration with `team_foreign_key=house_id`, `model_morph_key=user_id`, `model_has_roles` table `house_user`, `web` guard, and `House::class` as team model.
- Produces: `house_user` columns `user_id`, `house_id`, `role_id`, and `model_type`; `house_id` is a string UUID referencing `tenants.id`, and `user_id` references `users.id`.
- Produces: existing `users.tenant_id` memberships backfilled into `house_user` with a House-scoped role; the legacy column remains named `tenant_id` until Task 2 removes the old one-House User trait.

- [ ] **Step 1: Write the backfill migration test**

Test migration of existing user/House assignments into one `house_user` row with its House-scoped role and ensure running the migration does not duplicate assignments.

- [ ] **Step 2: Run the focused test to verify the missing schema**

Run: `docker compose exec app php artisan test --filter=HouseTenancyTest`

Expected: new pivot/backfill assertions fail because Spatie and `house_user` are not configured.

- [ ] **Step 3: Install and configure Spatie v8**

Run Composer inside `app`; publish the package config/migration. Configure Teams, guard, House team model, table names, and the `user_id` morph key. Edit generated migration team columns to strings for House UUIDs; configure `house_user` as the role model pivot and include Spatie's `model_type`.

- [ ] **Step 4: Implement additive membership backfill**

Create House-scoped roles needed by legacy memberships and copy each current `users.tenant_id` assignment into `house_user` idempotently. Preserve the old column name until Task 2 replaces `BelongsToTenant`, so existing request behavior remains valid between tasks.

- [ ] **Step 5: Run tenancy and migration tests**

Run: `docker compose exec app php artisan test --filter='HouseTenancyTest|HouseMembershipMigrationTest'`

Expected: existing and new membership migration tests PASS, with no loss of legacy assignment values.

### Task 2: Validate active House context and add automatic global scopes

**Files:**
- Create: `backend/app/Models/HouseOwnedModel.php`
- Create: `backend/app/Models/Scopes/HouseScope.php`
- Create: `backend/app/Models/Scopes/UserHouseScope.php`
- Create: `backend/app/Models/Concerns/BelongsToHouse.php`
- Create: `backend/database/migrations/*rename_tenant_id_to_legacy_tenant_id.php`
- Create: `backend/database/migrations/*add_house_active_status.php`
- Modify: `backend/app/Models/User.php`
- Modify: `backend/app/Models/House.php`
- Modify: `backend/app/Http/Middleware/InitializeHouseTenancy.php`
- Modify: `backend/routes/api.php`
- Create: `backend/app/Http/Controllers/HouseContextController.php`
- Create: `backend/app/Http/Requests/SelectHouseContextRequest.php`
- Test: `backend/tests/Feature/HouseTenancyTest.php`
- Test: `backend/tests/Fixtures/HouseScopedRecord.php`

**Interfaces:**
- Consumes: Task 1 `User::teams()` relationship, `house_user` membership pivot, and `House` team model.
- Produces: `GET /api/house/context` returns the active House and authorized House list; `PUT /api/house/context` accepts `{ "house_id": "..." }` only when the authenticated user belongs to an active House, then stores it in the session.
- Produces: House middleware initializes tenancy and Spatie team context from the validated session selection; it restores prior tenancy/team state in `finally`.
- Produces: `HouseOwnedModel` applies `BelongsToHouse` global scope, returns no rows and rejects creates without House context, and assigns the active `house_id` on create; User queries are restricted to current House members while House tenancy is initialized.

- [ ] **Step 1: Write House-selection and global-scope tests**

Cover automatic selection for a sole House, explicit switching between two memberships, rejection of a non-member/inactive House, no access when membership is absent, model query isolation, and create-time `house_id` assignment.

- [ ] **Step 2: Run focused tests and verify expected failures**

Run: `docker compose exec app php artisan test --filter=HouseTenancyTest`

Expected: the new cases fail because House context still reads `users.tenant_id` and the global scopes do not exist.

- [ ] **Step 3: Implement the reusable direct-FK scope**

Implement `HouseScope` to constrain `house_id` while tenancy is initialized and return no rows otherwise; reject creates without active tenancy or with a mismatched `house_id`. Make `HouseOwnedModel` the documented base for future House-owned models.

- [ ] **Step 4: Implement membership-aware User scoping and context selection**

Add `UserHouseScope` using the `teams()` relation. Resolve a sole membership automatically; otherwise require `session('active_house_id')` to match an active House returned by the authenticated user's membership relation. Ignore client-supplied tenant headers.

- [ ] **Step 5: Initialize and restore both tenancy contexts**

Add the initial `is_active` House column (default true) so the new context can reject inactive Houses immediately. Update `InitializeHouseTenancy` to use the selected membership, set Stancl's tenant and Spatie's team ID, and restore prior states/loaded relations in `finally`. Replace `BelongsToTenant` on User with the membership scope; after that code no longer reads `tenant_id`, rename it to `legacy_tenant_id` in an additive migration. Register House context GET/PUT routes with existing authentication and OTP protections.

- [ ] **Step 6: Run House context and scope tests**

Run: `docker compose exec app php artisan test --filter=HouseTenancyTest`

Expected: all membership, context, inactive-House, and model-scope tests PASS.

### Task 3: Migrate legacy roles and preserve super-admin behavior

**Files:**
- Modify: `backend/app/Models/User.php`
- Modify: `backend/app/Http/Middleware/EnsureSuperAdmin.php`
- Modify: `backend/app/Http/Requests/UpdateProjectLogoRequest.php`
- Modify: `backend/app/Console/Commands/CreateSuperAdmin.php`
- Modify: `backend/app/Services/LoginOtpService.php`
- Modify: `backend/app/Http/Controllers/OtpBlockedAccountController.php`
- Modify: `backend/app/Http/Controllers/ProfileController.php`
- Modify: `backend/app/Providers/AppServiceProvider.php`
- Create: `backend/database/migrations/*preserve_legacy_user_roles.php`
- Test: `backend/tests/Feature/SuperAdminAuthTest.php`
- Test: `backend/tests/Feature/LoginOtpApiTest.php`
- Test: `backend/tests/Feature/OtpBlockedAccountAdminTest.php`
- Modify: `frontend/src/lib/auth.ts`
- Modify: `frontend/src/components/workspace-layout.tsx`
- Modify: `frontend/src/app/profile/page.tsx`

**Interfaces:**
- Consumes: Task 1 House-scoped role records and Task 2 current-team context.
- Produces: `User::isSuperAdmin(): bool`; User uses Spatie `HasRoles`; old scalar role is retained as `legacy_role`; auth response keeps a compatibility `role` string and exposes House-scoped `roles`. The central super-admin remains a `legacy_role` marker rather than an unassigned Spatie team role.

- [x] **Step 1: Write compatibility tests**

Cover preserved legacy role values, package roles for existing House members, command-created super-admin access, super-admin OTP exemptions, blocked-account filtering, and denial of super-admin House-context initialization.

- [x] **Step 2: Run focused tests and verify expected failures**

Run: `docker compose exec app php artisan test --filter='SuperAdminAuthTest|LoginOtpApiTest|OtpBlockedAccountAdminTest'`

Expected: package-role and migration assertions fail before implementation.

- [x] **Step 3: Implement role preservation and authorization**

Add `HasRoles`; migrate `users.role` to `legacy_role`; use `legacy_role` only for the central super-admin marker and use Spatie House roles for ordinary authorization. Do not create/assign a global `super_admin` Spatie role: team assignments require a House ID, while central admins have no House. Register a `Gate::before` super-admin rule and update the initial-admin command and OTP/admin checks without changing OTP security behavior.

- [x] **Step 4: Update auth payload compatibility**

Keep the existing frontend `role` display contract while returning the active House's role names in `roles`; update frontend parsing/display to tolerate zero or multiple roles.

- [x] **Step 5: Run focused authorization tests**

Run: `docker compose exec app php artisan test --filter='SuperAdminAuthTest|LoginOtpApiTest|OtpBlockedAccountAdminTest'`

Expected: all selected tests PASS with existing super-admin and OTP behavior preserved.

### Task 4: Add House details and protected House administration APIs

**Files:**
- Modify: `backend/app/Models/House.php`
- Create: `backend/database/migrations/*add_house_details_to_tenants_table.php`
- Create: `backend/app/Http/Requests/StoreHouseRequest.php`
- Create: `backend/app/Http/Requests/UpdateHouseRequest.php`
- Create: `backend/app/Http/Controllers/AdminHouseController.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/HouseManagementTest.php`

**Interfaces:**
- Produces: House fields `cluster`, `region`, `wh_region`, `code`, `name`, `district`, `email`, `address`, `lifting_date`, `latitude`, `longitude`, `bts_id`, and `is_active`; coordinates are `decimal(10,7)`, `lifting_date` is a date, and `is_active` defaults true.
- Produces: super-admin-only `GET/POST /api/admin/houses`, `GET/PATCH /api/admin/houses/{house}`; JSON responses expose only approved House fields and timestamps.

- [x] **Step 1: Write House API tests**

Cover list/create/show/update, duplicate code validation, optional field validation, inactive House behavior, and non-super-admin denial.

- [x] **Step 2: Run House tests to verify expected failures**

Run: `docker compose exec app php artisan test --filter=HouseManagementTest`

Expected: House metadata and admin routes do not yet exist.

- [x] **Step 3: Implement House metadata, validation, and endpoints**

Use an additive SQLite-compatible migration and Stancl custom columns. Protect admin routes with existing auth, OTP, and super-admin middleware. Keep `is_active=true` for new Houses and validate coordinates against latitude/longitude ranges.

- [x] **Step 4: Run House API tests**

Run: `docker compose exec app php artisan test --filter=HouseManagementTest`

Expected: all House CRUD and authorization cases PASS.

### Task 5: Add multi-House member and House-scoped role/permission APIs

**Files:**
- Create: `backend/app/Http/Requests/AssignHouseMemberRequest.php`
- Create: `backend/app/Http/Requests/StoreRoleRequest.php`
- Create: `backend/app/Http/Requests/SyncRolePermissionsRequest.php`
- Create: `backend/app/Http/Requests/SyncMemberAccessRequest.php`
- Create: `backend/app/Http/Controllers/AdminHouseMemberController.php`
- Create: `backend/app/Http/Controllers/AdminRoleController.php`
- Create: `backend/app/Http/Controllers/AdminPermissionController.php`
- Modify: `backend/app/Models/House.php`
- Modify: `backend/app/Models/User.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/HouseManagementTest.php`
- Test: `backend/tests/Feature/HouseRolePermissionTest.php`

**Interfaces:**
- Produces: `GET /api/admin/houses/{house}/members`, `PUT/DELETE /api/admin/houses/{house}/members/{user}` for House membership; membership assignment grants the House's default `member` role and removal affects only that House.
- Produces: super-admin-only permission catalog CRUD and House-scoped role CRUD/synchronization; multiple House roles and direct permissions are supported; global/super-admin roles cannot be assigned through House APIs.

- [ ] **Step 1: Write member and RBAC tests**

Cover adding one user to multiple Houses, House-local role assignment/removal, arbitrary ID rejection, non-super-admin denial, same-named role isolation across Houses, invalid/foreign permission IDs, multiple role assignment, and direct permissions.

- [ ] **Step 2: Run focused tests and verify expected failures**

Run: `docker compose exec app php artisan test --filter='HouseManagementTest|HouseRolePermissionTest'`

Expected: member and RBAC routes are missing.

- [ ] **Step 3: Implement membership APIs**

Derive the House only from the authorized route binding. Add/remove the `house_user` rows for the selected user and House; do not overwrite memberships in other Houses or delete the user account.

- [ ] **Step 4: Implement House role and global permission APIs**

Scope every role operation to the route House's team ID; validate permission IDs against the permission catalog; synchronize access only through Spatie APIs and clear the permission cache after catalog changes.

- [ ] **Step 5: Run member and RBAC tests**

Run: `docker compose exec app php artisan test --filter='HouseManagementTest|HouseRolePermissionTest'`

Expected: multi-House membership, role isolation, and authorization tests PASS.

### Task 6: Build House selection and super-admin management UI

**Files:**
- Modify: `frontend/src/components/ui/tenant-switcher.tsx`
- Modify: `frontend/src/components/workspace-layout.tsx`
- Create: `frontend/src/app/admin/houses/page.tsx`
- Create: `frontend/src/lib/house-management.ts`
- Test: `frontend/` existing lint/build commands

**Interfaces:**
- Consumes: Task 2 House context endpoints and Tasks 4–5 admin APIs.
- Produces: reusable House switcher that lists only authorized Houses and submits selection to the validated API; super-admin sidebar link and page for House metadata, memberships, roles, and permissions.

- [ ] **Step 1: Implement typed House context and admin API helpers**

Follow existing API URL, credential, CSRF, and error handling conventions; type the active House and House list.

- [ ] **Step 2: Connect the existing TenantSwitcher**

Load authorized House choices, submit selection to the server, refresh the workspace after success, and display pending/error states. Do not switch House by changing local state only.

- [ ] **Step 3: Build the super-admin House management page**

Use existing UI primitives, orange/zinc styling, 13px base typography, controlled forms, and explicit loading/empty/validation/error states. Display multiple memberships and roles without assuming a one-House user.

- [ ] **Step 4: Run frontend checks**

Run from `frontend/`: `npm run lint && npm run build`

Expected: lint and production build PASS.

### Task 7: Document scoping rules and verify integrated migrations

**Files:**
- Modify: `backend/AGENTS.md` or the directly relevant House architecture document in `docs/`
- Modify: `docs/superpowers/specs/2026-12-31-house-management-rbac-design.md`
- Test: backend full suite and Pint

**Interfaces:**
- Consumes: all previous task deliverables.
- Produces: developer guidance requiring House-owned Eloquent models to extend `HouseOwnedModel` and requiring explicit House predicates for raw/low-level queries; applied additive development migrations.

- [ ] **Step 1: Document the global-scope contract**

State which model base to extend, how active House context is established, and that query builder/raw SQL are not covered by Eloquent global scopes.

- [ ] **Step 2: Run additive development migrations**

Run: `docker compose exec app php artisan migrate`

Expected: migrations apply without dropping legacy account, House assignment, or OTP data.

- [ ] **Step 3: Run backend tests and Pint**

Run: `docker compose exec app php artisan test`

Run on host: `php backend/vendor/bin/pint --dirty --format agent`

Expected: backend suite and Pint PASS.

- [ ] **Step 4: Run frontend checks and inspect changed files**

Run from `frontend/`: `npm run lint && npm run build`

Run: `git diff --check`

Expected: all checks pass, and only requested House tenancy/RBAC changes are present.
