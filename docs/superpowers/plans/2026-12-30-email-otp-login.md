# Email OTP Login Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add email OTP verification to password login, an account security toggle, and an email-first delivery boundary that can later support phone.

**Architecture:** Keep Sanctum session authentication and delay session creation until an OTP challenge is verified. A backend OTP service owns cached challenges and delegates email delivery through a channel contract; authenticated API routes manage the account setting. The frontend consumes typed challenge responses and renders a two-step login.

**Tech Stack:** Laravel 13, PHP, Laravel cache/mail/session, PostgreSQL, Next.js 16, React 19, TypeScript, Node test runner.

**Spec:** [2026-12-30-email-otp-login-design.md](../specs/2026-12-30-email-otp-login-design.md)

## Global Constraints

- Continue to use Sanctum's CSRF-protected session cookies; do not issue bearer tokens.
- Only the existing super-admin role can authenticate.
- Never return the OTP in API responses or log plaintext OTPs.
- Reject `log` and `array` mailers outside testing so OTPs are not logged or falsely treated as delivered.
- Do not authenticate a user or reveal whether an account exists before OTP verification.
- Expire and consume successful challenges; enforce bounded attempts and endpoint throttling.
- OTP channels are extensible in code, but only email is exposed and available now.
- OTP is enabled by default; an account may disable it through authenticated Settings.
- OTP expires after five minutes; five incorrect codes invalidate the challenge.
- Limit verification routes to 10 attempts per minute per IP in addition to the five-attempt challenge limit.
- Permit at most three resends per minute, with a 60-second cooldown between resends.
- Resending replaces the code but preserves the original expiry and failed-attempt count.
- Keep only one active challenge per account; mail delivery failure or setting changes invalidate it.
- Use the configured Laravel mail transport; do not hardcode mail credentials or add a delivery dependency.

## Review Focus

- A failed mail transport or non-delivering mailer must not create an authenticated session or leave a usable challenge; test a delivery exception and an explicitly configured `log` mailer.
- Resend must not extend expiry or reset failed attempts; use separate fake-clock tests for each invariant.
- A setting update must invalidate a pending challenge; test that the previous code cannot authenticate afterward.
- Incorrect, expired, exhausted, and reused codes must never authenticate; test each challenge boundary.
- A password failure must remain generic for an unknown account, wrong password, and non-admin; retain and run the existing feature test.

---

### Task 1: OTP challenge and email delivery

**Files:**
- Create: `backend/app/Contracts/LoginOtpDelivery.php`
- Create: `backend/app/Services/EmailLoginOtpDelivery.php`
- Create: `backend/app/Services/LoginOtpService.php`
- Create: `backend/app/Exceptions/LoginOtpDeliveryException.php`
- Create: `backend/app/Http/Controllers/AuthController.php`
- Create: `backend/app/Http/Requests/LoginRequest.php`
- Create: `backend/app/Http/Requests/VerifyLoginOtpRequest.php`
- Create: `backend/app/Http/Requests/ResendLoginOtpRequest.php`
- Create: `backend/app/Mail/LoginOtpMail.php`
- Create: `backend/resources/views/emails/login-otp.blade.php`
- Modify: `backend/app/Providers/AppServiceProvider.php`
- Create: `backend/database/migrations/2026_12_30_165707_add_login_otp_enabled_to_users_table.php`
- Modify: `backend/app/Models/User.php`
- Modify: `backend/routes/api.php`
- Modify: `backend/tests/Feature/SuperAdminAuthTest.php`
- Test: `backend/tests/Feature/LoginOtpApiTest.php`

**Interfaces:**
- `LoginOtpDelivery::send(User $user, string $code): void`; bind it to `EmailLoginOtpDelivery`.
- `LoginOtpService::issue(User $user, bool $remember): string` returns an opaque challenge ID only after delivery succeeds.
- `LoginOtpService::verify(string $challengeId, string $code): array` returns `['user' => User, 'remember' => bool]`; invalid, expired, exhausted, and reused challenges raise a validation error.
- `LoginOtpService::resend(string $challengeId): void` replaces the code without changing expiry or failed-attempt count.
- `User.login_otp_enabled` is a boolean, database-default true, and not generally mass assignable.

- [x] **Step 1: Write focused failing API tests** named `test_enabled_admin_login_sends_otp_without_authenticating`, `test_verified_admin_login_consumes_code_and_regenerates_session`, `test_wrong_code_is_rejected`, `test_expired_code_is_rejected`, `test_fifth_wrong_code_invalidates_challenge`, `test_reused_code_is_rejected`, `test_resend_preserves_failed_attempt_limit`, `test_resend_does_not_extend_original_expiry`, `test_resend_mail_failure_invalidates_the_challenge`, `test_log_and_array_mailers_are_rejected_outside_testing`, and `test_login_otp_defaults_to_enabled`.
- [x] **Step 2: Run `docker compose exec -T app php artisan test --filter=LoginOtpApiTest`** and confirm the tests fail by assertion against the current password-only/404 behavior.
- [x] **Step 3: Implement the migration, user cast, delivery contract and email mailable, provider binding, cache-backed challenge service, auth requests/controller, and routes.** Store only a password hash of the code; keep one challenge per account; preserve the five-minute expiry and failed count on resend; invalidate after delivery errors; reject `log` and `array` mailers outside tests; create a session only after successful verification. Give each throttle limit a unique prefix.
- [x] **Step 4: Run `docker compose exec -T app php artisan test --filter='SuperAdminAuthTest|LoginOtpApiTest'`** and confirm existing auth behavior and new challenge API behavior pass.

