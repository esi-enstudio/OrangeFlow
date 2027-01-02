# PRD 05 — Payment Verification

Status: Implemented and reviewed (backend APIs, verification service, audit/notifications/events, Super Admin dashboard UI, PHPUnit tests, Playwright coverage).

Related: [Master PRD](PRD-00-MASTER.md) · [PRD 04 — Manual Payment System](PRD-04-MANUAL-PAYMENT-SYSTEM.md) · [PRD 03 — Subscription Order Management](PRD-03-SUBSCRIPTION-ORDER-MANAGEMENT.md)

## 1. Objective

Give the Platform Super Admin a centralized, auditable manual payment verification flow:

- Show a payment verification dashboard with totals and collected amount.
- Let the Super Admin inspect House, Order, Payment Method, sender/transaction details, and the private payment proof screenshot.
- Approve a pending payment: payment becomes `approved`, order becomes `paid`, subscription activation and invoice generation run inside the approval transaction, audit rows are written, and the House Admin is notified.
- Reject a pending payment with a required rejection reason.
- Prevent duplicate decisions, amount mismatches, concurrent decisions, and any edit/delete of verified payments.

Phase 05 scope is Super Admin verification only. No House approval route exists.

## 2. Scope

### In scope

- Super Admin payment dashboard APIs under `/api/admin/payments*`:
  - summary counters and total collected amount;
  - paginated/filterable payment queue;
  - payment detail with House, Order, payment method snapshot, verification data, and proof URL;
  - authorized private proof streaming (`GET /api/admin/payments/{payment}/proof`);
  - approve and reject actions.
- `App\Services\PaymentVerificationService`:
  - transactional approval and rejection with row locking;
  - amount/currency equality check against the authoritative order total (`Money::compare`);
  - payment status transitions through the existing `PaymentStatus` matrix;
  - order transition to `paid` through `SubscriptionOrderService::markPaid()`;
  - audit rows for `payment.approved` / `payment.rejected` (and `subscription_order.paid`);
  - post-commit `PaymentApproved` / `PaymentRejected` domain events;
  - database notification to active House members on approval.
- Schema additions for verification metadata on `payment_submissions` and a `notifications` table.
- Model-level guard: verification metadata can only be written together with a status transition; terminal payments remain immutable and undeletable.
- Super Admin UI at `/admin/payments`: dashboard cards, verification queue, detail review panel, private screenshot viewer, approve action, reject action with required reason.
- House payments UI shows rejection reason and verifier on the payment history row.
- Focused feature tests for authorization, dashboard/list/detail/proof, approve, reject, duplicate decisions, amount mismatch, non-payable orders, immutability, notifications, events, and inactive Houses.

### Out of scope (later phases)

- Subscription activation and invoice generation were implemented in later phases and now run inside `PaymentApprovalService::approve()`; `PaymentApproved` remains a post-commit integration event for later listeners.
- Payment resubmission after rejection (order stays `payment_submitted` for normal orders; plan-change orders mark the linked change rejected).
- Refunds, chargebacks, partial payments, automated verification, gateway webhooks.
- Multi-Super-Admin assignment/claiming of verification queue.

## 3. Dependencies from PRD-03 / PRD-04

- `payment_submissions` with immutable financial fields, unique normalized `transaction_id`, private WebP `proof_path`, and `payment_method_snapshot`.
- `PaymentStatus` enum (`pending_verification → approved | rejected`, terminal after decision) and model guards.
- `SubscriptionOrderService::markPaid()` and ordered status transition matrix (`payment_submitted → paid`).
- `PaymentProofService::response()` for authorized private proof streaming.
- `AuditLogService`, `Money`, `BelongsToHouse` / `HouseScope`, Spatie permissions / Super Admin middleware.
- Existing payment payload formatter (`FormatsPaymentPayloads`) extended with verification data and context-aware proof URLs.

## 4. Data model changes

### Migration `2027_01_01_080000_add_verification_to_payment_submissions_table.php`

| Column | Type | Rules |
| --- | --- | --- |
| `verified_by` | unsigned big int nullable | Super Admin user ID for manual approval/rejection; null for automated server-verified gateway approvals; indexed |
| `verified_at` | timestamp nullable | Decision timestamp |
| `rejection_reason` | text nullable | Set only on rejection |
| index | `(status, verified_at)` | Queue/summary queries |

No FK constraint is added on `verified_by` in this alteration for SQLite migration compatibility; when set, the value is always an authenticated Super Admin ID.

### Migration `2027_01_01_080001_create_notifications_table.php`

