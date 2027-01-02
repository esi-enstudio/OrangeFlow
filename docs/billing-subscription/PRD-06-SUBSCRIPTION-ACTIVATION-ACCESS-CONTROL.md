# PRD 06 — Subscription Activation & Access Control

Status: Implemented and reviewed (backend activation/expiry services, middleware, House APIs, House dashboard UI, feature + Playwright tests).

Related: [Master PRD](PRD-00-MASTER.md) · [PRD 05 — Payment Verification](PRD-05-PAYMENT-VERIFICATION.md) · [PRD 03 — Subscription Order Management](PRD-03-SUBSCRIPTION-ORDER-MANAGEMENT.md)

## 1. Objective

Activate a House subscription automatically after a manual payment is approved, and enforce plan-based feature access from the backend:

- Create the House subscription inside the payment approval transaction; no activation without an approved payment.
- Store House, Plan, Price, cycle, duration, dates, status, activation time, and immutable snapshots.
- Support the statuses `pending`, `active`, `expired`, `cancelled`, `suspended`, and `trialing`.
- Allow plan-feature access only while the House has a valid active/trialing subscription.
- Provide Laravel middleware (`subscription.active`, `subscription.feature`) that blocks expired or feature-less House API requests.
- Show a House Admin subscription dashboard with Current Plan, Status, Start Date, Expiry Date, Remaining Days, and Available Features.
- Keep billing pages available while expired, keep Super Admin outside House subscription restrictions, and preserve House tenant isolation.

## 2. Scope

### In scope

- `subscriptions` table with immutable snapshot columns, status guards, and a database-level one-active-subscription-per-House constraint.
- `SubscriptionStatus` enum, `SubscriptionException`, `Subscription` model, and `SubscriptionService`.
- Automatic activation inside `PaymentVerificationService::approve()`.
- Lazy expiry on subscription reads plus scheduled `subscriptions:expire` command.
- Middleware `EnsureActiveSubscription` (`subscription.active`) and `EnsureFeatureAccess` (`subscription.feature`).
- House APIs: `GET /api/house/subscription`, `GET /api/house/features`, `GET /api/house/features/{feature}`.
- Permission `subscriptions.view`; all House subscription/feature routes require it in the active House context.
- House UI at `/billing/subscription` and House navigation item "Subscription".
- Plan archive guard: a plan with active/trialing subscriptions cannot be archived.
- Focused feature tests for activation, snapshots, authorization, cross-House isolation, expiry blocking, scheduler command, status transitions, and immutability.

### Out of scope (later phases)

- Invoice/receipt generation, payment resubmission after rejection, refunds.
- Feature-level usage metering, limit enforcement in business modules, and feature flags outside the plan snapshot.
- Super Admin subscription management UI, manual suspension/reactivation endpoints, and trial creation flows.
- Email/SMS/push delivery of notifications.

## 3. Dependencies from PRD-01–PRD-05

- `plan_subscriptions` inputs come from the paid `SubscriptionOrder` rows: `plan_id`, `plan_price_id`, `billing_cycle`, `duration_days`, `currency`, `total_amount`, `plan_snapshot`, `pricing_snapshot`.
- Paid orders are produced only by `PaymentVerificationService::approve()` via `SubscriptionOrderService::markPaid()`.
- `PaymentSubmission` provides `payment_id` and `transaction_id` for the price snapshot.
- `BelongsToHouse` / `HouseScope` and Spatie teams enforce House tenancy; `AuditLogService` records audit rows; `Money` remains the money helper.
- `SubscriptionOrderService` and `PaymentVerificationService` keep their existing statuses, audits, notifications, and events.

## 4. Data model

### Migration `2027_01_01_090000_create_subscriptions_table.php`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | |
| `house_id` | string FK → `tenants.id` | `cascadeOnDelete`; House scoped |
| `subscription_order_id` | bigint nullable unique FK → `subscription_orders.id` | `restrictOnDelete`; one subscription per order; nullable for future manual/trial records |
| `plan_id` | bigint FK → `plans.id` | `restrictOnDelete` |
| `plan_price_id` | bigint nullable FK → `plan_prices.id` | `restrictOnDelete` |
| `status` | string(20) default `pending` | Enum `SubscriptionStatus` |
| `billing_cycle` | string(20) | Copied from order |
| `duration_days` | unsigned integer | Copied from order, minimum 1 |
| `currency` | string(3) default `BDT` | Copied from order |
| `start_date` | date nullable | Activation day |
| `end_date` | date nullable | Inclusive last active day |
| `activated_at` | timestamp nullable | Activation time |
| `cancelled_at` | timestamp nullable | Set on cancellation |
| `plan_snapshot` | JSON | Immutable plan identity, features, limits copied from order |
| `price_snapshot` | JSON | Immutable pricing snapshot copied from order plus payment/order references |
| `created_at` / `updated_at` | timestamps | |

