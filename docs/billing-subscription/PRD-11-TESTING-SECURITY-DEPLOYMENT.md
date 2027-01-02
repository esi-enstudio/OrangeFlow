# PRD-11: Testing, Security & Deployment — Phase 11 Production Readiness

This phase verifies that the Billing & Subscription module can run in production with correct billing math, isolated tenants, safe payment flows, and reliable operations. It depends on PRD-01 through PRD-10.

## 1. Objectives

- Functional correctness across plans, checkout, orders, payments, subscriptions, renewals, invoices, and plan changes.
- Payment security and safe payment-proof handling.
- Strict multi-tenant isolation between Houses.
- Data integrity and idempotent financial transitions under duplicate requests.
- Acceptable performance and production stability through queue, scheduler, storage, logging, monitoring, and backups.

## 2. Requirements and implementation

### FR-01 Unit & calculation testing

Pure math is covered by PHPUnit unit tests; database-backed calculations are covered by focused feature tests:

| Area | Coverage |
| --- | --- |
| Price and discount calculation | `Tests\Unit\MoneyTest`, `BillingCalculationTest::test_price_discount_billing_cycle_and_coupon_totals_use_decimal_math` |
| Coupon discount (fixed, percentage, cap, subtotal cap) | `PlanCheckoutTest`, `BillingCalculationTest` |
| Billing cycle calculation (30/90/365 days, invalid cycle) | `Tests\Unit\BillingCycleTest`, `BillingCalculationTest` |
| Subscription expiry calculation (inclusive dates, day-after expiry, grace period) | `Tests\Unit\SubscriptionCalculationTest`, `BillingCalculationTest::test_subscription_dates_are_inclusive_and_expire_the_day_after_end_date` |
| Renewal calculation (extension vs restart) | `Tests\Unit\SubscriptionCalculationTest`, `BillingCalculationTest::test_renewal_period_boundaries_extend_active_and_restart_expired_subscriptions` |
| Upgrade calculation (prorated remaining credit) | `BillingCalculationTest::test_upgrade_preview_prorates_remaining_credit_on_first_and_last_day` |

### FR-02 Feature testing

| Flow | Test suite |
| --- | --- |
| Plan creation and price versioning | `PlanManagementTest`, `PlanPricingApiTest` |
| Checkout preview/confirm and order creation | `PlanCheckoutTest` |
| Order management and status transitions | `SubscriptionOrderManagementTest` |
| Manual payment submission and proof storage | `ManualPaymentSystemTest` |
| Payment approval / rejection | `PaymentVerificationTest` |
| Subscription activation and feature access | `SubscriptionActivationTest` |
| Renewal and renewal history | `RenewalManagementTest` |
| Upgrade / downgrade plan changes | `PlanChangeManagementTest` |
| Invoice generation and billing history | `InvoiceBillingHistoryTest` |
| Notifications, expiry and reminders | `NotificationAutomationTest` |
| Payment gateway administration | `PaymentGatewayManagementTest` |
| Gateway checkout, server-side callback verification, and approval attribution | `GatewayCheckoutFlowTest` |
| Signed webhook validation, duplicate handling, and renewal grace behavior | `GatewayWebhookTest` |
| Automatic renewal, retries, and capped grace access | `AutoRenewalTest` |

### FR-03 Multi-tenant testing

`BillingTenantIsolationTest` verifies that House B cannot list, view, cancel, pay, download, or change House A records:

- Subscription and feature access.
- Orders and order cancellation.
- Payment submissions and payment proof files.
- Invoices and invoice PDFs.
- Renewal orders, renewal history, and plan-change endpoints.
- House-scoped model queries return no House A rows.
- Super Admins are rejected on House billing routes.

### FR-04 Concurrency and idempotency testing

`BillingConcurrencyTest` covers:

