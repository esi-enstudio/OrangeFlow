# API Standards — OrangeFlow

## Routing and contracts

- All API routes live in `backend/routes/api.php` (Laravel auto-prefixes `/api`) and return JSON.
- Use RESTful verbs and appropriate HTTP status codes (`200`, `202` for OTP challenge, `204` for no-content mutations, `401`, `422`, `423` for blocked accounts, `429` for throttled requests).
- Keep response payloads stable; check `frontend/src/lib/` for consumers before changing a field name or type.

## Authentication and session

- Stateful Sanctum session auth (`auth:sanctum`) with `web` guard; CSRF via `/sanctum/csrf-cookie` + `X-XSRF-TOKEN` on mutations.
- CORS in `backend/config/cors.php` allows only `http://localhost:3000` with credentials; do not widen it.
- Session, cache, and queue use Redis (`REDIS_CLIENT=phpredis`).

## Validation, throttling, and errors

- Use Form Request classes in `backend/app/Http/Requests/` for input validation and authorization.
- Apply per-route throttling (named limiters such as `login`, `login-otp-verify`, `auth-session`); never remove or weaken limiters on sensitive routes.
- Return consistent error JSON (`message`, optional `errors` map); keep `APP_DEBUG=false` so stack traces never leak.
- Never expose hidden model attributes (`#[Hidden]`), tokens, or internal paths in responses.

## Frontend integration

- Frontend API client: `frontend/src/lib/auth.ts`, `profile.ts`, `project-branding.ts`.
- Handle loading, empty, and error states in the UI; keep authorization and critical validation on the backend.

See `backend/AGENTS.md` §§6–10 for the full rules.
