# OrangeFlow

Full-stack project with a Laravel API and a Next.js frontend.

## Stack

- **Frontend:** Next.js 16.5.3, React 19, TypeScript, Tailwind CSS, App Router
- **Backend:** Laravel 13.17 (PHP 8.5), PHP-FPM + Nginx
- **Database:** PostgreSQL 17
- **Cache / Queue / Session:** Redis 7

## Architecture

- **Backend, queue worker, scheduler, PostgreSQL, Redis and Nginx** run in Docker (`docker-compose.yml`).
- **Mailpit** runs in Docker and captures local mail for testing; it does not deliver email externally.
- **Frontend** does **not** run in Docker. It runs on the host with `npm run dev`.

## Ports

| Service | URL |
|---|---|
| Frontend (host) | http://localhost:3000 |
| Backend API (Docker, Nginx) | http://localhost:8002 |
| Mailpit inbox (host loopback) | http://localhost:8025 |
| PostgreSQL | internal only (`postgres:5432`) |
| Redis | internal only (`redis:6379`) |
| Mailpit SMTP | internal only (`mailpit:1025`) |

> Port 8000 was already in use on the host, so the API uses **8002**.

## First-time setup

```bash
composer create-project laravel/laravel backend   # done
npx create-next-app@latest frontend               # done
docker compose up -d --build
```

Laravel `.env` (in `backend/`) is configured for:

- `DB_CONNECTION=pgsql`, `DB_HOST=postgres`, database/user/password `orangeflow`
- `CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`, `REDIS_HOST=redis`
- `MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, `MAIL_PORT=1025` (messages appear in the local Mailpit inbox and are not delivered externally)
- `APP_URL=http://localhost:8002`

Mailpit keeps test messages in a Docker volume with automatic message deletion disabled. Clear them from the inbox at `http://localhost:8025` when needed.

Frontend `.env.local` (in `frontend/`):

```
NEXT_PUBLIC_API_URL=http://localhost:8002
```

## Run / Stop / Restart

### Backend (Docker)

Run these from the project root.

| Task | Command |
|---|---|
| Start | `docker compose up -d` |
| Stop | `docker compose stop` |
| Restart | `docker compose restart` |
| Status | `docker compose ps` |
| Logs | `docker compose logs -f` (or `docker compose logs -f app`, `queue`, `scheduler`, `nginx`, `postgres`, `redis`) |
| Rebuild after Dockerfile or compose change | `docker compose up -d --build` |
| Down (keeps data volume) | `docker compose down` |
| Down and delete data volumes | `docker compose down -v` |

### Frontend (host)

Run these inside `frontend/`.

| Task | Command |
|---|---|
| Start (dev, hot reload) | `npm run dev` |
| Stop | `Ctrl + C` in the terminal |
| Restart | `Ctrl + C`, then `npm run dev` |
| Production build and run | `npm run build` then `npm start` |

### Daily start

```bash
docker compose up -d
cd frontend && npm run dev
```

### Stop for the day

1. Press `Ctrl + C` in the frontend terminal.
2. From the project root: `docker compose stop`

## Useful commands

```bash
# Run database migrations
docker compose exec app php artisan migrate

# Create the initial super-admin (the generated password is shown once)
docker compose exec app php artisan admin:create admin@example.com

# Clear Laravel caches
docker compose exec app php artisan optimize:clear

# Check API health
curl http://localhost:8002/api/health

# List scheduled billing jobs (orders:expire, subscriptions:expire, plan changes, reminders)
docker compose exec app php artisan schedule:list

# Back up the database (writes to backups/ with a .sha256 checksum)
scripts/backup-db.sh backups

# Test a restore into a scratch database
scripts/restore-db.sh backups/<file>.dump orangeflow_restore_test
```

Production deployment, environment, queue, scheduler, logging, monitoring, and backup/recovery steps are in [`docs/deployment.md`](docs/deployment.md).

The super-admin signs in at `http://localhost:3000/login`. Store the generated
temporary password in a password manager; it is hashed in the database and
cannot be retrieved later.

Authentication uses Sanctum's first-party SPA session cookies, not bearer
tokens. The backend `.env.example` configures `SANCTUM_STATEFUL_DOMAINS` for
`localhost:3000`; update that value and the CORS allowed origin if the frontend
uses a different origin. Login is limited to three attempts per minute.

## Notes

- User avatars are stored under `user/avatar/` on the disk set by `AVATAR_DISK` (`public` locally; switch it to `s3` or another configured disk in production). After a fresh local setup, run `docker compose exec app php artisan storage:link` so Nginx can serve `/storage/...`.
- `docker compose restart` only restarts running containers. After a Dockerfile or compose change, use `docker compose up -d --build`.
- After changing `backend/.env`, run `docker compose restart app nginx queue scheduler`.
- `docker compose down -v` deletes the database data. `docker compose down` keeps it.
- CORS allows the frontend origin `http://localhost:3000` only.

## Folder structure

```
OrangeFlow/
├── automation/          # empty for now
├── backend/             # Laravel API (Docker)
│   ├── Dockerfile
│   ├── docker/nginx/default.conf
│   └── routes/api.php   # GET /api/health
├── frontend/            # Next.js app (host, npm run dev)
├── scripts/             # backup-db.sh, restore-db.sh
├── docs/deployment.md   # production deployment and recovery guide
├── docker-compose.yml
└── README.md
```