Indexes: `(house_id, status)`, `(status, end_date)`, `plan_id`, unique `subscription_order_id`, plus a PostgreSQL partial unique index:

```sql
CREATE UNIQUE INDEX subscriptions_one_active_per_house ON subscriptions (house_id) WHERE status = 'active'
```

This enforces "one primary active subscription per House" at the database level; the service also cancels any existing `active`/`trialing` subscription before inserting a replacement.

### `App\Models\Subscription` rules

- Uses `BelongsToHouse` (tenant context required for writes; reads are House scoped).
- Fillable: `house_id`, `subscription_order_id`, `plan_id`, `plan_price_id`, `status`, `billing_cycle`, `duration_days`, `currency`, `start_date`, `end_date`, `activated_at`, `cancelled_at`, `plan_snapshot`, `price_snapshot`.
- Default status `pending`; casts: status enum, dates, datetimes, snapshots to arrays.
- Immutable after creation: `house_id`, `subscription_order_id`, `plan_id`, `plan_price_id`, `billing_cycle`, `duration_days`, `currency`, `start_date`, `end_date`, `activated_at`, `plan_snapshot`, `price_snapshot` (`LogicException` on update).
- Terminal statuses `expired` and `cancelled` reject any update; all status updates are validated against the transition matrix (`LogicException` on invalid model save).
- Deletion always throws `LogicException`; subscriptions are permanent records.
- Helpers: `statusEnum()`, `hasAccess()`, `remainingDays()`, `features()`, `availableFeatures()`, `limits()`, `hasFeature()`, `featureSlugs()`, relations `order()`, `plan()`, `planPrice()`.
- `features()` and `limits()` read only the frozen `plan_snapshot`, never the live plan/features tables.

## 5. Statuses, dates, and expiry

### Status values

| Value | Label | Access granted | Terminal |
| --- | --- | --- | --- |
| `pending` | Pending | No | No |
| `active` | Active | Yes (when `end_date >= today`) | No |
| `trialing` | Trialing | Yes (when `end_date >= today`) | No |
| `expired` | Expired | No | Yes |
| `cancelled` | Cancelled | No | Yes |
| `suspended` | Suspended | No | No |

Allowed transitions:

- `pending → active | trialing | cancelled | expired`
- `trialing → active | expired | cancelled | suspended`
- `active → expired | cancelled | suspended`
- `suspended → active | expired | cancelled`
- `expired` and `cancelled` are terminal.

### Date rules

- `start_date = today` (activation day, start of day).
- `end_date = start_date + duration_days - 1` (inclusive last active day). A 30-day monthly plan activated on 2027-09-01 ends on 2027-09-30.
- Access requires status `active`/`trialing` and `end_date >= today`.
- `remaining_days = max(0, diffInDays(today, end_date) + 1)` (inclusive), so 30 on activation day and 1 on the last active day; 0 on or after expiry.
- A subscription is overdue when `end_date < today`; lazy expiry and `subscriptions:expire` transition it to `expired`.

## 6. Activation, supersession, and expiry flows

### Activation (`SubscriptionService::activateFromPaidOrder`)

Called inside `PaymentVerificationService::approve()`'s approval transaction, after the order is marked `paid` and before the approval audit row is written:

1. Resolve the House and reject inactive Houses (`SubscriptionException`).
2. Inside the House tenancy context and a transaction: lock the House row and the order row.
3. Reject if the order is not `paid`.
4. Idempotency: if a subscription already exists for `subscription_order_id`, return it without creating another or writing a second audit row.
5. Lazily expire overdue subscriptions for that House.
6. Lock any existing `active`/`trialing` subscriptions for the House and transition each to `cancelled` with reason `Superseded by a new subscription` and `superseded_by_order_id`; writes `subscription.cancelled`.
7. Create the new `active` subscription with `start_date` today, inclusive `end_date`, duration, cycle, currency, `activated_at = now()`, `plan_snapshot` copied from the order, and `price_snapshot` copied from order `pricing_snapshot` plus `order_id`, `order_number`, `currency`, `paid_amount`, `payment_id`, `transaction_id`.
8. Write `subscription.activated` audit row and return the refreshed model.

