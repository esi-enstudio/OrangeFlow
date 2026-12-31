# OrangeFlow OTP Mail Template Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the current plain login OTP email with OrangeFlow's responsive, table-based branded email template while preserving the existing queued OTP delivery behavior.

**Architecture:** The Laravel `LoginOtpMail` mailable remains the delivery boundary and gains recipient/support values. A Blade email view owns the complete HTML rendering, and `EmailLoginOtpDelivery` supplies the authenticated user's name and the configured mail-from address.

**Tech Stack:** Laravel 13, Blade, inline-CSS HTML email tables, PHPUnit.

**Spec:** `Pasted text #1.txt` shared attachment and the approved OrangeFlow adaptation.

## Global Constraints

- Keep the OTP flow queued and compatible with `LoginOtpMail`.
- Preserve a six-digit OTP and the existing five-minute challenge expiry.
- Use OrangeFlow branding and the orange accent `#EA580C`.
- Keep the email usable in desktop and mobile mail clients with inline CSS and table layouts.
- Do not expose or log OTP values outside the existing mail flow.

## Review Focus

- A recipient name containing HTML characters must render escaped, not executable: add a literal `<script>` fixture test.
- A configured support email containing an unsafe HTML character must remain escaped in the email body.
- An empty or missing recipient name must still produce safe, useful copy: use `there` as the fallback.
- A long OTP or malformed code must not break layout: preserve the six-character monospace box contract.
- The mail subject and expiry copy must match the actual five-minute OTP challenge.

---

### Task 1: Add the OTP mail rendering test

**Files:**
- Create: `backend/tests/Feature/LoginOtpMailTest.php`
- Modify: `backend/app/Mail/LoginOtpMail.php`
- Modify: `backend/app/Services/EmailLoginOtpDelivery.php`
- Modify: `backend/resources/views/emails/login-otp.blade.php`

**Interfaces:**
- `LoginOtpMail` consumes `code: string`, `recipientName: string`, and `supportEmail: string`.
- `EmailLoginOtpDelivery::send(User $user, string $code): void` passes `$user->name`, `config('mail.from.address')`, and `$code`.
- The Blade view receives `code`, `recipientName`, `supportEmail`, `appName`, and `expiryMinutes`.

- [ ] **Step 1: Write the failing test**

Create `backend/tests/Feature/LoginOtpMailTest.php` with a test named `test_login_otp_mail_renders_braned_content_with_safe_values` that instantiates `new LoginOtpMail('482910', 'Emil Rahman', 'support@orangeflow.local')`, renders it, and asserts the HTML contains:

- `OrangeFlow`
- `Hello Emil Rahman,`
- `482910`
- `This code will expire in <strong style="color: #0f172a;">1 minute</strong>.`
- `mailto:support@orangeflow.local`
- `&#039;` or `&lt;script&gt;` for an additional escaping fixture using `Emil <script>` and `support&lt;...`? Use separate assertions with the escaped test body.

The test must render the real mailable and assert real HTML output, not mock behavior.

- [ ] **Step 2: Run the test and verify it fails**

Run:

```bash
cd backend
docker compose exec app php artisan test --filter=LoginOtpMailTest
```

Expected: the test fails because `LoginOtpMail` does not accept recipient/support values or the Blade view is still the placeholder content.

- [ ] **Step 3: Add the minimal mail values**

Modify `LoginOtpMail::__construct` to accept:

```php
public readonly string $code,
public readonly string $recipientName,
public readonly string $supportEmail,
public readonly int $expiryMinutes = 1,
```

Update `EmailLoginOtpDelivery::send` to construct the mailable with `$user->name`, `(string) config('mail.from.address')`, and the existing code.

- [ ] **Step 4: Replace the Blade email view**

Replace `backend/resources/views/emails/login-otp.blade.php` with a 560px table-based HTML email using:

- a 5px OrangeFlow orange top bar
- an OrangeFlow text header
- `Hello {{ recipientName }}`
- the OTP in a monospace, letter-spaced highlight box
- the five-minute expiry and security warning
- support mailto copy
- a current-year footer
- inline CSS and Outlook MSO fallback

Escape every dynamic value through Blade. Derive `appName` from `config('app.name')` or `'OrangeFlow'`, with `appName = 'OrangeFlow'` as the normal project value.

- [ ] **Step 5: Run the focused test**

Run:

```bash
cd backend
docker compose exec app php artisan test --filter=LoginOtpMailTest
```

Expected: the real rendered mailable contains the OrangeFlow template and escaped dynamic values.

- [ ] **Step 6: Run existing OTP tests**

Run:

```bash
cd backend
docker compose exec app php artisan test --filter=LoginOtp
```

Expected: OTP API and mail delivery tests remain green.

- [ ] **Step 7: Run the Laravel test suite**

Run:

```bash
cd backend
docker compose exec app php artisan test
```

Expected: the backend suite passes, or unrelated pre-existing failures are reported by name.
