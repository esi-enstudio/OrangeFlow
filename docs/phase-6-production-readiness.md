# Phase 6 Production Readiness Checklist

- [ ] Run all Laravel tests.
- [ ] Run Pint on changed PHP files.
- [ ] Run Next.js lint.
- [ ] Run Next.js production build.
- [ ] Run Playwright specs for House, member, role, permission, and audit flows.
- [ ] Verify PostgreSQL migrations on a copy of production data.
- [ ] Verify inactive and archived Houses deny protected resources.
- [ ] Verify cross-House role assignment is rejected.
- [ ] Verify removed members lose role/direct access.
- [ ] Verify permission changes invalidate cache.
- [ ] Verify subscription feature and user permission are both required.
- [ ] Verify audit records contain actor, target, House, reason, IP, and old/new values.
- [ ] Verify no secrets or credentials are committed.
- [ ] Verify CSRF, CORS, OTP, and secure cookie settings.
- [ ] Verify audit and admin routes remain super-admin-only.
