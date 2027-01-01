# PRD-08: Plan Change Management Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add upgrade and downgrade management for active/trialing House subscriptions.

**Architecture:** Reuse subscription orders, manual payment submissions, payment verification, and immutable subscription snapshots. Add a dedicated plan-change aggregate for immutable history and scheduled downgrade state.

**Tech Stack:** Laravel 13, PHP 8.5, PostgreSQL, Sanctum, Spatie permissions, Next.js 16, React 19, TypeScript.

**Spec:** `docs/superpowers/specs/2027-01-01-prd08-plan-change-management-design.md`

## Global Constraints

- Upgrade payment approval is the only event that applies an upgrade.
- Downgrades become effective on the next renewal date and may be cancelled before then.
- Remaining subscription credit is prorated from remaining inclusive days.
- All money is calculated with `App\Support\Money`/bcmath; API responses use decimal strings.
- Financial and history rows are immutable by model guards.
- Cross-House access returns `404`; House routes require `subscriptions.view`.
- Super Admin verifies all upgrades through the existing payment route.
- Live usage is not enforced because no usage-tracking subsystem exists.

## Review Focus

- Concurrent duplicate upgrade/downgrade actions must not create multiple unresolved records.
- Expired/cancelled/pending/suspended subscriptions must not be changeable.
- Upgrades must not apply before payment approval; rejection and expiry must leave history pending/rejected and no period mutation.
- Target and current plan cycles/durations that differ must use only server snapshots and remain immutable.
- Downgrade effective date, cancellation race, and scheduler replay must remain atomic and idempotent.

---

### Task 1: Add Plan-Change Persistence and Model Guards

**Files:**
- Create: `backend/database/migrations/2027_01_01_130000_create_subscription_plan_changes_table.php`
- Create: `backend/app/Models/SubscriptionPlanChange.php`
- Create: `backend/app/Exceptions/PlanChangeException.php`
- Create: `backend/database/factories/SubscriptionPlanChangeFactory.php`
- Test: `backend/tests/Feature/PlanChangeManagementTest.php`

**Interfaces:**
- Consumes: `Subscription`, `SubscriptionOrder`, `PaymentSubmission`, `Plan`, `PlanPrice`, `User`.
- Produces: `SubscriptionPlanChange` constants and controlled transitions for `scheduled`, `pending_payment`, `applied`, `cancelled`, and `rejected`.

- [ ] **Step 1: Write model and persistence tests**

Create tests asserting:
1. The plan-change record preserves old/new plan snapshots and payment/order references.
2. Direct immutable field updates throw `LogicException`.
3. Deletion throws `LogicException`.
4. Controlled status transitions reject invalid transitions.
5. Only one scheduled downgrade exists for a subscription.

- [ ] **Step 2: Run the focused test and verify it fails**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: FAIL because migration/model do not exist.

- [ ] **Step 3: Implement migration and model**

Create the table and model with immutable snapshots, controlled status transition methods, House scoping, and relations to subscription, order, payment, plans, and users.

- [ ] **Step 4: Run the focused test**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: PASS for persistence and guard cases.

### Task 2: Add Upgrade/Downgrade Pricing and Eligibility Service

**Files:**
- Create: `backend/app/Services/PlanChangeService.php`
- Create: `backend/app/Http/Requests/PlanChangePreviewRequest.php`
- Create: `backend/app/Http/Requests/ConfirmUpgradeRequest.php`
- Create: `backend/app/Http/Requests/ConfirmDowngradeRequest.php`
- Create: `backend/app/Http/Requests/CancelPlanChangeRequest.php`
- Test: `backend/tests/Feature/PlanChangeManagementTest.php`

**Interfaces:**
- Produces:
  - `preview(Subscription $subscription, string $targetPlanId, string $billingCycle, ?string $couponCode): array`
  - `confirmUpgrade(Subscription $subscription, array $input): array`
  - `confirmDowngrade(Subscription $subscription, array $input): SubscriptionPlanChange`
  - `cancel(SubscriptionPlanChange $change, User $actor): SubscriptionPlanChange`

