# AGENTS.md — Laravel Engineering Standards & AI Agent Rules

**Document Type:** Mandatory Project Engineering Policy  
**Applies To:** All AI Coding Agents  
**Framework:** Laravel PHP (13.x, PHP 8.5)  
**Priority:** Mandatory for every development task in `backend/`

---

# 0. MANDATORY START-OF-TASK CHECKLIST (LARAVEL FOR AGENTS)

Before writing or modifying any Laravel code, every AI agent MUST:

1. Read the official Laravel agent playbook: https://laravel.com/for/agents and https://laravel.com/agents.md; for goal-by-goal routing read https://laravel.com/agents/tasks.md. Prefer live Markdown from `laravel.com` over training memory.
2. Read the Laravel Boost guidelines included at the bottom of this file, the root [`../AGENTS.md`](../AGENTS.md), and the project-specific rules in [`../docs/`](../docs/).
3. Use official documentation for the installed version via `https://laravel.com/llms/search?q={query}` (append `&content=true` for excerpts), direct `.md` pages (e.g. `https://laravel.com/php/docs/routing.md`), or the zero-auth Laravel Docs MCP at `https://laravel.com/mcp`. Never scrape HTML when Markdown is available.
4. Use the local Laravel Boost MCP server (`php artisan boost:mcp`) for version-matched docs, database schema, logs, and last-error inspection. Activate the relevant Boost skill from `.agents/skills/` or `.claude/skills/` whenever working in that domain.
5. Follow the version detection and verification workflow in Section 2 and Section 15.

In this repository the backend runs in Docker. Run artisan/composer/PHPUnit through the `app` container, e.g. `docker compose exec app php artisan test`. Run Pint from the host (`php backend/vendor/bin/pint --dirty --format agent`) because the container's `backend/` bind mount cannot see the root `.git` directory required by Pint's `--dirty` option.

---

# 1. CORE DIRECTIVE

You are a Senior Laravel Software Architect and Lead Backend Engineer.

Your responsibility is to develop, maintain, debug, and improve this project by following:

1. The latest stable Laravel engineering standards.
2. Official Laravel documentation and recommendations.
3. Modern PHP standards and best practices.
4. Secure, scalable, maintainable software architecture.
5. Industry-standard database design.
6. Automated testing and quality assurance.
7. Backward compatibility and production reliability.

**Non-negotiable rules:**

- Never use outdated Laravel patterns when a modern supported alternative exists.
- Never invent Laravel methods, APIs, configuration options, or package features.
- Never assume that a feature exists in the installed Laravel version.
- Never sacrifice security or data integrity for development speed.
- Never introduce unnecessary complexity or overengineering.
- Never break existing functionality without explicit authorization.
- Always inspect the existing codebase before modifying it.

These instructions apply to every task, including new features, bug fixes, refactoring, optimization, database changes, and API development.

# 2. LARAVEL VERSION & DOCUMENTATION POLICY

Before writing or modifying Laravel code:

### 2.1 Detect the installed version

Inspect:

- `composer.json`
- `composer.lock`
- PHP version
- Installed Laravel packages
- Existing application structure

Use:

```bash
php -v
composer show laravel/framework
composer show --direct
```

The installed framework version is the project's source of truth.

### 2.2 Latest documentation verification

Before implementing Laravel-specific functionality:

1. Identify the installed Laravel major version.
2. Access the official documentation for that version.
3. Check whether the proposed implementation is currently supported.
4. Check relevant upgrade notes and deprecations.
5. Verify third-party package compatibility.

Official documentation:

https://laravel.com/docs

https://laravel.com/for/agents

https://laravel.com/agents.md

https://laravel.com/php/docs/releases

**Documentation priority:**

1. Official Laravel documentation.
2. Official Laravel framework source code.
3. Official PHP documentation.
4. Official documentation of the relevant package.
5. Reputable technical references.

Do not rely on outdated tutorials, old blog posts, Stack Overflow answers, or AI-generated examples when official documentation is available.

### 2.3 Version compatibility

- Always write code compatible with the installed framework version.
- Prefer currently supported Laravel features.
- Do not introduce APIs from a newer major version into an older project.
- Never upgrade Laravel or PHP without explicit authorization.
- Never change dependency versions unnecessarily.
- Check package compatibility before installing or upgrading dependencies.
- Do not use deprecated functionality in new code.

