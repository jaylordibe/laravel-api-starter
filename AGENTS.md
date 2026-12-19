<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.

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
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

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


---

# Repository truth — laravel-api-starter

Repository truth for every coding agent. Keep it short: only what applies to
most changes. The reasoning behind each rule lives in
[`docs/engineering-conventions.md`](docs/engineering-conventions.md);
situational playbooks live in `.claude/skills/`.

Engineering methodology (gates, risk tiers, evidence language, review lenses,
`/work-item`) comes from the `himoa` plugin and is not restated here.
**Where a framework standard conflicts with this file, this file wins.** It
also supersedes any parent-workspace `CLAUDE.md`. No `tasks/` directory.

**This file holds rules, not history.** Add a rule only when a change alters
something most changes need; feature detail belongs in the code, its tests and
`docs/`, and what changed and when belongs in the commit history.

## Project

Laravel 13 / PHP 8.5 **API starter template**: the base every new API is
created from, so a defect here propagates into every project created after it.
Ships `User`
(Passport auth), `AppVersion`, `DeviceToken`, `ActivityLog`, `JobStatus`,
`Constant`.

PostgreSQL; Redis queues via Horizon; Passport bearer tokens; Spatie
`laravel-permission`, `laravel-activitylog`, `laravel-data`; `brick/math`;
`dedoc/scramble` for OpenAPI. Composer, `composer.lock` committed.

**A template, not a deployed project, so it is always current.** A project
created from it moves forward on its own and never takes later template
changes. There are no deployed copies to upgrade and no consumers: never weigh
backward compatibility, mixed versions, deploy order, upgrade notes or an
existing database's migration history here. A schema change edits the migration
that creates the table, never a new forward migration; a contract change just
changes the contract.

Everything runs in Docker. Most commands run inside the
`${SERVICE_NAME}-api` container (`laravel-api` by default):
`docker exec -it laravel-api bash -c "php artisan <cmd>"`. Local dev and
production use different images; `DEPLOYMENT.md` owns the runtime contract.

## Canonical commands

| Purpose | Command | Notes |
|---|---|---|
| Install | `composer install` | In container |
| Lint / format check | `vendor/bin/pint --test` | Evidence is `--test` |
| Format (apply) | `vendor/bin/pint` | Mandatory closing step on every change |
| Static analysis | `vendor/bin/phpstan analyse` | Larastan, `phpstan.neon` (level 5, no baseline) |
| Unit + feature tests | `php artisan test --parallel` | In container |
| Full test run (host) | `./test.sh` | `--parallel`; each worker migrates + seeds its own DB (`RefreshDatabase`) |
| Single test (host) | `./test.sh <Filter> <path/to/Test.php>` | |
| CI flavour (host) | `./test-pipeline.sh` | What `.github/workflows/test.yml` runs |
| Migrations | `php artisan migrate` / `migrate:status` | Applying pending migrations is allowed; `migrate:fresh`/`reset`/`refresh`/`rollback`, `--seed`, `db:wipe`, `db:seed` and `schema:dump` are denied (human-owned) |
| Security scan | `composer audit` | |
| Validate runtime config | `php artisan app:check-config` | Runs at container start |
| Run locally (host) | `./start.sh` / `./stop.sh` | `fresh` / `reset` are destructive, human-owned |

No build step exists: `N/A`, never evidence. Type checking is the static-analysis row.

## High-risk paths

| Path pattern | Why |
|---|---|
| `app/Http/Requests/*`, `app/Http/Resources/*` | The request/response contract |
| `app/Http/Middleware/*`, `routes/api.php`, `config/auth.php` | Auth and route exposure |
| `database/migrations/*` | Schema |
| `app/Providers/AppServiceProvider.php`, `bootstrap/app.php` | Rate limits, middleware, proxies |
| `config/custom.php` | Non-table defaults and limits |
| `app/Models/BaseModel.php`, `app/Data/BaseData.php`, `app/Http/Requests/BaseRequest.php` | Every resource inherits them |

## Architecture

Every resource follows one pipeline. `AppVersion` is the cleanest CRUD
reference; `User` adds auth. No alternate patterns.

```
Route (routes/api.php)
  → Controller    thin; no business logic, no error branching
    → Request     authorizes, validates, builds typed Data   extends BaseRequest
      → Service   all business rules; throws framework exceptions
        → Repository  all Eloquent/DB access (plain class, no base)
          → Model                                      extends BaseModel
  → Resource (App\Http\Resources\*) shapes the JSON
```

No `app/Http/Kernel.php` or `app/Console/Kernel.php`: middleware, exceptions
and routing live in `bootstrap/app.php`, providers in `bootstrap/providers.php`,
schedules in `routes/console.php`.

## Cross-cutting conventions

- **Controllers:** `$request->toData()` / `toFilterData()` → service →
  `return new XResource(...)` or `XResource::collection(...)`; a delete
  returns `response()->noContent()`. Never branch on service results. The
  route id is the handler's `int` parameter, passed to the service.
