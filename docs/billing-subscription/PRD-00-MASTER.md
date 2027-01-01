# Billing & Subscription System — Master PRD

This document defines the shared architecture, standards, and cross-phase contracts for the OrangeFlow billing and subscription system. Each phase has its own implementation-ready PRD in this directory and must follow the rules below.

## 1. Document index

| Phase | PRD | Status |
| --- | --- | --- |
| 01 | [Plan & Pricing Management](PRD-01-PLAN-PRICING.md) | Implemented |
| 02 | [Plan Selection & Checkout](PRD-02-PLAN-SELECTION-CHECKOUT.md) | Implemented |
| 03 | [Subscription Order Management](PRD-03-SUBSCRIPTION-ORDER-MANAGEMENT.md) | Implemented |
| 04 | [Manual Payment System](PRD-04-MANUAL-PAYMENT-SYSTEM.md) | Implemented |
| 05 | [Payment Verification](PRD-05-PAYMENT-VERIFICATION.md) | Implemented |
| 06 | [Subscription Activation & Access Control](PRD-06-SUBSCRIPTION-ACTIVATION-ACCESS-CONTROL.md) | Implemented |
| 07 | [Renewal Management](PRD-07-RENEWAL-MANAGEMENT.md) | Implemented |
| 08 | [Upgrade & Downgrade Management](../superpowers/specs/2027-01-01-prd08-plan-change-management-design.md) | Implemented |
| 09 | [Invoice & Billing History](PRD-09-INVOICE-BILLING-HISTORY.md) | Implemented |
| 10 | [Notifications & Automated Expiry](PRD-10-NOTIFICATIONS-AUTOMATED-EXPIRY.md) | Implemented |
| 11 | [Testing, Security & Deployment](PRD-11-TESTING-SECURITY-DEPLOYMENT.md) | Implemented |
| 12 | Separate PRD added when specified | Reserved |

## 2. Product goals

- Let Super Admins manage purchasable plans, billing cycles, prices, features, and limits.
- Expose a stable public pricing API for landing-page and upgrade flows.
- Let House Admins compare purchasable plans, apply coupons, review a server-calculated checkout summary, and confirm checkout to create a pending-payment Subscription Order.
- Manage Subscription Order status, expiry, cancellation, and permanent order history per House.
- Let Super Admins configure manual payment methods/instructions/logos and let House Admins submit secure manual payments with private proof storage, duplicate-transaction prevention, and permanent history.
- Let Super Admins verify manual payments from a dashboard, inspect private proofs, approve or reject with a reason, and preserve verification audit rows and House Admin notifications.
- Activate a House subscription automatically inside payment approval, enforce plan-based feature access with backend middleware, expire overdue subscriptions, and show a House subscription dashboard.
- Let House Admins renew active or expired subscriptions through renewal checkout and the existing manual payment workflow, extending active periods without interruption or restarting expired periods from approval, with permanent renewal history.
- Provide a reliable foundation for later invoicing and usage-limit phases.
- Preserve historical pricing and feature data: already-created subscriptions and orders must never change when a plan is edited.

## 3. Shared architecture

### 3.1 Backend

- Laravel REST API under `backend/`, auto-prefixed with `/api`.
- Controllers stay thin; write flows live in service classes under `App\Services`.
- Validation lives in Form Requests; authorization uses Policies, middleware, and Spatie permissions.
- Business writes run inside `DB::transaction`.
- Standard JSON envelopes: `{ "plan": ... }`, `{ "plans": [...] }`, `{ "feature": ... }`, `{ "features": [...] }`, `{ "coupon": ... }`, `{ "coupons": [...] }`, `{ "checkout": ... }`, `{ "order": ... }`, `{ "orders": [...], "meta": {...} }`, `{ "payment_method": ... }`, `{ "payment_methods": [...] }`, `{ "payment": ... }`, `{ "payments": [...], "meta": {...} }`, `{ "subscription": ... }`, `{ "renewals": [...], "meta": {...} }`, `{ "checkout": ..., "renewal": ... }` for renewal preview, `{ "summary": ... }`, `{ "message": ... }`, `{ "code": ... }` for subscription middleware blocks (`subscription_inactive` / `feature_unavailable`), validation errors return `422` with `errors`.
- Authentication uses Sanctum session cookies with CSRF protection; mutations require `X-XSRF-TOKEN`.
- Role checks:
  - Super Admin: `User::isSuperAdmin()` (`legacy_role === 'super_admin'`) and `EnsureSuperAdmin` middleware for `/api/admin/*`.
  - House-scoped access: authenticated session + active user + OTP-not-blocked + `InitializeHouseTenancy` + Spatie permission (`can:<permission>`) with `house_id` team context.