### Task 2: Account OTP setting API

**Files:**
- Create: `backend/app/Http/Requests/UpdateLoginOtpSettingRequest.php`
- Modify: `backend/app/Http/Controllers/AuthController.php`
- Modify: `backend/app/Services/LoginOtpService.php`
- Modify: `backend/routes/api.php`
- Modify: `backend/app/Models/User.php`
- Test: `backend/tests/Feature/LoginOtpSettingTest.php`

**Interfaces:**
- `PATCH /api/auth/login-otp-setting`: authenticated only; accepts `{ enabled: boolean }`; returns `{ login_otp_enabled: boolean }` and invalidates a pending challenge.
- `GET /api/auth/session` and successful password-only/verified login user payloads include `login_otp_enabled` (implemented in Task 1).
- `LoginOtpService::updateSetting(User $user, bool $enabled): User` updates the setting while holding the same per-account challenge lock.

- [x] **Step 1: Write failing setting API tests** named `test_guest_cannot_update_otp_setting`, `test_setting_update_invalidates_pending_challenge`, and `test_disabled_otp_keeps_password_only_login`.
- [x] **Step 2: Run `docker compose exec -T app php artisan test --filter=LoginOtpSettingTest`** and confirm the setting endpoint is missing or incomplete.
- [x] **Step 3: Implement `LoginOtpService::updateSetting(User $user, bool $enabled): User` to acquire the account challenge lock, invalidate its pending challenge, save the boolean directly, and return the user. Call it from the authenticated controller endpoint.**
- [x] **Step 4: Run `docker compose exec -T app php artisan test --filter='SuperAdminAuthTest|LoginOtpApiTest|LoginOtpSettingTest'`** and confirm existing authentication, challenge, and setting behavior pass.

### Task 3: Two-step frontend login

**Files:**
- Modify: `frontend/src/lib/auth.ts`
- Modify: `frontend/src/app/login/page.tsx`
- Modify: `frontend/src/lib/validation/auth-schemas.ts`
- Modify: `frontend/tests/auth.test.mjs`
- Test: `frontend/tests/login-otp.test.mjs`

**Interfaces:**
- `login(email, password, remember)` returns a discriminated result: `{ otpRequired: false, user }` or `{ otpRequired: true, challengeId }`.
- `verifyLoginOtp(challengeId, code)` returns `AuthUser`.
- `resendLoginOtp(challengeId)` resolves only when the server accepts the resend.
- Keep CSRF, credentialed requests, and existing `AuthError` handling.

- [x] **Step 1: Write failing Node tests** for parsing both login responses, posting verification and resend with CSRF, and handling malformed/error responses.
- [x] **Step 2: Run `cd frontend && node --experimental-transform-types --test tests/auth.test.mjs tests/login-otp.test.mjs`** and confirm the new API cases fail.
- [x] **Step 3: Implement typed auth helpers and update the login page to switch from credentials to a six-digit OTP form.** Preserve remember choice, show resend and return-to-login actions, prevent workspace navigation before verification, and surface server errors.
- [x] **Step 4: Run `cd frontend && node --experimental-transform-types --test tests/auth.test.mjs tests/login-otp.test.mjs`** and confirm all auth helper tests pass.
- [x] **Step 5: Run `cd frontend && npm run build`** and confirm TypeScript and Next.js compilation succeed.

### Task 4: Settings UI, documentation, and full verification

**Files:**
- Modify: `frontend/src/app/settings/page.tsx`
- Modify: `frontend/src/lib/auth.ts`
- Modify: `frontend/src/components/ui.tsx` only if an existing switch control is unavailable
- Modify: `backend/README.md`
- Modify: `frontend/tests/auth.test.mjs`

**Interfaces:**
- Add `updateLoginOtpSetting(enabled: boolean): Promise<boolean>` to the auth helper, using `PATCH /api/auth/login-otp-setting` and Sanctum CSRF.
- Settings displays the authenticated user's current OTP state, can update it, and identifies email as the current delivery channel.

- [x] **Step 1: Write a failing auth-helper test** that setting updates send the expected CSRF-protected request and parse the returned boolean.
- [x] **Step 2: Run `cd frontend && node --experimental-transform-types --test tests/auth.test.mjs`** and confirm the new setting test fails.
- [x] **Step 3: Implement the Settings security card and helper.** Initialize from the authenticated user payload, keep UI state synchronized after save, and show errors rather than a success-shaped fallback.
- [x] **Step 4: Document that actual email delivery requires a configured Laravel mail transport and list the supported environment variables without adding credentials.**
- [x] **Step 5: Run `docker compose exec -T app php artisan test` and `cd frontend && node --experimental-transform-types --test tests/*.test.mjs && npm run build`; confirm all suites and the production build pass.**