- **Requests:** three per resource: `CreateXRequest`, `UpdateXRequest`
  (each with `authorize()`, which runs before validation) and
  `XFilterRequest` for lists. `getById` and `delete` take `GenericRequest`;
  `delete` checks its permission with `Gate::authorize()`. Read input via
  `BaseRequest` helpers, never raw `$request->input()`. Enums use
  `Rule::enum()`; uniqueness is a `Rule::unique()` rule.
- **Data:** two per resource, `XData` and `XFilterData` (`extends BaseData`).
  `MetaData` is the universal query envelope.
- **Services** return the payload directly (`Model`, paginator,
  `Collection`, `void`) and take the record id explicitly on update/delete.
  Repositories load with `findOrFail()`.
- **Errors are Laravel's own.** A missing record is `ModelNotFoundException`
  → 404 `{"message": "Record not found."}`; a rejected input or business
  rule is `ValidationException::withMessages([field => message])` → 422
  `{"message", "errors"}`; 401/403/409/429 are the framework's. There is no
  `success` key. Never add a result-object pattern or a custom 400.
- **Authorization:** non-public routes under `auth:api`; Spatie roles and
  permissions. Ownership scoping lives in repository queries only; there is
  no global safety net. Constrain numeric route ids with `->whereNumber()`.
- **Models** extend `BaseModel` (soft deletes, audit stamps). `$fillable`
  stays empty; casts go in a `casts()` method; table names come from
  `DatabaseTableConstant`.
- **Money:** `Brick\Math\BigDecimal`, never float. `BigDecimalCast`,
  `BaseRequest::bigDecimal()`, `MathUtil::divide()`.
- **Placement:** lookups in `app/Constants`, pure transforms in
  `app/Utils/*Util.php`, integrations behind `app/Utils/<Domain>Util`.
  Never `env()` outside `config/`.
- **Enums** are string-backed and `use EnumTrait`.
- **Style:** Laravel Pint's `laravel` preset (`pint.json`), which also puts
  `declare(strict_types=1);` in every PHP file; snake_case test methods
  with `#[Test]`; type-hint everything, full PHPDoc. Run `vendor/bin/pint`
  after any `make:*` generator.
- **OpenAPI is generated** by Scramble from rules, Resources and route
  middleware. Fix the code, never an annotation.

## Non-obvious invariants

- **Strict types everywhere.** A scalar is
  never coerced: pass `$request->string('x')->toString()`, not the
  `Stringable`; a route id arrives as the handler's `int` parameter, exact
  because the route is `whereNumber()`. Pint adds
  the declaration. CI runs `pint --test` and `phpstan`, never a fixing form.
- **The default list order is fixed at `created_at desc`** (`BaseRequest`). Changing it reorders every list response.
- **A column-modifying migration restates every existing attribute**
  (`nullable`, `default`, length, ...) or it is silently dropped.
- **No MySQL-only migration syntax**; use `->useCurrent()->useCurrentOnUpdate()`.
- **`LIKE` is case-sensitive on PostgreSQL.** Search with `whereLike()`
  (ILIKE there) and `DatabaseUtil::containsPattern()`, which escapes the
  term's own wildcards.
- **The image must not contain `bootstrap/cache/config.php`.** The
  `Dockerfile` caches views only; `docker/entrypoint.sh` caches config.
- **`api` mode disables Horizon on purpose**; `all` is the single-container
  exception.
- **Trusted proxies are split on purpose:** which proxies in
  `config/trustedproxy.php`, which headers in `bootstrap/app.php`.
- **Rate limits read `config('custom.rate_limits.*')`.** Defaults are the
  production floor; never raise them in a real environment.
- **Authorization runs before validation.** Create/update permissions live
  in the Form Request's `authorize()`, so a caller without them gets 403,
  never the rules. A list's read scope stays in the service or repository.
- **`.dockerignore` excluding `storage/*.key` is load-bearing** (also
  `storage/app`, `.env*`, `database/*.sqlite`).
- **API docs are gated by `RestrictApiDocsAccess`**, not a gate: open in
  `local`, denied in `production`, Basic auth elsewhere.
- **Destructive commands are denied in `.claude/settings.json`** in both host
  and container forms. Add a new artisan rule in every form.

## Deep references

| Task | Where |
|---|---|
| Reasoning behind every rule above | `docs/engineering-conventions.md` |
| Scaffold a CRUD resource | `php artisan app:generate-resource <Model>`, then the `resource-pattern` skill |
| Auth, Passport, verification, RBAC, rate limiting | `auth-security` skill |
| Feature/unit tests | `feature-testing` skill |
| Money and decimal arithmetic | `money-precision` skill |
| Queued jobs, console and scheduled commands | `background-work` skill |
| Third-party integrations | `external-integration` skill |
| Horizon / Passport / general Laravel | `configuring-horizon`, `passport-development`, `laravel-best-practices` skills |
| API contract worksheet | `docs/api-contract.md` |
| Database design worksheet | `docs/database-design.md` |
| CI, security and image publishing | `.github/workflows/test.yml`, `security.yml`, `security-dast.yml`, `publish-image.yml` |
| Deployment and runtime modes | `DEPLOYMENT.md` |
| MCP endpoint (`/api/mcp`), its OAuth sign-in, adding a tool | `docs/mcp.md` |
