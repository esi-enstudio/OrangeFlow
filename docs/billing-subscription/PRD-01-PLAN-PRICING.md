# PRD 01 — Plan & Pricing Management

Status: Implemented (backend + Super Admin UI + tests).

Related: [Master PRD](PRD-00-MASTER.md)

## 1. Objective

Give Super Admins a complete, auditable way to create and maintain subscription plans with multiple billing cycles, versioned pricing, dynamic features, and configurable limits; expose a safe public pricing API and a limited House Admin view of active plans.

## 2. Scope

### In scope

- Plan CRUD: create, list, show, update, activate/deactivate, archive (soft delete).
- Multiple billing cycles per plan: `monthly`, `quarterly`, `yearly`; each with price, absolute discount, final price, duration in days, and version.
- Shared feature catalog and per-plan feature assignment.
- Per-plan configurable limits as key/value pairs (integer or `null` for unlimited).
- Public pricing API exposing only purchasable plans with comparison-ready payloads.
- House Admin endpoint listing active, currently-priced plans for the active House, gated by `plans.view`.
- Audit logs for plan and feature mutations.
- Super Admin Next.js admin page `/admin/plans`.

### Out of scope (later phases)

- Subscriptions, orders, invoices, payments, refunds, coupons, taxes.
- Currency selection and multi-currency formatting.
- Active-subscription archive guard (requires subscription data from a later phase; Phase 01 already enforces the deactivate-before-archive rule).
- Plan editing of existing subscriptions (historical snapshot handling is guaranteed by price immutability + later snapshotting).

## 3. Data model

All migrations live in `backend/database/migrations/2027_01_01_*.php`.

### `plans`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto |
| `name` | varchar(255) | required |
| `slug` | varchar(255) unique | required, lowercase kebab-case |
| `description` | text nullable | optional |
| `display_order` | unsigned int default 0 | lower sorts first |
| `is_popular` | boolean default false | highlight flag |
| `is_active` | boolean default true | purchasable flag |
| `created_at`, `updated_at` | timestamps | |
| `deleted_at` | timestamp nullable | archive marker (`SoftDeletes`) |

Indexes: unique `slug`, index `(is_active, display_order)`.

Model: `App\Models\Plan` with `SoftDeletes`, relations `prices()`, `currentPrices()`, `features()`, `limits()`, and scope `purchasable()` = active + `whereHas` current price.

### `plan_prices`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto |
| `plan_id` | FK → `plans.id` cascade | |
| `billing_cycle` | varchar(20) | enum `monthly`, `quarterly`, `yearly` |
| `price` | decimal(12,2) | >= 0 |
| `discount` | decimal(12,2) default 0 | >= 0 and <= price |
| `duration_days` | unsigned int | 1–3650 |
| `version` | unsigned int default 1 | increments per `(plan, cycle)` on change |
| `is_current` | boolean default true | only current rows are exposed as active |
| `created_at`, `updated_at` | timestamps | |

Constraints/indexes: unique `(plan_id, billing_cycle, version)`, index `(plan_id, is_current)`.

Immutability (`App\Models\PlanPrice`):
- Casts: `billing_cycle` → `App\Enums\BillingCycle`, `price`/`discount` → `decimal:2`, `version`/`duration_days` → int, `is_current` → bool.
- `finalPrice()` computes `bcsub(price, discount, 2)`.
- `updating` guard throws `LogicException` when any of `plan_id`, `billing_cycle`, `price`, `discount`, `duration_days`, `version` is dirty; only `is_current` may change on an existing row.
- `deleting` guard throws `LogicException`; price history is never deleted.
- `plans` cascade delete would remove prices at DB level on hard delete, but application code never force-deletes plans.

### `features`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto |
| `name` | varchar(255) unique | required |
| `slug` | varchar(255) unique | required lowercase kebab-case |
| `description` | text nullable | |
| `sort_order` | unsigned int default 0 | |
| `is_active` | boolean default true | inactive features are omitted from public payloads |
| `created_at`, `updated_at` | timestamps | |