Standard Laravel database notifications table: `id` UUID, `type`, `notifiable` morphs, `data` text, `read_at`, timestamps, index on notifiable + `read_at`.

### `App\Models\PaymentSubmission` guard updates

- `verified_by`, `verified_at`, `rejection_reason` are fillable and cast (`verified_at` datetime).
- On create: status forced to `pending_verification`; verification fields forced to `null`.
- On update:
  - verification fields can only be set when `status` also changes (`LogicException` otherwise);
  - existing terminal status guard blocks any update after `approved` / `rejected`;
  - existing immutable field list still blocks financial/transaction/snapshot edits;
  - existing deleting guard blocks deletion.
- New `verifiedBy()` relation loads the reviewing Super Admin without the House user scope.

## 5. Verification flow

### Payment status model

| Value | Label | Meaning |
| --- | --- | --- |
| `pending_verification` | Pending verification | Submitted by House, waiting for Super Admin decision |
| `approved` | Approved | Verified by Super Admin; terminal |
| `rejected` | Rejected | Rejected with reason by Super Admin; terminal |

Allowed transitions remain `pending_verification → approved | rejected`. No other transition exists.

### Approval flow (`PaymentVerificationService::approve`)

1. Resolve the payment's House (ignoring `HouseScope`); reject with `409` if the House is inactive.
2. Enter that House's tenancy context (and set Spatie team ID) so `BelongsToHouse` guards and House-scoped models operate safely.
3. Inside `DB::transaction`:
   - lock the payment row (`lockForUpdate`);
   - reject `409` if payment is not `pending_verification` (`This payment has already been approved.` / `rejected.`);
   - lock the order row;
   - verify payment `amount` and `currency` equal the order `total_amount` and `currency` using `Money::compare`; mismatch returns `409` `Payment amount does not match the order total.`;
   - transition the order to `paid` via `SubscriptionOrderService::markPaid()` (adds `subscription_order.paid` audit; invalid order status returns `409`, e.g. cancelled/expired order);
   - set payment `status = approved`, `verified_by = actor`, `verified_at = now()`, `rejection_reason = null`;
   - activate subscription or apply an approved plan change, and generate the invoice inside the same transaction;
   - send the `payment.approved` notification to active House members through `NotificationService` (database + mail with dedupe/delivery tracking);
   - write `payment.approved` audit row with reviewer, timestamp, previous/new status, rejection reason null, order number, amount, currency, transaction ID, House/order/method IDs.
4. After commit:
   - dispatch `App\Events\PaymentApproved` for later-phase listeners.

### Rejection flow (`PaymentVerificationService::reject`)

1. Resolve House and enter its tenancy context.
2. Inside `DB::transaction`:
   - lock payment row; reject `409` if not `pending_verification`;
   - set `status = rejected`, `verified_by = actor`, `verified_at = now()`, `rejection_reason = trimmed reason`;
   - lock the linked order; reject a linked plan change when the order is a plan-change order;
   - send the `payment.rejected` notification to active House members through `NotificationService` (includes order number and rejection reason);
   - write `payment.rejected` audit row with reviewer, timestamp, previous/new status, rejection reason, transaction/amount/order metadata.
3. After commit dispatch `App\Events\PaymentRejected`.
4. For normal orders the order status stays `payment_submitted` (resubmission policy is deferred). No approval notification is sent.

### Concurrency and duplicate prevention

- Both actions lock the payment row inside a transaction and re-read its status before writing, so two concurrent decisions cannot both succeed.
- A second approve/reject on a terminal payment returns `409` `This payment has already been approved.` / `This payment has already been rejected.`.
- Payment and order updates share one DB transaction, so audit rows and statuses commit or roll back together.

## 6. API contracts

### Super Admin endpoints (middleware: `auth:sanctum`, active user, OTP-not-blocked, `EnsureSuperAdmin`, admin throttle)

| Method | Path | Throttle | Purpose |
| --- | --- | --- | --- |
| GET | `/api/admin/payments/summary` | `admin-payments` 60/min | Dashboard totals |
| GET | `/api/admin/payments` | `admin-payments` 60/min | Paginated verification queue |
| GET | `/api/admin/payments/{payment}` | `admin-payments` 60/min | Full payment review detail |
| GET | `/api/admin/payments/{payment}/proof` | `admin-payment-proof` 30/min | Private WebP proof stream |
| POST | `/api/admin/payments/{payment}/approve` | `admin-payment-verify` 20/min | Approve and mark order paid |
| POST | `/api/admin/payments/{payment}/reject` | `admin-payment-verify` 20/min | Reject with reason |

`{payment}` is numeric (`whereNumber`). Guests receive `401`; authenticated non-Super-Admins receive `403`; missing payment returns `404`.