- Sensitive and low-cost endpoints are rate-limited with named `throttle:<limit>,1,<bucket>` middleware.

### 3.2 Data & money rules

- PostgreSQL 17 in Docker; schema changes only through Laravel migrations.
- Money is stored as `decimal(12,2)` and exposed as strings; all arithmetic uses `bcmath` via the shared `App\Support\Money` helper (`normalize`, `compare`, `add`, `subtract`, `percentageOf`, cents helpers), never floats.
- Financial/immutable records (pricing history, subscription orders, payment submissions, subscriptions, subscription renewals, later invoices) must never be updated in place. Edit flows insert new versioned rows and retire the previous row with `is_current = false`; orders store immutable `plan_snapshot` and `pricing_snapshot` plus the exact `plan_price_id`; payment submissions store immutable financial fields and a `payment_method_snapshot`; subscriptions store immutable dates, plan identity, `plan_snapshot`, and `price_snapshot` (only the controlled renewal method may update the period/dates/status); subscription renewals are immutable history records.
- Plan prices share a single implicit currency; Phase 02 pins `currency = 'BDT'` on `subscription_orders` and Phase 04 copies it to `payment_submissions`.
- Destructive deletes are avoided for configured plans: archive via `deleted_at` soft delete, blocked while active/trialing subscriptions reference the plan. Subscription orders, payment submissions, and subscriptions are financial records and are never deleted by application code; payment methods with submission history are not deleted.
- Payment method logos are public assets re-encoded to WebP on `filesystems.payment_logo_disk` (`public` by default); payment proofs are re-encoded to WebP on the private `billing.payment_proof_disk` (`local` default) and are only streamed through an authorized House endpoint.

### 3.3 Audit logging

- `activity_logs` stores `user_id`, `event`, `auditable_type`, `auditable_id`, `old_values`, `new_values`, `ip_address`, timestamps.
- `App\Services\AuditLogService::record()` is the shared writer; every state-changing billing action writes an audit row inside the same transaction.
- Current events: `plan.created`, `plan.updated`, `plan.archived`, `feature.created`, `coupon.created`, `coupon.updated`, `subscription_order.created`, `subscription_order.expired`, `subscription_order.cancelled`, `subscription_order.payment_submitted`, `subscription_order.paid`, `payment_method.created`, `payment_method.updated`, `payment.submitted`, `payment.approved`, `payment.rejected`, `subscription.activated`, `subscription.expired`, `subscription.cancelled`, `subscription.suspended`, `subscription.renewed`. Later phases append their own `*.created`, `*.updated`, `*.cancelled` events.
- Payment approval also writes a database notification (`PaymentApprovedNotification`) for active House members and dispatches `PaymentApproved` after commit; rejection dispatches `PaymentRejected`.
- Audit `old_values`/`new_values` never contain secrets or raw credentials.

### 3.4 Shared services (do not duplicate)

