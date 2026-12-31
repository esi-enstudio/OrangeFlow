# Database Standards — OrangeFlow

## Engine and access

- PostgreSQL 17 inside Docker (`postgres` service, database `orangeflow`); internal port only.
- All schema changes go through Laravel migrations in `backend/database/migrations/`. Never alter tables by hand.
- `phpunit.xml` runs tests against SQLite `:memory:` with `RefreshDatabase`, so test migrations must remain SQLite-compatible.

## Migration workflow

1. Create a migration with `docker compose exec app php artisan make:migration <name>`.
2. Make schema changes reversible where practical; account for existing rows (defaults, backfills) before adding non-nullable columns.
3. Run `docker compose exec app php artisan migrate` and confirm with `php artisan migrate:status`.
4. Never drop tables, truncate, or delete production records without explicit authorization.

## Conventions

- Primary keys via Laravel defaults (`id`, timestamps).
- Foreign keys, unique constraints, and indexes for queried columns (see `users_role_index`, unique `email`).
- Explicit column types, nullability, and defaults; verify the resulting payload types match frontend validators (e.g. `login_otp_enabled` must be a boolean, never null).
- Eloquent: define casts and relationships, use eager loading to avoid N+1, select only needed columns, paginate collections, and wrap multi-write operations in `DB::transaction()`.
- Mass assignment: use `#[Fillable]` / `$fillable` or validated attributes only.

See `backend/AGENTS.md` §5 for the full rules.