### Summary response (`200`)

```json
{
  "summary": {
    "total_payments": 12,
    "pending_payments": 3,
    "approved_payments": 8,
    "rejected_payments": 1,
    "total_collected_amount": "8100.00",
    "currency": "BDT"
  }
}
```

`total_collected_amount` sums only `approved` payment amounts using decimal strings (`Money::normalize`).

### List query parameters (`IndexAdminPaymentRequest`)

| Parameter | Rules |
| --- | --- |
| `status` | optional enum `pending_verification|approved|rejected` (trimmed/lowercased; invalid → `422`) |
| `house_id` | optional string max 36 |
| `order_id` | optional integer ≥ 1 |
| `transaction_id` | optional string max 100 (trimmed/uppercased partial match) |
| `page` | optional integer ≥ 1 |
| `per_page` | optional integer 1..100, default 20 |

List response (`200`): `{ "payments": [...], "meta": { current_page, last_page, per_page, total } }`, newest first.

### Payment payload (admin list/detail/action responses)

Extends the Phase 04 House payment payload with:

- `proof_url`: `/api/admin/payments/{id}/proof` when a proof exists;
- `verified_by`: `{ id, name } | null`;
- `verified_at`: ISO timestamp | null;
- `rejection_reason`: string | null;
- `house`: `{ id, name, code, email, address, district, region, is_active } | null`;
- `order`: full order payload from `FormatsOrderPayloads::orderPayload(..., true)` including plan snapshot, billing cycle, duration, pricing fields, totals, dates, snapshots.

Core fields remain: `id`, `order_id`, `payment_method` snapshot, `amount`, `currency`, `sender_number`, `transaction_id`, `payment_date`, `note`, `status`, `status_label`, `proof_available`, `submitted_by`, timestamps.

House `GET /api/house/payments` / `GET /api/house/payments/{payment}` payloads now also include `verified_by`, `verified_at`, and `rejection_reason` so the House can see the decision and reason. House proof URL remains `/api/house/payments/{payment}/proof`.

### Action responses and errors

- Approve success (`200`): `{ "payment": ... }` with status `approved`, `order.status = paid`, verifier data.
- Reject success (`200`): `{ "payment": ... }` with status `rejected`, `rejection_reason`, verifier data.
- Reject validation failure (`422`): `errors.rejection_reason` when missing/blank.
- Already processed (`409`): `This payment has already been approved.` or `This payment has already been rejected.`
- Amount/currency mismatch (`409`): `Payment amount does not match the order total.`
- Order not payable (`409`): existing order transition message, e.g. `Order status cannot transition from cancelled to paid.`
- Inactive House (`409`): `Payments for an inactive House cannot be verified.`
- Missing payment (`404`).
- Proof endpoint returns `200` with `Content-Type: image/webp`, `X-Content-Type-Options: nosniff`, private no-store cache headers; missing proof returns `404`.

## 7. Audit logging

| Event | Subject | old_values | new_values | Actor |
| --- | --- | --- | --- | --- |
| `subscription_order.paid` | SubscriptionOrder | `status = payment_submitted` | `status = paid`, `order_number`, `expires_at` | Super Admin |
| `payment.approved` | PaymentSubmission | `status = pending_verification` | `status`, `previous_status`, `new_status`, `house_id`, `subscription_order_id`, `order_number`, `payment_method_id`, `amount`, `currency`, `transaction_id`, `verified_by`, `verified_at`, `rejection_reason = null` | Super Admin |
| `payment.rejected` | PaymentSubmission | `status = pending_verification` | `status`, `previous_status`, `new_status`, `house_id`, `subscription_order_id`, `payment_method_id`, `amount`, `currency`, `transaction_id`, `verified_by`, `verified_at`, `rejection_reason` | Super Admin |

Audit rows never include proof paths, secrets, or file contents.

## 8. Notifications and trigger events

- Approval and rejection notifications are sent through `NotificationService` (`AutomatedBillingNotification`, database + mail, dedupe-tracked in `notification_deliveries`) to active House members. The approval payload includes `type = payment.approved`, `title`, `message`, `payment_id`, `order_id`, `order_number`, `amount`, `currency`, `transaction_id`, `approved_at`, `action_url`. The rejection payload includes `type = payment.rejected`, `order_id`, `order_number`, `rejection_reason`, `action_url`.
- The earlier separate `PaymentApprovedNotification` class was removed during review because it sent a second duplicate approval notification to the same members.
- `App\Events\PaymentApproved` is dispatched after commit with the approved `PaymentSubmission`. Later phases attach listeners for Subscription Activation Service and Invoice Generation.
- `App\Events\PaymentRejected` is dispatched after commit with the rejected `PaymentSubmission`.