Because activation shares the approval transaction, a failed activation rolls back payment approval and order `paid` state. No HTTP endpoint can create or activate a subscription manually.

### Order status and subscription relationship

- Payment approval requires payment `pending_verification` and payable order; it marks order `paid`; activation only accepts a `paid` order.
- Duplicate payment approval returns `409` before activation runs; activation itself is idempotent per order.
- A new paid order for the same House supersedes the previous active/trialing subscription.

### Expiry

- **Lazy expiry:** `SubscriptionService::currentForHouse()` (used by the dashboard) and `activeForHouse()` (used by both middlewares) call `expireForHouse()` inside the House context, transitioning overdue active/trialing rows to `expired` with actor `null` and audit `subscription.expired`. This happens even if the scheduler has not run.
- **Scheduled expiry:** `php artisan subscriptions:expire` (scheduled every minute with `withoutOverlapping` in `routes/console.php`) finds overdue Houses across `HouseScope`, enters each active House context, expires overdue subscriptions transactionally, writes `subscription.expired` audits with actor `null`, and prints `Expired N subscription(s).`
- Inactive Houses are skipped by the command and return no subscription on dashboard/middleware checks.
- Dashboard history: when no active/trialing subscription exists, `/api/house/subscription` returns the latest subscription record (e.g., `expired` or `cancelled`) so the House Admin sees its status and end date.

## 7. Middleware and feature access

Registered aliases in `bootstrap/app.php`:

| Alias | Class | Behavior |
| --- | --- | --- |
| `subscription.active` | `EnsureActiveSubscription` | Requires an active House, resolves the valid active/trialing subscription (with lazy expiry); otherwise returns `403` JSON `{ "message": "Your subscription is not active. Please renew your plan.", "code": "subscription_inactive" }`. Sets `current_subscription` request attribute. |
| `subscription.feature` | `EnsureFeatureAccess` | Applies the same active-subscription check, then verifies the route `{feature}` slug exists in the subscription's frozen plan snapshot; otherwise `403` with `code = feature_unavailable` and message `Your current plan does not include the {feature} feature.` Sets `current_subscription`. |

- Access checks are backend-authoritative; UI state never grants access.
- Feature slugs are normalized lowercase/trimmed; route `{feature}` is constrained to `[a-z0-9-]{1,100}`.
- House tenancy (`InitializeHouseTenancy`) and `can:subscriptions.view` run before these middlewares on the feature group, so guests get `401`, non-permitted members get `403`, and Super Admin is rejected by House tenancy.
- Billing routes (`/api/house/plans`, `/api/house/checkout/*`, `/api/house/orders*`, `/api/house/payments*`, `/api/house/payment-methods`) remain free of subscription middleware so expired Houses can renew.

## 8. API contracts

### House endpoints (middleware: `auth:sanctum`, active user, OTP-not-blocked, `InitializeHouseTenancy`, `can:subscriptions.view`)

| Method | Path | Extra middleware | Throttle | Purpose |
| --- | --- | --- | --- | --- |
| GET | `/api/house/subscription` | — | `house-subscription` 60/min | Dashboard data; always accessible while authenticated with permission, including when expired or no subscription |
| GET | `/api/house/features` | `subscription.active` | `house-feature-access` 60/min | List features available in the current plan snapshot |
| GET | `/api/house/features/{feature}` | `subscription.feature` | `house-feature-access` 60/min | Check/enforce access to one plan feature |

`{feature}` must match `[a-z0-9-]{1,100}`.

### `GET /api/house/subscription` (`200`)

`{ "subscription": null }` when the House has no subscription yet; otherwise:

```json
{
  "subscription": {
    "id": 1,
    "house_id": "3bc3d1d9-3b9b-470a-9397-72a6d920acb4",
    "order_id": 5,
    "plan": { "id": 2, "name": "Professional Plan", "slug": "professional-plan", "description": "..." },
    "billing_cycle": "monthly",
    "duration_days": 30,
    "status": "active",
    "status_label": "Active",
    "start_date": "2027-09-01",
    "end_date": "2027-09-30",
    "activated_at": "2027-09-01T10:00:00+00:00",
    "cancelled_at": null,
    "remaining_days": 30,
    "is_active": true,
    "currency": "BDT",
    "features": [{ "id": 1, "name": "Reports", "slug": "reports", "description": null }],
    "plan_features": [{ "id": 1, "name": "Reports", "slug": "reports", "description": null }],
    "limits": { "max_employees": 100 },
    "plan_snapshot": { "...": "..." },
    "price_snapshot": { "...": "..." },
    "created_at": "...",
    "updated_at": "..."
  }
}
```

