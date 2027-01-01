<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.5
- inertiajs/inertia-laravel (INERTIA_LARAVEL) - v3
- laravel/framework (LARAVEL) - v13
- laravel/mcp (MCP) - v0
- laravel/prompts (PROMPTS) - v0
- laravel/wayfinder (WAYFINDER) - v0
- larastan/larastan (LARASTAN) - v3
- laravel/boost (BOOST) - v2
- laravel/pail (PAIL) - v1
- laravel/pint (PINT) - v1
- laravel/sail (SAIL) - v1
- pestphp/pest (PEST) - v4
- phpunit/phpunit (PHPUNIT) - v12
- @inertiajs/react (INERTIA_REACT) - v3
- react (REACT) - v19
- tailwindcss (TAILWINDCSS) - v4
- @laravel/vite-plugin-wayfinder (WAYFINDER_VITE) - v0
- eslint (ESLINT) - v9
- prettier (PRETTIER) - v3

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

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

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Always use `search-docs` before making code changes. Do not skip this step. It returns version-specific docs based on installed packages automatically.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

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

=== herd rules ===

# Laravel Herd

- The application is served by Laravel Herd at `https?://[kebab-case-project-dir].test`. Use the `get-absolute-url` tool to generate valid URLs. Never run commands to serve the site. It is always available.
- Use the `herd` CLI to manage services, PHP versions, and sites (e.g. `herd sites`, `herd services:start <service>`, `herd php:list`). Run `herd list` to discover all available commands.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-react-development` when working with Inertia client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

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

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== wayfinder/core rules ===

# Laravel Wayfinder

Use Wayfinder to generate TypeScript functions for Laravel routes. Import from `@/actions/` (controllers) or `@/routes/` (named routes).

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

## Pest

- This project uses Pest for testing. Create tests: `php artisan make:test --pest {name}`.
- The `{name}` argument should not include the test suite directory. Use `php artisan make:test --pest SomeFeatureTest` instead of `php artisan make:test --pest Feature/SomeFeatureTest`.
- Run tests: `php artisan test --compact` or filter: `php artisan test --compact --filter=testName`.
- Do NOT delete tests without approval.

=== inertia-react/core rules ===

# Inertia + React

- IMPORTANT: Activate `inertia-react-development` when working with Inertia React client-side patterns.

</laravel-boost-guidelines>

## Using Laravel Boost proactively

The block above is generated by Boost and gets overwritten on update, so this section lives outside it. Reach for the Boost MCP tools first, not as a fallback:

- **Before any code change:** call `search-docs` (scoped with `packages`) for the framework or package involved. Do this even when you think you know the answer; versions here are new (Laravel 13, Inertia 3, Pest 4, Tailwind 4).
- **Before touching the database:** `database-schema` to read table structure, `database-query` for read-only checks. Don't guess column names or write raw SQL in tinker.
- **Before sharing or opening a URL:** `get-absolute-url`.
- **After frontend changes or when a page misbehaves:** `browser-logs` for recent errors, before assuming the cause.
- **To see routes, config or app state:** prefer Boost and `php artisan route:list` / `config:show` over reading files by hand.
- If the Boost MCP fails to connect ("Connection closed"), tell the user at the start rather than silently falling back to guesses. A worktree has no `vendor/` of its own, so `artisan` provisions one from the main checkout on first run (`scripts/worktree-bootstrap.php`, hard links, no copy). If the main checkout has no install either, run `composer install` there once.

## UI screenshots in PRs (owner rule)

Any PR that changes user-visible UI (Blade/Inertia/Vue/React components, CSS/Tailwind, layouts, emails, icons, copy) must include before and after screenshots in the PR description: capture them by running the app locally (desktop, and mobile width when layout is affected), and embed them in the PR body. If the PR has no UI changes, write `No UI changes` in the Screenshots section. Do not mark a UI PR ready for review without screenshots.

## Independent agent review for big PRs (owner rule)

For any PR with big changes, the authoring agent must start a new, independent Cursor agent to review the PR (a fresh agent with no shared context, not the authoring agent reviewing itself), then address or explicitly answer each finding and re-request review from that reviewer until it comes back clear. Summarize the review rounds and outcome in the PR description. Treat a PR as big when it is roughly 300+ changed lines, spans multiple subsystems, or touches database migrations, auth/security, billing, or public API/MCP surfaces; when unsure, treat it as big.

## Pull request approval and release ledger

Open every PR against `develop`. Ruben runs production releases. Rigel verifies the production result against the released commit.

Ada can approve small, low-risk changes for `develop`, including isolated one-line fixes, documentation additions or edits, and icon swaps. Judge by impact as well as size. Route changes involving runtime contracts, permissions, billing, migrations, infrastructure, or release behavior to Ruben. Ada-authored changes need independent review. Required CI must be green before marking a PR ready for review. Existing review and evidence requirements still apply. GitHub Actions PR-review workflows are advisory and requested by label (see `RELEASING.md`); their check results do not gate deterministic CI. The independent-review requirement for big changes and disposition of any review findings remain required.

Every PR, including docs and icon changes, must add one entry to the [Artfct Release Changelog](https://artfct.dev/a/y0qwyqfntnayc) and add the matching entry under `Unreleased` in `CHANGELOG.md`. Include the PR link, what changed, why, the user or operational impact, and any verification or release notes. Link the artifact from the PR description and identify the entry by PR number. The reviewer checks both entries before approval.

Record entries as pending until the PR merges. After merge, the author records the merge SHA and marks the entry as merged to `develop`. Ledger entries are database rows: use `db_set` and `db_update` on artifact `y0qwyqfntnayc`, collection `entries`, row `pr-<number>`, and pass `if_version`. The page lists the fields. Never republish the page to add or change an entry. Before release, reconcile the ledger against the last production release and the exact candidate SHA. Record the release tag and date only for changes included in the verified production release.

### Ready to approve

A PR is ready for approval only when every gate holds at the head commit. "Ready for review" comes earlier: green CI plus the existing evidence.

1. **Shape.** Targets `develop`, is not a draft, is mergeable, and names the head SHA in the description. The diff matches the linked issue and carries no unrelated files, secrets, or debug output. A bug fix names the root cause, not just the symptom.
2. **No CI issues.** Every required check is green at that SHA. A failed, cancelled, or timed-out required check blocks approval; fix it and re-run. Never bypass. A skipped check counts only when the workflow says it is not required for this change.
3. **Feedback settled.** Every review finding has a disposition: fixed, or a written reason it does not apply or the current behaviour is intentional. Reply on the thread with the fixing commit or the reason, then resolve it. A fixed-but-unanswered thread is not settled.
4. **Evidence, pstack and ledger.** The description describes the head, not an earlier commit: what and why, impact, and the proof each acceptance criterion names. For code changes it carries the pstack proof (`AGENTS.md` pstack workflow): the changed behaviour exercised against the real artifact or the mapped `verify-artfct` journey, the focused tests with commit and exit status, and a linked Artfct evidence artifact or a named blocker. Prose, lint, and a compile are not proof. It ends with the `#### Guidance Sources:` footer. The release-ledger entry and the `CHANGELOG.md` Unreleased entry exist, link this PR, and state impact and verification.
5. **Big changes.** A big PR (roughly 300+ lines, multiple subsystems, migrations, auth/security, billing, or public API/MCP) carries an independent-review summary and how each finding was closed.