## 9. Authorization matrix

| Capability | Super Admin | House Admin | Other users / guests |
| --- | --- | --- | --- |
| View verification dashboard/queue/summary (`/api/admin/payments*`) | Yes | No (`403`) | No (`401`/`403`) |
| View payment review detail & private proof (`/api/admin/payments/{id}`, `/proof`) | Yes | No (`403`) | No (`401`/`403`) |
| Approve payment (`POST /api/admin/payments/{id}/approve`) | Yes | No (`403`) | No (`401`/`403`) |
| Reject payment with reason (`POST /api/admin/payments/{id}/reject`) | Yes | No (`403`) | No (`401`/`403`) |
| View House payment history/decision/reason (`/api/house/payments*`) | No (`403`) | Yes (`payments.view`, own House only) | No |
| Approve via House route (`POST /api/house/payments/{id}/approve`) | Route does not exist (`404`) | Route does not exist (`404`) | `404`/`401` |

- Only Super Admin can verify payments; the admin route group is protected by `EnsureSuperAdmin` plus Form Request `isSuperAdmin()` checks.
- Cross-House isolation remains enforced on House endpoints (`HouseScope`); admin endpoints intentionally span all Houses but always require Super Admin.

## 10. Business rules & acceptance mapping

| Rule / acceptance criterion | Implementation |
| --- | --- |
| Admin can see pending payments | `/api/admin/payments?status=pending_verification`, default queue filter `pending_verification`, dashboard `pending_payments` counter |
| Dashboard counters and collected amount | `/api/admin/payments/summary`; collected sum only `approved` amounts via decimal string normalization |
| Payment detail shows all review data | Admin payment payload with `house`, full `order`, `payment_method_snapshot`, sender, transaction ID, amount, payment date, note, proof URL, submitter |
| Only authorized Super Admin can approve/reject | `EnsureSuperAdmin` + Form Request authorization; guest `401`, non-admin `403`; House approval route absent (`404`) |
| Approve updates payment/order/subscription trigger/invoice trigger/audit/notification | Transaction sets payment `approved`, order `paid` via service, activates subscription or applies plan change, generates invoice, writes `payment.approved` + `subscription_order.paid`, sends one deduped notification through `NotificationService`, dispatches `PaymentApproved` after commit |
| Duplicate approval prevented | Row lock + status re-check inside transaction; terminal payments return `409` |
| Concurrent approval prevented | `lockForUpdate()` on payment (and order) inside one DB transaction |
| Amount mismatch blocks approval | `Money::compare` against authoritative order total + currency check; `409`, no status changes |
| Rejection requires reason and saves it | `RejectPaymentRequest` required trimmed reason (`422` otherwise); stored in `rejection_reason` and audit |
| Payment audit history preserved | `activity_logs` rows include verified_by, verified_at, rejection_reason, previous/new status; immutable payment rows never deleted |
| Verified payment cannot be silently edited/deleted | Model terminal-status guard + immutable fields + deleting guard; no admin edit/delete routes |
| Payment proof stays private | Stored on private disk; streamed only through House/Admin proof endpoints; public disk never used |
| Rejection reason visible to House | House payment payload includes `rejection_reason`, `verified_by`, `verified_at`; House payments page displays it |
| Subscription/invoice triggered on approval | `SubscriptionService::activateFromPaidOrder()` / `applyApprovedPlanChange()` and `InvoiceService::generateForApprovedPayment()` run inside the approval transaction; `PaymentApproved` remains the post-commit integration event |

## 11. Frontend

### `/admin/payments` (Super Admin, nav "Payment Verification")

- Auth guard redirects guests to `/login` and non-Super-Admins to `/dashboard`.
- Summary cards: Total payments, Pending, Approved, Rejected, Total collected.
- Status filter (default Pending verification) and paginated queue table: Submitted, House, Order, Transaction, Amount, Status, Review action.
- Review panel: payment details, House information, Order information, Payment method snapshot, private proof screenshot viewer (blob URL fetched with credentials, revoked after use), verification status.
- Pending payments show Approve button and Reject form with required rejection reason; server errors shown inline; success alerts and refreshed summary/list after each action.
- Terminal payments show decision info and cannot be edited.

### `/billing/payments` (House)

- Payment history rows show rejection reason when rejected and verifier name when approved.
- Existing submit flow unchanged; after approval the House view reflects `approved`, verifier, and order `paid`.

### Client (`frontend/src/lib/payments.ts`)

