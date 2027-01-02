# Phase 6 API Security and Audit Documentation

## Effective Permission Middleware

House routes use `effective.permission:<permission>,<subscription-feature>` middleware. The middleware checks:

1. authenticated active account;
2. active House membership;
3. active, non-archived House;
4. active subscription feature, where supplied;
5. active permission key granted directly or through a House role.

Catalog permissions and subscription features remain separate. Effective access requires both.

## Audit API

`GET /api/admin/audit-logs`

Super-admin-only. Optional filters:

- `search`: event or reason text;
- `event`: exact event;
- `house_id`: House context;
- `actor_id`: actor user ID;
- `page`, `per_page`.

Records include actor, timestamp, action, target type/id, House ID, reason, IP address, old values, and new values.

## Permission Cache

House member role/direct access changes, role permission changes, permission CRUD, and role deletion clear the Spatie permission cache after successful mutations. House, member, role, and permission mutations remain transactional where multiple writes are required.

## Authorization Rules

- Super-admin administration is separate from House-local authorization.
- Cross-House role IDs and inactive/archived House access are denied.
- Membership removal deletes House role/direct permission pivots.
- Direct and role grants use an allow-union.
- Explicit deny overrides are not implemented.