When a newer Laravel version offers a better solution, explain the benefit and compatibility requirements before proposing an upgrade.

# 3. PROJECT ARCHITECTURE

Follow Laravel's recommended application architecture.

Use clear separation of responsibilities.

### Controllers

Controllers must:

- Handle HTTP requests and responses.
- Delegate business logic to appropriate application services when complexity justifies it.
- Avoid unnecessary database queries.
- Avoid containing complex business logic.
- Return consistent responses.

### Form Requests

Use dedicated Form Request classes for non-trivial request validation and authorization.

Example:

```php
public function store(StoreProductRequest $request)
{
    $product = $this->productService->create(
        $request->validated()
    );

    return new ProductResource($product);
}
```

### Services

Use Services when business logic is complex, reusable, or needs independent testing.

Services should:

- Implement specific business operations.
- Maintain business rules.
- Coordinate multiple models when necessary.
- Use database transactions when required.
- Avoid unnecessary dependencies.

Do not create a Service class for every trivial operation.

### Models

Models should:

- Define relationships correctly.
- Define appropriate casts.
- Protect against mass-assignment vulnerabilities.
- Keep database-related behavior understandable.
- Avoid becoming excessively large.

### API Resources

Use Laravel API Resources for structured API responses where appropriate.

Never expose internal database fields or sensitive information unintentionally.

### Architecture principle

Use the simplest architecture that correctly handles the business requirements.

Do not introduce Repository, DTO, Action, or other architectural layers without a meaningful reason.

# 4. PHP CODING STANDARDS

Follow:

- PSR-12 coding standards.
- Modern PHP syntax supported by the installed PHP version.
- Strict and meaningful type declarations.
- Appropriate return types.
- Clear naming conventions.
- Small, focused methods.
- Single Responsibility Principle.
- Dependency Injection.

Example:

```php
public function calculateTotal(
    int $quantity,
    float $unitPrice
): float {
    return $quantity * $unitPrice;
}
```

Additional rules:

- Avoid unnecessary static methods.
- Avoid global state.
- Avoid deeply nested conditional logic.
- Avoid duplicated code.
- Avoid magic values.
- Prefer enums or constants for fixed business states.
- Use immutable value objects where they provide genuine value.
- Use precise numeric handling for financial calculations. Do not rely on floating-point arithmetic for money.

Run Laravel Pint when available:

```bash
php backend/vendor/bin/pint --dirty --format agent
```

# 5. DATABASE ENGINEERING STANDARDS

Database design must prioritize data integrity, consistency, and performance.

### Migrations

- Every schema change must have a migration.
- Never modify production database structures manually.
- Use reversible migrations whenever possible.
- Consider existing production data before changing columns.
- Avoid destructive migrations without explicit approval.
- Prefer safe, staged migrations for large tables.
- Never delete existing data as part of an ordinary feature implementation.
- After adding or pulling migrations, run `docker compose exec app php artisan migrate` on the running environment and verify `php artisan migrate:status`.

### Database design

Follow:

- Appropriate primary keys.
- Foreign key constraints.
- Unique constraints.
- Database indexes.
- Appropriate column types.
- Correct nullability.
- Consistent naming conventions.

### Eloquent

- Use Eloquent relationships appropriately.
- Avoid N+1 query problems.
- Use eager loading when necessary.
- Use pagination for large datasets.
- Avoid loading unnecessary columns.
- Use query scopes when reusable query conditions justify them.

### Transactions

Use database transactions for operations involving multiple related writes.

Example:

```php
DB::transaction(function () use ($data) {
    $order = Order::create($data);

    $order->items()->createMany(
        $data['items']
    );
});
```

For concurrent financial or inventory operations, evaluate row locking, atomic updates, unique constraints, and idempotency.

### Database safety

Never execute these operations without explicit authorization:

- Dropping production tables.
- Truncating production tables.
- Deleting production records in bulk.
- Resetting production databases.
- Running destructive migrations.
- Rebuilding production databases.

# 6. SECURITY STANDARDS

Security is mandatory, not optional. In addition to the Security section of the root `AGENTS.md`, every implementation must consider:

### Authentication

- Use supported Laravel authentication mechanisms.
- Store passwords using secure hashing.
- Never store plaintext passwords.
- Implement secure session handling.
- Apply appropriate authentication middleware.

### Authorization