Index: `(is_active, sort_order)`.

### `feature_plan` (pivot)

| Column | Type | Rules |
| --- | --- | --- |
| `plan_id` | FK → `plans.id` cascade | |
| `feature_id` | FK → `features.id` cascade | |

Composite primary key `(plan_id, feature_id)`.

### `plan_limits`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto |
| `plan_id` | FK → `plans.id` cascade | |
| `key` | varchar(100) | lowercase `^[a-z][a-z0-9_]{0,99}$` |
| `value` | bigint nullable | `null` = unlimited, otherwise >= 0 |
| `created_at`, `updated_at` | timestamps | |

Unique `(plan_id, key)`. Example keys: `max_employees`, `max_users`, `storage_limit_mb`, plus any custom key.

### `activity_logs`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto |
| `user_id` | FK → `users.id` nullOnDelete | actor |
| `event` | varchar(100) indexed | e.g. `plan.created` |
| `auditable_type` | varchar(255) nullable | morph class |
| `auditable_id` | unsigned bigint nullable | |
| `old_values` | json nullable | snapshot before change |
| `new_values` | json nullable | snapshot after change |
| `ip_address` | varchar(45) nullable | request IP |
| `created_at`, `updated_at` | timestamps | |

Index: `(auditable_type, auditable_id)`.

## 4. State model & transitions

Plan states are derived from `is_active` + `deleted_at`:

| State | `is_active` | `deleted_at` | Public/House visible | Purchasable | Admin visible |
| --- | --- | --- | --- | --- | --- |
| Active (priced) | true | null | Yes | Yes | Yes |
| Active (unpriced) | true | null | No | No | Yes |
| Inactive | false | null | No | No | Yes |
| Archived | false | not null | No | No | No (excluded by SoftDeletes) |

Transitions:
- Create → Active by default (`is_active` optionally false).
- Active ↔ Inactive: `PATCH /api/admin/plans/{plan}` with `{ "is_active": bool }`.
- Inactive → Archived: `DELETE /api/admin/plans/{plan}` soft-deletes.
- Active → Archived: rejected with `422` validation error on `is_active` (`Deactivate the plan before archiving it.`).
- Archived plans are restored only via future explicit flow; no restore endpoint in Phase 01.
- Later phase extension: also reject archive when active subscriptions reference the plan.

## 5. Business rules

### 5.1 Pricing versioning

- Incoming prices on create/update are keyed by `billing_cycle`; duplicate cycles are rejected by validation.
- Update semantics:
  - Omitted billing cycles are left untouched (do not pass `prices` key to preserve all cycles; passing a `prices` array with some cycles deactivates current prices for cycles not included in the array).
  - For a supplied cycle: if `price`, `discount`, and `duration_days` match the current row, nothing changes (same row ID/version).
  - If changed: current row gets `is_current = false`, a new row is inserted with `version = max(version for plan+cycle) + 1`, `is_current = true`.
  - Existing rows are never deleted or have financial fields modified.
- `discount` is an absolute amount (same currency as `price`); `discount <= price` is enforced at validation and `final_price = price - discount` via bcmath.
- Missing `discount` defaults to `"0"`.
- Money inputs accepted as numeric strings/numbers with up to 2 decimals, normalized to 2 decimals before insert.
- Later subscription/order records must store `plan_prices.id` so future price changes cannot alter historical amounts.

### 5.2 Features

- Create via `POST /api/admin/features`; unique `name` and `slug`.
- `feature_ids` on plan create/update syncs the pivot. Only validated existing feature IDs are accepted.
- Omitting `feature_ids` leaves the current assignment unchanged; sending `[]` clears it.
- Public payload includes only `is_active = true` features, ordered by `sort_order`, then `name`.

### 5.3 Limits

- `limits` is a map of key → integer or `null`.
- Keys must match `^[a-z][a-z0-9_]{0,99}$`; values are non-negative integers or `null` (unlimited).
- Sending `limits` replaces the whole map: keys not present are removed; sending `{}` clears all limits. Omitting the key leaves limits unchanged.
- Admin payload orders limits by key; empty limits serializes as `{}`.
- Validation rejects invalid keys and non-integer/negative values.

