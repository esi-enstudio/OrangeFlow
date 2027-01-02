# PRD 02 — Plan Selection & Checkout

Status: Implemented (backend APIs + House Admin pricing/checkout pages + tests).

Related: [Master PRD](PRD-00-MASTER.md) · [PRD 01 — Plan & Pricing Management](PRD-01-PLAN-PRICING.md) · [PRD 03 — Subscription Order Management](PRD-03-SUBSCRIPTION-ORDER-MANAGEMENT.md)

> Updated by PRD 03: the `pending` order status is now `pending_payment`, orders store `expires_at`, and pending-order cancellation/expiry/order-history APIs live in Phase 03. Amounts, snapshots, and checkout pricing rules in this document remain unchanged.

## 1. Objective

Give an authenticated House Admin a professional plan-selection and checkout flow for their active House:

- Compare currently purchasable plans, billing cycles, features, limits, and discounts.
- Apply coupons with server-validated rules and discount limits.
- View a server-calculated checkout summary.
- Confirm checkout to create a `pending` Subscription Order with a unique order number and immutable plan/pricing snapshot.

All prices, discounts, and totals are calculated on the backend. Frontend-submitted price fields are ignored.

## 2. Scope

### In scope

- Public-style House plan listing reused from PRD-01 (`GET /api/house/plans`), gated by `plans.view`.
- Checkout preview API (`POST /api/house/checkout/preview`) returning authoritative plan/cycle/coupon totals.
- Checkout confirmation API (`POST /api/house/checkout/confirm`) creating a unique pending Subscription Order.
- Super Admin coupon management API (`GET/POST/PATCH /api/admin/coupons`) used to configure coupon codes.
- Database tables `coupons` and `subscription_orders`, plus immutable snapshots on orders.
- House Admin pricing page `/billing/plans`:
  - plan cards with plan name, price, billing cycle, features, limits, discount, and Select Plan button;
  - Monthly/Quarterly/Yearly billing cycle selector with live price updates;
  - side-by-side plan comparison table;
  - House navigation item visible to non-Super-Admin workspace users.
- House Admin checkout summary page `/billing/checkout`:
  - server-backed summary rows (Plan Price, Discount, Tax, Total);
  - coupon input/apply/remove with inline validation errors;
  - Confirm checkout action showing the returned order number;
  - duplicate pending checkout (`409`) and validation errors surfaced clearly.
- Focused backend feature tests covering authorization, pricing, coupon rules, snapshot immutability, duplicate pending prevention, and unique order numbers.

### Out of scope (later phases)

- Payment processing, payment status, invoices, receipts, refunds.
- Subscription activation/entitlement writing from paid orders.
- Pending-order cancellation/expiry flow (Phase 02 creates pending orders; later phases transition them).
- Tax engines/rates (Phase 02 stores `tax_amount = 0.00` on orders and checkout responses).
- Multi-currency selection (orders pin `currency = 'BDT'`; Phase 01 plan prices remain single-currency).
- Dedicated Super Admin coupon management UI (API is available now; UI can be added later).
- Automatic archive guard for plans referenced by active subscriptions (still a later-phase extension).

## 3. Dependencies from PRD-01

