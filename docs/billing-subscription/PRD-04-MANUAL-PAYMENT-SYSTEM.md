# PRD 04 — Manual Payment System

Status: Implemented and reviewed (backend APIs, secure proof storage, payment submission/history, Super Admin and House UI, PHPUnit tests, Playwright coverage).

Related: [Master PRD](PRD-00-MASTER.md) · [PRD 01 — Plan & Pricing Management](PRD-01-PLAN-PRICING.md) · [PRD 02 — Plan Selection & Checkout](PRD-02-PLAN-SELECTION-CHECKOUT.md) · [PRD 03 — Subscription Order Management](PRD-03-SUBSCRIPTION-ORDER-MANAGEMENT.md)

## 1. Objective

Provide a secure manual payment submission flow for subscription orders:

- Let Super Admins configure manual payment methods and payment instructions (bKash, Nagad, Bank Transfer, and Other Manual Method), including logos and active status.
- Let House Admins submit payment details and an optional/required payment proof screenshot for a `pending_payment` order.
- Validate payment amount against the server-side order total, prevent duplicate transaction IDs, require a sender number only for mobile-banking methods, and reject inactive methods.
- Store payment proofs privately, re-encoded to WebP, with absolutely no public proof URL.
- Move the order to `payment_submitted` and the payment to `pending_verification`; keep the subscription inactive until a later approval phase.
- Permanently preserve every payment submission and its payment-method snapshot.
- Make it impossible for a House user to approve their own payment: no House approval endpoint exists and new submissions are always created as `pending_verification`.

Phase 04 includes the Super Admin **Payment Methods** page, the House **Payments** history page, and the House **Submit payment** form. Payment approval/rejection and subscription activation are intentionally deferred to the next phase.

## 2. Scope

### In scope

- Payment method management (Super Admin):
  - create, list, view, and update methods (name, payment type, account number, account type, instructions, active status);
  - upload, replace, and remove a method logo;
  - no hard delete of methods once configured.
- Payment types enum: `bkash`, `nagad`, `bank_transfer`, `other`, with labels `bKash`, `Nagad`, `Bank Transfer`, `Other Manual Method`.
- House payment method listing: active methods only plus payment configuration (screenshot requirement, max size, allowed MIME types).
- Manual payment submission for an order:
  - `payment_method_id` (required, active),
  - `amount` (required, must equal order total with decimal-money comparison),
  - `sender_number` (required for `bkash` and `nagad`; omitted/optional for bank transfer and other),
  - `transaction_id` (required, trimmed/uppercased, globally unique),
  - `payment_date` (required date),
  - `note` (optional),
  - `screenshot` (required or optional by config, JPG/PNG/WebP, configurable max size, dimensions capped).
- Server-side order and payment status synchronization:
  - order `pending_payment → payment_submitted` through `SubscriptionOrderService::markPaymentSubmitted()`;
  - payment created as `pending_verification`;
  - overdue `pending_payment` order is expired before accepting payment and returns `409`.
- Secure proof storage:
  - private disk (`local` by default, override with `BILLING_PAYMENT_PROOF_DISK`);
  - re-encoded to WebP preserving aspect ratio (max dimension 2400);
  - served only through an authenticated House-scoped stream endpoint with `Cache-Control: private, no-store, max-age=0` and `X-Content-Type-Options: nosniff`.
- Payment history APIs and UI: list with filters/pagination, detail, proof viewer, method snapshot preserved even if the method is later renamed, changed, or deactivated.
- Immutability and permanence guards on `PaymentSubmission`: financial fields, transaction details, proof metadata, and method snapshot cannot change; submissions cannot be deleted; new submissions cannot be created as approved.
- Audit logging for payment method create/update and payment submission.
- Typed frontend client and UI:
  - `/admin/payment-methods`
  - `/billing/payments`
  - `/billing/payments/submit?order={id}`
  - checkout success links directly to the payment submission form.

### Out of scope (next phases)

