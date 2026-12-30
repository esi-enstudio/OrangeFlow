# Email OTP Login Design

## Intent

Add a second verification step to OrangeFlow sign-in so an account with login OTP enabled must prove access to its registered email after entering its password. Provide a security setting on the Settings page and keep delivery extensible for a future phone/SMS channel.

## Goals

- Require a one-time email code on every password login when the account setting is enabled.
- Default the setting to enabled for existing and new users.
- Let an authenticated user enable or disable OTP from Settings.
- Keep the login session unauthenticated until the code is verified.
- Keep OTP generation, verification, and delivery in backend services with a delivery contract that can later support SMS.
- Keep the existing Laravel session + Sanctum SPA authentication.

## Non-goals

- Phone number collection, phone verification, or SMS delivery in this change.
- Replacing password authentication or changing account roles.
- Adding a third-party mail/SMS dependency or provider credentials to source control.

## Approaches

1. **Mandatory OTP with an informational Settings card:** strongest policy but does not let the user control the requested setting. Not selected.
2. **Per-account OTP toggle, enabled by default, with email delivery:** selected. It gives the user a real security setting while preserving OTP for all logins by default. An authenticated user can disable it, so OTP is required on every login only while that account setting is enabled.
3. **Global OTP policy setting:** could force one policy across all accounts, but this app's existing settings are user-facing and the current login is account-based. It adds global configuration and administration semantics that were not requested.

## Design

Add a boolean `login_otp_enabled` user field, defaulting to true. Password login validates credentials and role first. If OTP is enabled, it creates a short-lived opaque challenge and sends a six-digit code to the account email, returning a challenge response without authenticating the session. Store only a hash of the code with its expiry, remember choice, and bounded failure state. Verification is one-time, expires after five minutes, and only then logs in and regenerates the session. Allow at most five incorrect codes per challenge; further failures invalidate it. Permit no more than three resends per minute and require a 60-second cooldown between resends. A resend replaces the code but preserves the original expiry and failed-attempt count. Keep only one active challenge per account. Mail delivery failure invalidates the challenge and returns an explicit error so the user can start login again. Changing the OTP setting invalidates that account's pending challenge.

If OTP is disabled for the account, preserve the current password-only session behavior. Add authenticated API operations to read and update the setting; update it explicitly rather than through general profile mass assignment. Show the toggle in a Login security card on the Settings page, defaulting to on, and describe email as the current delivery method.

Use a backend delivery interface with an email implementation. The interface accepts a user and code so a future SMS implementation can be added without changing the authentication challenge flow. Use Laravel's configured mail transport; do not hardcode mail credentials. Reject the `log` and `array` mailers outside the testing environment so plaintext OTPs are not written to logs or falsely treated as delivered. The current development default is `MAIL_MAILER=log`, so actual inbox delivery requires configuring SMTP or another supported transport in the backend environment.

The login UI becomes a two-step form: credentials, then code with resend and return-to-login actions. Preserve the remember choice across the challenge, report server errors, and only navigate to the workspace after verification.

## Constraints and security

- Continue to use Sanctum's CSRF-protected session cookies; do not issue bearer tokens.
- Only the existing super-admin role can authenticate.
- Never return the OTP in API responses or log plaintext OTPs.
- Reject non-delivering `log` and `array` mailers outside tests; a configuration failure must not look like a delivered OTP.
- Do not authenticate a user or reveal whether an account exists before OTP verification.
- Expire and consume successful challenges; enforce bounded attempts and endpoint throttling.
- OTP channels are extensible in code, but only email is exposed and available now.

## Acceptance

- A valid password for an OTP-enabled super-admin starts an email challenge and does not create an authenticated session.
- A correct unexpired code authenticates the account once; wrong, expired, exhausted, and reused codes do not.
- Invalid credentials, non-admin users, and mail delivery errors do not create an authenticated session.
- A non-delivering mailer cannot create a challenge or authenticate the account outside testing.
- With OTP disabled, a valid super-admin password retains current login behavior.
- An authenticated user can read and update the OTP setting; guests cannot.
- The Settings page shows and updates the setting, and the login flow supports requesting, resending, and verifying email codes.
- Tests cover challenge lifecycle, throttling/security boundaries, setting behavior, and frontend login state transitions.