- `Plan::scopePurchasable()` defines purchasable plans: active, not archived, at least one current price.
- `PlanPrice` rows are immutable and versioned. Current rows are selected with `is_current = true`.
- `PlanPrice::finalPrice()` = `price - discount` (plan discount is an absolute amount).
- Plan features and limits come from `features`/`feature_plan`/`plan_limits` and are copied into the order snapshot.
- House access middleware stack: `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `InitializeHouseTenancy`, Spatie `can:<permission>`.
- Audit writes use `App\Services\AuditLogService` inside the same transaction.
- Money formatting/arithmetic follows PRD-00: `decimal(12,2)` columns, decimal strings in JSON, bcmath helper `App\Support\Money`.

Phase 02 does not duplicate PRD-01 plan management logic. It reads purchasable plans and current prices and extends the shared money helper.

## 4. Data model

Migrations (created after the PRD-01 migrations):

- `backend/database/migrations/2027_01_01_050854_create_coupons_table.php`
- `backend/database/migrations/2027_01_01_050855_create_subscription_orders_table.php`

### `coupons`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto |
| `code` | varchar(64) unique | required; normalized to uppercase trimmed; `^[A-Z0-9][A-Z0-9_-]*$` |
| `description` | text nullable | optional; blank normalized to null |
| `discount_type` | varchar(20) default `fixed` | enum `fixed`, `percentage` (`App\Enums\CouponDiscountType`) |
| `discount_value` | decimal(12,2) | required; `> 0`; for `percentage`, must be `<= 100` |
| `max_discount_amount` | decimal(12,2) nullable | optional cap; if present `> 0` |
| `min_purchase_amount` | decimal(12,2) default 0 | optional minimum payable subtotal; `>= 0` |
| `valid_from` | timestamp nullable | optional start; coupon rejected before this time |
| `valid_until` | timestamp nullable | optional end; coupon rejected after this time; must be `>= valid_from` |
| `is_active` | boolean default true | inactive coupons rejected at checkout |
| `created_at`, `updated_at` | timestamps | |

Index: `(is_active, valid_from, valid_until)`.

Model: `App\Models\Coupon` with `discount_type` cast to `CouponDiscountType`, money columns cast `decimal:2`, date columns cast `datetime`, `orders()` hasMany relation.

Factory: `Database\Factories\CouponFactory`.

### `subscription_orders`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto |
| `order_number` | varchar(40) unique | required; generated server-side `SO-YYYYMMDD-XXXXXXXX` |
| `house_id` | varchar FK → `tenants.id` cascade | required; active House context |
| `user_id` | FK → `users.id` nullOnDelete | actor (House Admin) who created the order |
| `plan_id` | FK → `plans.id` restrictOnDelete | referenced plan |
| `plan_price_id` | FK → `plan_prices.id` restrictOnDelete | exact price version used |
| `coupon_id` | FK → `coupons.id` nullOnDelete nullable | applied coupon, if any |
| `status` | varchar(20) default `pending` | Phase 02 only creates `pending` |
| `billing_cycle` | varchar(20) | `monthly`, `quarterly`, `yearly` |
| `duration_days` | unsigned int | copied from selected `plan_prices.duration_days` |
| `currency` | varchar(3) default `BDT` | pinned on order |
| `plan_price` | decimal(12,2) | snapshot of price before discounts |
| `plan_discount` | decimal(12,2) default 0 | snapshot of plan's absolute discount |
| `subtotal` | decimal(12,2) | `plan_price - plan_discount` |
| `coupon_code` | varchar(64) nullable | snapshot of applied coupon code |
| `coupon_discount` | decimal(12,2) default 0 | coupon amount applied to subtotal |
| `tax_amount` | decimal(12,2) default 0 | Phase 02 placeholder `0.00` |
| `total_amount` | decimal(12,2) | payable total (`subtotal - coupon_discount + tax`) |
| `plan_snapshot` | json | immutable plan/features/limits snapshot |
| `pricing_snapshot` | json | immutable pricing/cycle/coupon calculation snapshot |
| `created_at`, `updated_at` | timestamps | |

Indexes: `(house_id, status)`, `(plan_id, status)`, `coupon_id`.

Model: `App\Models\SubscriptionOrder` using `BelongsToHouse` (global House scope + active House create guard), relations to `user`, `plan`, `planPrice`, `coupon`. Constants: `STATUS_PENDING = 'pending'`.

Factory: `Database\Factories\SubscriptionOrderFactory`.

Snapshot shapes created by `CheckoutService`:

```json
{
  "plan_snapshot": {
    "id": 1,
    "name": "Professional Plan",
    "slug": "professional-plan",
    "description": "For growing houses",
    "features": [
      { "id": 5, "name": "Employee Management", "slug": "employee-management" }
    ],
    "limits": { "max_employees": 100, "max_users": 20 }
  },
  "pricing_snapshot": {
    "plan_price_id": 10,
    "price_version": 1,
    "billing_cycle": "monthly",
    "plan_price": "1000.00",
    "plan_discount": "100.00",
    "duration_days": 30,
    "coupon": {
      "code": "SAVE10",
      "discount_type": "percentage",
      "discount_value": "10.00",
      "discount": "50.00"
    },
    "subtotal": "900.00",
    "coupon_discount": "50.00",
    "tax_amount": "0.00",
    "total": "850.00"
  }
}
```

`pricing_snapshot.coupon` is `null` when no coupon was applied. Empty limits snapshot serializes as `{}`.

## 5. State model & transitions

### Subscription Order status (Phase 02)

| Status | Created by | Meaning |
| --- | --- | --- |
| `pending` | `POST /api/house/checkout/confirm` | Checkout confirmed; awaiting later payment/activation phase |

Phase 02 transitions:

- No order exists → `confirm` creates one `pending` order.
- Existing `pending` order for the same House → `confirm` returns `409 Conflict` (`A pending checkout already exists for this House.`).
- A second House may create its own pending order concurrently.
- Orders are financial records: Phase 02 never updates or deletes them. Later phases will add `paid`, `cancelled`, `expired`, etc. and must not overwrite the stored snapshots/amounts.

Concurrency handling:

- `CheckoutService::confirm()` runs in a DB transaction and locks the active `House` row (`lockForUpdate()`) before checking for an existing pending order for that House.
- The unique order number is checked against all orders (bypassing House scope) and the DB column has a unique constraint.

## 6. Business rules

### 6.1 Checkout pricing

All calculations happen in `App\Services\CheckoutService::buildCheckout()`:

1. Validate `billing_cycle` enum and plan purchasability (`Plan::purchasable()` with current prices, active features, limits).
2. Select the current `plan_prices` row matching the requested billing cycle; reject if missing with `422` on `billing_cycle`.
3. `plan_price = price`, `plan_discount = discount`, `subtotal = plan_price - plan_discount`.
4. Apply coupon (if supplied) against `subtotal`.
5. `coupon_discount = coupon.discount or 0.00`.
6. `tax_amount = 0.00`.
7. `total = subtotal - coupon_discount` (never below zero because coupon discount is capped at subtotal).
8. `total_discount = plan_discount + coupon_discount`.
9. Currency is returned as `BDT`.

Request fields such as `plan_price`, `total`, `discount`, etc. are not accepted by validation rules and are ignored; only `plan_id`, `billing_cycle`, and optional `coupon_code` influence calculation.

### 6.2 Coupon rules

`App\Services\CouponService::apply()`:

- `coupon_code` trimmed; empty string becomes `null` (no coupon).
- Coupon lookup is case-insensitive for input because code is normalized uppercase.
- Rejected (`422` validation error on `coupon_code`) when:
  - code not found (`The coupon code is invalid.`);
  - inactive (`The coupon code is inactive.`);
  - before `valid_from` (`The coupon code is not active yet.`);
  - after `valid_until` (`The coupon code has expired.`);
  - subtotal is below `min_purchase_amount` (`This coupon requires a minimum purchase of X.`);
- Discount calculation:
  - `fixed`: `discount_value` as an absolute amount;
  - `percentage`: percentage of `subtotal`, rounded half-up to 2 decimals.
- `max_discount_amount` caps the coupon discount when present.
- Coupon discount is capped at `subtotal` (payable total cannot be negative).
- Coupon `min_purchase_amount` is compared against `subtotal` (after plan discount).
- Preview returns the applied coupon metadata (`code`, `discount_type`, `discount_value`, `discount`) or `null`.
- Confirmation re-validates the coupon server-side inside the transaction; a coupon changed/deactivated after preview cannot be used.

Plan discount and coupon discount are additive for display: `total_discount = plan_discount + coupon_discount`.

### 6.3 Checkout confirmation & order number

- `confirm` performs the same calculation as preview inside the transaction.
- Prevention of duplicate `pending` checkout per House happens before calculation/order creation.
- Order number format: `SO-YYYYMMDD-XXXXXXXX` (date of creation + 8 random uppercase alphanumeric characters), guaranteed unique by application retry check and unique DB index.
- `plan_snapshot` copies plan identity, active ordered features, and sorted limits.
- `pricing_snapshot` copies `plan_price_id`, price `version`, cycle, duration, amounts, and applied coupon.
- `plan_id`, `plan_price_id`, and `coupon_id` are also stored as foreign keys for querying; historical display/calculation must use stored amounts/snapshots, never current plan rows.

### 6.4 Authorization

- Preview/confirm are behind:
  `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `InitializeHouseTenancy`, `can:plans.view`, plus route throttle.