- `features` contains only accessible features: non-empty for valid `active`/`trialing`, empty array for `expired`/`cancelled`/`suspended`/`pending` or when no valid date range.
- `plan_features` always exposes the plan snapshot features (including when expired) for display.
- `is_active` mirrors `hasAccess()`; `remaining_days` is 0 when expired; `limits` is a JSON object of snapshot limits.
- `plan` display data comes from `plan_snapshot`, so later plan edits do not change historical subscription display.

### `GET /api/house/features` (`200`)

```json
{ "features": [{ "id": 1, "name": "Reports", "slug": "reports", "description": null }] }
```

Inactive/expired subscription → `403` with `code = subscription_inactive`.

### `GET /api/house/features/{feature}` (`200`)

```json
{
  "feature": { "slug": "reports", "allowed": true },
  "subscription": {
    "id": 1,
    "plan": { "id": 2, "name": "Professional Plan", "slug": "professional-plan" },
    "status": "active",
    "status_label": "Active",
    "end_date": "2027-09-30",
    "remaining_days": 30
  }
}
```

- Feature not in the plan snapshot → `403` `code = feature_unavailable`, message `Your current plan does not include the {feature} feature.`
- Inactive/expired subscription → `403` `code = subscription_inactive`, message `Your subscription is not active. Please renew your plan.`

## 9. Audit logging

| Event | Subject | old_values | new_values | Actor |
| --- | --- | --- | --- | --- |
| `subscription.activated` | Subscription | `[]` on creation; `{ "status": previous }` on reactivation via transition | `status = active`, `house_id`, `subscription_order_id`, `order_number`, `plan_id`, `plan_name`, `billing_cycle`, `duration_days`, `start_date`, `end_date`, `activated_at`, `currency`, `payment_id` | Super Admin approving payment (or service actor) |
| `subscription.expired` | Subscription | `{ "status": previous }` | `status = expired`, `previous_status`, `new_status`, `house_id`, `subscription_order_id`, `plan_id`, `start_date`, `end_date`, `cancelled_at` | `null` (system/lazy or scheduled expiry) |
| `subscription.cancelled` | Subscription | `{ "status": previous }` | transition fields plus `reason` and `superseded_by_order_id` when superseded | Approving Super Admin or service actor |
| `subscription.suspended` | Subscription | `{ "status": previous }` | transition fields | Service actor |

Audit rows never include proof paths, secrets, or file contents.

## 10. Authorization matrix

| Capability | Super Admin | House Admin (`subscriptions.view` in active House) | Other users / guests |
| --- | --- | --- | --- |
| View House subscription dashboard (`GET /api/house/subscription`, `/billing/subscription` UI) | No (`403` on API; redirected from House UI) | Yes (own House only; accessible when expired) | No (`401`/`403`) |
| List available features (`GET /api/house/features`) | No (`403`) | Yes only with valid active/trialing subscription and permission | No |
| Check feature access (`GET /api/house/features/{feature}`) | No (`403`) | Yes only if active/trialing and feature exists in plan snapshot; otherwise `403` | No |
| Create/activate subscription automatically | Through payment approval (`/api/admin/payments/{id}/approve`) | No | No |
| Manual subscription create/activate/delete endpoint | Does not exist | Does not exist | Does not exist |
| Billing pages/APIs while expired (`/api/house/plans`, `/orders*`, `/payments*`, `/payment-methods`, checkout) | No (House routes reject Super Admin) | Yes per existing permissions | No |
| Manage global plans/features/coupons/payment verification | Yes | No | No |

Notes:
- `subscriptions.view` is a normal Spatie permission managed per House like `payments.view`; `plans.view`, `orders.view`, `orders.cancel`, `payments.view`, `payments.submit` keep their Phase 01–05 behavior.
- Super Admin bypasses plan/payment policies but `InitializeHouseTenancy` intentionally rejects Super Admin on House-scoped routes; Super Admin is outside subscription restrictions in admin functionality and cannot be blocked by a House subscription.

## 11. Business rules & acceptance mapping