- Payment approval/rejection endpoints or UI, verification notes, admin review queue.
- Subscription activation/entitlement changes after approval (`paid` order handling).
- Invoices, receipts, refunds, chargebacks, or automated payment verification.
- Deleting payment methods that have submission history or rewriting historical payment snapshots.
- Multi-currency payments (`currency` remains pinned to `BDT`).
- Changing tax rules (`tax_amount` remains `0.00`).

## 3. Dependencies from PRD-01/02/03

- `SubscriptionOrder` with House global scope, immutable financial/snapshot fields, and status transition guard.
- `SubscriptionOrderService::markPaymentSubmitted()` transitions `pending_payment → payment_submitted`, expires overdue orders first, and audits the transition.
- House middleware stack: `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `InitializeHouseTenancy`, then Spatie `can:<permission>`.
- Shared `App\Support\Money` (`normalize`, `compare`) for exact decimal equality; no float arithmetic.
- Shared `App\Services\AuditLogService::record()` inside the same transaction.
- Existing image processing (`App\Services\SquareImageProcessor`) and public/private disk configuration.
- Existing permissions/roles admin UI is used to grant `payments.view` and `payments.submit` per House.

## 4. Data model changes

Migrations:

- `backend/database/migrations/2027_01_01_070000_create_payment_methods_table.php`
- `backend/database/migrations/2027_01_01_070001_create_payment_submissions_table.php`

### `payment_methods`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto increment |
| `name` | varchar(100) | required, trimmed |
| `payment_type` | varchar(30) | `bkash`, `nagad`, `bank_transfer`, `other` |
| `account_number` | varchar(100) | required, trimmed |
| `account_type` | varchar(100) | required, trimmed |
| `instructions` | text nullable | trimmed; blank becomes `null` |
| `logo_path` | varchar(255) nullable | relative path on public logo disk under `payment-methods/{uuid}.webp` |
| `is_active` | boolean default `true` | inactive methods are hidden from Houses and reject new submissions |
| timestamps | | |

Indexes: `is_active`, `payment_type`.

### `payment_submissions`

| Column | Type | Rules |
| --- | --- | --- |
| `id` | bigint PK | auto increment |
| `house_id` | uuid FK `tenants.id` | cascade delete on tenant removal; House global scope |
| `subscription_order_id` | bigint FK `subscription_orders.id` | `restrictOnDelete` |
| `payment_method_id` | bigint FK `payment_methods.id` | `restrictOnDelete` |
| `user_id` | bigint FK `users.id` nullable | `nullOnDelete`; actor who submitted |
| `status` | varchar(30) default `pending_verification` | `pending_verification`, `approved`, `rejected` |
| `currency` | varchar(3) default `BDT` | copied from order |
| `amount` | decimal(12,2) | must equal order total |
| `sender_number` | varchar(50) nullable | required for bKash/Nagad |
| `transaction_id` | varchar(100) unique | globally unique after trim/uppercase normalization |
| `payment_date` | date | required |
| `note` | text nullable | optional, trimmed |
| `proof_path` | varchar(255) nullable | private disk path `payment-proofs/{house_id}/{uuid}.webp` |
| `proof_size` | unsigned int nullable | byte size of re-encoded WebP |
| `proof_mime` | varchar(50) nullable | always `image/webp` when proof exists |
| `payment_method_snapshot` | json | immutable method snapshot at submission time |
| timestamps | | |

Indexes: `(house_id, status)`, `(house_id, created_at)`, `subscription_order_id`, `payment_method_id`; unique `transaction_id`.

Configuration:

- `backend/config/billing.php`:
  - `billing.payment_proof_disk` ← `BILLING_PAYMENT_PROOF_DISK` (default `local`)
  - `billing.payment_proof_max_size_kb` ← `BILLING_PAYMENT_PROOF_MAX_SIZE_KB` (default `5120`, min 100)
  - `billing.payment_screenshot_required` ← `BILLING_PAYMENT_SCREENSHOT_REQUIRED` (default `true`)
  - `billing.payment_method_logo_max_size_kb` ← `BILLING_PAYMENT_METHOD_LOGO_MAX_SIZE_KB` (default `2048`, min 100)
- `backend/config/filesystems.php`:
  - `filesystems.payment_logo_disk` ← `PAYMENT_LOGO_DISK` (default `public`)
- `backend/.env.example` documents all five variables.

Models/enums:

- `App\Enums\PaymentMethodType` (`requiresSenderNumber(): bKash/Nagad = true`)
- `App\Enums\PaymentStatus` (`PendingVerification`, `Approved`, `Rejected`; transitions only from pending to approved/rejected; approved/rejected are terminal)
- `App\Models\PaymentMethod` (fillable fields, enum/boolean casts, `active()` scope, `requiresSenderNumber()`, `logoUrl()`, `logoDisk()`, submissions relation)
- `App\Models\PaymentSubmission` (`BelongsToHouse`, casts, `order()`, `paymentMethod()`, `user()`, immutability/deletion guards)
- Factories: `PaymentMethodFactory`, `PaymentSubmissionFactory`

## 5. Payment status model & invariants

| Value | Label | Meaning |
| --- | --- | --- |
| `pending_verification` | Pending verification | Submitted by House Admin, waiting for payment review |
| `approved` | Approved | Reserved for future approval phase |
| `rejected` | Rejected | Reserved for future rejection phase |

Guards in `PaymentSubmission`:

- `creating`: status is always forced to `pending_verification`; a submission can never be created directly as approved or rejected.
- `updating`:
  - terminal statuses (`approved`, `rejected`) cannot be modified;
  - immutable fields cannot become dirty: `house_id`, `subscription_order_id`, `payment_method_id`, `user_id`, `currency`, `amount`, `sender_number`, `transaction_id`, `payment_date`, `note`, `proof_path`, `proof_size`, `proof_mime`, `payment_method_snapshot`;
  - `status` may only follow `PendingVerification → Approved | Rejected`; this is prepared for the future verification service, not exposed via any Phase 04 House route.
- `deleting`: always throws `LogicException`; payment submissions are permanent records.
- `payment_method_snapshot` captures `{id, name, payment_type, payment_type_label, account_number, account_type, instructions, logo_url, requires_sender_number}` at submission time. Later method updates/deactivation never rewrite existing submissions (verified by test).
- Order synchronization:
  - submission service locks the order row for update and calls `SubscriptionOrderService::markPaymentSubmitted()` inside the same DB transaction;
  - overdue pending orders are expired and rejected with `409 Expired orders cannot accept payment.`;
  - an existing `payment_submitted` order rejects another payment submission with `409`;
  - subscription remains inactive because no subscription activation exists in Phase 04.

## 6. Secure image handling

### Payment method logos (public assets)

- Validation (`StorePaymentMethodRequest` / `UpdatePaymentMethodLogoRequest`): file, image, MIME in `jpg,jpeg,png,webp`, `mimetypes:image/jpeg,image/png,image/webp`, max size from config (default 2048 KB), `dimensions:max_width=2048,max_height=2048`.
- `PaymentMethodLogoService` re-encodes to a square WebP (`SquareImageProcessor::toWebp`, max dimension 512), stores under `payment-methods/{uuid}.webp` on `filesystems.payment_logo_disk` (public).
- Replacing/removing a logo deletes the old file after the DB transaction succeeds; failed processing returns validation error on `logo`; storage failure returns `500` without leaking internals.
- Payment logo upload failure cleans up any newly stored file.

### Payment proofs (private assets)

- Validation (`StorePaymentRequest`): file, image, MIME in `jpg,jpeg,png,webp`, `mimetypes:image/jpeg,image/png,image/webp`, max size from `billing.payment_proof_max_size_kb` (default 5120 KB), `dimensions:max_width=4096,max_height=4096`; required or nullable based on `billing.payment_screenshot_required`.
- `PaymentProofService`:
  - re-encodes to WebP preserving aspect ratio with max dimension 2400 (`SquareImageProcessor::toWebpPreservingAspect`);
  - generates a random UUID path scoped by House: `payment-proofs/{house_id}/{uuid}.webp`;
  - stores on private disk `billing.payment_proof_disk` (default `local` → `storage/app/private`), never the `public` disk;
  - malformed images that pass MIME checks but fail GD processing return `422` on `screenshot`.
- On transaction failure after file storage, the proof file is deleted; unique transaction-ID race failure also deletes the proof.
- Proof access:
  - `GET /api/house/payments/{payment}/proof` requires authenticated House session + `payments.view`, resolves only within the active House via `HouseScope`, and streams the WebP inline with `Content-Type: image/webp`, `Cache-Control: private, no-store, max-age=0`, `X-Content-Type-Options: nosniff`.
  - Proof is never linked from `/storage`; no public route exists.
  - Missing proof returns `404`; another House's payment returns `404`; guest `401`; missing permission `403`; Super Admin `403`.

## 7. API contracts

### Super Admin payment method endpoints

All routes are under `/api/admin` and protected by `auth:sanctum`, `EnsureUserIsActive`, `EnsureOtpAccountNotBlocked`, `EnsureSuperAdmin`, `throttle:60,1,admin`, plus model policy checks.

| Method | Path | Throttle | Purpose |
| --- | --- | --- | --- |
| GET | `/api/admin/payment-methods` | admin bucket | List all methods (including inactive), ordered by `id` |
| POST | `/api/admin/payment-methods` | `admin-payment-methods` 30/min | Create method; `multipart/form-data` supports optional `logo` |
| GET | `/api/admin/payment-methods/{paymentMethod}` | admin bucket | View one method |
| PATCH | `/api/admin/payment-methods/{paymentMethod}` | `admin-payment-methods` 30/min | Partial update: `name`, `payment_type`, `account_number`, `account_type`, `instructions`, `is_active` |
| POST | `/api/admin/payment-methods/{paymentMethod}/logo` | `admin-payment-method-logo` 10/min | Upload/replace logo (`multipart/form-data`, field `logo`) |
| DELETE | `/api/admin/payment-methods/{paymentMethod}/logo` | `admin-payment-method-logo` 10/min | Remove logo |

Create request fields:

| Field | Rules |
| --- | --- |
| `name` | required string max 100 (trimmed) |
| `payment_type` | required enum `bkash|nagad|bank_transfer|other` (lowercased/trimmed) |
| `account_number` | required string max 100 |
| `account_type` | required string max 100 |
| `instructions` | sometimes nullable string max 5000; blank becomes `null` |
| `is_active` | sometimes boolean |
| `logo` | sometimes nullable file/image/mimes/mimetypes/max/dimensions as above |

Update request fields: same fields as create but each is `sometimes required` and no `logo` (use the logo endpoint). Unknown fields ignored by `validated()`. Policy `delete` returns `false`; no delete endpoint exists.

Payment method payload (returned as `payment_method` in admin responses and as items in House responses):

```json
{
  "id": 1,
  "name": "bKash Personal",
  "payment_type": "bkash",
  "payment_type_label": "bKash",
  "account_number": "01712345678",
  "account_type": "Personal",
  "instructions": "Send money and submit the transaction ID.",
  "logo_url": "http://localhost:8002/storage/payment-methods/uuid.webp",
  "is_active": true,
  "requires_sender_number": true,
  "created_at": "2027-01-01T10:00:00+00:00",
  "updated_at": "2027-01-01T10:00:00+00:00"
}
```

Admin responses: `{ "payment_methods": [...] }`, `{ "payment_method": {...} }` (`201` on create). Errors: `401`, `403`, `404` (numeric id constrained), `422` validation, `500` generic storage error.

### House payment endpoints

| Method | Path | Authorization | Throttle | Purpose |
| --- | --- | --- | --- | --- |
| GET | `/api/house/payment-methods` | House session + `payments.view` | `house-payment-methods` 60/min | Active methods + payment config for the form |
| POST | `/api/house/orders/{order}/payments` | House session + `payments.submit` | `house-payment-submit` 10/min | Submit manual payment for a pending-payment order |
| GET | `/api/house/payments` | House session + `payments.view` | `house-payments` 60/min | Paginated payment history for active House |
| GET | `/api/house/payments/{payment}` | House session + `payments.view` | `house-payments` 60/min | Payment submission details |
| GET | `/api/house/payments/{payment}/proof` | House session + `payments.view` | `house-payment-proof` 30/min | Stream private proof image |

There is **no** House approve/reject endpoint. A request such as `POST /api/house/payments/{payment}/approve` returns `404` (covered by test).

`GET /api/house/payment-methods` response:

```json
{
  "payment_methods": [ /* active methods ordered by id, payment method payload */ ],
  "payment_config": {
    "screenshot_required": true,
    "screenshot_max_size_kb": 5120,
    "screenshot_mime_types": ["image/jpeg", "image/png", "image/webp"]
  }
}
```

`POST /api/house/orders/{order}/payments` (`multipart/form-data`):

| Field | Rules |
| --- | --- |
| `payment_method_id` | required integer `exists:payment_methods,id`; must be active at both pre-check and locked transaction re-check |
| `amount` | required numeric decimal `0..2` places, `> 0`, max `9999999999.99`; must equal order `total_amount` using `Money::compare` |
| `sender_number` | nullable string max 50 (trimmed; blank becomes `null`); required when method type is `bkash` or `nagad` |
| `transaction_id` | required string max 100; trimmed + uppercased; globally unique across all Houses |
| `payment_date` | required date |
| `note` | nullable string max 2000; blank becomes `null` |
| `screenshot` | required when `billing.payment_screenshot_required` else nullable; file/image/mimes/mimetypes/max/dimensions as above |

The service ignores any client attempts to set `status`, totals, currency, or House; `validated()` only includes declared fields and the service constructs the record.

Success `201`:

```json
{
  "payment": {
    "id": 1,
    "order_id": 42,
    "order": {
      "id": 42,
      "order_number": "SO-20270101-A1B2C3D4",
      "status": "payment_submitted",
      "status_label": "Payment submitted",
      "total": "1000.00",
      "currency": "BDT"
    },
    "payment_method": {
      "id": 1,
      "name": "bKash Personal",
      "payment_type": "bkash",
      "payment_type_label": "bKash",
      "account_number": "01712345678",
      "account_type": "Personal",
      "instructions": "Send money and submit the transaction ID.",
      "logo_url": "http://localhost:8002/storage/payment-methods/uuid.webp",
      "requires_sender_number": true
    },
    "amount": "1000.00",
    "currency": "BDT",
    "sender_number": "01712345678",
    "transaction_id": "TXN-ABC-123",
    "payment_date": "2027-06-01",
    "note": "Paid from personal bKash",
    "status": "pending_verification",
    "status_label": "Pending verification",
    "proof_available": true,
    "proof_url": "/api/house/payments/1/proof",
    "submitted_by": { "id": 2, "name": "House Admin" },
    "created_at": "2027-06-01T10:00:00+00:00",
    "updated_at": "2027-06-01T10:00:00+00:00"
  }
}
```

`GET /api/house/payments` query parameters (`IndexPaymentRequest`):

| Parameter | Rules |
| --- | --- |
| `status` | optional enum `pending_verification|approved|rejected` (trimmed/lowercased; invalid → `422`) |
| `order_id` | optional integer `>= 1` |
| `page` | optional integer `>= 1` |
| `per_page` | optional integer `1..100`, default `20` |

List response: `{ "payments": [...], "meta": { "current_page", "last_page", "per_page", "total" } }`, newest first (`created_at DESC, id DESC`), scoped to the active House. Detail response: `{ "payment": {...} }`.

Errors:

- `401` guest on any House payment endpoint.
- `403` House member without `payments.view`/`payments.submit`; Super Admin rejected by House middleware (`403`).
- `404` missing/another House's order or payment; unknown route like `/approve`.
- `409` order is expired, cancelled, already `payment_submitted`, or another status transition is invalid (order transition exception).
- `422` validation errors (`payment_method_id` inactive/missing, amount mismatch, missing sender number, missing/invalid screenshot, duplicate transaction ID, invalid proof image).
- `500` generic message if private proof storage or logo storage fails; no stack traces or paths leaked.

## 8. Services & processing flow

- `App\Services\PaymentMethodService`: create/update method, logo replace/delete, audit rows, cleanup on failure.
- `App\Services\PaymentMethodLogoService`: re-encode square WebP logo, store on public logo disk, delete old logo.
- `App\Services\PaymentProofService`: re-encode proof WebP preserving aspect, generate House-scoped random path, store on private disk, delete, stream response with security headers.
- `App\Services\PaymentSubmissionService::submit()`:
  1. Pre-validate method exists/active, conditional sender number, screenshot requirement, amount equality, normalized transaction-ID uniqueness.
  2. Process screenshot to WebP in memory before opening the transaction; invalid image → `422`.
  3. Open DB transaction; lock order row for update; if overdue pending order, expire it through `SubscriptionOrderService` and reject with `409`.
  4. Lock payment method row for update; re-check active and conditional sender number and amount equality and duplicate transaction ID.
  5. Call `SubscriptionOrderService::markPaymentSubmitted()` (locks/saves order and writes `subscription_order.payment_submitted` audit).
  6. Create `PaymentSubmission` with `pending_verification`, immutable method snapshot, security metadata.
  7. Store proof bytes on private disk (inside transaction; rollback cleanup on any failure).
  8. Write `payment.submitted` audit row.
  9. Return created submission; controller reloads with `order`, `user` relations and returns `201`.
- Transaction-ID race: unique DB constraint violation is converted to validation error on `transaction_id` and proof cleanup runs.
- `App\Support\Money` is used for amount equality; amounts are persisted/returned as two-decimal strings.

## 9. Audit logging

| Event | Subject | old_values | new_values | Actor |
| --- | --- | --- | --- | --- |
| `payment_method.created` | PaymentMethod | `[]` | method snapshot (`name`, `payment_type`, `account_number`, `account_type`, `instructions`, `logo_path`, `is_active`) | Super Admin |
| `payment_method.updated` | PaymentMethod | previous snapshot | updated snapshot | Super Admin |
| `payment.submitted` | PaymentSubmission | `[]` | `house_id`, `subscription_order_id`, `order_number`, `payment_method_id`, `payment_method_name`, `amount`, `currency`, `transaction_id`, `payment_date`, `status`, `has_proof` | submitting user |
| `subscription_order.payment_submitted` | SubscriptionOrder | previous order status | new status, order number, expiry | submitting user |

`payment_method.updated` fires for field updates, logo replacement, and logo removal. Audit payloads never include proof file contents or secrets.

## 10. Authorization matrix

| Capability | Super Admin | House Admin with permission | Other House members / guests |
| --- | --- | --- | --- |
| Manage payment methods & logos (`/api/admin/payment-methods*`, `/admin/payment-methods`) | Yes | No (`403` admin middleware) | No (`403`/`401`) |
| List active House payment methods (`GET /api/house/payment-methods`) | No (`403` House middleware) | Yes (`payments.view`) | No (`403`/`401`) |
| Submit payment for own House pending order (`POST /api/house/orders/{order}/payments`) | No | Yes (`payments.submit`) | No (`403`/`401`) |
| List/view own House payments (`GET /api/house/payments*`) | No | Yes (`payments.view`) | No (`403`/`401`) |
| Stream own House payment proof (`GET .../proof`) | No | Yes (`payments.view`) | No (`404` cross-House; `403`/`401`) |
| Approve/reject payment | No Phase 04 endpoint | No Phase 04 endpoint | No |

- `payments.view` and `payments.submit` are ordinary Spatie permissions managed per House in the existing permissions/roles admin UI.
- Super Admin receives policy bypass only for admin payment-method routes and is blocked by `InitializeHouseTenancy` from House payment routes.

## 11. Business rules & acceptance mapping

| Rule / acceptance criterion | Implementation |
| --- | --- |
| Multiple manual methods (bKash, Nagad, Bank Transfer, Other) | `PaymentMethodType` enum + admin create/update UI/API; validation restricts type |
| Super Admin configures account number/type, instructions, logo, active status | Admin endpoints, Form Requests, `PaymentMethodService`, logo service, `/admin/payment-methods` page |
| House payment form fields & conditional sender number | `StorePaymentRequest`, `PaymentSubmissionService`, `/billing/payments/submit` page; bKash/Nagad require sender number |
| Amount must match order amount | `Money::normalize` + `Money::compare` in service (pre-check and locked re-check) |
| Duplicate transaction ID prevented | Normalized uppercase global uniqueness check + DB unique index race handling + cross-House test |
| Screenshot JPG/PNG/WebP, configurable max size, secure storage | Validation mimes/mimetypes/max/dimensions + WebP re-encode + private disk + random House-scoped path |
| Unauthorized file access prevented | Proof never on public disk; only streamed through `payments.view` House-scoped route with `no-store`/`nosniff`; tests cover guest/permission/cross-House |
| Statuses on submission: payment `pending_verification`, order `payment_submitted` | Forced in `PaymentSubmissionService` + model creating guard; `SubscriptionOrderService::markPaymentSubmitted()` |
| Inactive method cannot receive new submissions | Active-only House listing + service checks active before and inside locked transaction; test covers deactivation |
| User cannot approve own payment | No House approval route; `POST /api/house/payments/{id}/approve` → `404`; new submissions forced pending; status update guard reserved for future verification service |
| History permanently preserved | No delete endpoint/path; model deleting guard; list/detail/proof endpoints for House; method snapshot preserves historical details after method edits/deactivation |
| Subscription remains inactive until approval | Phase 04 only moves order to `payment_submitted`; no subscription activation code runs; approval/activation deferred |
| Unresolved order blocks new checkout | Existing `CheckoutService` pending-checkout rule includes `payment_submitted`; test confirms `409 A pending checkout already exists for this House.` |
| Expired order rejects payment | Service expires overdue order inside locked transaction and returns `409`; test confirms persistence/audit |
| Financial records immutable | `PaymentSubmission` immutable field guard, forced pending create status, terminal status guard, deletion guard; tests cover |
| Audit trail | `payment_method.created/updated`, `payment.submitted`, `subscription_order.payment_submitted`; tests assert activity logs |

## 12. Frontend

- `frontend/src/lib/payments.ts` — typed client and runtime payload parsers for admin methods, House methods/config, payment history, submission, and authenticated proof blob fetch; CSRF via `X-XSRF-TOKEN`; multipart uploads use `FormData` with `credentials: "include"`.
- `frontend/src/lib/billing-checkout.ts` — added `getHouseOrder()` and `getHouseOrders(status?)` using existing order parser.
- `/admin/payment-methods` — Super Admin create/edit methods, active toggle, logo upload/replace/remove, list table with method snapshot details, field-level errors, loading/empty/error states; Super Admin guard redirects non-super-admins to `/dashboard`.
- `/billing/payments` — House payment history with status filter, pagination, proof viewer fetching authenticated blob URL and revoking it on unmount; pending order list with "Submit payment" links; Super Admin redirected to `/admin/payment-methods`.
- `/billing/payments/submit?order={id}` — House payment form with active methods, conditional sender number, order-total helper, payment date, transaction ID, configurable screenshot input, optional note, server field errors, success state explaining subscription stays inactive pending verification; non-`pending_payment` orders cannot be submitted from UI.
- `/billing/checkout` — confirmation success now links "Continue to payment" to the submit page for the created order.
- `WorkspaceLayout` navigation adds Billing → Payments (House) and Administration → Payment Methods (Super Admin); `page-title.ts` registers new routes.
- Maintained 13px base font, orange-600 accent, zinc neutrals, white cards with 1px zinc-200 borders and rounded-xl corners.
- Shared code after review: `ResolvesActiveHouse` controller concern replaces nine duplicate active-House guards; `NormalizesPaymentMethodInput` request concern removes duplicate normalization in create/update requests; `PaymentMethod::resolvedType()` and `PaymentMethod::submissionSnapshot()` centralize enum resolution and snapshot shape; `PaymentSubmissionService` uses shared validation guards for pre-check and locked re-check; logo cleanup failures do not mask successful DB updates; the submit page shares one data-loading helper between initial load and retry.

## 13. Tests & verification

New feature suite `backend/tests/Feature/ManualPaymentSystemTest.php` (6 tests, 276 assertions):

1. Super Admin payment method management: guest/unauthorized/member rejections, create/trim/normalize all four types, logo re-encode to WebP and replace/remove cleanup, optional instructions clearing, invalid type/logo validation, audit events.
2. House payment submission lifecycle: active-only methods, `payment_config`, valid multipart submission, statuses, snapshot/payload, private WebP proof storage, proof streaming headers/content, guest/permission/cross-House isolation, duplicate submission `409`, no approve route `404`, unresolved order blocks checkout, audit events, historical snapshot preserved after method rename/deactivation, second House cannot access/submit.
3. Validation and uniqueness: amount mismatch, inactive method, missing sender number, missing/invalid/corrupt screenshot, duplicate transaction ID across Houses, successful distinct submission.
4. Configurable screenshot requirement/size and optional proof submission; proof endpoint `404` when no proof.
5. Overdue/expired order rejects payment with `409`, persists expiry/audit, creates no submission.
6. Payment submission immutability/permanence: amount/transaction edits throw, delete throws, approval via model allowed once (for future service), terminal status cannot change back.

Browser coverage: `frontend/e2e/manual-payments.spec.ts` (shared API helpers in `frontend/e2e/support/api.ts`, proof/logo fixture in `frontend/e2e/fixtures/payment-proof.png`). The spec runs the Super Admin payment-method UI flow (create bKash method with logo, active/inactive toggle, validation), verifies inactive methods are hidden from the House API, then runs the House Admin flow: pending order link, conditional sender number, amount-mismatch `422`, valid proof submission to `payment_submitted`/`pending_verification`, authenticated proof viewer, no House approve route (`404`), and inactive subscription check. It needs the four `E2E_*` account variables; the House Admin account must have no unresolved order, and the spec skips when credentials are absent.

Verification run:

- `docker compose exec -T app php artisan test` → 265 passed (3642 assertions), including `ManualPaymentSystemTest` (6 tests, 276 assertions).
- `php backend/vendor/bin/pint --dirty --format agent` on changed backend files → clean.
- `cd frontend && npm run lint` → passed.
- `cd frontend && npm run build` → passed; new routes `/admin/payment-methods`, `/billing/payments`, `/billing/payments/submit` build successfully.
- `cd frontend && npx playwright test e2e/manual-payments.spec.ts` with temporary local Super Admin/House Admin accounts → 1 passed. Temporary accounts and E2E data were removed after the run.

## 14. Deployment / operational notes

- Run `docker compose exec app php artisan migrate` to create `payment_methods` and `payment_submissions` (tested on local PostgreSQL).
- Ensure `public` disk link exists (`php artisan storage:link`) for payment method logos; proofs use the private `local` disk and do not require public exposure.
- Add optional env settings to deployment config if defaults need overriding:
  - `BILLING_PAYMENT_PROOF_DISK=local`
  - `BILLING_PAYMENT_PROOF_MAX_SIZE_KB=5120`
  - `BILLING_PAYMENT_SCREENSHOT_REQUIRED=true`
  - `BILLING_PAYMENT_METHOD_LOGO_MAX_SIZE_KB=2048`
  - `PAYMENT_LOGO_DISK=public`
- After env changes run `php artisan config:clear` (or `optimize:clear`); ensure `storage/app/private` is writable by the app container user and not web-accessible.
- Grant House Admins `payments.view` and `payments.submit` permissions per House via the permissions/roles admin UI; Super Admin manages methods via `/admin/payment-methods`.

## 15. Future-phase hooks

- **Payment verification/approval phase:** add Super Admin (or authorized reviewer) approve/reject endpoints; transition payment `pending_verification → approved|rejected` through a new service inside a DB transaction with audit logs; on approval call `SubscriptionOrderService::markPaid()` and only then activate subscription/entitlements; on rejection keep order/audit history and allow a controlled resubmission policy if specified later.
- **Proof retention/cleanup:** proofs are permanent records in Phase 04; any future retention policy must preserve submission history and audit trail.
- **Invoices/receipts:** read stored `payment_submissions` amounts/currency/transaction/method snapshot and order snapshots; never recalculate historical amounts from current methods or plans.
- **Review UI:** reuse `paymentPayload` shape and permission separation; House endpoints must remain read/submit-only and never expose approval actions to House users.