Approval means Ruben can press merge; approval is not merge. Ada may approve small, low-risk PRs under the delegation above; everything else waits for Ruben. If a gate cannot be met for an environmental reason, say so and decide with Ruben; never silently waive it.

## Design Context

The source of truth for all visual and content design is `DESIGN.md` at the repository root. Read it before designing or building any UI. The summary below is only orientation.

### Users
Primary user (owner decision, 2026-10-20): **agent-native teams**, such as startups and teams that run many different AI agents (Claude, Claude Code, Cursor, Codex, ChatGPT, Copilot) and feel friction sharing work between them. The buyer is whoever sets those agents up for the team. This supersedes the 2026-10-04 "business users first" decision. Artifacts are anything an AI makes that is worth keeping: interactive HTML, reports, specs, markdown docs, tables, mockups. The landing page may use the words this audience uses ("agent", "index", "search", "shared context", tool names, "MCP" where it helps), but no terminal, CLI snippet, JSON, DOM selector or code block belongs on it; setup details live on the /connect pages and /docs.

### Product idea
What a person's AI makes is shared to their team (the user chooses what to share), stored and indexed, and every AI tool on the team can read it with sources. It works across Claude, ChatGPT, Copilot, Cursor and other major AI tools.

### Aesthetic direction
Warm, editorial and calm: **Oxblood & Bone**. Bone ground `#F7F5F2`, Paper `#FBFAF8`, Hairline `#DEDAD2`, Charcoal `#262624`, one Oxblood accent `#701A24`. Newsreader serif for headlines, Manrope for interface and body. Hairline dividers over boxed cards, subtle motion that explains the product, a single light theme.

### Not this
The previous Solarized Light / ASCII / retrofuturistic direction was for the free single-file tool. It is being replaced. Do not reintroduce ASCII art, Solarized colors, Instrument Sans, gradients, or terminal imagery in new work. The currently deployed free tool may still show the old look until it is redesigned.

### Free tool
Removed (2026-11-22): the `/free` page and the Worker's anonymous ephemeral artifacts are gone. Every artifact is permanent and authenticated.

### Copy rules
Plain language, sentence case, no invented customers, certifications, prices or statistics. Technical words are fine when the audience uses them ("agent", "index", "MCP"); avoid internal jargon such as "harness", "multi-hop" or "provenance".