- Types/parsers updated with `verified_by`, `verified_at`, `rejection_reason`, admin House/order payloads, and `PaymentSummary`.
- New functions: `getAdminPaymentSummary`, `getAdminPayments`, `getAdminPayment`, `approveAdminPayment`, `rejectAdminPayment`, `fetchAdminPaymentProofUrl`.
- Page title registered for `/admin/payments`; workspace navigation adds Super Admin "Payment Verification" item.

## 12. Tests

New feature suite: `backend/tests/Feature/PaymentVerificationTest.php` (5 tests):

1. Dashboard/list/detail/proof authorization and contracts: guest `401`, member `403`, empty and populated summary, status/house/order/transaction filters, validation errors, detail fields (House/Order/method/sender/transaction/amount/date/proof URL/submitter), private WebP proof stream headers/content, missing payment `404`.
2. Approval lifecycle: approve `200`, payment `approved` with verifier/time, order `paid`, audit rows (`payment.approved` with previous/new status + verifier + rejection null; `subscription_order.paid`), `PaymentApproved` dispatched, `PaymentRejected` not dispatched, House notification stored with order/amount, duplicate approve/reject `409` without second audit, House API shows approved/verifier/paid, approved payment immutable and undeletable.
3. Rejection lifecycle: missing/blank reason `422`, trimmed reason saved, payment `rejected` with verifier/time/reason, order remains `payment_submitted`, `payment.rejected` audit with reason and previous/new status, `PaymentRejected` event dispatched, no notification, duplicate reject/approve `409`, House API exposes reason.
4. Approval blocked on amount mismatch (`409`, payment pending/order submitted, no event) and non-payable order (cancelled order → `409` transition error, payment pending, no event).
5. Verification fields cannot be changed without status change (`LogicException`); inactive House blocks approval (`409`), payment/order unchanged, no event.

Existing Phase 03/04 suites continue to pass; full backend suite passes.

Review fixes (PRD-05 review):

- Removed the duplicate approval notification path (`PaymentApprovedNotification`) and kept the single deduped `NotificationService` notification (database + mail). The approval notification now also carries amount, currency, transaction ID, and approval timestamp.
- Removed dead duplicate `notifyHouseAdmins()` code and unused imports from `PaymentVerificationService`.
- Removed the redundant pre-transaction payment lock in `PaymentVerificationService::approve()`; `PaymentApprovalService::approve()` locks inside the transaction.
- Rejection notification now uses the real order number and includes `order_number` in its payload.
- Approval tests assert one approval notification only (no duplicate) and rejection tests assert reason/order number in the House notification.

Browser coverage: `frontend/e2e/payment-verification.spec.ts` (uses shared helpers in `frontend/e2e/support/api.ts` and fixture `frontend/e2e/fixtures/payment-proof.png`). It runs the Super Admin `/admin/payments` flow: dashboard summary cards, pending queue review, House/Order/Payment method details, private screenshot viewer, approval (verified-by, paid order, subscription/invoice side effects visible through admin APIs, duplicate approve `409`), required rejection reason validation, rejection with reason preserved, House history showing rejected/order submitted, and duplicate reject/approve `409`. Requires the four `E2E_*` account variables and a House Admin account with no unresolved order; skips when credentials are absent.

Verification run:

- `docker compose exec -T app php artisan test` → 265 passed (3648 assertions); focused `PaymentVerificationTest`, `GatewayCheckoutFlowTest`, `AutoRenewalTest` → 12 passed (546 assertions).
- `php backend/vendor/bin/pint --dirty --format agent` on changed backend files → clean.
- `cd frontend && npm run lint` → passed.
- `cd frontend && npm run build` → passed.
- `cd frontend && npx playwright test e2e/payment-verification.spec.ts` with temporary local Super Admin/House Admin accounts → 1 passed. Temporary accounts and E2E data were removed after the run.

## 13. Future-phase hooks

- **Subscription activation:** implemented synchronously inside the approval transaction (`SubscriptionService::activateFromPaidOrder()` / `applyApprovedPlanChange()`) for atomicity; `PaymentApproved` remains a post-commit event for later listeners.
- **Invoices/receipts:** generated inside the approval transaction from immutable payment/order rows and snapshots; never recompute historical amounts from current plans/methods.
- **Rejection resubmission:** define controlled resubmission policy (likely cancel/reopen order via existing transitions) if required.
- **Notification UI:** House notification API/UI already expose read/unread notifications from the `notifications` table; approval/rejection events use the same `NotificationService` path.
- **Reporting:** extend `/api/admin/payments/summary` or add dedicated reports across Houses and date ranges using approved payments only.