- `CheckoutRequest::authorize()` also checks `plans.view`.
- `CheckoutController` verifies `tenant()` is an active `House` instance; no House context or inactive House is rejected.
- Super Admin cannot use House checkout endpoints (`InitializeHouseTenancy` rejects with `403`).
- Guests receive `401`; authenticated members without `plans.view` receive `403`.
- Coupon admin endpoints are under `/api/admin/*` (`EnsureSuperAdmin`) and Form Request `isSuperAdmin()` checks.
- CSRF applies to all mutations from the browser through `csrfToken()` + `X-XSRF-TOKEN` and `credentials: "include"`.

## 7. API contracts

Base URL: `http://localhost:8002/api`. JSON responses. Validation errors use `422` with `{ "message": "...", "errors": { ... } }`.

### 7.1 Super Admin coupon endpoints

Middleware: `/api/admin/*` (`auth:sanctum`, active user/OTP checks, `EnsureSuperAdmin`, default `admin` throttle).

| Method | Path | Extra throttle | Purpose |
| --- | --- | --- | --- |
| GET | `/api/admin/coupons` | default admin | List coupons ordered by `code` |
| POST | `/api/admin/coupons` | `admin-coupons` 30/min | Create coupon |
| PATCH | `/api/admin/coupons/{coupon}` | `admin-coupons` 30/min | Update coupon (partial) |

