# PRD-08 - Upgrade & Downgrade Management

## Intent

Let a House Admin move the current active/trialing subscription to a higher or
lower purchasable plan. Upgrades require manual-payment approval. Downgrades
are scheduled for the next renewal date and may be cancelled before that date.

## Goals

- Preview and create upgrade checkouts with backend-calculated differences.
- Reuse the existing manual payment and Super Admin verification workflows.
- Apply an approved upgrade immediately to the same subscription row.
- Schedule downgrades for the current subscription end date.
- Apply and cancel scheduled downgrades atomically.
- Preserve immutable plan-change history.
- Show limit warnings when a lower plan's limits are below the current limits.

## Non-goals

- Gateway payments, credits, refunds, or partial payment retries.
- Upgrade after a downgrade is already scheduled.
- Pause/resume, cancellation, or manual effective-date edits.
- Prorated billing for a plan switch that changes the billing cycle unless the
  target cycle is selected as part of the upgrade preview.
- Live usage enforcement or usage analytics: no usage-tracking subsystem exists
  in the current repository.

## Approaches

1. **No credit (not selected):** charge the full target plan price. This is
   simple but ignores the paid current-period credit promised by PRD-08.
2. **Cycle-level pro-rata credit (not selected):** calculate credit from both
   plan prices and cycle durations. It has ambiguous behavior when cycles differ
   and would require extra configuration.
3. **Remaining-day credit (selected):** calculate the current plan's effective
   daily credit from the current cycle price and remaining inclusive days, then
   subtract that credit from the target plan price. It is deterministic,
   backend-calculated, and compatible with the existing money and billing-cycle
   models.

## Money rules

Use `App\Support\Money` and bcmath. The preview stores no floating-point values.

For an upgrade:

- `old_cycle_price = current subscription price_snapshot.final price`
- `remaining_days = max(1, today diff end_date inclusive)`
- `old_period_days = current subscription.duration_days`
- `unused_credit = round(old_cycle_price * remaining_days / old_period_days, 2)`
- `target_price = target plan current price`
- `target_discount = target plan current plan discount`
- `subtotal = target_price - target_discount`
- `coupon` and `tax` follow existing checkout rules
- `additional_due = max(0, subtotal - unused_credit)`

If a coupon is applied, discount it only after the unused-credit subtraction.
The payable amount is `max(0, subtotal - unused_credit - coupon_discount)`.
All response amounts remain decimal strings.

## Data model

Create `subscription_plan_changes` with:

- `house_id`, `subscription_id`, `subscription_order_id` nullable,
  `payment_id` nullable
- `change_type` (`upgrade` or `downgrade`)
- `status` (`pending_payment`, `scheduled`, `applied`, `cancelled`, `rejected`)
- `old_plan_id`, `old_plan_snapshot`, `old_price_snapshot`
- `new_plan_id`, `new_plan_snapshot`, `new_price_snapshot`
- `old_billing_cycle`, `new_billing_cycle`
- `old_duration_days`, `new_duration_days`
- `effective_date` nullable
- `credit_amount`, `charge_amount`, `currency`
- `reason` nullable
- `created_by`, `approved_by`, `approved_at`, `cancelled_by`,
  `cancelled_at`, timestamps

Plan-change rows are immutable after creation except controlled status transitions.
No application-code deletion path is allowed.

The order uses the existing `subscription_orders` table. Add
`order_type = plan_change`, `plan_change_id` on the order. The change record
is linked to the order and payment. Downgrades do not create an order or payment.

## Upgrade flow

1. House Admin previews a higher-plan target for the current active/trialing
   subscription. Invalid or lower-plan targets return `422` or `409`.
2. The backend compares plan `display_order`, resolves the target current price,
   and snapshots the target plan/features/limits.
3. Preview returns upgrade credit, target total, additional payable amount,
   effective date and limit warnings.