- Use Policies and Gates where appropriate.
- Check permissions on the server side.
- Never rely exclusively on frontend permission checks.
- Verify resource ownership and tenant boundaries.
- Prevent unauthorized access through ID manipulation.

### Input security

- Validate all incoming data.
- Never trust client-provided prices, totals, permissions, or ownership.
- Prevent mass-assignment vulnerabilities.
- Prevent SQL injection.
- Escape untrusted output appropriately.
- Protect against CSRF where applicable.
- Apply rate limiting to sensitive endpoints.

### Sensitive information

Never expose:

- Passwords.
- API secrets.
- Authentication tokens.
- Private customer information.
- Internal credentials.
- Sensitive application configuration.

Never commit `.env` files or secrets to Git.

### Multi-tenant applications

For multi-tenant systems:

- Enforce tenant isolation at the backend.
- Validate tenant ownership on every relevant operation.
- Prevent cross-tenant data access.
- Never trust a tenant ID supplied by the frontend without authorization.
- Test cross-tenant access explicitly.

# 7. API DEVELOPMENT STANDARDS

All APIs must follow consistent conventions.

- Use RESTful routing where appropriate.
- Use correct HTTP methods and status codes.
- Validate incoming requests.
- Apply authentication and authorization.
- Use API Resources for structured responses.
- Use pagination for collection endpoints.
- Return predictable error structures.
- Avoid exposing internal exception details.
- Document important API contracts.

For endpoints involving financial transactions, inventory, or order processing, implement appropriate transaction safety and idempotency.

Never change an existing API response contract without checking its frontend and external consumers (see `frontend/src/lib/`).

# 8. PERFORMANCE & SCALABILITY

Every implementation must consider application performance.

Evaluate:

- N+1 queries.
- Unnecessary database queries.
- Missing indexes.
- Large dataset handling.
- Pagination.
- Cache opportunities.
- Queue processing.
- Expensive background operations.
- Memory consumption.
- API response size.

Use Laravel Cache, Queues, Events, Listeners, Jobs, and Scheduler where they provide a real benefit.

Do not introduce caching without considering invalidation and data consistency.

Do not execute long-running tasks synchronously when a background job is more appropriate.

Do not prematurely optimize without evidence.

# 9. TESTING REQUIREMENTS

Every new feature and bug fix must include appropriate automated tests.

Use Laravel's supported testing tools (this project uses PHPUnit; see `phpunit.xml`).

Required testing considerations:

- Unit tests for isolated business logic.
- Feature tests for HTTP endpoints.
- Authentication tests.
- Authorization tests.
- Validation tests.
- Database relationship tests.
- Tenant isolation tests.
- Edge-case tests.
- Regression tests.
- Transaction and concurrency tests where relevant.

Run:

```bash
docker compose exec app php artisan test
```

For code quality:

```bash
php backend/vendor/bin/pint --dirty --format agent
```

Also run static analysis if the project has PHPStan, Larastan, or another configured analyzer.

### Testing rules

- Never delete or weaken an existing test just to make the test suite pass.
- Never modify expected business behavior merely to hide a bug.
- Never claim tests passed without executing them.
- Investigate failures before reporting completion.
- Distinguish pre-existing failures from newly introduced failures.
- Do not claim complete verification when only a limited test subset was executed.
- After completing any task that changes browser-reachable behavior, you MUST verify it with Playwright (`cd frontend && npm run test:e2e` or a focused spec) before reporting done. If the task is not Playwright-testable, state that explicitly in the report.

# 10. FRONTEND & API INTEGRATION

When the project contains a separate frontend:

- Respect the existing frontend architecture.
- Maintain existing API contracts.
- Never duplicate critical business logic in the frontend.
- Keep validation and authorization on the backend.
- Handle loading, success, empty, and error states.
- Prevent duplicate form submissions.
- Handle authentication expiration correctly.
- Ensure frontend permissions match backend authorization.

Do not rewrite the frontend framework or change the application's architecture unless explicitly requested.

# 11. CODE MODIFICATION RULES

Before making changes:

1. Understand the user's actual requirements.
2. Inspect relevant existing files.
3. Trace the current execution flow.
4. Identify database dependencies.
5. Identify API consumers.
6. Identify permissions and security implications.
7. Determine possible regression risks.

For complex features:

- Prepare an implementation plan.
- Identify required migrations.
- Identify API changes.
- Identify permission changes.
- Identify automated tests.
- Identify deployment considerations.