Create request fields:

| Field | Rules |
| --- | --- |
| `code` | required string max 64; trimmed/uppercased; `^[A-Z0-9][A-Z0-9_-]*$`; unique |
| `description` | sometimes nullable string max 2000; blank trimmed to null |
| `discount_type` | required enum `fixed\|percentage` |
| `discount_value` | required numeric, 0–2 decimals, `> 0`, max `9999999999.99`; percentage `<= 100` |
| `max_discount_amount` | sometimes nullable numeric, 0–2 decimals, `> 0`, max `9999999999.99` |
| `min_purchase_amount` | sometimes numeric, 0–2 decimals, `>= 0`, max `9999999999.99` |
| `valid_from` | sometimes nullable date |
| `valid_until` | sometimes nullable date; after-hook checks `valid_until >= valid_from` |
| `is_active` | sometimes boolean |

Update request fields are the same but `sometimes`, with `code` uniqueness ignoring the current coupon. Unknown coupon code format/duplicate returns `422`.

Coupon payload:

```json
{
  "coupon": {
    "id": 1,
    "code": "SAVE10",
    "description": "Save ten percent",
    "discount_type": "percentage",
    "discount_value": "10.00",
    "max_discount_amount": "50.00",
    "min_purchase_amount": "500.00",
    "valid_from": null,
    "valid_until": null,
    "is_active": true,
    "created_at": "2027-01-01T05:08:54+00:00",
    "updated_at": "2027-01-01T05:08:54+00:00"
  }
}
```

List response: `{ "coupons": [ ...coupon payloads... ] }`.

### 7.2 House checkout endpoints

