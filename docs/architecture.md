# Architecture — OrangeFlow

## Repository layout

| Path | Role |
| --- | --- |
| `backend/` | Laravel 13.17 API (PHP 8.5), runs in Docker (`app`, `queue`, `nginx`) |
| `frontend/` | Next.js 16.5.3 App Router SPA, runs on host at `http://localhost:3000` |
| `docker-compose.yml` | Defines `app`, `queue`, `nginx`, `postgres`, `redis` |
| `automation/` | Reserved, empty |
| `AGENTS.md` | Root agent instructions and mandatory Laravel standards pointer |
| `backend/AGENTS.md` | Mandatory Laravel Engineering Standards + Laravel Boost guidelines |
| `docs/` | Project-specific engineering rules (this directory) |

## Runtime boundaries

- Nginx serves the Laravel API on `http://localhost:8002`; `frontend/.env.local` points `NEXT_PUBLIC_API_URL` there.
- PostgreSQL 17 and Redis 7 stay internal to Docker; never publish their ports.
- Redis backs cache, queue, and session. Do not switch to `file` or `database` drivers.
- The frontend calls the API only through `NEXT_PUBLIC_API_URL` with `credentials: "include"` and `X-XSRF-TOKEN` on mutations.

## House tenancy

- A distribution House is represented by `App\Models\House` in the central `tenants` table; all Houses use the same PostgreSQL database.
- User-to-House membership and House-scoped roles are stored in Spatie Teams' `house_user` pivot. Users may belong to multiple Houses; central super-admins remain unassigned.
- The active House is selected in the authenticated session after validating the user's `house_user` membership and the House's active status. Never trust a request header or arbitrary route/body/query House ID to select the tenant.
- `GET /api/house/context` returns the authenticated user's available active Houses and current selection. `PUT /api/house/context` changes selection only after membership validation.
- House-specific routes must use `auth:sanctum` and `InitializeHouseTenancy`. Future House-owned Eloquent models must extend `App\Models\HouseOwnedModel`, which applies the active House global scope and rejects creates without House context.
- Eloquent global scopes do not apply to the query builder, `DB::table`, or raw SQL. Add an explicit `house_id` predicate to every low-level query and tenant-aware validation query. Authorized central administration may bypass Eloquent scopes only after its authorization check.

## Backend layers (`backend/app/`)

- `Http/Controllers/` — thin HTTP handlers; delegate non-trivial logic to services.
- `Http/Requests/` — validation and authorization for non-trivial requests.
- `Services/` — reusable business operations (e.g. `LoginOtpService`, `AvatarService`, `ProjectLogoService`).
- `Models/` — Eloquent models with casts, relationships, `$fillable`/`#[Fillable]`, and payload formatting (e.g. `User::toAuthPayload()`).
- `Mail/`, `resources/views/emails/` — transactional mail templates.
- `routes/api.php` — all JSON API routes, auto-prefixed with `/api`.

Keep the simplest architecture that fits the requirement; do not add Repository/DTO/Action layers without a concrete reason. See `backend/AGENTS.md` §3.
