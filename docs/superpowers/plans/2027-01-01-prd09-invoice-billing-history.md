# PRD-09 Invoice & Billing History Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Generate immutable invoices after payment approval and provide secure House/Admin invoice and billing-history views.

**Architecture:** Add an immutable `invoices` table and `InvoiceService`; generate inside `PaymentVerificationService::approve()`, freeze snapshots, render PDFs through Dompdf, and expose tenant-scoped APIs plus frontend history pages.

**Tech Stack:** Laravel 13, PHP 8.5, PostgreSQL, Dompdf, PHPUnit, Next.js, React, TypeScript.

**Spec:** `docs/superpowers/specs/2027-01-01-prd09-invoice-billing-history-design.md`

## Global Constraints

- Invoice is created only after successful payment approval.
- `payment_id` and invoice number are unique.
- Invoice financial fields and snapshots are immutable.
- House invoice access is tenant-scoped.
- Super Admin is the only Admin invoice viewer.
- PDF responses are private attachments; no untrusted HTML.
- No refunds or corrections mutate an issued invoice.

## Review Focus

- Duplicate approval: no second invoice or mutated total.
- Cross-House invoice/PDF: return `404`.
- Invoice number race: unique and retry-safe.
- Amount mismatch: invoice never uses client-supplied totals.
- Approved-only generation: pending/rejected payments create no invoice.
- Paid invoice immutability: update/delete attempts throw.
- Billing history: orders/payments/invoices/renewals are all represented from stored records.

---

### Task 1: Add invoice schema and model

**Files:**
- Create: `backend/database/migrations/2027_01_01_120000_create_invoices_table.php`
- Create: `backend/app/Models/Invoice.php`
- Create: `backend/app/Enums/InvoiceStatus.php`
- Test: `backend/tests/Feature/InvoiceBillingHistoryTest.php`

**Interfaces:**
- Produces `InvoiceStatus::Issued`
- Produces immutable `Invoice` model.

- [ ] **Step 1:** Add a failing test that creates an invoice and asserts unique number/payment fields, frozen snapshots, update/delete rejection.
- [ ] **Step 2:** Run the focused test and verify it fails because invoice classes/table do not exist.
- [ ] **Step 3:** Create migration/enums/model with unique constraints and immutable guards.
- [ ] **Step 4:** Run the focused test and verify it passes.

### Task 2: Generate invoice on approved payment

**Files:**
- Create: `backend/app/Services/InvoiceService.php`
- Modify: `backend/app/Services/PaymentVerificationService.php`
- Modify: `backend/app/Models/PaymentSubmission.php` if needed
- Test: `backend/tests/Feature/InvoiceBillingHistoryTest.php`

**Interfaces:**
- Produces `InvoiceService::generateForApprovedPayment(PaymentSubmission, User): Invoice`

- [ ] **Step 1:** Add failing tests for approved payment invoice creation, duplicate approval, and rejected/pending no invoice.
- [ ] **Step 2:** Run the focused test and verify invoice generation is missing.
- [ ] **Step 3:** Implement `InvoiceService` with row locks, unique invoice number, snapshot freezing, and duplicate prevention.
- [ ] **Step 4:** Wire generation inside `PaymentVerificationService::approve()` before post-commit dispatch.
- [ ] **Step 5:** Run the focused test and verify approval/rejection behavior passes.

### Task 3: Add PDF rendering and invoice APIs

**Files:**
- Create: `backend/resources/views/invoices/pdf.blade.php`
- Create: `backend/app/Http/Controllers/InvoiceController.php`
- Create: `backend/app/Http/Controllers/AdminInvoiceController.php`
- Create: `backend/app/Http/Controllers/Concerns/FormatsInvoicePayloads.php`
- Create: `backend/app/Http/Requests/IndexInvoiceRequest.php`
- Modify: `backend/routes/api.php`
- Modify: `backend/composer.json`
- Test: `backend/tests/Feature/InvoiceBillingHistoryTest.php`

**Interfaces:**
- Produces House/Admin list/detail/PDF routes.

- [ ] **Step 1:** Add failing HTTP tests for House isolation, Admin access, PDF headers/content, and invalid invoice access.
- [ ] **Step 2:** Run the focused test and verify routes fail.
- [ ] **Step 3:** Install a Laravel-compatible Dompdf dependency and implement PDF generation.
- [ ] **Step 4:** Implement controllers/Form Requests/routes and private PDF streaming.
- [ ] **Step 5:** Run the focused test and verify it passes.

### Task 4: Add billing history API and frontend

**Files:**
- Create: `backend/app/Http/Controllers/BillingHistoryController.php`
- Create: `backend/app/Services/BillingHistoryService.php`
- Create: `frontend/src/lib/invoices.ts`
- Create: `frontend/src/app/billing/history/page.tsx`
- Modify: `frontend/src/app/billing/payments/page.tsx`
- Test: `backend/tests/Feature/InvoiceBillingHistoryTest.php`
- Test: `frontend/tests/invoice-billing-history.test.mjs`

**Interfaces:**
- Produces `{ orders, payments, invoices, renewals }` billing-history response.

- [ ] **Step 1:** Add failing API/UI tests for combined history and secure invoice download links.
- [ ] **Step 2:** Run tests and verify missing implementation fails.
- [ ] **Step 3:** Implement server aggregation and typed frontend page with PDF download.
- [ ] **Step 4:** Run focused backend/frontend tests and verify pass.

### Task 5: Remove topbar tenant selector visible label

**Files:**
- Modify: `frontend/src/components/ui/tenant-switcher.tsx`
- Test: `frontend/tests/tenant-switcher.test.mjs`

- [ ] **Step 1:** Add a failing source test that requires no `<Label>` wrapper and an `aria-label`.
- [ ] **Step 2:** Run test and verify it fails.
- [ ] **Step 3:** Remove the visible label and keep `aria-label={label}`.
- [ ] **Step 4:** Run test and verify pass.

### Task 6: Add PRD-09 documentation and verify

**Files:**
- Create: `docs/billing-subscription/PRD-09-INVOICE-BILLING-HISTORY.md`
- Modify: `docs/billing-subscription/PRD-00-MASTER.md`
- Modify: `backend/.env.example` if PDF config is needed

- [ ] **Step 1:** Document invoice fields, routes, immutability, and PDF behavior.
- [ ] **Step 2:** Run full Laravel tests.
- [ ] **Step 3:** Run Pint.
- [ ] **Step 4:** Run frontend lint/build.
- [ ] **Step 5:** Review the final `main` diff and status.
