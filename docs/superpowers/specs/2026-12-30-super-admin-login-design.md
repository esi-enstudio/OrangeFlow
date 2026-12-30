# Super-Admin Sanctum SPA Authentication Design

## Intent

The owner needs a real super-admin account and a working way to sign in to OrangeFlow. The login flow already uses Laravel sessions; this change adopts Sanctum's first-party SPA authentication so the Next.js frontend can keep using secure, CSRF-protected session cookies.

## Goals

- Configure Laravel Sanctum for first-party SPA authentication.
- Keep session-cookie authentication for the existing browser frontend.
- Restrict the authenticated workspace to users with the `super_admin` role.
- Provide a CLI-only bootstrap command that creates the first super-admin with a generated, one-time password.
- Connect the existing login, dashboard, and logout screens to the API.

## Non-goals

- Issuing personal access tokens or supporting third-party API clients.
- User invitations, registration, password reset, or a general permissions system.
- Changing the existing dashboard preview content into real project data.
- Adding a fixed or committed admin password.

## Constraints and security

- Keep the existing Laravel, Next.js, and PostgreSQL stack; Sanctum is the only auth package added.
- Keep API traffic on `NEXT_PUBLIC_API_URL` and retain the configured localhost CORS origin.
- Use Sanctum stateful API middleware with Laravel's session guard, CSRF protection, password hashing, and session regeneration.
- Protect authenticated API endpoints with `auth:sanctum`.
- Only a super-admin may authenticate; return generic invalid-credential errors.
- Limit login to three attempts per minute and generate the initial password at command runtime; never persist or log it in source/config.
- Bootstrap the local database only after migrations; show the generated password once to the operator.

## Approaches

1. **Seed a static demo user:** simple, but the current login is only a preview and committed credentials would be unsafe. Rejected.
2. **Sanctum SPA authentication:** uses stateful cookie sessions and CSRF protection for the first-party Next.js browser client; selected because it fits the existing login/session flow and avoids exposing bearer tokens to the browser.
3. **Sanctum personal access tokens:** intended for mobile or third-party clients, but adds token issuance, storage, and revocation concerns that this browser-only login does not need. Rejected.

## Design

Keep the existing `role` column, super-admin bootstrap command, and auth screens. Install and configure Sanctum, register `statefulApi` middleware, and configure the local frontend as a stateful domain. Initialize CSRF through Sanctum's `/sanctum/csrf-cookie` endpoint. Keep the existing `/api/auth/login`, `/api/auth/user`, and `/api/auth/logout` response shapes; use Laravel's session guard to log in, protect current-user/logout with `auth:sanctum`, and limit login to three attempts per minute.

The frontend uses one typed auth helper to make credentialed requests and send the URL-decoded Sanctum `XSRF-TOKEN` cookie as `X-XSRF-TOKEN`. The login form reports API errors, dashboard checks the current session before displaying its preview, and the logout screen ends the session before confirming sign-out. README instructions explain bootstrapping and securely storing the generated credential.

## Acceptance

- The existing Next.js origin is treated as stateful and Sanctum CSRF/session cookies work through the configured API origin.
- A newly provisioned super-admin can sign in and obtain an authenticated session.
- A fourth login attempt within one minute is rejected with HTTP 429.
- Invalid credentials and non-admin accounts cannot sign in.
- Unauthenticated users cannot access the authenticated-user endpoint or dashboard preview.
- Logout invalidates the session.
- The initial password is generated at runtime and never hard-coded.
