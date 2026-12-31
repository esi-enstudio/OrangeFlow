# Security Policy — OrangeFlow

This document summarizes project-specific enforcement. The complete mandatory rules are in the root [`AGENTS.md`](../AGENTS.md) (**Security (mandatory)**) and [`backend/AGENTS.md`](../backend/AGENTS.md) (§6, §13, §16).

## Authentication & sessions

- Passwords hashed via Laravel's `hashed` cast; regenerate sessions on login and password change.
- Invalidate sessions, remember tokens, and pending OTP challenges when credentials or security settings change.
- Sanctum CSRF (`credentials: "include"` + `X-XSRF-TOKEN`) required on all mutations.
- `SESSION_ENCRYPT=true` in `.env.example`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`, `SESSION_SECURE_COOKIE=true` in production over HTTPS with HSTS.
- CORS allowlist is `http://localhost:3000` only.

## Authorization & input

- Every sensitive route uses `auth:sanctum` and role/ownership checks on the server (e.g. `EnsureSuperAdmin`, `EnsureOtpAccountNotBlocked`). Never rely on hidden UI.
- Validate input with Form Requests (backend) and Zod (frontend); parameterized Eloquent queries only; mass-assignment protection intact.
- React escapes output; never pass untrusted data to `dangerouslySetInnerHTML`, `eval`, or dynamic `href`/`src`.

## House tenancy

- House-specific routes must authenticate with Sanctum and initialize tenancy from the authenticated session's House selection only after validating the user's `house_user` membership and House active status. Never use a client-supplied tenant ID or `X-Tenant` header as authorization.
- Reject users without an active House membership and central super-admins from House routes. Users with multiple Houses must select one from the membership-validated House context endpoint.
- Future House-owned Eloquent models must extend `App\Models\HouseOwnedModel` to inherit the fail-closed `house_id` global scope and create guard.
- Eloquent global scopes do not cover the query builder, `DB::table`, or raw SQL. Add an explicit `house_id` predicate to every low-level query and tenant-aware validation rule; bypass a global scope only in explicitly authorized central administration code.

## Rate limiting & OTP

- Per-route throttle limiters on login, OTP verify/resend, uploads, and admin actions.
- OTP codes are random, short-lived, stored hashed, attempt-limited, single-use, and invalidated on credential/setting changes; never log OTPs.

## Uploads

- Allowlisted image MIME types, size and dimension limits, re-encode to safe WebP, random filenames, disk storage outside executable paths; never trust original filenames or client MIME types (`AvatarService`, `ProjectLogoService`).

## Secrets & headers

- Never commit `.env`, `.env.local`, keys, or credentials; keep `APP_DEBUG=false` and `APP_ENV=production` in production.
- Keep security headers in `backend/docker/nginx/default.conf` and `frontend/next.config.ts`; server tokens/powered-by disabled; PostgreSQL/Redis ports not exposed.
