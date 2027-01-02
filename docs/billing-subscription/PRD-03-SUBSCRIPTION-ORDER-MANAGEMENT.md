# PRD 03 — Subscription Order Management

Status: Implemented (backend APIs, expiry scheduler/command, order state service, tests).

Related: [Master PRD](PRD-00-MASTER.md) · [PRD 01 — Plan & Pricing Management](PRD-01-PLAN-PRICING.md) · [PRD 02 — Plan Selection & Checkout](PRD-02-PLAN-SELECTION-CHECKOUT.md)

## 1. Objective

Provide a centralized, auditable Subscription Order management system for purchase, renewal, and plan-change flows:

- Persist every confirmed checkout as a unique Subscription Order with immutable pricing and snapshots.
- Manage the complete order status lifecycle (`pending_payment`, `payment_submitted`, `paid`, `cancelled`, `expired`).
- Let a House Admin list, filter, and inspect their House's orders and order history.
- Let a House Admin cancel a pending-payment order.
- Expire unpaid orders after a configurable window and prevent payment submission on expired orders.
- Permanently preserve previous orders; no application code path edits financial fields or deletes orders.

Phase 03 is **Core Backend** (API, services, scheduler/command, model guards, tests). A dedicated House Admin order-history UI is not part of this phase; the typed frontend client was updated for the new status and expiry fields.

## 2. Scope

### In scope

- Rename the Phase 02 `pending` order status to `pending_payment` and migrate existing rows.
- Add `expires_at` to `subscription_orders` with a configurable default window (`BILLING_ORDER_EXPIRY_HOURS`, default 24 hours).
- `App\Enums\SubscriptionOrderStatus` enum with labels and explicit transition rules.
- `App\Services\SubscriptionOrderService`:
  - expire overdue `pending_payment` orders (`orders:expire` command + lazy expiry on House reads/checkout);
  - House Admin cancellation of `pending_payment` orders;
  - guarded status transitions for future payment phases (`markPaymentSubmitted`, `markPaid`, `transition`);
  - audit records for every status change.
- House order APIs:
  - `GET /api/house/orders` — paginated list, optional status filter;
  - `GET /api/house/orders/{order}` — detailed order including immutable plan/pricing snapshots;
  - `POST /api/house/orders/{order}/cancel` — cancel a pending-payment order.
- Model-level immutability guards: order amounts/snapshots cannot be changed, terminal orders cannot be modified, and orders can never be deleted.
- Checkout confirmation reuses the order service to expire overdue orders before duplicate-pending prevention; unresolved `pending_payment` and `payment_submitted` orders block a new order.
- Scheduler entry `orders:expire` every minute with `withoutOverlapping()`.
- Focused feature tests for creation/expiry/status, history, cross-House access, permissions, command, and immutability.
- Minimal frontend update: order payload parser accepts `expires_at`, `order_date`, `updated_at`, `status_label`; checkout confirmation shows a readable status label.

### Out of scope (later phases)

- Payment record persistence, payment verification/rejection, receipts, invoices, refunds.
- Actual payment-submission/paid endpoints or payment UI (service methods and transition guards are ready for Phase 04).
- Subscription activation/entitlement writing from paid orders.
- Renewal/plan-change specific endpoints (existing checkout flow can create a new order once no unresolved order blocks the House).
- Super Admin order-management UI/API beyond the existing internal service transitions.
- House Admin order list/detail React pages (API contracts are final and ready for the UI phase).
- Tax engines/rates (`tax_amount` remains `0.00`).
- Multi-currency selection (`currency` remains pinned to `BDT`).

## 3. Dependencies from PRD-01/02