### 5.4 Public purchasable filter

- `GET /api/plans` and `GET /api/plans/{slug}` return only plans with `is_active = true`, not archived, and at least one `is_current` price.
- Public payload omits `is_active`, price `version`, and timestamps; includes `is_popular`, `display_order`, current prices with `final_price`, active features, limits map. Suitable for comparison tables.
- Inactive, archived, and unpriced plans return `404` on detail endpoint and are absent from list.
- Public plan detail lookup is by slug route binding (`{plan:slug}`); archived plans are not resolved due to `SoftDeletes`.

### 5.5 House Admin view

- `GET /api/house/plans` is behind `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `InitializeHouseTenancy`, `can:plans.view`, throttle `60/min`.
- Returns the same public-style array `{ "plans": [...] }` filtered to active, currently-priced, non-archived plans.
- Super Admin cannot call House endpoints (`InitializeHouseTenancy` rejects them); House users without `plans.view` get `403`; guests get `401`.

## 6. API contracts

Base URL: `http://localhost:8002/api`. JSON responses; errors use Laravel standard `{ "message": "...", "errors": { ... } }` for `422`.

### 6.1 Admin endpoints (Super Admin only)

Middleware: `/api/admin/*` already applies `auth:sanctum`, active user/OTP checks, `EnsureSuperAdmin`, plus route throttles below.

| Method | Path | Throttle | Purpose |
| --- | --- | --- | --- |
| GET | `/api/admin/plans` | default admin | List all non-archived plans sorted by `display_order`, `name` |
| POST | `/api/admin/plans` | `admin-plans` 30/min | Create plan |
| GET | `/api/admin/plans/{plan}` | default admin | Show plan (route by numeric ID) |
| PATCH | `/api/admin/plans/{plan}` | `admin-plans` 30/min | Update plan (partial) |
| DELETE | `/api/admin/plans/{plan}` | `admin-plans` 30/min | Archive plan (soft delete) → `204` |
| GET | `/api/admin/features` | default admin | List feature catalog sorted by `sort_order`, `name` |
| POST | `/api/admin/features` | `admin-features` 30/min | Create feature |

Plan create/update request fields:

| Field | Rules |
| --- | --- |
| `name` | required on create; string max 255; trimmed |
| `slug` | required on create; lowercase kebab regex `^[a-z0-9]+(?:-[a-z0-9]+)*$`; max 255; unique among plans (ignoring self on update) |
| `description` | sometimes nullable string max 5000; blank trimmed to null |
| `display_order` | sometimes integer 0–65535 |
| `is_popular` | sometimes boolean |
| `is_active` | sometimes boolean |
| `prices` | sometimes list max 3 |
| `prices.*.billing_cycle` | required enum `monthly|quarterly|yearly`, distinct within request |
| `prices.*.price` | required numeric, 0–2 decimals, min 0, max 9999999999.99 |
| `prices.*.discount` | sometimes numeric, 0–2 decimals, min 0, max 9999999999.99, <= price (after-hook bcmath compare) |
| `prices.*.duration_days` | required integer 1–3650 |
| `feature_ids` | sometimes list of distinct integers existing in `features.id` |
| `limits` | sometimes array max 50 keys; keys match lowercase pattern; each value nullable integer 0–999999999999 |

Admin plan payload:

```json
{
  "plan": {
    "id": 1,
    "name": "Professional Plan",
    "slug": "professional-plan",
    "description": "For growing houses",
    "display_order": 3,
    "is_popular": true,
    "is_active": true,
    "prices": [
      {
        "id": 10,
        "billing_cycle": "monthly",
        "price": "2000.00",
        "discount": "200.00",
        "final_price": "1800.00",
        "duration_days": 30,
        "version": 1
      }
    ],
    "features": [
      { "id": 5, "name": "Reports", "slug": "reports", "description": "Access operational reports.", "sort_order": 5, "is_active": true }
    ],
    "limits": { "max_employees": 200, "max_users": 50 },
    "created_at": "2027-01-01T05:00:00+00:00",
    "updated_at": "2027-01-01T05:00:00+00:00"
  }
}
```

