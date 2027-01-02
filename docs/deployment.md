# Production Deployment & Operations — OrangeFlow

This guide covers production readiness for the billing and subscription module (PRD-11, Phase 11). It applies to the Laravel API in `backend/` and the Docker services in `docker-compose.yml`.

## 1. Pre-deployment checks

Run these checks before every production release and fix any failure:

```bash
# Backend tests (SQLite in-memory, RefreshDatabase)
docker compose exec app php artisan test

# Code style on changed backend files (run on the host; the container mount cannot see .git)
php backend/vendor/bin/pint --dirty --format agent
# Container alternative without Git metadata:
docker compose exec app ./vendor/bin/pint --test

# Dependency security audits
docker compose exec app composer audit --no-interaction
cd frontend && npm audit --omit=dev --audit-level=high && cd ..

# Frontend lint and production build (inside frontend/)
npm run lint
npm run build
```

The same checks run in CI through `.github/workflows/laravel-quality.yml` (Pint, PHPUnit, `composer audit`, frontend `npm ci`, `npm audit`, lint, and production build).

The billing test suites cover calculation math, checkout, orders, manual payments, verification, activation, renewals, invoices, plan changes, notifications, multi-tenant isolation, concurrency/idempotency, and security (`BillingCalculationTest`, `BillingTenantIsolationTest`, `BillingConcurrencyTest`, `BillingSecurityTest`, plus unit tests in `tests/Unit`).

## 2. Environment configuration

Keep secrets out of Git. Copy values from a secret manager or the production `.env`; keep `backend/.env.example` in sync with variable names.

Required production values:

| Key | Production value | Notes |
| --- | --- | --- |
| `APP_ENV` | `production` | Never `local` or `testing`. |
| `APP_DEBUG` | `false` | Stack traces must not be exposed. |
| `APP_URL` | `https://api.example.com` | Public API origin used in links and validation. |
| `FRONTEND_URL` | `https://app.example.com` | Frontend origin used in password reset links. |
| `APP_KEY` | random, stored in secret store | Rotate with care; encrypts sessions. |
| `SESSION_ENCRYPT` | `true` | Keep enabled. |
| `SESSION_HTTP_ONLY` | `true` | Keep enabled. |
| `SESSION_SAME_SITE` | `lax` | Keep enabled. |
| `SESSION_SECURE_COOKIE` | `true` | Requires HTTPS in front of Nginx. |
| `SANCTUM_STATEFUL_DOMAINS` | `app.example.com` | Must match the frontend origin host. |
| `DB_CONNECTION` / host / db | `pgsql` / internal service | PostgreSQL stays on the Docker network only. |
| `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION` | `redis` | Do not switch back to `file`/`database`. |
| `REDIS_HOST` | `redis` | Redis stays on the Docker network only. |
| `MAIL_MAILER` | `smtp` (or another real transport) | `log`, `array`, and local Mailpit are not production delivery transports. |
| `LOG_CHANNEL` / `LOG_STACK` | `stack` / `daily` | Daily files with rotation. |
| `LOG_DAILY_DAYS` | `14` or more | Retention for operational logs. |
| `LOG_LEVEL` | `info` | Use `debug` only during a short investigation. |
| `BILLING_PAYMENT_PROOF_DISK` | `local` | Private disk for payment proofs. |
| `BILLING_ORDER_EXPIRY_HOURS` | `24` (or business policy) | Unpaid orders expire after this window. |
| `BILLING_PAYMENT_PROOF_MAX_SIZE_KB` | `5120` | Enforced by validation. |
| `BILLING_PAYMENT_SCREENSHOT_REQUIRED` | `true` | Per business policy. |
| `BILLING_NOTIFICATION_TIMEZONE` | `Asia/Dhaka` or business timezone | Used by renewal reminders. |
| `FILESYSTEM_DISK` | `local` | Default disk. |
| `PAYMENT_LOGO_DISK`, `AVATAR_DISK` | `public` locally; switchable to `s3` | Public brand/user assets only. |

Update `backend/config/cors.php` `allowed_origins` to the production frontend origin. Keep `supports_credentials` true.

Never put payment proofs, `.env`, keys, OTP codes, or passwords in logs or audit rows.

After changing `backend/.env`, restart the application containers: `docker compose restart app nginx queue scheduler`.