| Service | Responsibility |
| --- | --- |
| `App\Services\AuditLogService` | Write activity log rows for audited events |
| `App\Services\PlanService` | Plan create/update/archive, price versioning, feature/limit sync |
| `App\Services\FeatureService` | Feature catalog creation |
| `App\Services\CouponService` | Coupon create/update/list payloads and coupon validation/discount calculation |
| `App\Services\CheckoutService` | Authoritative checkout pricing, coupon application, pending-checkout lock, order creation with snapshots, unique order number, `expires_at`, and renewal order creation (`order_type = renewal`, `renewal_subscription_id`) |
| `App\Services\SubscriptionOrderService` | Order expiration, House cancellation, guarded status transitions, and status audit logging |
| `App\Services\PaymentMethodService` | Manual payment method create/update, logo replacement/removal, audit logging |
| `App\Services\PaymentMethodLogoService` | Secure WebP logo processing/storage on public disk |
| `App\Services\PaymentProofService` | Secure WebP proof processing/storage on private disk, cleanup, authorized streaming |
| `App\Services\PaymentSubmissionService` | Validated manual payment submission, amount equality, duplicate transaction prevention, order/payment status synchronization, audit logging |
| `App\Services\PaymentVerificationService` | Super Admin payment approval/rejection with row locks, amount equality, order paid sync, subscription activation inside the approval transaction, verification audit, notification, and post-commit events |
| `App\Services\SubscriptionService` | Automatic subscription activation from paid orders, renewal extension/restart from paid renewal orders with immutable renewal records, one-active-per-House supersession, expiry, dashboard current/active lookup, guarded status transitions, tenant context handling, audit logging |
| `App\Services\RenewalService` | Renewal eligibility/current-subscription checks, renewal preview/confirm orchestration, paginated House renewal history |
| `App\Http\Middleware\EnsureActiveSubscription` / `EnsureFeatureAccess` | `subscription.active` / `subscription.feature` backend access control for House feature APIs |
| `App\Support\Money` | Shared bcmath decimal money arithmetic/formatting (`decimal(12,2)` strings) |
| Later phases | Invoice and entitlement services must reuse `AuditLogService`, `Money`, `SubscriptionService`, `Subscription` snapshots, `SubscriptionOrderService` status transitions, and immutable order/payment/subscription rows instead of re-implementing pricing, payment, subscription, or plan state rules |

### 3.5 Authorization matrix

| Capability | Super Admin | House Admin (`plans.view` / `orders.*` / `payments.*` in active House) | Other users / guests |
| --- | --- | --- | --- |
| Manage plans & prices (admin API, UI) | Yes | No | No |
| Manage feature catalog | Yes | No | No |
| View active purchasable plans | No (use public/admin API) | Yes through the House API; other members can view the public catalog read-only | Public catalog only; checkout still requires `plans.view` |
| Manage coupons (`/api/admin/coupons`) | Yes | No | No |
| Preview/confirm House checkout (`/api/house/checkout/*`) | No | Yes (`plans.view`) | No |
| List/view own House orders (`/api/house/orders*`) | No (`403`) | Yes (`orders.view`) | No (`403`/`401`) |
| Cancel own House `pending_payment` order | No (`403`) | Yes (`orders.cancel`) | No (`403`/`401`) |
| Manage manual payment methods & logos (`/api/admin/payment-methods*`, `/admin/payment-methods`) | Yes | No | No |
| View active payment methods & payment config (`/api/house/payment-methods`) | No (`403`) | Yes (`payments.view`) | No (`403`/`401`) |
| Submit manual payment for own House order (`/api/house/orders/{order}/payments`) | No (`403`) | Yes (`payments.submit`) | No (`403`/`401`) |
| List/view own House payments & private proofs (`/api/house/payments*`) | No (`403`) | Yes (`payments.view`) | No (`403`/`401`; cross-House `404`) |
| Payment verification dashboard/queue/detail/private admin proofs (`/api/admin/payments*`, `/admin/payments`) | Yes | No (`403`) | No (`401`/`403`) |
| Approve or reject pending payments with reason (`/api/admin/payments/{payment}/approve|reject`) | Yes | No (`403`) | No (`401`/`403`) |
| View House subscription dashboard (`/api/house/subscription`, `/billing/subscription`) | No (`403`; redirected from House UI) | Yes (`subscriptions.view`, own House, even when expired) | No (`401`/`403`) |
| List/check paid features (`/api/house/features*`) | No (`403`) | Yes only with active/trialing subscription and feature in plan snapshot (`subscriptions.view`) | No (`401`/`403`) |
| Renewal preview/order (`POST /api/house/subscriptions/{id}/renewal/preview|confirm`, `/billing/renewal`) | No (`403`) | Yes for own current active/trialing/expired subscription (`subscriptions.view`; cross-House `404`) | No (`401`/`403`) |
| View renewal history (`GET /api/house/renewals`, `/billing/subscription` history table) | No (`403`) | Yes, own House only (`subscriptions.view`) | No (`401`/`403`) |
| Open House `/billing/plans`, `/billing/checkout`, `/billing/payments*`, `/billing/subscription`, `/billing/renewal` UI | Redirected to admin pages | Yes (API still enforces permission; billing stays available when expired) | Plans catalog is read-only; other billing actions remain unavailable |
| Public pricing API | Public | Public | Public |
| View archived/inactive plans | Yes (admin API only) | No | No |

