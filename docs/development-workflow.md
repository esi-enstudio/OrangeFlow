# Development Workflow — OrangeFlow

## Before writing code (mandatory)

1. Read root [`AGENTS.md`](../AGENTS.md), [`backend/AGENTS.md`](../backend/AGENTS.md), and the relevant file(s) in `docs/`.
2. Follow https://laravel.com/for/agents and https://laravel.com/agents.md; verify Laravel APIs against the installed version via live Markdown docs (`/llms/search?q=`, direct `.md` pages) or the Laravel Docs MCP (`https://laravel.com/mcp`).
3. Use the local Laravel Boost MCP (`php backend/artisan boost:mcp`) for version-matched docs, schema, and logs; activate relevant skills in `backend/.agents/skills/` or `backend/.claude/skills/`.
4. Inspect `git status` and existing files; check installed package versions (`composer show --direct`, `frontend/package.json`).

## Commands

```bash
# Backend (project root)
docker compose up -d
docker compose exec app php artisan migrate
docker compose exec app php artisan test
php backend/vendor/bin/pint --dirty --format agent   # host: container mount cannot see .git
docker compose exec app php artisan optimize:clear

# Frontend (frontend/)
npm run dev
npm run lint
npm run build
npm run test:e2e     # Playwright (mandatory after every browser-reachable task)
```

## Workflow phases

1. **Understand** — requirements, existing implementation, affected modules, versions.
2. **Verify** — official docs, package compatibility, security and performance considerations.
3. **Plan** — approach, migrations, API changes, permissions, tests.
4. **Implement** — small focused changes following existing conventions; tests alongside the change.
5. **Verify** — `php artisan test`, Pint, `npm run lint`, `npm run build`, and reproduce the issue/fix where relevant. CI runs Pint and PHPUnit via `.github/workflows/laravel-quality.yml`.
6. **Playwright (mandatory when browser-testable)** — after every task that changes a browser-reachable page, form, navigation, UI state, or user-facing API flow, run Playwright from `frontend/` (`npm run test:e2e` or a focused `npx playwright test e2e/<spec>.spec.ts`). Start the Docker backend and frontend dev server first if needed. Never commit E2E credentials; use temporary local accounts with OTP disabled and clean them up. If the task is not browser-testable, state why in the report.
7. **Report** — files changed, migrations, API/permission changes, commands run and their results (including Playwright run or why it was not applicable), remaining issues or deployment steps.

Never weaken or delete tests to hide a failure, and never report success without running the checks.