4. Confirmation creates a pending plan-change record and `subscription_order`
   with `order_type = plan_change`. Existing one-unresolved-order rules apply.
5. House Admin submits payment through the existing
   `/api/house/orders/{order}/payments` endpoint.
6. Super Admin approves through the existing admin payment verification route.
   Payment approval atomically:
   - marks the order paid,
   - applies the target plan/snapshot/limits/cycle/duration to the subscription,
   - keeps the same subscription row and current start date,
   - sets `end_date = approval date + target duration - 1`,
   - records the plan change as `applied`,
   - writes audit events.
7. Rejection leaves the order/payment terminal according to existing PRD-05
   rules and the plan-change record `rejected`; no subscription change occurs.

Approved upgrade is immediate and never waits for the old end date.

## Downgrade flow

1. House Admin previews a lower-plan target for the current active/trialing
   subscription.
2. The effective date is the current subscription `end_date + 1 day` only if
   it is a renewal boundary. The scheduled target billing cycle uses the target
   plan price for the next period.
3. Confirmation creates a `scheduled` plan-change record and snapshots old/new
   plans and prices. No order or payment is created.
4. House Admin can cancel the scheduled downgrade before `effective_date`.
5. A scheduled command runs daily/lazily, locks the House and change row, and
   applies the change only on or after `effective_date`.
6. Application updates the same subscription row to the target plan, cycle,
   duration, snapshots, start date and end date, marks the change `applied`,
   and writes audit history.

Scheduled downgrade is applied at the next renewal date and has no payment.

## Limit warnings

The preview and scheduled-downgrade payload include an array of limit warnings:

- `key`
- `current_limit`
- `target_limit`
- `message`

Warnings are generated only for limits shared by the old and target plans and
where the target limit is lower. The API will return
`usage_comparison_available: false` because actual resource usage is not tracked.
No live usage check is silently inferred or enforced.

## API contracts

House routes require `auth:sanctum`, active user, OTP-not-blocked,
`InitializeHouseTenancy`, and `can:subscriptions.view`.

- `GET /api/house/subscriptions/{subscription}/plan-changes`
- `POST /api/house/subscriptions/{subscription}/plan-change/preview`
- `POST /api/house/subscriptions/{subscription}/upgrade/confirm`
- `POST /api/house/subscriptions/{subscription}/downgrade/confirm`
- `POST /api/house/plan-changes/{planChange}/cancel`

Admin:

- reuse `POST /api/admin/payments/{payment}/approve|reject`

## Authorization and security

- Only the current House subscription may be changed.
- Another House's subscription or plan-change row returns `404`.
- Super Admin is not permitted on House plan-change routes.
- All amount calculations are server-side and use bcmath/Money.
- Price snapshots and plan-change records are immutable.
- All writes use row locks and DB transactions.
- Audit events:
  - `subscription_plan_change.upgrade_previewed`
  - `subscription_plan_change.upgrade_created`
  - `subscription_plan_change.approved`
  - `subscription_plan_change.scheduled`
  - `subscription_plan_change.applied`
  - `subscription_plan_change.cancelled`
  - `subscription_plan_change.rejected`

## UI

- Add upgrade/downgrade actions to `/billing/subscription`.
- Add `/billing/plan-change` preview and confirmation UI.
- Show credit, payable amount, effective date, limit warnings, and history.
- Show a cancellable scheduled-downgrade state.
- Link plan-change records into `/billing/history`.

## Acceptance tests

- Upgrade preview is server-calculated and isolated by House.
- Upgrade confirmation creates pending order/change without immediate mutation.
- Payment approval atomically applies upgrade and creates immutable history.
- Payment rejection leaves subscription unchanged.
- Downgrade preview schedules at the next period boundary.
- Scheduled downgrade is applied only on/effective after the date.
- Cancelling a scheduled downgrade leaves the subscription unchanged.
- Duplicate/reserved orders and concurrent actions are rejected safely.
- Upgrade/downgrade history remains readable and immutable.
