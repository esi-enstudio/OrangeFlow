# Single-Database House Tenancy Design

## Intent

Introduce `stancl/tenancy` as the foundation for isolating distribution-house data in OrangeFlow's existing PostgreSQL database. The ERD states that each application user belongs to one House, so the authenticated user's server-side assignment determines the active House.

## Goals

- Install a `stancl/tenancy` release compatible with Laravel 13.
- Configure Single Database tenancy: retain one database connection and disable database switching/provisioning behavior.
- Represent a House with the package's Tenant contract/model and persist a House name.
- Associate each non-central user with at most one House using the package-standard `tenant_id`.
- Initialize tenancy only after Sanctum authentication, using the authenticated user's stored association; ignore client-supplied tenant identifiers.
- Provide a protected House-context endpoint and focused tests for authentication, assignment, and isolation.

## Non-goals

- Build House/Distributor administration, invitations, tenant selection UI, or the ERD's business modules.
- Add domain/subdomain tenancy or tenant databases.
- Convert existing central super-admin or profile/admin operations into House-owned data operations.
- Add tenant-scoped models for business data that does not exist yet.

## Constraints and security

- Keep public health, branding, and login/session endpoints public as currently designed.
- Tenant-specific APIs must use both `auth:sanctum` and the authenticated-user House initialization middleware.
- A missing House assignment must fail closed for House-specific APIs. Super-admin stays in central context and cannot enter those routes implicitly.
- Use the package's `BelongsToTenant` concern for tenant-owned Eloquent models; low-level DB queries and tenant-aware validation still require explicit scoping.
- Preserve SQLite compatibility in migrations and tests.

## Approaches

1. **Derive the House from the authenticated user's stored assignment (selected).** Matches the ERD's one-user/one-House relationship, needs no tenant selector, and prevents spoofing another House through headers or query parameters.
2. **Accept an active House ID and check a user-to-House membership pivot.** Supports users switching between Houses, but adds a many-to-many relationship and frontend selection not present in the current ERD.
3. **Resolve a House from domain/subdomain.** Not selected because the current SPA/API uses shared local origins and there is no House-domain model or domain setup.

## Implementation calls

- Use the package-compatible v3 line (currently v3.10.1) and verify the resolved version during installation.
- Map the package Tenant model to OrangeFlow's House concept while retaining the package's central `tenants` table and `tenant_id` convention.
- Keep central `super_admin` accounts unassigned; ordinary users without an assigned House are denied access to House-specific routes.
- Add only a minimal authenticated endpoint that returns the current House context; tenant CRUD and assignment workflows remain a separate feature.