- `SubscriptionOrder` with House global scope, unique order number, plan/pricing snapshots, `plan_price_id`, coupon snapshot fields.
- `CheckoutService::confirm()` creates orders inside a DB transaction with a House row lock and duplicate-pending prevention.
- House middleware stack: `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `InitializeHouseTenancy`, then Spatie `can:<permission>`.
- Shared money helper `App\Support\Money` and audit writer `App\Services\AuditLogService`.
- Phase 02 tests continue to exercise checkout; expected order status was updated to `pending_payment`.

## 4. Data model changes

Migration:

- `backend/database/migrations/2027_01_01_060000_add_expiration_to_subscription_orders_table.php`
  - adds `expires_at` timestamp nullable after `total_amount`;
  - adds index `(status, expires_at)`;
  - converts existing `pending` rows to `pending_payment` and backfills `expires_at` for unresolved rows (`created_at + order expiry hours`);
  - rollback converts `pending_payment` and `payment_submitted` back to `pending` and drops the column/index.

Phase 02 migration `2027_01_01_050855_create_subscription_orders_table.php` now defaults `status` to `pending_payment` for fresh installs.

### `subscription_orders` additions

| Column | Type | Rules |
| --- | --- | --- |
| `status` | varchar(20) | `pending_payment`, `payment_submitted`, `paid`, `cancelled`, `expired` |
| `expires_at` | timestamp nullable | set by `CheckoutService` at creation (`created_at + BILLING_ORDER_EXPIRY_HOURS`, default 24h); model fills if omitted; exposed in all order payloads |

Configuration:

- `backend/config/billing.php` → `billing.order_expiry_hours` from `BILLING_ORDER_EXPIRY_HOURS` (minimum 1).
- `backend/.env.example` documents `BILLING_ORDER_EXPIRY_HOURS=24`.

Model guard (`App\Models\SubscriptionOrder`):

- `status` cast to `SubscriptionOrderStatus`; `expires_at` cast to `datetime`.
- `expiryHours()` returns the configured window.
- `isOverdue()` is true only for `pending_payment` orders with `expires_at <= now()`.
- Creating fills `status = pending_payment` and `expires_at` when omitted.
- Updating throws `LogicException` if:
  - the stored/original status is terminal (`paid`, `cancelled`, `expired`);
  - any immutable field is dirty: `order_number`, `house_id`, `user_id`, `plan_id`, `plan_price_id`, `coupon_id`, `order_type`, `renewal_subscription_id`, `plan_change_id`, `billing_cycle`, `duration_days`, `currency`, `plan_price`, `plan_discount`, `subtotal`, `coupon_code`, `coupon_discount`, `tax_amount`, `total_amount`, `expires_at`, `plan_snapshot`, `pricing_snapshot`, `created_at`.
  - a direct `status` change violates the transition matrix (`canTransitionTo`), even outside the service.
  - only `status` (through the service) and `updated_at` may change on editable orders.
- Deleting throws `LogicException`; orders are permanent financial records.

## 5. Order status model & transitions

`App\Enums\SubscriptionOrderStatus`:

| Value | Label | Meaning |
| --- | --- | --- |
| `pending_payment` | Payment awaiting | Order created, awaiting payment submission |
| `payment_submitted` | Payment submitted | Payment evidence submitted, awaiting verification |
| `paid` | Paid | Payment completed |
| `cancelled` | Cancelled | Order cancelled before payment completion |
| `expired` | Expired | Unpaid order passed `expires_at` |

Transition matrix (`canTransitionTo`):

| From | Allowed targets |
| --- | --- |
| `pending_payment` | `payment_submitted`, `cancelled`, `expired` |
| `payment_submitted` | `paid`, `cancelled` |
| `paid` | none (terminal) |
| `cancelled` | none (terminal) |
| `expired` | none (terminal) |

Service-enforced rules (`App\Services\SubscriptionOrderService`):

- **Expiration:** only `pending_payment` orders with `expires_at <= now()` are expired automatically. `payment_submitted` orders are not auto-expired; payment verification must resolve them.
- **House cancellation (`cancel`):** only `pending_payment` orders may be cancelled by a House Admin. An overdue pending order is expired first and the cancellation request returns `409`. Cancelling an already expired/paid/cancelled order returns `409`.
- **Payment submission (future Phase 04):** `markPaymentSubmitted()` / `transition(..., PaymentSubmitted)` expires an overdue pending order (persisting the expiry + audit), then throws `InvalidOrderStatusTransitionException` (`409`, `Expired orders cannot accept payment.`). Already-expired orders reject payment submission with the same message.
- **Cancellation transition:** `transition(..., Cancelled)` on an overdue pending order expires it first (persisting the expiry + audit), then throws `409 Expired orders cannot be cancelled.`. Invalid cancellation transitions from terminal statuses fail without altering the order.
- **Paid sync (future Phase 04):** `markPaid()` / `transition(..., Paid)` only succeeds from `payment_submitted`; payment service must call this inside its transaction to keep payment and order status synchronized.
- **Generic transition:** rejects invalid transitions with `409` and `Order status cannot transition from X to Y.`; failed transitions do not alter the order (except the documented overdue expiry guard for payment/cancellation attempts).
- All transitions lock the order row, save inside a transaction, and write an audit row.

Concurrency:

- Expiry command/list/show/cancel use `lockForUpdate()` on matching pending orders.
- Checkout locks the House row, expires overdue orders, then checks for unresolved statuses (`pending_payment`, `payment_submitted`) before creating a new order.
- At most one unresolved order may exist per House; `paid`, `cancelled`, and `expired` orders do not block a new checkout/renewal order.

## 6. Expiration

- Every new order gets `expires_at = now() + billing.order_expiry_hours`.
- **Scheduler:** `routes/console.php` schedules `orders:expire` every minute with `withoutOverlapping()`; run `php artisan schedule:work`/cron in production.
- **Command:** `php artisan orders:expire` runs `SubscriptionOrderService::expireOverdueOrders()` across all active Houses in each House's tenancy context, prints `Expired N subscription order(s).`, and exits successfully.
- **Lazy expiry:** House order index/show/cancel and checkout confirmation also expire overdue orders for the active House before reading/checking, so stale pending orders cannot block checkout or display an outdated status even if the scheduler has not run yet.
- Expiration writes an audit row per order with actor `null` (system action).
- An expired order keeps all original amounts/snapshots and remains visible in order history.

## 7. API contracts

### House order endpoints

| Method | Path | Authorization | Throttle | Purpose |
| --- | --- | --- | --- | --- |
| GET | `/api/house/orders` | House session + `orders.view` | `house-orders` 60/min | Paginated order history for active House |
| GET | `/api/house/orders/{order}` | House session + `orders.view` | `house-orders` 60/min | Order details with snapshots |
| POST | `/api/house/orders/{order}/cancel` | House session + `orders.cancel` | `house-order-cancel` 20/min | Cancel a `pending_payment` order |

Notes:

- `{order}` is a numeric ID constrained with `whereNumber`; non-numeric values return `404`.
- Queries run under `InitializeHouseTenancy` + `HouseScope`; another House's order returns `404` (no cross-House leakage or existence disclosure).
- Guests receive `401`; authenticated House members without the required Spatie permission receive `403`; Super Admin receives `403` from House middleware.
- No order create/update/delete endpoint exists; creation remains `POST /api/house/checkout/confirm`.

### List query parameters (`IndexOrderRequest`)

| Parameter | Rules |
| --- | --- |
| `status` | optional; trimmed/lowercased; must be a valid `SubscriptionOrderStatus` value (`422` otherwise) |
| `page` | optional integer `>= 1` |
| `per_page` | optional integer `1..100`, default `20` |

List response (`200`):

```json
{
  "orders": [
    {
      "id": 42,
      "order_number": "SO-20270101-A1B2C3D4",
      "status": "pending_payment",
      "status_label": "Payment awaiting",
      "house_id": "3bc3d1d9-3b9b-470a-9397-72a6d920acb4",
      "plan": {
        "id": 2,
        "name": "Professional",
        "slug": "professional",
        "description": "For growing houses"
      },
      "billing_cycle": "monthly",
      "duration_days": 30,
      "plan_price": "1000.00",
      "plan_discount": "100.00",
      "subtotal": "900.00",
      "coupon_code": "WELCOME10",
      "coupon_discount": "90.00",
      "total_discount": "190.00",
      "tax_amount": "0.00",
      "total": "810.00",
      "currency": "BDT",
      "order_date": "2027-01-01T10:00:00+00:00",
      "created_at": "2027-01-01T10:00:00+00:00",
      "expires_at": "2027-01-02T10:00:00+00:00",
      "updated_at": "2027-01-01T10:00:00+00:00"
    }
  ],
  "meta": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 20,
    "total": 1
  }
}
```

Order ordering is newest first (`created_at DESC, id DESC`).

### Order detail response (`200`)

Same fields as list item plus:

- `plan.features`: frozen list of `{id, name, slug}` from `plan_snapshot`;
- `plan.limits`: frozen limits map from `plan_snapshot` (empty limits serialize as `{}`);
- `plan_snapshot`: exact stored plan snapshot;
- `pricing_snapshot`: exact stored pricing/cycle/coupon calculation snapshot.

All amounts come from stored order rows/snapshots; current plan prices are never re-read for historical orders.

### Checkout confirm response (`201`)

`POST /api/house/checkout/confirm` now returns the same order payload with:

- `status`: `pending_payment`
- `status_label`: `Payment awaiting`
- `order_date`, `created_at`, `expires_at`
- existing amount/plan fields unchanged.

### Errors

- `409` duplicate unresolved order during checkout: `A pending checkout already exists for this House.`
- `409` invalid order cancellation/transition: descriptive `message` (for example `Only pending payment orders can be cancelled (current status: cancelled).` or `Expired orders cannot be cancelled.`).
- `409` expired payment attempt: `Expired orders cannot accept payment.`
- `404` missing or another House's order.
- `422` invalid list filters (`errors.status`, `errors.per_page`, etc.).

## 8. Audit logging

`AuditLogService` events added in Phase 03:

| Event | Subject | old_values | new_values | Actor |
| --- | --- | --- | --- | --- |
| `subscription_order.expired` | SubscriptionOrder | `status` | `status`, `order_number`, `expires_at` | `null` (system) |
| `subscription_order.cancelled` | SubscriptionOrder | `status` | `status`, `order_number`, `expires_at` | House Admin user |
| `subscription_order.payment_submitted` | SubscriptionOrder | `status` | `status`, `order_number`, `expires_at` | actor passed by future payment service |
| `subscription_order.paid` | SubscriptionOrder | `status` | `status`, `order_number`, `expires_at` | actor passed by future payment service |

`subscription_order.created` (Phase 02) additionally includes `expires_at` in `new_values`; its `status` is `pending_payment`.

## 9. Authorization matrix (updated)

| Capability | Super Admin | House Admin | Other House members / guests |
| --- | --- | --- | --- |
| List/view own House orders (`orders.view`) | No (`403` on House API) | Yes | No (`403`/`401`) |
| Cancel own House `pending_payment` order (`orders.cancel`) | No | Yes | No |
| View another House's order | No | No (`404`) | No |

- `orders.view` and `orders.cancel` are ordinary Spatie permissions, not built-in roles; grant them per House via the existing permissions/roles admin UI.
- Live local dummy data assigns both permissions to the House Admin member alongside `plans.view`.

## 10. Business rules & acceptance mapping

| Rule / acceptance criterion | Implementation |
| --- | --- |
| Unique order number | Existing unique column + `CheckoutService::generateOrderNumber()` |
| House ID mandatory | House context FK + `BelongsToHouse` create guard |
| Order amount immutable | Model `IMMUTABLE_FIELDS` guard throws `LogicException`; API never accepts order edits |
| Paid order cannot be edited | Terminal-status guard throws `LogicException`; service transitions reject changing paid orders |
| Order date & expiry stored | `created_at`/`order_date`, `expires_at` set at creation |
| Unpaid order expires | `orders:expire` scheduled command + lazy expiry on House reads/checkout |
| Expired order rejects payment | `SubscriptionOrderService` transition/`markPaymentSubmitted` guard returns `409` |
| Payment/order status synchronization | All status changes go through `SubscriptionOrderService` transaction + audit; paid only via valid transition |
| House Admin sees own orders/details | `/api/house/orders` + `/api/house/orders/{order}` with `orders.view` |
| Cross-House access blocked | `HouseScope` + active House context; returns `404`; explicit tests |
| Previous orders permanently preserved | No delete path; `deleting` guard; cancelled/expired/paid remain in history; no state rewriting of historical orders |
| Concurrent duplicate orders prevented | Existing House row lock + unresolved status check; expired pending orders are expired before the check |

## 11. Tests

New feature suite: `backend/tests/Feature/SubscriptionOrderManagementTest.php` (8 tests):

1. House Admin list/view/cancel lifecycle, expiry timestamp, audit event, duplicate allowance after cancellation, history ordering/filtering/pagination, invalid filters, cancelling a non-pending order.
2. Cross-House `404` isolation, missing permissions `403`, Super Admin `403`, guest `401`.
3. Overdue order lazy expiry on show, expired cancel rejection, expiry audit, overdue order no longer blocks new checkout, expired status filter.
4. `orders:expire` command expires overdue orders across multiple Houses, leaves a fresh order pending, writes audit rows.
5. `pending_payment → payment_submitted → paid` synchronized transitions, unresolved order blocks new checkout, paid order allowed to be followed by new order, amount/snapshot/order-date immutability, no deletion, paid terminal guard, audit events.
6. Overdue/expired order rejects payment submission, persists expiry, and allows a replacement checkout afterward.
7. Overdue order cancellation transition persists expiry and reports the cancellation-specific `409` error without writing a cancelled audit row.
8. Detailed order payload serializes empty plan limits as JSON objects (`{}`) for both `plan.limits` and `plan_snapshot.limits`.

Existing Phase 02 suite `PlanCheckoutTest` was updated to assert `pending_payment`; full backend suite passes.

## 12. Future-phase hooks

- **Phase 04 payments:** create payment records inside a transaction and call `SubscriptionOrderService::markPaymentSubmitted()` / `markPaid()` (or use `transition()` with a valid state); on payment failure/retry keep status synchronized and never mutate order amounts/snapshots.
- **Invoices/receipts:** read stored `subscription_orders` amounts, currency, `plan_snapshot`, and `pricing_snapshot`; do not recalculate historical prices from current `plan_prices`.
- **Subscriptions/entitlements:** only activate from a `paid` order; preserve `plan_price_id` and snapshot link.
- **UI phase:** add typed order list/detail client calls reusing the existing payload shape (`orders`, `meta`, `order`) and permissions `orders.view` / `orders.cancel`.
