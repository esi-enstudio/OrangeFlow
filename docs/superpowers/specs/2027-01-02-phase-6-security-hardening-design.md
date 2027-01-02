# Phase 6 Security and Quality Assurance Design

## Intent

Harden the complete House, member, role, and permission system for production use. Keep backend authorization authoritative, preserve House and subscription boundaries, expose administrative activity centrally, and verify cross-House and cache behavior through automated tests.

## Goals

- Enforce authenticated user, active account, House membership, active House, subscription feature, and granted permission at the backend.
- Keep super-admin routes protected by existing middleware and explicit Laravel authorization.
- Use one effective-permission policy that combines role permissions and direct permissions as an allow-union.
- Keep subscription feature access separate from user permission access and require both where feature-specific code is used.
- Extend audit records with actor, timestamp, action, target, House context, old/new values, and IP address.
- Add `/admin/audit-logs` with filters and paginated audit history.
- Add cross-House, inactive-House, removed-member, role-cache, direct-permission, and feature-access tests.
- Provide API documentation and a production readiness checklist.

## Non-goals

- No explicit permission-deny override is introduced.
- No subscription/plan feature model is redesigned in this phase.
- No permanent House deletion is introduced.

## Security policy

The effective permission policy has these ordered checks:

1. Authenticated.
2. User account active.
3. User has membership in the selected House.
4. Selected House is active and not archived.
5. Subscription feature is available when the route represents a feature-gated resource.
6. Role permissions or direct permissions grant the requested key.

Global super-admin access remains separate and bypasses House-local permission checks only for centrally authorized administration routes.

## Approaches

- **Central `EffectiveAccess` service (selected):** single service returns allowed/denied reason and combines role/direct grants. Middleware and controllers use it where business resources require a feature plus permission.
- Add route-level annotations without shared logic: rejected because repeated checks drift.
- Trust only Spatie `hasPermissionTo`: rejected because it does not include active House, membership, subscription feature, or deactivation policy.

## Audit

`ActivityLog` remains the audit record. A House context column and reason column are added only if the migration can remain backward compatible. Existing audit payloads continue to work. Administrative mutation responses do not expose internal audit details.

## Review focus

- Cross-House role assignment is impossible.
- Inactive House denies House routes.
- Removed membership clears role/direct access.
- Permission cache changes invalidate stale grants.
- House-specific subscription features cannot replace user permissions.
