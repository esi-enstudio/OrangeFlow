# PRD-10 Notifications & Automated Expiry Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Add queued database/email notifications, duplicate-safe renewal reminders, expiry notifications, and notification read APIs.

**Architecture:** Add a delivery-ledger model for dedupe/retry, a queued Laravel notification with database/mail channels, scheduler commands for expiry/reminders, and service calls at existing payment/subscription event points.

**Tech Stack:** Laravel 13, PHP 8.5, PostgreSQL, Redis/queue config, PHPUnit, Next.js.

**Spec:** `docs/superpowers/specs/2027-01-01-prd10-notifications-expiry-design.md`

## Global Constraints

- Notifications use Laravel queue and database/mail channels.
- Duplicate delivery is prevented by unique dedupe keys.
- Failed deliveries are logged and retryable.
- Reminder timezone is configurable.
- Scheduler jobs are idempotent and overlap-protected.
- No SMS/WhatsApp provider dependency.

## Review Focus

- Duplicate reminder: 7/3/1/0 run twice sends once.
- Expiry: only active/trialing overdue subscriptions transition and notify once.
- Failure: failed mail delivery is recorded and retryable.
- Tenant isolation: notification list/read only affects active House/current user.
- Payment events: submitted/approved/rejected/invoice-generated notifications use correct actors.
- Subscription events: activated/renewed/suspended/upgrade/downgrade/expired use one event per transition.

---

### Task 1: Add notification delivery ledger

**Files:**
- Create: `backend/database/migrations/2027_01_01_140000_create_notification_deliveries_table.php`
- Create: `backend/app/Models/NotificationDelivery.php`
- Create: `backend/app/Notifications/AutomatedBillingNotification.php`
- Test: `backend/tests/Feature/NotificationAutomationTest.php`

**Interfaces:**
- Produces `NotificationDelivery` immutable identity with queued/sent/failed transitions.
- Produces queued database/mail `AutomatedBillingNotification`.

- [ ] **Step 1:** Add a failing test for unique dedupe keys and status transitions.
- [ ] **Step 2:** Run the focused test and verify missing classes fail.
- [ ] **Step 3:** Add migration/model/notification.
- [ ] **Step 4:** Run the focused test and pass.

### Task 2: Add notification service and event failure tracking

**Files:**
- Create: `backend/app/Services/NotificationService.php`
- Modify: `backend/app/Providers/AppServiceProvider.php`
- Test: `backend/tests/Feature/NotificationAutomationTest.php`

**Interfaces:**
- Produces `NotificationService::sendOnce(...)`.
- Produces sent/failed event listeners updating delivery rows.

- [ ] **Step 1:** Add failing tests for first-send, duplicate-send, failed-to-retry.
- [ ] **Step 2:** Run the focused test and verify service missing fails.
- [ ] **Step 3:** Implement delivery ledger and notification sent/failed listeners.
- [ ] **Step 4:** Run focused tests and pass.

### Task 3: Add renewal reminders and scheduled expiry notifications

**Files:**
- Create: `backend/app/Console/Commands/SendRenewalReminders.php`
- Modify: `backend/routes/console.php`
- Modify: `backend/app/Services/SubscriptionService.php`
- Modify: `backend/config/billing.php`
- Modify: `backend/.env.example`
- Test: `backend/tests/Feature/NotificationAutomationTest.php`

**Interfaces:**
- Produces `billing:renewal-reminders`
- Produces idempotent 7/3/1/0 reminder delivery and expired subscription notice.

- [ ] **Step 1:** Add failing tests for reminder dates, timezone, duplicate runs, and expired notice.
- [ ] **Step 2:** Run focused test and verify command missing fails.
- [ ] **Step 3:** Implement reminder command and timezone config.
- [ ] **Step 4:** Wire subscription expiry to notification service.
- [ ] **Step 5:** Run focused tests and pass.

### Task 4: Wire payment and subscription notifications

**Files:**
- Modify: `backend/app/Services/PaymentSubmissionService.php`
- Modify: `backend/app/Services/PaymentVerificationService.php`
- Modify: `backend/app/Services/InvoiceService.php`
- Modify: `backend/app/Services/SubscriptionService.php`
- Modify: `backend/app/Services/PlanChangeService.php`
- Test: `backend/tests/Feature/NotificationAutomationTest.php`

**Interfaces:**
- Sends one dedupe-safe notification per billing event.

- [ ] **Step 1:** Add failing tests for submitted/approved/rejected/invoice/activated/renewed/suspended/plan-change events.
- [ ] **Step 2:** Run focused test and verify event notifications missing.
- [ ] **Step 3:** Wire existing service transitions.
- [ ] **Step 4:** Run focused tests and pass.

### Task 5: Add notification APIs and frontend bell

**Files:**
- Create: `backend/app/Http/Controllers/NotificationController.php`
- Modify: `backend/routes/api.php`
- Modify: `frontend/src/components/workspace-layout.tsx`
- Create: `frontend/src/lib/notifications.ts`
- Test: `backend/tests/Feature/NotificationAutomationTest.php`
- Test: `frontend/tests/notification-automation.test.mjs`

**Interfaces:**
- Produces House notification list/read/read-all endpoints and unread bell count.

- [ ] **Step 1:** Add failing backend/frontend tests.
- [ ] **Step 2:** Run tests and verify missing implementation fails.
- [ ] **Step 3:** Implement endpoints and frontend polling/dropdown.
- [ ] **Step 4:** Run tests and pass.

### Task 6: Document and verify

**Files:**
- Create: `docs/billing-subscription/PRD-10-NOTIFICATIONS-AUTOMATED-EXPIRY.md`
- Modify: `docs/billing-subscription/PRD-00-MASTER.md`

- [ ] **Step 1:** Document channels, dedupe, timezone, scheduler, and retry behavior.
- [ ] **Step 2:** Run full Laravel suite.
- [ ] **Step 3:** Run Pint.
- [ ] **Step 4:** Run frontend lint/build.
- [ ] **Step 5:** Review final `main` diff/status.