Shared middleware: `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `InitializeHouseTenancy`, `can:plans.view`.

| Method | Path | Extra throttle | Purpose |
| --- | --- | --- | --- |
| POST | `/api/house/checkout/preview` | `house-checkout-preview` 60/min | Calculate checkout summary without creating an order |
| POST | `/api/house/checkout/confirm` | `house-checkout-confirm` 20/min | Create pending Subscription Order (`201`) |

Request body (both endpoints):

```json
{
  "plan_id": 1,
  "billing_cycle": "monthly",
  "coupon_code": "SAVE10"
}
```

- `plan_id`: required integer existing in `plans`; service additionally requires purchasable.
- `billing_cycle`: required enum `monthly|quarterly|yearly`; service requires a current price for that cycle on the plan.
- `coupon_code`: optional nullable string max 64; empty string treated as null.
- Validation failures (`422` on `plan_id` or `billing_cycle`): invalid/archived/inactive/unpriced plan, unknown plan ID, unsupported billing cycle.
- Coupon failures are `422` on `coupon_code` (even on confirm).

Preview response (`200`):

```json
{
  "checkout": {
    "plan": {
      "id": 1,
      "name": "Professional Plan",
      "slug": "professional-plan",
      "description": "For growing houses"
    },
    "billing_cycle": "monthly",
    "duration_days": 30,
    "plan_price": "1000.00",
    "plan_discount": "100.00",
    "subtotal": "900.00",
    "coupon": {
      "code": "SAVE10",
      "discount_type": "percentage",
      "discount_value": "10.00",
      "discount": "50.00"
    },
    "coupon_discount": "50.00",
    "total_discount": "150.00",
    "tax_amount": "0.00",
    "total": "850.00",
    "currency": "BDT"
  }
}
```

Without a coupon, `coupon` is `null` and `coupon_discount` is `"0.00"`.

Confirm response (`201`):

```json
{
  "order": {
    "id": 1,
    "order_number": "SO-20270101-A1B2C3D4",
    "status": "pending",
    "house_id": "house-uuid",
    "plan": {
      "id": 1,
      "name": "Professional Plan",
      "slug": "professional-plan",
      "description": "For growing houses"
    },
    "billing_cycle": "monthly",
    "duration_days": 30,
    "plan_price": "1000.00",
    "plan_discount": "100.00",
    "subtotal": "900.00",
    "coupon_code": "SAVE10",
    "coupon_discount": "50.00",
    "total_discount": "150.00",
    "tax_amount": "0.00",
    "total": "850.00",
    "currency": "BDT",
    "created_at": "2027-01-01T05:10:00+00:00"
  }
}
```

Duplicate pending checkout response (`409`):

```json
{ "message": "A pending checkout already exists for this House." }
```

No `subscription_orders` row is created by preview. A failed confirm creates no order.

### 7.3 Existing House plan listing

`GET /api/house/plans` (PRD-01) returns the public plan payload list for the active House and remains required by the pricing page. It is gated by the same `plans.view` permission.

## 8. Authorization matrix

| Capability | Super Admin | House Admin (`plans.view` in active House) | Other authenticated member | Guest |
| --- | --- | --- | --- | --- |
| Manage coupons (`/api/admin/coupons`) | Yes | No (`403`) | No (`403`) | No (`401`) |
| View House plans (`/api/house/plans`) | No (`403`) | Yes | No (`403`) | No (`401`) |
| Preview/confirm checkout | No (`403`) | Yes | No (`403`) | No (`401`) |
| Manage plans/prices/features (PRD-01 admin) | Yes | No (`403`) | No (`403`) | No (`401`) |
| Open `/billing/plans` or `/billing/checkout` UI | Redirected to `/admin/plans` | Yes (if API grants access) | Page loads but API returns `403` | Redirected to `/login` |

Notes:

- `plans.view` is still the single House permission for viewing plans and checking out in Phase 02. No new built-in role was added.
- Super Admin coupon APIs exist without a dedicated UI page in Phase 02.

## 9. Audit logging

| Event | Subject | `old_values` | `new_values` |
| --- | --- | --- | --- |
| `coupon.created` | Coupon | empty (stored null) | coupon snapshot |
| `coupon.updated` | Coupon | snapshot before | snapshot after |
| `subscription_order.created` | SubscriptionOrder | empty (stored null) | order number, status, plan id/slug, cycle, duration, all amount fields, coupon code |

All audit rows are written inside the same DB transaction as the mutation via `AuditLogService`. No secrets are logged.

## 10. Frontend (House Admin)

### 10.1 API client

- `frontend/src/lib/billing-checkout.ts`:
  - typed parsers for public House plan payloads, checkout preview, and order responses;
  - `getHousePlans()`, `previewCheckout()`, `confirmCheckout()`;
  - mutations use `csrfToken()` and `X-XSRF-TOKEN`;
  - display helpers `formatMoney()` (BDT symbol `৳`), `billingCycleLabel()`, `formatLimitLabel()`, `formatLimitValue()`.

### 10.2 Pricing page `/billing/plans`

- Redirects guests to `/login` and Super Admin to `/admin/plans`.
- Uses `WorkspaceLayout` with active nav `Billing`.
- Loads plans from `GET /api/house/plans`; shows API errors (e.g. missing permission/House context) with Retry.
- Global billing cycle selector with accessible pressed states for Monthly/Quarterly/Yearly; card and comparison prices update dynamically from the plan's current price rows.
- Plan cards show:
  - Plan Name and description;
  - Plan Price (final price with original struck-through when discounted);
  - Billing Cycle badge and duration days;
  - Discount amount or `None`;
  - Features list;
  - Limits list (`Unlimited` for null);
  - Select Plan button linking to `/billing/checkout?plan={id}&cycle={cycle}` (disabled when the selected cycle is unavailable for the plan).
- Side-by-side comparison table (shown when at least two plans exist):
  - plan columns with selected-cycle price and savings;
  - feature inclusion rows across the union of plan features;
  - limit rows across the union of plan limit keys.

### 10.3 Checkout summary page `/billing/checkout`

- Reads `plan` and `cycle` query parameters; invalid/missing selection shows a guided error with a link back to plans.
- On load calls `POST /api/house/checkout/preview` with plan id and billing cycle (no frontend price values sent).
- Shows selected plan card (name, description, billing cycle, duration) and order summary rows:
  - Plan Price;
  - Discount (total discount with plan/coupon breakdown);
  - Tax;
  - Total.
- Coupon form:
  - Apply submits code to `preview`; server validation errors on `coupon_code` are shown inline;
  - applied coupon shows its code and saved amount with a Remove action;
  - invalid/expired/inactive/minimum-failed coupons stay rejected and do not alter stored calculations;
  - coupon input is disabled/blocked while requests are in flight.
- Confirm checkout:
  - calls `POST /api/house/checkout/confirm` with plan, cycle, and currently applied coupon code only;
  - `201` switches to a confirmation card showing the unique Order Number, pending status, plan/cycle, and order summary;
  - `409` displays the backend duplicate-pending message;
  - `422` displays the field error, clears the stale preview/coupon, and refreshes preview;
  - `401` redirects to login.
- Accessibility/UI: uses project 13px base scale, orange-600 accent, zinc neutrals, white cards with 1px zinc-200 borders, rounded-xl corners, labels, `aria-invalid`, error `role="alert"`, accessible table headers/caption, keyboard-focus outlines.

### 10.4 Navigation

- `WorkspaceLayout` adds `Billing` (href `/billing/plans`) to the Workspace section for non-Super-Admin users; Super Admin keeps the Administration → Plans link to `/admin/plans`.
- `page-title.ts` maps `/billing/plans` to "Plans & Billing" and `/billing/checkout` to "Checkout".

## 11. Edge cases handled

- House Admin tries checkout for inactive, archived, unpriced, or missing plan → `422` on `plan_id`; no order created.
- Billing cycle not configured for plan → `422` on `billing_cycle`.
- Archived plan so `Route`/exists validation passes but service rejects because of `Plan::purchasable()` + soft delete scope.
- Coupon input case/whitespace normalized (` save10 ` → `SAVE10`).
- Invalid, inactive, not-yet-valid, expired, or below-minimum coupon → `422` on `coupon_code`.
- Fixed coupon larger than subtotal → discount capped at subtotal; total `0.00` (not negative).
- Percentage coupon exceeds `max_discount_amount` → capped at maximum.
- Percentage coupon `discount_value > 100` rejected at coupon creation/update validation.
- Coupon code duplicate (including normalization) rejected on create/update.
- Multiple Houses can each have their own pending checkout; same House cannot create a second until the first is resolved by a later phase.
- Concurrent confirm attempts for same House are serialized by row lock on House plus pending check.
- Order number collision retried (20 attempts) and protected by unique DB constraint.
- Client-submitted `plan_price`/`total` attempts are ignored; server values used.
- Plan renamed, repriced, or archived after order creation leaves the order's snapshots and amounts unchanged because order stores snapshot + FK price version and never mutates it.
- Preview endpoint never creates an order; confirm validation failures/duplicate pending create no order.
- Coupon changes after preview are re-validated on confirm.
- Billing cycle changes in pricing UI update all plan cards and comparison table dynamically.

## 12. Seed data

- No coupons are seeded (codes must be intentionally created by a Super Admin via API).
- PRD-01 `FeatureSeeder` and plan data remain unchanged.

## 13. Test coverage (implemented)

`backend/tests/Feature/PlanCheckoutTest.php` (9 tests, 234 assertions):

- House Admin checkout preview:
  - ignores client-supplied `plan_price`/`total`;
  - applies plan discount and percentage coupon with maximum cap (৳1000 − ৳100 plan = ৳900; 10% = ৳90 capped at ৳50 → total ৳850);
  - switching cycle updates duration/price/discount/coupon reset (yearly: ৳10000 − ৳1000 = ৳9000);
  - preview creates no order.
- Coupon validation:
  - invalid, inactive, expired, future/not-started, and below-minimum coupons rejected with `422` `coupon_code`;
  - oversized fixed coupon capped at subtotal, total `0.00`.
- Checkout confirmation:
  - creates pending order with expected snapshot fields;
  - unique order number matches `^SO-\d{8}-[A-Z0-9]{8}$`;
  - order row stores house, actor, coupon, totals;
  - audit row `subscription_order.created`;
  - plan rename/repricing/limit change after order leaves order snapshots and total unchanged and retires old price version;
  - coupon changed/deactivated after preview is rejected on confirm and creates no order.
- Duplicate pending prevention:
  - second confirm for same House returns `409` with message;
  - another House can checkout and receives a different order number; two pending orders total.
- Authorization & validation:
  - unauth guest `401`;
  - member without `plans.view` `403`;
  - Super Admin rejected on House endpoints `403`;
  - missing fields/unknown plan/inactive/unpriced/archived plan → `422`;
  - unsupported billing cycle → `422`.
- Separate guest authentication test for both checkout endpoints.
- Super Admin coupons:
  - guest `401`, member `403`, Super Admin create/list/update;
  - code normalization, duplicate code, percentage > 100, invalid date range, negative discount, invalid code regex rejected;
  - update partial fields, deactivate, list, duplicate code on update rejected;
  - switching a fixed coupon with value over 100 to `percentage` is rejected without changing the stored coupon;
  - audit rows for `coupon.created` and `coupon.updated`.

Frontend/browser coverage: `frontend/e2e/billing-checkout.spec.ts` covers the House Admin pricing cycle selector, comparison table, plan selection, checkout preview totals, invalid/valid/removed coupon behavior, confirm `422` preview refresh, order confirmation, duplicate pending `409`, and invalid checkout links. It requires temporary House Admin credentials (`E2E_HOUSE_ADMIN_EMAIL`, `E2E_HOUSE_ADMIN_PASSWORD`) and Super Admin API credentials (`E2E_SUPER_ADMIN_EMAIL`, `E2E_SUPER_ADMIN_PASSWORD`) to create isolated plans/coupon fixtures.

Existing PRD-01 tests (`PlanManagementTest`, `PlanPricingApiTest`) continue to pass unchanged.

## 14. Verification commands

```bash
docker compose exec app php artisan migrate
docker compose exec app php artisan test
# host lacks php in this environment; run Pint inside container on changed paths:
docker compose exec app ./vendor/bin/pint --dirty --format agent
cd frontend && npm run lint && npm run build
```

## 15. Follow-up notes for later phases

- Phase 03+ must transition pending orders (paid/cancelled/expired) and may add a cancellation endpoint; Phase 02 deliberately has no way to create a second pending order for the same House.
- Payment/invoice phases must use stored `subscription_orders` amounts/snapshots and `plan_price_id`; never recalculate historical orders from current plan prices.
- Tax calculation can replace the `'0.00'` placeholder in `CheckoutService` while preserving `tax_amount` in order snapshots.
- Future active-subscription archive guard (PRD-01 extension) should check subscriptions linked to plans; existing orders reference plans with `restrictOnDelete`.
- Add a dedicated Super Admin coupon management UI if desired; APIs and audit logs are already in place.
