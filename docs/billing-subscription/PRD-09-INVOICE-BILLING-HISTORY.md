# PRD-09 — Invoice & Billing History

Status: Implemented.

## Invoice records

Approved manual payments generate exactly one immutable `invoices` row inside the payment approval transaction.

Each invoice freezes:

- House identity and address snapshot
- Subscription and order references
- Plan and plan-price references
- Plan/pricing snapshots
- Payment method snapshot
- Subtotal, discount, tax, total, and paid amount
- Billing period, payment date, transaction ID
- Invoice number, issue time, and approver

Invoice numbers use `INV-YYYYMMDD-XXXXXXXX`. `payment_id` and `invoice_number` are unique.

## PDF

Invoices render through a Blade template using Laravel Dompdf and download with private attachment headers. The PDF includes House, distributor, plan, billing period, subtotal, discount, tax, total, paid amount, payment date, transaction ID, and payment method.

## APIs

House:

- `GET /api/house/invoices`
- `GET /api/house/invoices/{invoice}`
- `GET /api/house/invoices/{invoice}/pdf`
- `GET /api/house/billing-history`

Super Admin:

- `GET /api/admin/invoices`
- `GET /api/admin/invoices/{invoice}`
- `GET /api/admin/invoices/{invoice}/pdf`

House invoice access is tenant-scoped and requires `payments.view`; Super Admin access is protected by `EnsureSuperAdmin`.

## Billing history

The House billing-history response includes stored:

- Subscription orders
- Payment submissions
- Invoices
- Subscription renewals

Plan-change records are included only if an existing PRD-08 table/model is present; PRD-09 does not create duplicate plan-change state.
