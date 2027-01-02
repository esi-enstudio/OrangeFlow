# PRD 07 — Renewal Management

Status: Implemented and reviewed (renewal checkout APIs, manual payment reuse, atomic extension/restart on approval, immutable renewal history, House renewal UI, feature + Playwright tests).

Related: [Master PRD](PRD-00-MASTER.md) · [PRD 03 — Subscription Order Management](PRD-03-SUBSCRIPTION-ORDER-MANAGEMENT.md) · [PRD 04 — Manual Payment System](PRD-04-MANUAL-PAYMENT-SYSTEM.md) · [PRD 05 — Payment Verification](PRD-05-PAYMENT-VERIFICATION.md) · [PRD 06 — Subscription Activation & Access Control](PRD-06-SUBSCRIPTION-ACTIVATION-ACCESS-CONTROL.md)

## 1. Objective

Let a House Admin renew the current active or expired subscription through the existing manual payment workflow:

- Show a renewal option for active and expired subscriptions.
- Calculate renewal checkout totals from the current plan price and selected billing cycle on the server.
- Create a renewal Subscription Order that uses the existing manual payment submission and Super Admin verification flow.
- Extend an active subscription from the day after its current end date without interrupting access.
- Restart an expired subscription from the payment approval date.
- Preserve every approved renewal as immutable renewal history and never extend before payment approval.

## 2. Scope

### In scope

- `subscription_orders` renewal columns (`order_type`, `renewal_subscription_id`).
- Immutable `subscription_renewals` history table and `SubscriptionRenewal` model.
- `RenewalService` for eligibility, duplicate-pending checks, preview metadata, confirmed renewal orders, and paginated history.
- `CheckoutService::confirmRenewal()` reusing pricing, coupon, snapshot, expiry, and pending-order locking rules.
- `RenewalController` + requests under `subscriptions.view`:
  - `GET /api/house/renewals`
  - `POST /api/house/subscriptions/{subscription}/renewal/preview`
  - `POST /api/house/subscriptions/{subscription}/renewal/confirm`
- Atomic renewal application inside `PaymentVerificationService::approve()` through `SubscriptionService::activateFromPaidOrder()`.
- Controlled subscription period update (`Subscription::applyRenewalPeriod`) for extension/restart while normal direct date/status writes remain blocked.
- Renewal history audit event `subscription.renewed`.
- House UI: "Renew subscription" actions and renewal history table on `/billing/subscription`; renewal checkout page `/billing/renewal`; typed client functions in `frontend/src/lib/subscription.ts`.
- Focused feature tests for active extension, expired restart, rejection without extension, duplicate prevention, authorization, cross-House isolation, and history preservation.

### Out of scope (later phases)