- Duplicate payment approval returns `409`; one subscription, one invoice, one audit row.
- Repeated checkout confirmation returns `409`; only one pending order per House.
- Repeated renewal confirmation returns `409`; only one pending renewal order per subscription.
- Duplicate payment submission on the same order returns `409`.
- Duplicate transaction IDs are rejected case-insensitively across Houses.
- The partial unique index `subscriptions_one_active_per_house` blocks a second active subscription at database level; a later activation supersedes the old active subscription instead of creating a parallel one.
- Duplicate renewal approval does not extend the subscription twice.

Database row locks (`lockForUpdate`) and the partial unique index provide the real parallel-execution guard on PostgreSQL; the SQLite test suite verifies the same idempotent behavior and constraint definitions.

### FR-05 Security testing

`BillingSecurityTest` covers:

- Authentication: guests receive `401` on all House and admin billing endpoints.
- Authorization: members without permissions receive `403`; Super Admin is rejected on House routes.
- IDOR prevention: cross-House IDs return `404` (see `BillingTenantIsolationTest`).
- SQL injection: hostile filter values are validated or treated as literal search text; raw input is never interpolated into SQL.
- XSS: script payloads in notes and transaction IDs are stored and returned as JSON data (`application/json`), never as HTML.
- CSRF/CORS: Sanctum stateful middleware, `ValidateCsrfToken`, stateful domain list, and CORS allowlist remain enforced; `/sanctum/csrf-cookie` responds.
- File upload security: PHP payloads, SVG files, text files, `.php` names, and oversized dimensions are rejected; accepted proofs are re-encoded to WebP with UUID filenames on the private disk.
- Rate limiting: payment submission (`10/min`) and payment verification (`20/min`) return `429` after the limit.
- Gateway callbacks cannot approve from client-reported success alone; webhook signatures and duplicate event handling are verified, and automated gateway approvals do not masquerade as Super Admin verification.
- Sensitive data exposure: API payloads omit `proof_path`, `proof_mime`, `proof_size`, `payment_method_snapshot`, passwords, and tokens; proof responses use `image/webp`, `nosniff`, and private no-store cache headers.
- Payment proof access control: proofs require House permission and House scoping (or Super Admin on the admin route).

### FR-06 Deployment readiness

- **Database migration:** `docs/deployment.md` §3, including backup-before-migrate and `migrate --force` procedure.
- **Queue worker:** `queue` service in `docker-compose.yml`; `docs/deployment.md` §4.
- **Scheduler:** `scheduler` service running `schedule:work`, with `orders:expire`, `subscriptions:expire`, `billing:apply-scheduled-plan-changes`, `billing:renewal-reminders`, and `billing:auto-renew`; `docs/deployment.md` §5.
- **File storage:** private proof disk and public asset disk rules; `docs/deployment.md` §6.
- **Environment configuration:** production values and secret handling; `docs/deployment.md` §2.
- **Logging and monitoring:** daily logs, health endpoints, failed jobs, notification deliveries, backup age; `docs/deployment.md` §9.
- **Backup strategy and recovery:** `scripts/backup-db.sh`, `scripts/restore-db.sh`, retention, and restore procedure; `docs/deployment.md` §7–§8. Verified against local PostgreSQL: checksum OK, scratch restore matched migration/order/payment/subscription counts, and `subscriptions_one_active_per_house` exists.
- **CI checks:** `.github/workflows/laravel-quality.yml` runs Pint, PHPUnit, `composer audit`, static analysis when configured, plus frontend `npm ci`, `npm audit`, lint, and production build.

## 3. Acceptance criteria

- All critical tests pass (`docker compose exec app php artisan test`).
- Multi-tenant isolation is verified by `BillingTenantIsolationTest` and existing House tenancy tests.
- No critical security vulnerability remains; `BillingSecurityTest` passes.
- Payment approval idempotency is verified; duplicate approval/rejection returns `409` and changes nothing twice.
- Queue worker and scheduler are configured as Docker services with documented operations.
- Database backup and recovery process is scripted, documented, and verified against local PostgreSQL.