| Rule / acceptance criterion | Implementation |
| --- | --- |
| Approved payment activates subscription | `PaymentVerificationService::approve()` calls `SubscriptionService::activateFromPaidOrder()` inside the approval transaction |
| No activation without payment approval | No activation endpoint; service requires order status `paid`; inactive orders reject with `SubscriptionException`; direct transition requires allowed matrix |
| Correct start/end dates calculated | `start_date = today`, `end_date = start_date + duration_days - 1` (inclusive); verified on last day (remaining 1) and next day (expired, remaining 0) |
| One primary active subscription per House | Service cancels existing active/trialing before insert plus partial unique index `subscriptions_one_active_per_house` |
| Plan snapshot preserved | `plan_snapshot` and `price_snapshot` copied at activation; `Subscription` model makes them immutable; feature/limit reads use snapshot only; frozen when live plan changes |
| Subscription dashboard fields | `/billing/subscription` + `GET /api/house/subscription`: Current Plan, Status, Start Date, Expiry Date, Remaining Days, Available Features, plus billing cycle, activated time, price paid, plan limits |
| Plan feature access enforced | `subscription.active` / `subscription.feature` middlewares check the frozen feature slugs; `/api/house/features/{feature}` returns `403 feature_unavailable` for features outside the plan |
| Expired subscription blocks paid feature access | Lazy/scheduled expiry transitions to `expired`; feature endpoints return `403 subscription_inactive`; dashboard `features` empty, `is_active` false, remaining 0 |
| Billing page access stays available | `/billing/plans`, `/billing/checkout`, `/billing/payments*` and their APIs have no subscription middleware; expired House can renew |
| Super Admin outside subscription restrictions | House subscription/feature routes reject Super Admin via House tenancy; admin APIs remain governed by Super Admin middleware, not House subscriptions |
| Backend authoritative | Middleware and service checks run server-side on every House feature request; UI merely reflects server payload |
| Expired House restricted API request blocked | `GET /api/house/features*` returns `403` for expired/no subscription |
| Cross-House data access prevented | `BelongsToHouse` / `HouseScope`, `InitializeHouseTenancy`, and service House context; another House's dashboard returns `null` and its own features stay blocked |
| Plan with active subscription cannot be archived | `PlanService::archive()` rejects with `422` validation error `plan` while active/trialing subscriptions reference the plan; archiving works after expiry |

## 12. Frontend

### `/billing/subscription` (House Admin, nav "Subscription")

- Auth guard redirects guests to `/login`, Super Admin to `/admin/plans`, and verifies active House session via existing `WorkspaceLayout`/`getSessionUser` pattern.
- Header: "Subscription" title and description, "View plans" action.
- Summary card: plan name from snapshot, status badge (`Active`/`Trialing` green, `Pending`/`Suspended` orange, `Expired`/`Cancelled` violet), status, start date, expiry date, remaining days (0 when inactive), billing cycle, activated at, price paid, plan code.
- Inactive/expired alert explains that paid features are blocked; header actions offer "Renew subscription" and "Change plan".
- Available features card lists accessible feature names/slugs; inactive subscription shows the empty/locked explanation.
- Plan limits card lists snapshot limits (`max_employees`, etc.).
- Empty state when no subscription exists: "No subscription yet" with "Choose a plan" action to `/billing/plans`.
- Links to `/billing/plans` and `/billing/payments` remain available; page adds a 13px base-font Tailwind UI consistent with other billing pages.
- Workspace navigation adds "Subscription" (`CalendarIcon`, `/billing/subscription`) for non-Super-Admin billing users; `/billing/subscription` page title registered.

### Client (`frontend/src/lib/subscription.ts`)

- Types/parsers: `SubscriptionStatus`, `SubscriptionFeature`, `SubscriptionPlanSummary`, `HouseSubscription`; `getHouseSubscription(): Promise<HouseSubscription | null>` calls `GET /api/house/subscription` with credentials and validates the payload.
- `frontend/src/lib/page-title.ts`: `/billing/subscription` → "Subscription".
- `frontend/src/components/workspace-layout.tsx`: "Subscription" section type, nav item, and Super Admin hide condition.

## 13. Tests

New feature suite: `backend/tests/Feature/SubscriptionActivationTest.php` (7 tests):

