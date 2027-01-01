# PRD-09 Invoice & Billing History Design

## Intent

Generate an immutable invoice for every approved payment and let Houses and Super Admins retrieve invoice history and PDF downloads securely.

## Goals

- Create exactly one invoice for one approved payment.
- Freeze house, plan, billing period, financial, payment method, and transaction data.
- Generate and stream a professional PDF.
- Expose House billing history for orders, payments, invoices, and renewals.
- Expose Super Admin all-House invoice management.

## Non-goals

- Refund, credit-note, or correction posting.
- Invoice editing or deletion after generation.
- Recalculating historical totals from current plans/prices.
- Automated tax engines or external accounting integrations.

## Approaches

1. **Immutable invoice row plus Dompdf Blade template (selected).** It preserves frozen snapshots and uses the existing Laravel stack.
2. **Generate PDFs without storing rows.** This loses the unique invoice number, history, and security guarantees.
3. **Store HTML only.** It does not satisfy downloadable PDF or immutable paid-invoice requirements.

## Data model

Create `invoices` with:

- House, subscription, subscription order, payment, plan, plan price references
- Unique invoice number
- Status `issued`
- Currency and frozen decimal financial fields
- Billing period start/end
- House snapshot, plan snapshot, pricing snapshot
- Payment method snapshot, transaction ID, payment date
- Issued-at and approver references

Unique constraints: `payment_id` and `invoice_number`. The model blocks updates/deletes after creation.

## Generation

Inside `PaymentVerificationService::approve()`, after the order is paid and payment is approved, call `InvoiceService::generateForApprovedPayment()` in the same DB transaction. `payment_id` uniqueness and row locking make generation idempotent.

Invoice number uses `INV-YYYYMMDD-XXXXXXXX`; generation rechecks uniqueness.

## PDF

Use Dompdf for server-side PDF rendering from `resources/views/invoices/pdf.blade.php`. Store no untrusted HTML. Responses stream with private cache headers and `Content-Disposition: attachment; filename="INV...pdf"`.

## APIs

House:

- `GET /api/house/invoices`
- `GET /api/house/invoices/{invoice}`
- `GET /api/house/invoices/{invoice}/pdf`
- `GET /api/house/billing-history`

Admin:

- `GET /api/admin/invoices`
- `GET /api/admin/invoices/{invoice}`
- `GET /api/admin/invoices/{invoice}/pdf`

House routes require `subscriptions.view` or `payments.view` based on the existing authorization matrix. Admin routes require Super Admin middleware.

## Billing history

The House history API aggregates paginated order and payment lists plus invoice and renewal collections. PRD-08 plan-change records are included if and only if their table/service exists; it is not duplicated in PRD-09.

## Security

House invoices resolve only inside the active tenant and return `404` for another House. Admin PDF access is Super Admin-only. Invoice fields, totals, and snapshots are read-only and never accepted from clients.