Notes:
- `plans.view`, `orders.view`, `orders.cancel`, `payments.view`, `payments.submit`, and `subscriptions.view` are normal Spatie permissions managed from the existing permissions/roles admin UI for each House. They are not built-in roles; a House Admin gets access by having the permissions in the active House context.
- Super Admin receives policy bypass through `AppServiceProvider`, controls admin payment methods via `/api/admin/payment-methods*` and payment verification via `/api/admin/payments*`, and is rejected by `InitializeHouseTenancy` on House-scoped endpoints.
- Super Admin verifies manual payments. Gateway payments are approved only after server-side provider verification; automated approvals keep `verified_by` null and record `verification_source = gateway` in the audit row. House payment rows expose `verified_by`, `verified_at`, and `rejection_reason` for transparency, and active House members receive a database notification on approval.

## 4. Cross-phase invariants

1. A plan is purchasable only when `is_active = true`, not soft-deleted, and has at least one current price row.
2. Editing a plan never mutates an existing `plan_prices` row's financial fields (`plan_id`, `billing_cycle`, `price`, `discount`, `duration_days`, `version`). The model throws `LogicException` if code attempts it.
3. Orders snapshot the exact `plan_prices.id` plus immutable `plan_snapshot` (plan identity, features, limits) and `pricing_snapshot` (version, cycle, duration, amounts, coupon); later phases must never re-read the latest price to calculate historical amounts and must not mutate existing order rows/snapshots.
4. Archiving is soft delete only. Phase 01 requires the plan to be inactive first; when subscriptions exist (later phase), archiving must also be blocked while any active subscription references that plan. Orders reference plans/prices with `restrictOnDelete`.
5. The public pricing API and House plans view expose only active, non-archived, currently-priced plans.
6. All money comparisons/calculations use `App\Support\Money`/bcmath; API responses return decimal strings (`"1000.00"`), never floats. Prices submitted by clients are never trusted.
7. Order creation sets `status = pending_payment` and `expires_at = created_at + billing.order_expiry_hours` (default 24h). At most one unresolved order (`pending_payment` or `payment_submitted`) may exist per House; the check runs with a `House` row lock inside the order-creation transaction after expiring overdue orders, and returns `409` on conflict. `paid`, `cancelled`, and `expired` orders do not block a new checkout/renewal order.
8. Checkout totals are authoritative server-side: `subtotal = plan_price - plan_discount`; coupon applies to `subtotal` with validity/minimum/max cap/subtotal cap; `tax_amount = 0.00` until a later tax phase; `total = subtotal - coupon_discount + tax`; `total_discount = plan_discount + coupon_discount`.
9. Subscription order statuses are `pending_payment`, `payment_submitted`, `paid`, `cancelled`, `expired`. Allowed transitions: `pending_payment → payment_submitted | cancelled | expired`; `payment_submitted → paid | cancelled`; `paid`, `cancelled`, `expired` are terminal. Only `pending_payment` orders auto-expire; expired/overdue orders reject payment submission with `409`.
10. Order financial fields, identity fields, and snapshots are immutable after creation; terminal orders cannot be modified; orders can never be deleted by application code. All status changes go through `SubscriptionOrderService` inside a transaction with an audit row.
11. `orders:expire` is scheduled every minute (`withoutOverlapping`) and also runs lazily before House order reads, cancellation, and checkout confirmation, so overdue orders cannot block new checkouts even before the scheduler runs.
12. House order APIs (`orders.view` for list/show, `orders.cancel` for cancellation) are House-scoped; another House's order returns `404`, and previous orders remain visible permanently in history.
13. Manual payment methods have `payment_type` in `bkash`, `nagad`, `bank_transfer`, `other`; `bkash` and `nagad` require a sender number, while bank transfer and other accept it optionally. Inactive methods cannot receive new submissions and are hidden from House listings. Payment methods are not deleted; logo replacement/removal cleans up prior public files.
14. A payment submission is accepted only for a House's `pending_payment` non-expired order, with an amount exactly equal to the order total (bcmath `Money::compare`), an active method, and a globally unique normalized (`trim` + uppercase) `transaction_id`. On success the payment becomes `pending_verification` and the order transitions to `payment_submitted` inside one transaction with audit rows; subscription activation does not occur in Phase 04.
15. Payment submissions store an immutable `payment_method_snapshot` and immutable financial/transaction/proof fields; they cannot be deleted and new submissions are always forced to `pending_verification`. No House approval endpoint exists; payment verification is a future phase.
16. Payment proofs are never publicly accessible: they are stored on the private `billing.payment_proof_disk`, re-encoded to WebP preserving aspect ratio, and streamed only through `GET /api/house/payments/{payment}/proof` with House scoping and `payments.view`.
17. Payment submission history remains visible permanently per House, with list filters by status/order and pagination; another House's payment or proof returns `404`. Proof fetch failures do not expose paths or stack traces.
18. Manual payment verification is restricted to Super Admins. Approval requires the payment to be `pending_verification`, payment amount and currency to equal the authoritative order total (`Money::compare`), and the order to be transitionable to `paid`; the payment row and order row are locked inside one DB transaction. Blocked cases return `409` and change nothing. Gateway payment approval is allowed only after server-side provider verification.
19. Approval marks the order `paid` through `SubscriptionOrderService::markPaid()` (with `subscription_order.paid` audit), writes a `payment.approved` audit (previous/new status, verification source, reviewer, time, rejection reason null), dispatches `PaymentApproved` after commit, and sends a database notification to active House members. Manual approval sets `verified_by` to the Super Admin; automated gateway approval leaves it null.
20. Manual rejection requires a non-empty `rejection_reason` (`422` otherwise), sets payment `rejected` with `verified_by`/`verified_at`/reason, writes `payment.rejected` audit (previous/new status, reviewer, time, reason), dispatches `PaymentRejected` after commit, and leaves order status unchanged in Phase 05.
21. Approved and rejected payments are terminal and immutable: no edit/delete path exists, model guards block modification/deletion, and verification metadata can only be written together with a status change. Duplicate approve/reject attempts return `409`.
22. Subscription activation and invoice generation are not persisted in Phase 05; Phase 06 activates subscriptions synchronously inside the approval transaction, while `PaymentApproved` remains a post-commit hook for later listeners. The only API for approval/rejection is under `auth:sanctum` + `EnsureSuperAdmin` (`/api/admin/payments/{payment}/approve|reject`); no House approval route exists.
23. A House subscription is created only by `SubscriptionService::activateFromPaidOrder()` inside payment approval (`PaymentVerificationService::approve()`); no HTTP route creates or activates subscriptions manually, and an order must be `paid` and its House active. Activation is idempotent per `subscription_order_id`.
24. Subscription dates are inclusive: `start_date = today`, `end_date = start_date + duration_days - 1`; access requires status `active`/`trialing` and either `end_date >= today` or an applicable `grace_ends_at >= today`; `remaining_days` counts through the later of the paid end date and grace end date; a subscription expires when both dates are before today.
25. Subscription statuses are `pending`, `active`, `expired`, `cancelled`, `suspended`, `trialing`. Allowed transitions: `pending → active | trialing | cancelled | expired`; `trialing → active | expired | cancelled | suspended`; `active → expired | cancelled | suspended`; `suspended → active | expired | cancelled`; `expired`/`cancelled` are terminal. Only `active`/`trialing` grant access. One primary `active` subscription per House is enforced by the service supersession step and a partial unique index `subscriptions_one_active_per_house`; a new activation cancels any existing `active`/`trialing` subscription with reason `Superseded by a new subscription` and writes `subscription.cancelled`.
26. Subscription `plan_snapshot` and `price_snapshot` are immutable and copied from the paid order/payment at activation; features and limits always come from the snapshot, so later plan edits never change historical access. Subscription identity, dates, and snapshots cannot be updated directly; terminal subscriptions cannot be modified; subscriptions can never be deleted. The only controlled exception is `Subscription::applyRenewalPeriod()` used by the Phase 07 renewal flow to update the period/status and reactivate an expired subscription.
27. Expiry runs lazily before subscription dashboard/feature checks and via `subscriptions:expire` every minute (`withoutOverlapping`), transitions overdue `active`/`trialing` rows to `expired` with actor `null` and `subscription.expired` audit, and skips inactive Houses. An expired House is blocked from paid feature APIs (`403`, `code = subscription_inactive`) while billing APIs (`/api/house/plans`, `/orders*`, `/payments*`, `/payment-methods`) and `GET /api/house/subscription` remain accessible.
28. House subscription/feature APIs require `subscriptions.view` in active House context plus `subscription.active`/`subscription.feature` middleware as applicable; feature checks require the route slug to exist in the frozen plan snapshot (`403`, `code = feature_unavailable` otherwise). Access control is backend-authoritative; Super Admin is rejected by House tenancy on these routes and is not restricted by House subscriptions.
29. `/api/house/subscription` returns `{ "subscription": null }` when no subscription exists, otherwise the latest active/trialing record or most recent historical record with `features` (accessible only) and `plan_features` (full snapshot). Another House's data is never visible due to `BelongsToHouse` / `HouseScope`.
30. A renewal order is a normal `SubscriptionOrder` with immutable `order_type = renewal` and `renewal_subscription_id` pointing to the current subscription; `CheckoutService::confirmRenewal()` reuses the subscription plan's current prices, coupons, snapshots, order expiry, and pending-order locking. Renewal preview/confirm never extends a subscription by itself.
31. Renewal is allowed only for the current subscription of an active House with status `active`, `trialing`, or `expired`; `pending`, `suspended`, and `cancelled` return `409`. At most one unresolved order exists per House and at most one unresolved renewal order per subscription (`409` `A renewal order is already pending for this subscription.`); `subscription_renewals.subscription_order_id` is unique.
32. Renewal payments use the existing manual payment submission and Super Admin verification routes. A rejected or unapproved payment never extends/restarts a subscription; only approval inside `PaymentVerificationService::approve()` applies renewal atomically with payment approval and order `paid`.
33. Active/trialing renewal extends from the day after the current inclusive end date: `new_start = previous_end_date + 1 day`, `new_end = new_start + duration_days - 1`; the same subscription stays active with unchanged `start_date`/`activated_at`, so access is uninterrupted and the one-active-per-House index remains intact. `renewal_type = extension`.
34. Expired/overdue renewal restarts on the approval date: `new_start = today`, `new_end = today + duration_days - 1`; the same subscription becomes `active` with `start_date = new_start`, `end_date = new_end`, `activated_at = approval time`, `cancelled_at = null`. `renewal_type = restart`.
35. Every approved renewal writes an immutable `subscription_renewals` row preserving `previous_status`, previous/new dates, duration, cycle, amount, currency, order/payment IDs, plan/price snapshots, approver, and approval time, plus a `subscription.renewed` audit. Renewal records cannot be updated or deleted; sequential renewals preserve each prior record; duplicate approval is `409`/idempotent and cannot double-extend.
36. Renewal history (`GET /api/house/renewals`) is paginated and House-scoped (newest approval first). Renewal UI shows the option/history on `/billing/subscription` and server-calculated renewal checkout on `/billing/renewal`; after order creation the House Admin continues through the existing payment submission screen; Super Admin verifies through the existing admin payment endpoints.

