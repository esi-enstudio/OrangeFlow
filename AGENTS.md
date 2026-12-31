# AGENTS.md

Instructions for coding agents working on **OrangeFlow**.

## Project overview

OrangeFlow is a full-stack web application:

- **Frontend:** Next.js 16.5.3, React 19, TypeScript, Tailwind CSS v4, App Router (`frontend/`)
- **Backend:** Laravel 13.17, PHP 8.5 (`backend/`)
- **Database:** PostgreSQL 17
- **Cache / Queue / Session:** Redis 7

## Architecture (important)

- **Backend runs in Docker** via `docker-compose.yml`: `app` (PHP-FPM), `queue` (Redis worker), `nginx`, `postgres`, `redis`.
- **Frontend does NOT run in Docker.** It runs on the host with `npm run dev` on port 3000.
- API is served through Nginx on **http://localhost:8002**. Port 8000 is busy on the host, so do not use it.
- Frontend reads the API URL from `NEXT_PUBLIC_API_URL` in `frontend/.env.local` (`http://localhost:8002`).
- PostgreSQL and Redis are internal to Docker only. Do not expose their ports to the host.
- `automation/` is empty for now and is not in Docker. Leave it alone unless a task asks for it.

## Folder structure

```
OrangeFlow/
├── automation/              # empty, reserved
├── backend/                 # Laravel API (Docker)
│   ├── Dockerfile
│   ├── docker/nginx/default.conf
│   ├── config/cors.php      # allows http://localhost:3000 only
│   └── routes/api.php       # GET /api/health
├── frontend/                # Next.js app (host)
│   └── .env.local           # NEXT_PUBLIC_API_URL
├── .agents/skills/          # installed agent skills (Superpowers)
├── .claude/skills/          # same skills for Claude Code
├── skills-lock.json
├── docker-compose.yml
├── README.md
└── AGENTS.md
```

## Commands

Run Docker commands from the project root.

### Backend (Docker)

```bash
docker compose up -d            # start app, queue, nginx, postgres, redis
docker compose stop             # stop (keeps data)
docker compose restart          # restart running containers
docker compose up -d --build    # rebuild after Dockerfile or compose change
docker compose ps               # status
docker compose logs -f app      # logs (also: queue, nginx, postgres, redis)
docker compose exec app php artisan migrate
docker compose exec app php artisan optimize:clear
docker compose down             # remove containers (keeps volumes)
docker compose down -v          # remove containers AND data volumes
```

After changing `backend/.env`: `docker compose restart app nginx`.

### Frontend (host, inside `frontend/`)

```bash
npm run dev       # dev server, http://localhost:3000
npm run build     # production build
npm start         # run production build
npm run lint      # ESLint
```

### Checks

```bash
curl http://localhost:8002/api/health   # API health: {"status":"ok","service":"orangeflow-api"}
docker compose exec app php artisan test # Laravel tests
```

## Environment and secrets

- Never commit `.env`, `.env.local`, `.env*.local`, `vendor/`, or `node_modules/`.
- `backend/.env.example` and `frontend/.env.example` are committed and must stay in sync with the real env vars.
- Backend `.env` keys that matter:
  - `APP_URL=http://localhost:8002`
  - `DB_CONNECTION=pgsql`, `DB_HOST=postgres`, `DB_PORT=5432`, `DB_DATABASE=orangeflow`, `DB_USERNAME=orangeflow`, `DB_PASSWORD=orangeflow`
  - `CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`, `REDIS_HOST=redis`, `REDIS_CLIENT=phpredis`
- Do not hardcode hostnames or ports in code. Use env vars.

## Coding conventions

- **API routes:** put them in `backend/routes/api.php` (auto-prefixed with `/api`). Return JSON.
- **CORS:** `backend/config/cors.php` allows only `http://localhost:3000` with credentials. Update it only if the frontend origin changes.
- **Database:** PostgreSQL. Use Laravel migrations for schema changes. Do not edit the database by hand.
- **Redis:** use it for cache, queue, and session. Do not switch back to `database` or `file` drivers.
- **Backend code:** follow Laravel conventions (`backend/AGENTS.md` has extra Laravel notes). Keep controllers thin; use Form Requests and Services when logic grows.
- **Frontend code:** TypeScript, App Router, `src/` folder, `@/*` import alias, Tailwind CSS v4 utilities. Call the backend only through `NEXT_PUBLIC_API_URL`.
- **Font size:** the project standard font size is **13px**. `html` and `body` are set to 13px in `frontend/src/app/globals.css`. Keep body text at 13px. Use small helper text at 11-12px and headings at 18px or more. Do not change the base font size.
- **Frontend pages:** `/login`, `/logout`, `/password-reset` (email form; add `?token=...` to show the new-password form), and `/dashboard`. `/` redirects to `/login`. Auth pages are design previews only and are not connected to the API yet.
- **Frontend visuals:** use the orange-600 accent, zinc neutrals, white cards with 1px zinc-200 borders, and rounded-xl corners. Shared pieces live in `frontend/src/components/`.
- **Docker:** PHP extensions live in `backend/Dockerfile`. Nginx config lives in `backend/docker/nginx/default.conf`. The app container runs as UID 1000 to match the host user.
- Do not add new services or libraries unless the task needs them.

## Agent skills

Superpowers skills are installed in `.agents/skills/` and `.claude/skills/`, tracked in `skills-lock.json`.

- Use the skills when the task fits them: brainstorming before design, writing-plans before a multi-step build, test-driven-development for features and fixes, systematic-debugging for bugs, verification-before-completion before you report done.
- Read the matching `SKILL.md` before using a skill.
- Update skills with `npx skills update -p -y`. Add more with `npx skills add <owner/repo> --skill <name> -y`.
- Other installed skills in this folder: `tailwind-4-docs`, `web-design-guidelines`.

## Git

- The project has one Git repo at the root on branch `main`.
- Remote: `origin` = `git@github.com:esi-enstudio/OrangeFlow.git`.
- **Always commit and push to `main`.** Do not create separate branches or push to any other branch.
- Do not commit or push unless the user asks.
- Commit only the files for the current change. Never commit env files, `vendor/`, or `node_modules/`.

## General rules

- Read existing files before you edit them.
- Keep changes small and focused on the request.
- Run the smallest check that covers the change (compile, typecheck, lint, focused test).
- Report what you checked and what you could not check.