- [ ] **Step 1: Add failing eligibility and pricing tests**

Pin the remaining-credit formula with an old `1000.00` monthly price, 30 duration, and 10 remaining inclusive days: unused credit `333.33`. Add target `1500.00` quarterly test; assert additional due `1166.67` if no discount/coupon. Add lower-plan and same-plan `409/422` cases.

- [ ] **Step 2: Run the focused test and verify it fails**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: FAIL because `PlanChangeService` is absent.

- [ ] **Step 3: Implement server-side preview and confirmation**

Use plan `display_order` for upgrade/downgrade classification. Lock the House and subscription. Resolve target current price and snapshot. Calculate remaining credit using `Money` and integer arithmetic. Reuse existing checkout/coupon rules. Create upgrade orders with `order_type = plan_change` and immutable plan-change records.

- [ ] **Step 4: Add limit warning tests**

Assert shared target limits below current limits appear in preview; assert `usage_comparison_available = false`.

- [ ] **Step 5: Run focused tests**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: PASS for pricing, classification, locking, snapshots, and warnings.

### Task 3: Add Plan-Change HTTP API

**Files:**
- Create: `backend/app/Http/Controllers/PlanChangeController.php`
- Create: `backend/app/Http/Controllers/Concerns/FormatsPlanChangePayloads.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/PlanChangeManagementTest.php`

**Interfaces:**
- Routes:
  - `GET /api/house/subscriptions/{subscription}/plan-changes`
  - `POST /api/house/subscriptions/{subscription}/plan-change/preview`
  - `POST /api/house/subscriptions/{subscription}/upgrade/confirm`
  - `POST /api/house/subscriptions/{subscription}/downgrade/confirm`
  - `POST /api/house/plan-changes/{planChange}/cancel`

- [ ] **Step 1: Add failing API authorization and contract tests**

Assert guest `401`, plain member `403`, Super Admin `403`, cross-House `404`, invalid billing cycle `422`, preview payload shape, confirm `201`, and history pagination.

- [ ] **Step 2: Run the focused test and verify it fails**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: FAIL because routes/controller do not exist.

- [ ] **Step 3: Implement thin controllers and route middleware**

Use existing House tenancy and `can:subscriptions.view` middleware patterns. Keep authorization and validation in requests/services.

- [ ] **Step 4: Run API tests**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: PASS for HTTP contracts and tenant isolation.

### Task 4: Integrate Approved Upgrades into Payment Verification

**Files:**
- Modify: `backend/app/Services/PaymentVerificationService.php`
- Modify: `backend/app/Services/SubscriptionService.php`
- Modify: `backend/app/Models/Subscription.php`
- Modify: `backend/app/Models/SubscriptionOrder.php`
- Test: `backend/tests/Feature/PlanChangeManagementTest.php`

**Interfaces:**
- `SubscriptionService::applyApprovedPlanChange(SubscriptionOrder $order, PaymentSubmission $payment, User $actor): Subscription`
- `Subscription::applyUpgradePeriod(array $planSnapshot, array $priceSnapshot, string $billingCycle, int $durationDays, string $endDate): bool`

- [ ] **Step 1: Add failing upgrade application tests**

Assert pending approval leaves subscription unchanged; approved upgrade changes the same subscription row immediately and preserves history; duplicate approval returns `409`; rejected upgrade leaves it unchanged.

- [ ] **Step 2: Run the focused test and verify it fails**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: FAIL because upgrade application is absent.

- [ ] **Step 3: Implement atomic payment-approval integration**

Inside `PaymentVerificationService::approve()`, after marking the order paid and saving approved payment, detect `order_type = plan_change` and call the subscription service. The transaction must rollback payment, order, history, and subscription changes on failure.