- Automatic renewal, saved cards, gateway payments, partial payments, refunds.
- Reopening/resubmitting a rejected renewal payment order (Phase 05 policy remains: rejection leaves the order `payment_submitted`).
- Plan change/upgrade during renewal (renewal uses the subscription's plan and current purchasable prices).
- Super Admin renewal management UI, manual date edits, pause/resume, or prorated adjustments.
- Renewal reminder notifications or emails.

## 3. Dependencies from PRD-03 / PRD-04 / PRD-05 / PRD-06

- `SubscriptionOrder` lifecycle, immutable financial snapshots, unique order numbers, expiry window, and one-unresolved-order-per-House rule.
- `PaymentSubmissionService::submit()` and `PaymentVerificationService::approve()/reject()` unchanged; renewal payments use the same `/api/house/orders/{order}/payments` and `/api/admin/payments/{payment}/approve|reject` routes.
- `Subscription`, `SubscriptionStatus`, `SubscriptionService::activateFromPaidOrder()`, `Subscription::hasAccess()`, tenant scoping, middleware, and audit logging.
- `CheckoutService` pricing/coupon/snapshot rules and `FormatsOrderPayloads`.
- Spatie permission `subscriptions.view` in the active House context.

## 4. Data model

### Migration `2027_01_01_100000_add_renewal_to_subscription_orders_table.php`

| Column | Type | Rules |
| --- | --- | --- |
| `order_type` | string(20) default `new` | `new` or `renewal`; immutable after creation |
| `renewal_subscription_id` | bigint nullable FK → `subscriptions.id` | `restrictOnDelete`; set only for renewal orders; immutable after creation |

Indexes: `(house_id, order_type)`, `renewal_subscription_id`.

`SubscriptionOrder` adds constants `TYPE_NEW = 'new'`, `TYPE_RENEWAL = 'renewal'`, `isRenewal()`, `renewalSubscription()` relation, and includes both new fields in immutable fields. Existing rows default to `new`.

### Migration `2027_01_01_100001_create_subscription_renewals_table.php`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | |
| `house_id` | string FK → `tenants.id` | `cascadeOnDelete`; House scoped |
| `subscription_id` | bigint FK → `subscriptions.id` | `restrictOnDelete` |
| `subscription_order_id` | bigint unique FK → `subscription_orders.id` | `restrictOnDelete`; one renewal per paid order |
| `payment_id` | bigint nullable FK → `payment_submissions.id` | `restrictOnDelete`; approved payment |
| `renewal_type` | string(20) | `extension` or `restart` |
| `previous_status` | string(20) | Status before renewal (`active`, `trialing`, or `expired`) |
| `previous_start_date` / `previous_end_date` | date nullable | Previous period preserved verbatim |
| `new_start_date` / `new_end_date` | date | New period dates |
| `duration_days` | unsigned integer | Duration copied from renewal order |
| `billing_cycle` | string(20) | Cycle copied from renewal order |
| `amount` | decimal(12,2) | Paid renewal order total |
| `currency` | string(3) default `BDT` | |
| `plan_snapshot` | JSON | Plan identity/features/limits from renewal order |
| `price_snapshot` | JSON | Renewal pricing snapshot plus order/payment references |
| `approved_by` | bigint nullable FK → `users.id` | `nullOnDelete`; Super Admin who approved payment |
| `approved_at` | timestamp | Approval timestamp |
| timestamps | | |

Indexes: `(house_id, approved_at)`, `(subscription_id, approved_at)`.

### `App\Models\SubscriptionRenewal`

- Uses `BelongsToHouse`; fillable schema fields; casts dates, `amount:decimal:2`, snapshots arrays, `approved_at` datetime.
- Immutable records: any update throws `LogicException`; deletion always throws `LogicException`.
- Relations: `subscription()`, `order()` (`subscription_order_id`), `payment()`, `approvedBy()` (loads reviewer without `UserHouseScope`).

### Subscription model renewal guard

- `Subscription::applyRenewalPeriod(?string $startDate, string $endDate, ?DateTimeInterface $activatedAt = null)` is the only controlled way to update a subscription period.
- The method allows only statuses `active`, `trialing`, or `expired`; sets status `active`, clears `cancelled_at`, optionally updates `start_date`/`activated_at`, and always updates `end_date`.
- A private `renewalMutation` flag bypasses the normal immutable/terminal guards only for this method call and resets in `finally`. All direct writes to immutable fields/terminal statuses still throw as in Phase 06.
- Snapshots (`plan_snapshot`, `price_snapshot`) and original `subscription_order_id` remain immutable; renewal snapshots live in `subscription_renewals`.

## 5. Renewal flow

### Eligibility and duplicate prevention

- Only the **current** subscription of an active House can be renewed (`RenewalService::assertRenewable()` uses `SubscriptionService::currentForHouse()`, which also runs lazy expiry).
- Allowed statuses: `active`, `trialing` (access-granting, treated like active), `expired`. `pending`, `suspended`, and `cancelled` are rejected with `409`.
- Renewal checkout requires `subscriptions.view` in the active House context; cross-House subscription IDs return `404` via `HouseScope`.
- Confirming a renewal locks the House row, expires overdue orders/subscriptions, and rejects:
  - `409` `A renewal order is already pending for this subscription.` when the subscription has an unresolved (`pending_payment` or `payment_submitted`) renewal order;
  - `409` `A pending checkout already exists for this House.` for any other unresolved order.
- `subscription_renewals.subscription_order_id` is unique, and `activateFromPaidOrder()` returns the existing subscription when a renewal record already exists for the order (idempotent), so duplicate approval cannot double-extend.
- Sequential renewals are allowed: a second renewal order after the first is paid extends/restarts from the updated dates.

### Renewal checkout (`CheckoutService::confirmRenewal`)

- Uses the subscription's `plan_id` with `buildCheckout()`: current active purchasable plan prices, plan discount, coupon, `tax_amount = 0.00`, and server-calculated total (same rules as new checkout).
- Creates a normal `SubscriptionOrder` with `order_type = renewal`, `renewal_subscription_id`, immutable snapshots, unique order number, `status = pending_payment`, and the configured `expires_at`.
- Audit `subscription_order.created` includes `order_type` and `renewal_subscription_id`.
- Preview response calculates renewal dates without persisting anything:
  - `mode = extension` when the subscription currently grants access and `end_date >= today`: estimated start = `end_date + 1 day`, estimated end = start + `duration_days - 1`.
  - `mode = restart` when expired/overdue: estimated start = today (actual start is the approval date), estimated end = start + `duration_days - 1`.
  - `starts_on_approval = true` only for `restart`.
- Renewal order creation does not change subscription dates, status, or access. Access stays uninterrupted for an active subscription while payment is pending.

### Payment and approval

- House Admin submits manual payment using existing `POST /api/house/orders/{order}/payments` (same validation, proof upload, duplicate transaction prevention, order `payment_submitted` transition).
- Super Admin approves/rejects using existing `/api/admin/payments/{payment}/approve|reject`.
- Rejection leaves the renewal order `payment_submitted` and changes no subscription dates or renewal history (Phase 05 resubmission policy).
- Approval runs inside `PaymentVerificationService::approve()`'s DB transaction: `SubscriptionService::activateFromPaidOrder()` detects `order->isRenewal()` and calls `applyRenewalFromPaidOrder()` after marking the order `paid`.
- If renewal application fails (for example subscription status changed to cancelled before approval), the exception rolls back payment approval, order `paid`, audit, and renewal changes (`409`).

### Extension vs restart calculation

- **Active/trialing extension:** `new_start = previous_end_date + 1 day`, `new_end = new_start + duration_days - 1`. The same subscription row stays active; `start_date` and `activated_at` stay unchanged; no access gap; only one active subscription per House remains. `renewal_type = extension`.
- **Expired/overdue restart:** `new_start = approval date (today)`, `new_end = new_start + duration_days - 1`. The same subscription row becomes active with `start_date = new_start`, `end_date = new_end`, `activated_at = approval time`, `cancelled_at = null`. `renewal_type = restart`.
- In both cases a `subscription_renewals` row preserves previous status/dates, new dates, order/payment/amount/currency/snapshots, and approver, and `subscription.renewed` is audited.

## 6. API contracts

### House endpoints (middleware: `auth:sanctum`, active user, OTP-not-blocked, `InitializeHouseTenancy`, `can:subscriptions.view`)

| Method | Path | Throttle | Purpose |
| --- | --- | --- | --- |
| GET | `/api/house/renewals` | `house-renewals` 60/min | Paginated approved renewal history for the House |
| POST | `/api/house/subscriptions/{subscription}/renewal/preview` | `house-renewal-preview` 60/min | Calculate renewal checkout totals and estimated period dates |
| POST | `/api/house/subscriptions/{subscription}/renewal/confirm` | `house-renewal-confirm` 20/min | Create a pending renewal Subscription Order |

`{subscription}` is numeric (`whereNumber`). Request body for preview/confirm:

| Parameter | Rules |
| --- | --- |
| `billing_cycle` | required, `monthly|quarterly|yearly` (trimmed/lowercased) |
| `coupon_code` | optional nullable string max 64 |

### Renewal preview response (`200`)

```json
{
  "checkout": {
    "plan": { "id": 1, "name": "Starter", "slug": "starter", "description": "..." },
    "billing_cycle": "monthly",
    "duration_days": 30,
    "plan_price": "500.00",
    "plan_discount": "0.00",
    "subtotal": "500.00",
    "coupon": null,
    "coupon_discount": "0.00",
    "total_discount": "0.00",
    "tax_amount": "0.00",
    "total": "500.00",
    "currency": "BDT"
  },
  "renewal": {
    "subscription_id": 2,
    "mode": "extension",
    "current_status": "active",
    "current_status_label": "Active",
    "current_start_date": "2027-01-01",
    "current_end_date": "2027-01-30",
    "estimated_start_date": "2027-01-31",
    "estimated_end_date": "2027-03-01",
    "starts_on_approval": false,
    "remaining_days": 30
  }
}
```

For an expired subscription, `renewal.mode` is `restart`, `current_status` is `expired`, estimated dates start on today (approval date), and `starts_on_approval` is `true`.

### Renewal confirm response (`201`)

```json
{ "order": { "...": "standard order payload", "order_type": "renewal", "renewal_subscription_id": 2, "status": "pending_payment" } }
```

`GET /api/house/orders` and `GET /api/house/orders/{order}` now also include `order_type` and `renewal_subscription_id` for every order (`new` orders have `renewal_subscription_id = null`).

### Renewal history response (`200`)

```json
{
  "renewals": [
    {
      "id": 1,
      "subscription_id": 2,
      "order_id": 8,
      "order_number": "SO-20270101-XXXXXXXX",
      "payment_id": 5,
      "transaction_id": "LIVE-REN-XXXXXXXXXX",
      "renewal_type": "extension",
      "previous_status": "active",
      "previous_status_label": "Active",
      "previous_start_date": "2027-01-01",
      "previous_end_date": "2027-01-30",
      "new_start_date": "2027-01-31",
      "new_end_date": "2027-03-01",
      "duration_days": 30,
      "billing_cycle": "monthly",
      "amount": "500.00",
      "currency": "BDT",
      "plan": { "id": 1, "name": "Starter", "slug": "starter" },
      "plan_snapshot": { "...": "..." },
      "price_snapshot": { "...": "..." },
      "approved_by": { "id": 1, "name": "Super Admin" },
      "approved_at": "2027-01-01T10:00:00+00:00",
      "created_at": "2027-01-01T10:00:00+00:00"
    }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 1 }
}
```

Newest approvals appear first. `page` and `per_page` (1..100) follow existing pagination rules.

### Errors

- Validation errors: `422` with `errors.billing_cycle`, `errors.coupon_code`, or `errors.plan_id` (plan not purchasable/cycle unavailable).
- Not current subscription: `409` `Only the current subscription can be renewed.`
- Not renewable status (`pending`, `suspended`, `cancelled`): `409` `Only active or expired subscriptions can be renewed (current status: <status>).`
- Duplicate pending renewal: `409` `A renewal order is already pending for this subscription.`
- Other pending order in House: `409` `A pending checkout already exists for this House.`
- Cross-House/unknown subscription: `404`.
- Guests: `401`; authenticated users without `subscriptions.view` or Super Admin in House context: `403`.

## 7. Audit logging

| Event | Subject | old_values | new_values | Actor |
| --- | --- | --- | --- | --- |
| `subscription_order.created` | SubscriptionOrder | `[]` | Existing order fields plus `order_type` (`renewal`/`new`) and `renewal_subscription_id` | House Admin |
| `subscription.renewed` | Subscription | `status`, `start_date`, `end_date` (previous values) | `status = active`, `previous_status`, `new_status`, `renewal_type`, `renewal_id`, `house_id`, `subscription_order_id`, `order_number`, `payment_id`, `transaction_id`, `previous_start_date`, `previous_end_date`, `start_date`, `end_date`, `duration_days`, `billing_cycle`, `amount`, `currency` | Super Admin approving payment |

Existing `subscription_order.created`, `subscription_order.payment_submitted`, `subscription_order.paid`, `payment.submitted`, `payment.approved`, and `payment.rejected` audits continue unchanged.

## 8. Authorization matrix

| Capability | Super Admin | House Admin (`subscriptions.view` in active House) | Other users / guests |
| --- | --- | --- | --- |
| Preview renewal checkout (`POST /api/house/subscriptions/{id}/renewal/preview`) | No (`403`) | Yes for own current active/expired/trialing subscription | No (`401`/`403`; cross-House `404`) |
| Create renewal order (`POST /api/house/subscriptions/{id}/renewal/confirm`) | No (`403`) | Yes under same rules; duplicate pending renewal `409` | No |
| View renewal history (`GET /api/house/renewals`) | No (`403`) | Yes, own House only | No |
| View renewal history/actions on `/billing/subscription` and `/billing/renewal` UI | Redirected to admin | Yes (API permissions still enforced) | Redirected to login |
| Submit renewal payment / view renewal order | No (House routes reject Super Admin) | Yes via existing `payments.submit` / `orders.view` / `payments.view` routes | No |
| Approve/reject renewal payment | Yes via existing `/api/admin/payments/{id}/approve|reject` | No | No |
| Create new subscription order | Existing Phase 02–06 permissions | Yes via `plans.view` | No |

## 9. Business rules & acceptance mapping

| Rule / acceptance criterion | Implementation |
| --- | --- |
| Renewal option for active or expired subscription | `RenewalService::assertRenewable()` permits current active/trialing/expired subscription; `/billing/subscription` shows "Renew subscription" and `/billing/renewal` checkout |
| Renewal checkout calculates plan price and billing cycle | `CheckoutService::confirmRenewal()` reuses `buildCheckout()` from the subscription's plan and selected current cycle; preview returns server totals/coupon/duration |
| Renewal payment uses existing manual workflow | Renewal order uses existing `/api/house/orders/{order}/payments` and `/api/admin/payments/{payment}/approve|reject`; proof/transaction/verification logic unchanged |
| House Admin can create renewal order | `RenewalController::confirm` creates `order_type = renewal` linked to the current subscription with immutable snapshots |
| Manual payment can be submitted | Renewal order appears in existing pending orders list and `/billing/payments/submit?order={id}`; same payment submission APIs/UI |
| Active subscription extends after approval | `applyRenewalFromPaidOrder()` sets `new_start = previous_end + 1`, `new_end = new_start + duration - 1`, keeps subscription active with uninterrupted access |
| Expired subscription restarts from approval date | `applyRenewalFromPaidOrder()` detects expired/overdue and sets `start_date = today`, `end_date = today + duration - 1`, `status = active`, `activated_at = approval time` |
| No extension before payment approval | Renewal confirm only creates a `pending_payment` order; dates change only inside `PaymentVerificationService::approve()` transaction; rejected payment leaves dates unchanged |
| Duplicate renewal prevented | House lock + pending renewal check `409`; one unresolved order per House; unique `subscription_renewals.subscription_order_id`; idempotent service activation; duplicate payment approval `409` |
| Existing subscription history preserved | Same subscription row retained; every approval creates immutable `subscription_renewals` row with previous/new dates, snapshots, order/payment; `subscription.renewed` audit; `/api/house/renewals` lists records newest first |
| Cross-House data access prevented | `BelongsToHouse`/`HouseScope`, active House context, `findOrFail` on subscription id, House-scoped history query |
| Backend authoritative | Pricing, dates, eligibility, duplicate checks, and renewal application all run server-side; UI only displays preview results |

## 10. Frontend

### `/billing/renewal` (House Admin, nav "Subscription")

- Auth guard redirects guests to `/login`, Super Admin to `/admin/plans`; verifies active session.
- Back link to `/billing/subscription`; title "Renew subscription" and explanation that payment approval is required.
- Loads current subscription and current plans; only active/trialing/expired subscriptions proceed; no subscription shows "No subscription to renew" with plan link; non-renewable status shows blocked message; unavailable/archived plan shows renewal-unavailable alert.
- Billing cycle buttons for current plan's current prices (label, duration, final price); changing cycle recalculates server preview.
- Optional coupon apply/remove reusing checkout preview; server errors shown inline.
- Shows current plan/status/start/end and renewal schedule card (mode extension vs restart, new period estimated start/end, duration, approval-date note).
- Order summary shows plan price, total discount, tax, total, an approval-required notice, and "Create renewal order" action.
- Success state shows renewal order number and "Continue to payment" link to `/billing/payments/submit?order={id}` plus "Back to subscription".
- Page title `/billing/renewal` → "Renew subscription".

### `/billing/subscription` (House Admin)

- "Renew subscription" button in header and summary card for active/trialing/expired subscriptions; hidden for other statuses.
- Loads subscription plus `GET /api/house/renewals` (first 20 records).
- New "Renewal history" card with table: Approved at, Type (Extension/Restart badge), Previous period, New period, Amount, Order + plan/cycle, Approved by; empty state explains no approved renewals yet.

### Client (`frontend/src/lib/subscription.ts`)

- New types/parsers: `RenewalMode`, `RenewalInfo`, `RenewalPreview`, `RenewalRecord`, `RenewalListMeta`.
- New functions: `previewSubscriptionRenewal(subscriptionId, input)`, `confirmSubscriptionRenewal(subscriptionId, input)`, `getHouseRenewals(page, perPage)`.
- `frontend/src/lib/billing-checkout.ts`: exports `parseCheckoutPreview`/`parseOrder` for reuse; `SubscriptionOrder` adds optional `order_type` and `renewal_subscription_id`.
- `/billing/subscription` remains under Subscription navigation; `/billing/renewal` page title registered.

## 11. Tests

New feature suite: `backend/tests/Feature/RenewalManagementTest.php` (4 tests):

1. Active renewal preview/confirm and isolation: guest `401`, plain member `403`, Super Admin `403`; monthly/quarterly preview totals and extension dates; invalid cycle `422`; confirm creates `order_type = renewal` order linked to subscription with snapshot and audit; preview/confirm do not change subscription dates or create renewal records; duplicate pending renewal `409`; orders API exposes renewal fields; second House sees empty history and cannot access first House subscription (`404`).
2. Active extension and history: payment submission then approval extends same subscription (start unchanged, end `2027-10-30`, `remaining_days = 60`, activated time unchanged, one subscription row); immutable renewal record fields and snapshots; `subscription.renewed` audit; `/api/house/renewals` payload; duplicate approval `409` without double extension; second renewal extends again to `2027-11-29` and history lists both records newest first with previous record preserved; feature access stays allowed.
3. Expired restart: after expiry dashboard shows `expired`, feature API blocked; preview returns `mode = restart`, current status `expired`, estimated start/end from today; approval after payment submission sets same subscription `active` with new start/activation date `2027-10-10` and end `2027-11-08`; renewal record `restart` preserves expired previous dates; feature access and dashboard restored; history shows restart.
4. Rejected payment and non-renewable cases: cancel pending renewal order leaves subscription unchanged; rejected renewal payment leaves subscription active with old end date, zero renewal records, no `subscription.renewed` audit, empty history; cancelled subscription preview/confirm `409`; inactive plan preview `422`.

Existing Phase 01–06 suites continue to pass; full backend suite passes.

Playwright coverage: `frontend/e2e/renewal-management.spec.ts` — House Admin activates an initial subscription, opens `/billing/subscription` and sees "Renew subscription" plus empty renewal history, opens `/billing/renewal`, sees the extension schedule, checks server quarterly preview totals/dates, switches billing cycles, creates a renewal order, verifies pending renewal does not change dates or block feature access and duplicate renewal confirm returns `409`, submits the manual payment, Super Admin approves it, and then verifies the same subscription is extended from the day after the old end date, the immutable renewal history row appears with extension type/order/amount/approver, and `/billing/subscription` shows the renewal history. Requires a House Admin with `subscriptions.view`.

### Review fixes (PRD-07 review)

- Extracted the shared extension/restart date calculation into `Subscription::renewalPeriod()` and reused it in both `RenewalService::renewalSummary()` (preview) and `SubscriptionService::applyRenewalFromPaidOrder()` (approval) so preview and approval rules cannot drift.
- Added an approval-time current-subscription guard in `applyRenewalFromPaidOrder()`: a paid renewal order cannot renew an old subscription when another subscription is now current (`409 Only the current subscription can be renewed.`).
- Extracted duplicated `findHouseSubscription()` controller methods into the shared `ResolvesHouseSubscription` trait (used by `RenewalController`, `AutoRenewalController`, and `PlanChangeController`).
- Extracted duplicated `dateString()` helpers into `App\Support\DateValue::toDateString()` and reused it in subscription/renewal payload traits, `HouseSubscriptionController`, `SubscriptionService`, and `PaymentSubmissionService`.
- Removed the unused `RenewalException::missingSubscription()` duplicate helper.
- Extracted duplicated frontend billing display helpers (`formatDate`, `formatCycle`, `statusVariant`, renewal status check) into `frontend/src/lib/subscription-display.ts` and reused them in `/billing/subscription` and `/billing/renewal` pages.

## 12. Future-phase hooks

- **Invoices/receipts:** read renewal orders, approved payments, and `subscription_renewals` snapshots for renewal invoices; never recompute historical amounts from live plans.
- **Automatic renewal/reminders:** schedule reminders using subscription `end_date`/`remaining_days`; reuse `RenewalService` eligibility and confirm flow.
- **Rejected renewal retry:** when Phase 05 adds resubmission/cancel-reopen policy for rejected payments, renewal duplicate checks already distinguish cancelled/expired/paid orders from unresolved renewal orders.
- **Plan changes/upgrades:** if renewal should allow changing plans, extend `RenewalService` and pass the new plan id into `CheckoutService` while keeping order snapshots and renewal history immutable.
- **Renewal notifications:** notify House Admins after renewal approval/expiry when the notification center is built.