Local development uses Mailpit to capture messages without sending them to real recipients. Production must use a real mail provider with an authorized sender identity.

## 3. Database migrations

- Schema changes go only through Laravel migrations. Never modify the database by hand.
- Back up the database before every migration (see [Backup strategy](#7-backup-strategy)).
- Apply migrations from the `app` container:

```bash
scripts/backup-db.sh backups
docker compose exec app php artisan migrate --force
docker compose exec app php artisan migrate:status
```

- Migrations must stay SQLite-compatible because the test suite runs on SQLite `:memory:`.
- Review new migrations for existing rows: use defaults or backfills before adding non-nullable columns.
- `down()` should be reversible where practical, but do not rely on rollback for production data loss.

## 4. Queue worker

The `queue` service runs:

```bash
php artisan queue:work redis --sleep=3 --tries=3 --timeout=60
```

- Use one or more worker containers as load grows. `restart: unless-stopped` keeps the worker running.
- After every deployment, restart workers so they load new code: `docker compose exec app php artisan queue:restart`.
- Inspect failed jobs: `docker compose exec app php artisan queue:failed`; retry with `queue:retry all` after fixing the cause.
- Password reset emails are queued on Redis with encrypted payloads; the worker must be running to deliver them.
- Notification deliveries are deduplicated in `notification_deliveries` and retryable; check `status = failed` rows.
- Logs: `docker compose logs -f queue`.

## 5. Scheduler

The `scheduler` service runs `php artisan schedule:work` and runs these registered tasks:

| Command | Schedule | Purpose |
| --- | --- | --- |
| `orders:expire` | every minute, no overlap | Expire overdue `pending_payment` orders. |
| `subscriptions:expire` | every minute, no overlap | Expire active/trialing subscriptions after `end_date`. |
| `billing:apply-scheduled-plan-changes` | daily, no overlap | Apply scheduled downgrades on effective date. |
| `billing:renewal-reminders` | daily 09:00 (billing timezone), no overlap | Send 7/3/1/expiry-date renewal reminders once per active member. |
| `billing:auto-renew` | daily 01:00 (billing timezone), no overlap | Charge saved gateway tokens for auto-renewal subscriptions. |

- Check the schedule: `docker compose exec app php artisan schedule:list`.
- On a non-Docker host, run the equivalent cron entry instead of `schedule:work`:

```cron
* * * * * cd /var/www/backend && php artisan schedule:run >> /dev/null 2>&1
```

- Run exactly one scheduler instance. `withoutOverlapping()` uses the shared Redis cache lock.
- Logs: `docker compose logs -f scheduler`.

## 6. File storage

- **Payment proofs** are stored on the private `local` disk at `storage/app/private/payment-proofs/{house_id}/{uuid}.webp`. They are re-encoded to WebP and streamed only through `GET /api/house/payments/{payment}/proof` (House scoped, `payments.view`) or `GET /api/admin/payments/{payment}/proof` (Super Admin). Never change `BILLING_PAYMENT_PROOF_DISK` to `public`.
- **Payment method logos, project logo, and avatars** use the public disk (`PAYMENT_LOGO_DISK`/`AVATAR_DISK`, default `public`). Run `docker compose exec app php artisan storage:link` so Nginx serves `/storage/...`.
- The container runs as UID 1000. Ensure `backend/storage` and `backend/bootstrap/cache` remain writable by that user.
- Back up `backend/storage/app` (private proofs and public assets) together with the database. Proof files without their database rows are not useful, and database rows without proof files break proof downloads.
- Object storage (S3) can be enabled through the existing disks; keep proofs on a private disk.

## 7. Backup strategy

- **Database:** take a compressed custom-format dump every day, after the daily scheduler jobs and before maintenance:

```bash
scripts/backup-db.sh backups
```

The script writes `backups/orangeflow_<UTC timestamp>.dump` plus a `.sha256` checksum. Copy backups off the host to encrypted storage.
- **Retention:** keep 7 daily, 4 weekly, and 12 monthly backups (or the policy required by the business). Test restore at least monthly.
- **Files:** back up `backend/storage/app` (payment proofs and public assets) on the same schedule as the database.
- **Redis:** Redis holds cache, sessions, and queued jobs. It is not the source of truth for billing data. A Redis loss signs users out and can lose queued notifications; it does not change orders, payments, subscriptions, or invoices.
- **Secrets:** keep `.env` and `APP_KEY` in a secret manager, not in backups.
- Backups are ignored by Git (`backups/` is in `.gitignore`).

## 8. Recovery procedure

1. Stop queue workers and the scheduler to prevent writes during restore (put the app in maintenance mode first):

```bash
docker compose exec app php artisan down
docker compose stop queue scheduler
```

2. Verify the backup checksum and restore into a scratch database first:

```bash
sha256sum -c backups/orangeflow_<timestamp>.dump.sha256
scripts/restore-db.sh backups/orangeflow_<timestamp>.dump orangeflow_restore_test
```

3. Compare the live and restored databases (migration count, key table counts):

```bash
for db in orangeflow orangeflow_restore_test; do
  docker compose exec -T postgres psql -U orangeflow -d "$db" -tAc \
    "select 'migrations='||count(*) from migrations; select 'orders='||count(*) from subscription_orders; select 'payments='||count(*) from payment_submissions;"
done
```

4. For an intentional live restore, stop the app and run:

```bash
ALLOW_LIVE_RESTORE=true scripts/restore-db.sh backups/orangeflow_<timestamp>.dump orangeflow
docker compose exec app php artisan migrate --force
docker compose start queue scheduler
docker compose exec app php artisan optimize:clear
docker compose exec app php artisan up
```

5. Restore `backend/storage/app` from the matching file backup, then check `GET /api/health`, sign-in, a payment proof download, and the queue/scheduler logs.

The local recovery path (dump, checksum, scratch restore, table count comparison, and the `subscriptions_one_active_per_house` partial unique index) was verified with the Docker PostgreSQL service.

## 9. Logging & monitoring

- **Health:** `GET http://<host>/api/health` returns `{"status":"ok","service":"orangeflow-api"}`; `GET /up` checks the Laravel application. Both must return 200.
- **Containers:** `docker compose ps` must show `app`, `queue`, `scheduler`, `nginx`, `postgres`, and `redis` running; Postgres and Redis have healthchecks.
- **Application logs:** `backend/storage/logs/laravel-<date>.log` (daily channel); keep `LOG_LEVEL=info` in production.
- **Service logs:** `docker compose logs -f app`, `queue`, `scheduler`, `nginx`.
- **Billing signals to watch:**
  - Failed jobs: `docker compose exec app php artisan queue:failed` and the `failed_jobs` table.
  - Failed notifications: `notification_deliveries` rows with `status = failed`.
  - Pending payment queue: `payment_submissions` with `status = pending_verification`.
  - Expiry command output in scheduler logs (`Expired N ...`).
  - Backup age: the newest file in `backups/` must be less than 24 hours old.
- Alert on: health check failure, failed jobs above threshold, database/Redis container restart, disk space below 15%, missing daily backup, and spikes in `5xx` responses.
- Never log OTP codes, passwords, tokens, proof paths, or payment proof contents.

## 10. Security hardening checklist

- HTTPS in front of Nginx with `SESSION_SECURE_COOKIE=true`; uncomment the HSTS header in `backend/docker/nginx/default.conf`.
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` on HTTPS.
- Keep CORS allowlist and `SANCTUM_STATEFUL_DOMAINS` restricted to the production frontend origin.
- Keep security headers in the Nginx config and `frontend/next.config.ts`; `server_tokens off` and hidden `X-Powered-By`.
- Do not expose PostgreSQL or Redis ports to the host.
- Keep `config('sanctum.middleware.validate_csrf_token')` as `ValidateCsrfToken`; mutations require `X-XSRF-TOKEN` and `credentials: "include"`.
- Payment proofs stay on the private disk; the public disk contains only logos and avatars.
- Keep route rate limits in `backend/routes/api.php` (login, OTP, payment submit, verification, downloads, and admin actions).
- Run `composer audit` / `npm audit` as part of dependency updates.

## 11. Rollback plan

1. Keep the pre-deployment database dump from step 3; it is the restore point if a migration is not backward compatible.
2. Deploy the previous known-good build (`docker compose up -d --build` from the previous release tag/commit).
3. If the release included a destructive migration, restore the pre-deployment dump with the recovery procedure above.
4. Restart workers (`queue:restart`) and confirm `/api/health`, scheduler logs, and one billing read/write path.