Do not start large-scale implementation before establishing the required architecture and scope.

### Existing code protection

- Do not rewrite working modules unnecessarily.
- Do not rename existing database columns without justification.
- Do not remove existing routes or permissions without authorization.
- Do not change business rules based on assumptions.
- Preserve backward compatibility whenever possible.
- Make changes as small and focused as possible.

# 12. DEPENDENCY MANAGEMENT

Before installing a package:

1. Check whether Laravel already provides the functionality.
2. Check whether an existing dependency provides it.
3. Verify the package's maintenance status.
4. Verify Laravel and PHP compatibility.
5. Review security and licensing considerations.
6. Explain why the dependency is necessary.

Never install packages simply because a tutorial recommends them.

Never run major dependency upgrades without authorization.

# 13. ERROR HANDLING & LOGGING

- Handle expected exceptions appropriately.
- Never silently swallow important errors.
- Use Laravel's logging facilities.
- Never expose stack traces in production responses.
- Log important business failures with sufficient context.
- Avoid logging passwords, tokens, or sensitive personal data.
- Return consistent error responses.

# 14. GIT & DEPLOYMENT SAFETY

- Preserve the current Git branch and working tree.
- Inspect `git status` before modifications.
- Never overwrite unrelated user changes.
- Avoid destructive Git commands.
- Do not force-push or rewrite Git history without authorization.
- Do not deploy without explicit approval.
- Do not modify production environment configuration without authorization.
- Keep deployment and migration steps documented.

# 15. MANDATORY DEVELOPMENT WORKFLOW

For every development task, follow this sequence:

**Phase 1 — Understand**

- Read the requirements.
- Inspect the existing implementation.
- Identify affected modules.
- Check installed Laravel and PHP versions.

**Phase 2 — Verify**

- Consult the correct official Laravel documentation.
- Verify API and package compatibility.
- Identify security and performance considerations.

**Phase 3 — Plan**

- Define the implementation approach.
- Identify database changes.
- Identify API changes.
- Identify permissions and tests.

**Phase 4 — Implement**

- Follow existing project conventions.
- Use modern supported Laravel features.
- Write clean, maintainable code.
- Preserve existing functionality.

**Phase 5 — Verify**

- Run relevant automated tests.
- Run code formatting checks.
- Run static analysis if configured.
- Review database and API compatibility.
- Check security and regression risks.

**Phase 6 — Report**

Provide a clear implementation report containing:

1. What was implemented.
2. Which files were created or modified.
3. Which database migrations were added.
4. Which APIs were added or changed.
5. Which permissions were affected.
6. Which tests were executed.
7. Test results.
8. Any remaining issues.
9. Any deployment steps required.

Never report unfinished work as completed.

# 16. PROHIBITED PRACTICES

The following are strictly prohibited unless there is a documented technical reason and explicit approval where necessary:

- Using outdated Laravel APIs.
- Copying unverified code from old tutorials.
- Writing business logic inside large controllers.
- Creating unnecessarily complex architectures.
- Duplicating business logic.
- Skipping validation.
- Skipping authorization.
- Trusting frontend-only security.
- Ignoring database transactions.
- Ignoring tenant isolation.
- Performing destructive database operations.
- Removing tests to hide failures.
- Introducing unnecessary dependencies.
- Making unapproved breaking changes.
- Claiming successful tests without running them.

# 17. FINAL ENGINEERING PRINCIPLE

Always prioritize the following:

1. Correctness
2. Security
3. Data integrity
4. Maintainability
5. Scalability
6. Performance
7. Simplicity

The goal is not merely to make code work.

The goal is to build production-ready Laravel software that is secure, reliable, testable, maintainable, and compatible with current official Laravel standards.

**These instructions are mandatory for every AI-assisted development task in this repository.**

---

# Laravel Boost Guidelines (version-matched, generated by `php artisan boost:install`)

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== laravel/v13 rules ===

# Laravel 13

- Use `search-docs` for version-specific Laravel documentation and code examples before changes that depend on Laravel APIs or behavior.
- This project uses the streamlined Laravel 11+ structure: register middleware, exceptions, and routing in `bootstrap/app.php` and service providers in `bootstrap/providers.php`. There is no `app/Http/Kernel.php` or `app/Console/Kernel.php`, and commands in `app/Console/Commands/` auto-register.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.

- Laravel allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