1. Approved payment creates one active subscription with correct start/end dates, cycle, duration, currency, plan/price snapshots, plan snapshot features/limits, `subscription.activated` audit, idempotent service call, duplicate approval `409` without second audit/subscription, and second approved order superseding prior active subscription via `subscription.cancelled` (`Superseded by a new subscription`) leaving one active subscription.
2. Dashboard and feature authorization/contracts: guest `401`, plain member `403`, Super Admin `403`, pre-activation dashboard `null` and features `403 subscription_inactive`, active dashboard fields and feature lists, `/api/house/features`, `/api/house/features/reports` allowed, unknown feature `403 feature_unavailable`, second House admin sees `null`/`403` and cannot query first House's subscriptions due tenant scope.
3. Expiry and billing access: active on last day (`remaining_days = 1`, feature allowed); next day lazy expiry (`expired`, remaining 0, `features` empty, `plan_features` preserved, `subscription.expired` audit actor null); feature APIs `403 subscription_inactive`; billing APIs (`plans`, `orders`, `payments`, `payment-methods`, `subscription`) remain `200`.
4. `subscriptions:expire` command expires multiple overdue Houses across tenancy, leaves fresh active subscription untouched, writes two `subscription.expired` audits with actor null, prints `Expired 2 subscription(s).`.
5. Status transitions/immutability: `pending` has no access; `pending → active` audit; `active → suspended → active`; invalid `active → pending` rejected; immutable dates/snapshots throw `LogicException`; invalid model transition rejected; delete throws; `active → cancelled` sets `cancelled_at`; cancelled terminal cannot reactivate; terminal updates/deletes blocked; trialing grants access and expires terminal.
6. Snapshot freeze: after live plan name/features/price are changed outside the subscription snapshot, dashboard still exposes original plan name/features/price snapshot and feature check remains allowed.
7. Plan archive guard: deactivated plan with active subscription rejects archive (`422` validation error `plan`, plan not deleted); after expiry, archive succeeds (`204`, soft-deleted).

Existing Phase 01–05 suites continue to pass; full backend suite passes.

Playwright coverage: `frontend/e2e/subscription-activation.spec.ts` — House Admin sees "No subscription yet" and `403 subscription_inactive` before approval; after a manual payment is submitted the House is still inactive; after Super Admin approval the House dashboard shows Active status, plan name, start/expiry dates, remaining days, available feature, and plan limits; `/api/house/features/{slug}` is allowed for the plan feature and `403 feature_unavailable` for a feature outside the plan; billing pages stay reachable. Requires a House Admin with `subscriptions.view`.

### Review fixes (PRD-06 review)

- Fixed unreachable `subscription.suspended` notification code in `SubscriptionService::applyTransition()` (it was nested inside the `expired` branch). Suspended subscriptions now notify active House members once, matching the expired branch.
- Replaced duplicated private `inHouseContext()` implementations in `SubscriptionService` and `PaymentVerificationService` with the shared `HouseContextRunner::run()`.
- Extracted repeated price snapshot enrichment and snapshot array normalization in `SubscriptionService` into small helpers.
- `EnsureFeatureAccess` now extends `EnsureActiveSubscription` and reuses its active-subscription check instead of duplicating active House/tenant resolution.
- Removed duplicate status enum resolution in `HouseSubscriptionController` / `FormatsSubscriptionPayloads` (uses `Subscription::statusEnum()`), and removed the redundant feature field remapping.
- Fixed `NotificationService::notifyHouseMembers()` dedupe keys to be per recipient (`:user:{id}`), so every active member gets one delivery for House billing events; added a multi-member regression test in `NotificationAutomationTest`.
- Added a suspended-notification assertion in `SubscriptionActivationTest`.

## 14. Future-phase hooks

- **Invoices/receipts:** read the immutable paid order/payment rows and subscription snapshots; never recompute historical amounts from current plans.
- **Usage limits:** enforce `limits` from `Subscription::limits()` in module services and return consistent `403`/`422` errors; keep backend authoritative.
- **Subscription management:** add Super Admin list/detail/status actions (suspend/cancel/reactivate/trial) through `SubscriptionService::transition()` so matrix, audit, and tenancy rules remain centralized.
- **Notifications:** notify House Admins on activation/expiry/suspension when the notification center is built.
- **Module routes:** protect paid feature API routes with `subscription.feature:<slug>` (or `subscription.active` + explicit check) while keeping billing routes open.
- **Renewal flow:** implemented in Phase 07 (`PRD-07-RENEWAL-MANAGEMENT.md`): renewal orders extend active subscriptions from the day after `end_date` and restart expired subscriptions from approval; the subscription model exposes a controlled `applyRenewalPeriod()` method while normal date/status writes remain blocked.
