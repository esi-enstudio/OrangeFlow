# House Management and Dynamic RBAC Design

## Intent

Build the next administration layer on the existing House tenancy foundation: persist House business details, manage Houses and member assignments, and replace fixed application roles with database-backed Spatie roles and permissions. The goal is to let administrators safely administer access per House while retaining a central super-admin boundary.

## Goals

- Extend the existing `tenants` table used by `App\Models\House`; do not create a second House table.
- Add the House attributes `cluster`, `region`, `wh_region`, `code`, `name`, `district`, `email`, `address`, `lifting_date`, `latitude`, `longitude`, `bts_id`, and `is_active`.
- Install Spatie Laravel Permission and use House/tenant-aware Teams for dynamic roles and permissions.
- Support multiple roles per user and direct permissions through the package.
- Allow one user to belong to multiple Houses, with one or more House-scoped role assignments per membership.
- Use a `house_user` pivot for Spatie's `model_has_roles` table, with `user_id`, `house_id`, `role_id`, and Spatie's required `model_type`.
- Apply automatic House global scopes through `HouseOwnedModel` to House-owned Eloquent models so developers do not repeat `where('house_id', ...)`.
- Preserve the central `super_admin` boundary and existing OTP-lockout behavior.
- Provide super-admin-controlled House management, member assignment, House selection, and role/permission management.
- Keep all tenant assignment and authorization decisions server-side.

## Non-goals

- Inviting users.
- Distributor/cluster administration or downstream business modules.
- Replacing Sanctum authentication or the current OTP flow.
- Letting normal House members create or edit permission definitions unless granted an explicit permission.

## Constraints and security

- `App\Models\House` remains the stancl Tenant model backed by the `tenants` table; use its existing string UUID key and package behavior.
- House codes are unique. `name` and `code` are required; `is_active` defaults to true. Remaining business fields are nullable unless validation requires otherwise.
- Use appropriate date, boolean, decimal-coordinate, and string storage types, and keep SQLite test migrations compatible.
- Only super-admins may create/edit Houses or assign users to Houses. Ordinary users cannot set House membership, role, or permission through profile input.
- The active House comes from the authenticated session and must be validated against that user's `house_user` memberships and House active status on every House request. Ignore `X-Tenant` and arbitrary body/query House IDs except in the explicit House-selection endpoint, which verifies membership before updating the session.
- A user with no House membership is denied; a user with multiple memberships must select an active House. A single membership may be selected automatically.
- An inactive House must fail closed for House-specific access.
- House-specific roles and permissions are team-scoped to the current House. The central `super_admin` remains globally privileged and cannot enter House-specific routes implicitly.
- Reuse Spatie Teams' model-role pivot as `house_user`; configure its model morph key as `user_id`, team key as `house_id`, and table name as `house_user`. Do not create duplicate role-assignment pivots.
- Spatie v8 requires that the User model/database not define a `role` field, so preserve existing values under `legacy_role`; keep the central `super_admin` marker explicit and use House-scoped Spatie roles for members.
- Migrate existing `users.tenant_id` memberships to `house_user` and retain the old value as `legacy_tenant_id` for safe transition; application authorization must use only `house_user`.
- Future House-owned Eloquent models extend `App\Models\HouseOwnedModel`, which uses `BelongsToHouse` to scope reads and writes to the initialized House and rejects creates without House context or with a mismatched `house_id`. Apply a relationship-based scope to `User` through `house_user`. Privileged central administration must explicitly bypass a model scope only after authorization.
- Eloquent global scopes do not cover `DB::table`, the query builder, or raw SQL. Those queries and tenant-aware validation must include an explicit, parameterized `house_id` predicate.
- Do not modify unrelated worktree changes or commit/push unless explicitly asked.

## Approaches

1. **Use Spatie Teams directly as `house_user` (selected).** Configure the package's model-role pivot table and column names to the requested `user_id`, `house_id`, `role_id` shape (plus required `model_type`), avoiding duplicate membership/role data while supporting multiple Houses and roles.
2. **Create a separate custom `house_user` table plus Spatie's default role pivot.** This duplicates the same House-role assignment and risks them becoming inconsistent.
3. **Keep one `users.tenant_id` per user.** This cannot support the requested multi-House pivot and role-per-House assignment.

## Implementation calls

- Use the session's selected House, validated through `house_user`, as the source for stancl tenant initialization and Spatie's team context; restore both contexts after each request.
- Use Spatie's model-role pivot table name `house_user`, `user_id` morph key, and `house_id` team key; change generated team columns to string UUIDs.
- Use `legacy_role` only as the preserved central super-admin marker; ordinary roles are House-scoped Spatie roles, with a default `member` role on assignment.
- Provide authenticated House list/select endpoints and a reusable `TenantSwitcher`; never let a request header alone switch context.
- Provide super-admin-protected APIs and a small admin UI to manage Houses, assign existing users to multiple Houses, and manage each House's roles and permission assignments.
- Use `HouseOwnedModel` / `BelongsToHouse` for future direct-`house_id` entities, and relationship-based scoping for User queries. House-owned models fail closed without initialized tenancy; authorized central admin queries must explicitly remove the global scope.
- Raw/query-builder access is outside Eloquent global scopes and must always add an explicit `house_id` predicate.
- Store coordinates as fixed precision decimal values and `lifting_date` as a date. Exact decimal precision and validation limits should follow the focused implementation plan.
