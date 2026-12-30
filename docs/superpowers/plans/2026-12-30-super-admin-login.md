# Super-Admin Sanctum SPA Authentication Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Configure Sanctum's first-party SPA session authentication for OrangeFlow's super-admin login.

**Architecture:** Use Sanctum stateful API middleware and Laravel session cookies for the first-party Next.js app. Keep the existing super-admin-only login, throttling, role checks, and generated-password bootstrap command; use Sanctum CSRF cookies and `auth:sanctum` for protected API routes.

**Tech Stack:** Laravel 13, Sanctum, PHP 8.5, PostgreSQL 17, Next.js 16, React 19, TypeScript.

**Spec:** `docs/superpowers/specs/2026-12-30-super-admin-login-design.md`

## Global Constraints

- Keep the existing Laravel, Next.js, and PostgreSQL stack; Sanctum is the only auth package added.
- Keep API traffic on `NEXT_PUBLIC_API_URL` and retain the configured localhost CORS origin.
- Use Sanctum stateful API middleware with Laravel's session guard, CSRF protection, password hashing, and session regeneration.
- Protect authenticated API endpoints with `auth:sanctum`.
- Do not issue personal access tokens for the first-party browser frontend.
- Only a super-admin may authenticate; return generic invalid-credential errors.
- Limit login to three attempts per minute and generate the initial password at command runtime; never persist or log it in source/config.
- Bootstrap the local database only after migrations; show the generated password once to the operator.

## Review Focus

- The configured Next.js origin must be treated as stateful; assert Sanctum middleware and exercise cookie/session authentication.
- CSRF must use Sanctum's cookie endpoint and `X-XSRF-TOKEN`; assert the frontend sends the decoded cookie value.
- Incorrect credentials and non-super-admin credentials must return the same generic login failure.
- A fourth login attempt within one minute must return HTTP 429.
- Unauthenticated requests to `/api/auth/user` and `/api/auth/logout` must remain rejected.
- Login must regenerate the session ID; preserve the existing session-fixation regression assertion.
- Keep all existing bootstrap-command password/hash and duplicate-refusal tests passing.

---

### Task 1: Configure Sanctum SPA authentication

**Files:**
- Modify: `backend/composer.json`, `backend/composer.lock`
- Modify: `backend/bootstrap/app.php`
- Modify: `backend/config/sanctum.php`
- Modify: `backend/.env.example`
- Modify: `backend/routes/api.php`
- Modify: `backend/tests/Feature/SuperAdminAuthTest.php`

**Interfaces:**
- `GET /sanctum/csrf-cookie` initializes CSRF protection and sets Sanctum's `XSRF-TOKEN` cookie.
- `POST /api/auth/login` accepts `{ email, password, remember? }`, returns `{ user: { id, name, email, role } }` on success, and rejects other credentials with a generic 422 response.
- `GET /api/auth/user` returns the authenticated user object or 401.
- `POST /api/auth/logout` invalidates the session and returns `{ message: "Signed out." }`.

- [x] **Step 1: Write a failing feature test** asserting API auth uses Sanctum stateful authentication and protected routes reject guests while allowing authenticated super-admin sessions.
- [x] **Step 2: Run `docker compose exec app php artisan test --filter=SuperAdminAuthTest`** and confirm the Sanctum middleware/session assertion fails before implementation.
- [x] **Step 3: Install Sanctum and configure SPA auth** with the local frontend stateful domain, Sanctum stateful API middleware, Sanctum CSRF route, and `auth:sanctum` guards. Preserve login validation, throttling, role restriction, response shapes, and logout session invalidation.
- [x] **Step 4: Run the focused backend auth tests** and confirm all pass, including login session regeneration and guest rejection.

### Task 2: Use Sanctum CSRF cookies in the frontend

**Files:**
- Modify: `frontend/src/lib/auth.ts`
- Test: `frontend/tests/auth.test.mjs`
- Modify: `README.md`

**Interfaces:**
- `getCurrentUser(): Promise<AuthUser>` continues to load the session identity or throw on unauthenticated/network failure.
- `login(email: string, password: string, remember: boolean): Promise<AuthUser>` initializes `/sanctum/csrf-cookie`, then sends the decoded `XSRF-TOKEN` in `X-XSRF-TOKEN`.
- `logout(): Promise<void>` initializes CSRF and invalidates the Sanctum-authenticated session.

- [x] **Step 1: Add focused frontend coverage** for CSRF-cookie initialization, URL-decoded `X-XSRF-TOKEN` submission, and `credentials: "include"`.
- [x] **Step 2: Run `node --experimental-transform-types --disable-warning=ExperimentalWarning --disable-warning=MODULE_TYPELESS_PACKAGE_JSON --test tests/auth.test.mjs`** and confirm it fails against the old JSON CSRF endpoint implementation.
- [x] **Step 3: Update the auth helper** to call `/sanctum/csrf-cookie`, read/decode `XSRF-TOKEN`, and keep the existing typed login/current-user/logout response behavior.
- [x] **Step 4: Run `node --experimental-transform-types --disable-warning=ExperimentalWarning --disable-warning=MODULE_TYPELESS_PACKAGE_JSON --test tests/auth.test.mjs`, `npm run lint`, and `npm run build`** and confirm they pass.

### Task 3: Verify the complete browser/API flow

**Files:**
- Modify: `README.md`

- [x] **Step 1: Update the README** with the Sanctum stateful SPA flow and the required local `SANCTUM_STATEFUL_DOMAINS` setting.
- [x] **Step 2: Verify cookie-based login/current-user/logout** against the local API without issuing a personal access token.
- [x] **Step 3: Run the backend test suite and frontend lint/build**; confirm both pass.