- [ ] **Step 4: Run payment/upgrade tests**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: PASS for approval/rejection and immediate upgrade behavior.

### Task 5: Schedule and Apply Downgrades

**Files:**
- Create: `backend/app/Console/Commands/ApplyScheduledPlanChanges.php`
- Modify: `backend/routes/console.php`
- Modify: `backend/app/Models/Subscription.php`
- Modify: `backend/app/Services/PlanChangeService.php`
- Test: `backend/tests/Feature/PlanChangeManagementTest.php`

**Interfaces:**
- Produces: `PlanChangeService::applyScheduledChanges(?Carbon $effectiveAt): int`
- Command: `billing:apply-scheduled-plan-changes`

- [ ] **Step 1: Add failing scheduler tests**

Assert cancellation before effective date leaves the subscription unchanged; the daily command applies a due downgrade once; replay is idempotent; an applied downgrade is not applied again.

- [ ] **Step 2: Run the focused test and verify it fails**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: FAIL because scheduler/atomic application is absent.

- [ ] **Step 3: Implement cancellation and scheduled application**

Lock House/change/subscription rows. Apply only status `scheduled` and effective date `<= now`. Update the same subscription with target snapshots/cycle/duration and mark history applied in one transaction.

- [ ] **Step 4: Schedule command**

Register `billing:apply-scheduled-plan-changes` daily and use `withoutOverlapping`; also run lazily before plan-change reads.

- [ ] **Step 5: Run scheduler tests**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

Expected: PASS for cancellation, due application, and replay safety.

### Task 6: Add Frontend Plan-Change UI

**Files:**
- Create: `frontend/src/lib/plan-change.ts`
- Create: `frontend/src/app/billing/plan-change/page.tsx`
- Modify: `frontend/src/app/billing/subscription/page.tsx`
- Modify: `frontend/src/app/billing/history/page.tsx`
- Modify: `frontend/src/lib/page-title.ts`
- Test: `frontend/tests/plan-change-management.test.mjs`

**Interfaces:**
- Produces typed functions for preview, upgrade confirm, downgrade confirm, cancel, and history.

- [ ] **Step 1: Write failing frontend contract tests**

Test preview parsing, `additional_due`, downgrade effective date, limit warnings, and invalid API payload rejection.

- [ ] **Step 2: Run focused frontend test and verify it fails**

Run: `cd frontend && node --test tests/plan-change-management.test.mjs`

Expected: FAIL because plan-change client/UI do not exist.

- [ ] **Step 3: Implement typed client and pages**

Show upgrade/downgrade choices, server-calculated credit/payable amount, effective date, live-usage-unavailable notice, scheduled downgrade cancellation, and immutable history.

- [ ] **Step 4: Run frontend tests and lint**

Run: `cd frontend && node --test tests/plan-change-management.test.mjs && npm run lint`

Expected: PASS for parsers/UI tests and no lint errors.

### Task 7: Full Verification

**Files:**
- Modify: existing billing history formatter if plan-change collection is part of that API.
- Test: `backend/tests/Feature/PlanChangeManagementTest.php`
- Test: `frontend/tests/plan-change-management.test.mjs`

- [ ] **Step 1: Run targeted backend suite**

Run: `docker compose exec app php artisan test --filter=PlanChangeManagementTest`

- [ ] **Step 2: Run existing billing suites**

Run: `docker compose exec app php artisan test --filter='(PlanManagement|Checkout|SubscriptionOrder|ManualPayment|PaymentVerification|SubscriptionActivation|RenewalManagement|InvoiceBillingHistory)'`

- [ ] **Step 3: Run formatting and frontend build**

Run: `php backend/vendor/bin/pint --dirty --format agent`
Run: `cd frontend && npm run lint && npm run build`

- [ ] **Step 4: Verify plan-change behavior end-to-end**

Use local dummy House data and real API calls to verify upgrade preview, payment submission, approval, downgrade scheduling, cancellation, and scheduler application.
