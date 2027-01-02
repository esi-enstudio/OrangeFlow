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

## Invoice amounts

- `subtotal` is the gross plan price.
- `discount` is the effective reduction (plan discount, coupon discount, and plan-change credit) and is never negative.
- `total` is the order total and always satisfies `subtotal + tax - discount = total`.
- `paid_amount` is the approved payment amount.

## Billing period

- New subscription orders use the activated subscription period.
- Plan-change upgrades apply immediately, so the billed period starts on the approval day and ends on the subscription end date.
- Renewal orders use the stored renewal period (`new_start_date` to `new_end_date`) instead of the whole subscription span.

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
- Plan-change records

Plan-change records come from the existing PRD-08 table/model; PRD-09 does not create duplicate plan-change state.

## Refund and correction strategy

Issued invoices are immutable: updates and deletes are blocked in the model. Paid invoices are never edited silently. A future refund or correction must be recorded as a separate credit-note/adjustment row that references the original `invoice_id`, its amount, reason, and approver, and the original totals stay unchanged. No credit-note table or endpoint is implemented yet; add it as a separate change when refund or correction flows are scheduled.