Archive failure (`422`):

```json
{ "message": "Deactivate the plan before archiving it.", "errors": { "is_active": ["Deactivate the plan before archiving it."] } }
```

### 6.2 Public endpoints

| Method | Path | Throttle | Purpose |
| --- | --- | --- | --- |
| GET | `/api/plans` | `plans` 120/min | List purchasable plans (sorted `display_order`, `id`) |
| GET | `/api/plans/{plan:slug}` | `plans` 120/min | Show one purchasable plan by slug, else `404` |

Public payload (same shape for list items and show):

```json
{
  "plans": [
    {
      "id": 2,
      "name": "Professional Plan",
      "slug": "professional-plan",
      "description": "For growing houses",
      "display_order": 3,
      "is_popular": true,
      "prices": [
        { "id": 10, "billing_cycle": "monthly", "price": "2000.00", "discount": "200.00", "final_price": "1800.00", "duration_days": 30 }
      ],
      "features": [
        { "id": 5, "name": "Reports", "slug": "reports", "description": "Access operational reports." }
      ],
      "limits": { "max_employees": 200, "max_users": 50 }
    }
  ]
}
```

`GET /api/plans/{slug}` returns `{ "plan": { ...same shape... } }`.

### 6.3 House endpoint

| Method | Path | Middleware | Purpose |
| --- | --- | --- | --- |
| GET | `/api/house/plans` | `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `InitializeHouseTenancy`, `can:plans.view`, `throttle:60,1,house-plans` | Active purchasable plans in current House context |

Response: same public `{ "plans": [...] }` shape.

## 7. Authorization & permission setup

- Super Admin: `legacy_role = 'super_admin'` (existing central admin account). Enforced by `EnsureSuperAdmin` on `/api/admin/*`, `PlanPolicy` (`viewAny/view/create/update/delete`), and Form Request `authorize()`.
- `PlanPolicy::restore`/`forceDelete` return `false`.
- `store` feature request authorizes `isSuperAdmin()`.
- House Admin: assign Spatie permission `plans.view` to a House role (or directly to a member) through the existing Houses admin UI/API, then the member can load `/api/house/plans` in that House.
- No client-side-only protection: `/admin/plans` redirects non-super-admins to `/dashboard`, and all data APIs enforce server-side checks.
- CSRF: all mutations from the frontend use `csrfToken()` + `X-XSRF-TOKEN` header with `credentials: "include"`.

## 8. Audit logging

| Event | Subject | `old_values` | `new_values` |
| --- | --- | --- | --- |
| `plan.created` | Plan | `[]` (stored null) | plan snapshot (name, slug, description, display_order, is_popular, is_active, prices, feature slugs, limits) |
| `plan.updated` | Plan | snapshot before | snapshot after |
| `plan.archived` | Plan | snapshot before | `[]` (stored null) |
| `feature.created` | Feature | `[]` | feature snapshot |

Snapshots are taken inside the same DB transaction as the mutation; actor is the authenticated user and `ip_address` is the request IP.

## 9. Seed data

`Database\Seeders\FeatureSeeder` idempotently seeds 6 feature catalog entries and is called from `DatabaseSeeder`:

1. Employee Management (`employee-management`)
2. Inventory Management (`inventory-management`)
3. Commission Management (`commission-management`)
4. OTP Monitor (`otp-monitor`)
5. Reports (`reports`)
6. Live Location (`live-location`)

## 10. Frontend (Super Admin)

- Route: `/admin/plans` (`frontend/src/app/admin/plans/page.tsx`).
- Navigation: "Plans" item under Administration in `WorkspaceLayout`, visible only when `user.role === "super_admin"` (same filtering as Users/Houses).
- API client: `frontend/src/lib/plan-management.ts` (typed payload parsers, `getAdminPlans`, `savePlan`, `archivePlan`, `getAdminFeatures`, `createFeature`).
- Form/validation helpers: `frontend/src/lib/validation/plan-schemas.ts` (`validatePlanDraft`, `buildPlanInput`, `draftFromPlan`, slugify).
- Capabilities:
  - Plan list with active/inactive/popular badges, price summaries (with final price and version), feature badges, and limits.
  - Create/edit form with name, auto-generated slug (editable), description, display order, popular/active toggles, per-cycle pricing rows (monthly/quarterly/yearly with enable toggle, price, discount, duration days, live final price preview), feature checkboxes, built-in limits (`max_employees`, `max_users`, `storage_limit_mb`) and custom limit rows.
  - Activate/Deactivate button; Archive button disabled while active, two-step confirm for inactive plans.
  - Feature catalog card to add new features (`name`, `slug`, `sort_order`, `description`).
  - Client validation mirrors server rules; server `422` field errors are mapped back to fields (including price cycle indexes).

## 11. Edge cases handled

- Duplicate slug on create/update → `422` on `slug`; same plan may keep its own slug.
- Invalid or duplicate billing cycle → `422` on `prices.*.billing_cycle`.
- Discount greater than price → `422` on `prices.*.discount` via bcmath comparison.
- Discount/price > 2 decimal places → `422` (`decimal:0,2`).
- Duplicate feature IDs or unknown feature ID → `422`.
- Negative/non-integer limit, or invalid limit key → `422`.
- Plan with no prices is creatable/editable in admin but hidden everywhere public/house.
- Archived plan cannot be shown/fetched by admin `GET /api/admin/plans/{id}` (`404` due to soft delete) and is excluded from admin list.
- Update with identical price values creates no new version (no duplicate history row).
- Update with `prices: []` deactivates all current price rows (plan becomes unpurchasable until priced again).
- Updating only metadata leaves prices/features/limits untouched.
- Empty limits map serializes as `{}` in JSON, not `[]`.
- Numeric limits arriving as numeric strings (e.g. form input `"10"`) coerce to integers.
- Attempting to mutate/delete a `PlanPrice` model row directly throws `LogicException`.

## 12. Test coverage (implemented)

`backend/tests/Feature/PlanManagementTest.php`:
- Super Admin can create plan with prices, discount, final price, features, limits; DB + audit rows verified.
- Validation of required fields, types, slug regex, unknown cycle, money precision, discount > price, duplicate cycles, unknown feature IDs, invalid limit keys/values, numeric string coercion.
- Slug uniqueness on create and update; own slug allowed.
- Updating plan preserves immutable price history: identical price keeps row/version; changed price deactivates old row and inserts `version + 1`; original row values unchanged; direct mutation throws `LogicException`.
- Update replaces current billing cycles, feature assignment, and limits (omitted cycles deactivated, custom limits removed, audit `plan.updated`).
- Archive requires deactivation first (`422`), then soft-deletes, hides from admin list/show, writes `plan.archived`.
- Admin plan/feature endpoints restricted to Super Admin (`401` guest, `403` member).
- Feature catalog unique name/slug validation, listing, idempotent `FeatureSeeder`.

`backend/tests/Feature/PlanPricingApiTest.php`:
- Public API returns only active, currently-priced, non-archived plans; sorted by display order; excludes inactive features; omits internal fields; detail by slug; inactive/unpriced detail `404`.
- House member with `plans.view` sees active plans via `/api/house/plans`; member without permission gets `403`; house admin still `403` on admin endpoints.
- House endpoint requires auth + active House context; guest `401`; unassigned member and Super Admin `403`.

## 13. Manual / follow-up notes

- Run `docker compose exec app php artisan migrate` and `docker compose exec app php artisan db:seed --class=FeatureSeeder` in environments needing seeded features.
- To let a House Admin view plans, create permission `plans.view` in the Houses admin UI and attach it to a House role or member in that House.
- Phase 06 must add the archive guard for plans with active subscriptions and extend tests; do not weaken `PlanPrice` immutability.