## 5. Testing & verification standard

- Backend feature tests use PHPUnit `RefreshDatabase` with SQLite in-memory, JSON requests, and `Origin: http://localhost:3000` in `setUp()`.
- Each phase adds focused feature tests for authorization, validation, business rules, immutability, and rate limiting where applicable. Current billing suites: `PlanManagementTest`, `PlanPricingApiTest` (Phase 01), `PlanCheckoutTest` (Phase 02), `SubscriptionOrderManagementTest` (Phase 03), `ManualPaymentSystemTest` (Phase 04), `PaymentVerificationTest` (Phase 05), `SubscriptionActivationTest` (Phase 06), `RenewalManagementTest` (Phase 07), `PlanChangeManagementTest` (Phase 08), `InvoiceBillingHistoryTest` (Phase 09), `NotificationAutomationTest` (Phase 10), and the Phase 11 suites `BillingCalculationTest`, `BillingTenantIsolationTest`, `BillingConcurrencyTest`, `BillingSecurityTest`, `PaymentGatewayManagementTest`, `GatewayCheckoutFlowTest`, `GatewayWebhookTest`, and `AutoRenewalTest`, plus unit tests `MoneyTest` and `BillingCycleTest`.
- Production deployment, queue, scheduler, storage, logging, monitoring, and backup/recovery procedures are documented in [`docs/deployment.md`](../deployment.md).
- Required checks before reporting done:
  - `docker compose exec app php artisan test`
  - `php backend/vendor/bin/pint --dirty --format agent` (host) or Pint on changed backend paths inside the app container when the host lacks PHP
  - `npm run lint` and `npm run build` in `frontend/`
