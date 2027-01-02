# Releasing Artfct to production

Production Laravel services (Railway `web`, `queue`, and `scheduler`) deploy
from the `main` branch. Feature work merges into `develop`; staging deploys
from `develop`.

## Manual Worker and D1 steps

The Release to production Action has no Wrangler or D1 migration step. Its
push to `main` deploys the Laravel app and can also trigger a production
Cloudflare Workers Build. The `Workers Builds: artfct-engine` checks on
`8c86e17a`, `00cdd910` and `176a3e16` reported new Worker version IDs after
production releases; the deploy command was previously documented in
`eb162f95`. Do not assume the Worker stays at its manually deployed version.
Confirm the current Workers Builds trigger, branch, Worker name and deploy
command in Cloudflare before release. If its configuration cannot be verified,
stop and ask the release owner. Do not change a trigger without approval.

### Production preflight (before any live changes)

Ruben runs production releases. Stop at the candidate plan unless he has
explicitly authorized release of that exact SHA, including the manual D1
and Worker steps. PR merge approval alone does not authorize production changes.

Coordinate with the release owner so only one release is in progress, including
manual steps outside the Action's concurrency group. Check for active release
runs and Worker builds. Reconcile the release ledger against the last release,
fetch `develop`, `main` and tags, and record the exact candidate and current
`origin/main` SHA. Check out the candidate in a clean, dedicated checkout.

Run the read-only Action dry run and wait for its success:

```sh
git fetch origin develop main --tags
release_sha=$(git rev-parse HEAD) # HEAD is the reviewed candidate, not an arbitrary branch
gh workflow run "Release to production" --ref develop -f sha="$release_sha" -f dry_run=true
# Identify this dispatch (gh run list --workflow release-to-production.yml),
# watch its run ID, and confirm the summary names release_sha.
```

Proceed only after the gates, credentials and pinned SHA are confirmed. Use
the same explicit SHA in the real dispatch; never rely on the Action's default
(current `develop` HEAD). If the release candidate changes, redo approval,
preflight and the migration plan for that SHA. Before dispatch, verify
`origin/main` has not advanced and no other release is running; if it has,
stop and reconcile any changes already applied.

### D1 migration reconciliation (both environments)

Until RUB-708 corrects the production migration record, do not use
`wrangler d1 migrations apply` or `npm run worker:deploy -- --apply-migrations`.
Production `d1_migrations` was reported to record only 0001 through 0007,
although later migrations were applied manually. Check the actual schema;
do not assume that record or Git diff alone identifies unexecuted files.

1. Identify candidate migrations from the appropriate deployed baseline
   (last verified production release, or current staging Worker commit) to
   the candidate. Review each file and confirm the currently serving Worker
   is compatible with the migrated schema until the new Worker is live.
   Stop for a coordinated release plan if not.
2. Inspect the target database's migration record and schema with read-only
   queries. For example, to check the column added by migration 0014 in
   production:

   ```sh
   wrangler d1 execute artfct-artifacts --remote -c backend/wrangler.jsonc \
     --command "PRAGMA table_info(artifact_versions)"
   ```

   Check all affected tables, columns, indexes and any data invariants, not
   just that one column. Confirm the target database name and ID against the
   intended Wrangler configuration.
3. Reconcile prior migration receipts. A fully applied migration is **not**
   reapplied: record the verified-existing schema evidence if a receipt is
   missing. A partially applied or uncertain migration is a blocker; stop and
   investigate, rather than rerun it or edit `d1_migrations` to bypass it.
   `0014_handoff_idempotency.sql`, for example, contains an `ALTER TABLE ADD
   COLUMN` that fails if repeated.
4. Back up the target database before the first migration and apply only
   confirmed-unapplied files, in numeric order. After each successful command,
   verify the schema/data invariants and record a receipt in the release
   ledger: environment, database identity, migration filename and Git blob
   hash, candidate SHA, UTC time, and verification result. Do not include
   production data or secrets. A failed command, lost response or missing
   verification is a stop condition: reconcile the actual schema before
   retrying. `d1 execute --file` does not update `d1_migrations`.

### Production sequence (authorized release only)

1. Back up production D1 from the exact candidate checkout. Use a private,
   unique directory outside the repository (verify that location first):

   ```sh
   (
     set -eu
     umask 077
     backup_dir=$(mktemp -d "$HOME/artfct-d1-production.XXXXXXXX")
     if git -C "$backup_dir" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
       echo "Refusing to export D1 inside a Git checkout" >&2
       exit 1
     fi
     wrangler d1 export artfct-artifacts --remote --output "$backup_dir/artfct-artifacts-backup.sql" -c backend/wrangler.jsonc
     test -s "$backup_dir/artfct-artifacts-backup.sql"
   )
   ```

   Confirm the export succeeded and protect the backup as production data.
   Never add it to Git or upload it to the release ledger.

2. Reconcile the schema as above, then apply each confirmed-unapplied D1
   migration in `backend/migrations` (the config's `migrations_dir`), using
   one command per file:

   ```sh
   wrangler d1 execute artfct-artifacts --remote --file backend/migrations/<file>.sql -c backend/wrangler.jsonc
   ```

   Verify and record a receipt for every file before continuing.

3. Before changing the Worker, record the actual currently serving version(s)
   and traffic split as rollback evidence:

   ```sh
   wrangler deployments status --json -c backend/wrangler.jsonc
   ```

   Deploy from the clean checkout of the approved release SHA, not the current
   tip of another branch:

   ```sh
   npm run worker:deploy -- --deploy-triggers
   ```

   The script uploads a new version and deploys it at 100%.
   `--deploy-triggers` also deploys the routes and cron triggers. Record the
   printed rollback target and newly deployed version ID in the release ledger.
   If any step fails, stop and check the actual deployment and schema;
   do not blindly rerun the migration or deploy commands.

4. Recheck that the pinned SHA, approval, `main` baseline and release
   exclusivity still hold. Dispatch the Release to production Action
   explicitly for that same SHA:

   ```sh
   gh workflow run "Release to production" --ref develop -f sha="$release_sha"
   ```

   Watch the Action **and** any production Workers Build triggered by the
   fast-forward. The Action itself does not verify the Worker or apply D1
   migrations; migrated schema is a prerequisite even if the manual Worker
   deploy succeeds. Verify the final serving Worker version against the exact
   release SHA, not just against the earlier manual upload ID. Record its
   deployment ID, build receipt (if triggered), and Worker smoke result in the
   release ledger before claiming the release is live.

### Worker rollback

If the new Worker fails, stop the release and coordinate rollback with the
release owner. An in-flight Workers Build from `main` can overwrite a rollback;
ensure it cannot deploy (wait for or cancel the pending build with approval),
then restore the recorded known-good version and verify actual traffic:

```sh
wrangler versions deploy <previous-version-id>@100 --yes --message Rollback -c backend/wrangler.jsonc
```

The example assumes one previously serving version at 100%; restore the
recorded split if there was one. Confirm the previous Worker still supports
the migrated schema; do not automatically restore D1, as that can lose live
writes. If `main` already moved, coordinate the Laravel rollback and Worker
trigger before another fast-forward. `npm run worker:deploy` is not a rollback
command; it builds the current checkout.

### Staging (before merge)

A push to `develop` deploys the staging Worker through Cloudflare Workers
Builds, but does not apply D1 migrations. On 2027-01-01 the staging Worker
went live before its tables existed. For migration PRs, after CI and review
but **before** merging, obtain explicit authorization for the shared staging
mutation. Reconcile the real schema and receipts against the reviewed PR
head using the steps above, confirm compatibility with the current staging
Worker, and back up staging D1 outside any Git checkout using the private
backup procedure above with database `artfct-staging`, staging config
`backend/wrangler.staging.jsonc`, and a distinct backup directory. Apply only
confirmed-unapplied files from the reviewed candidate:

```sh
wrangler d1 execute artfct-staging --remote --file backend/migrations/<file>.sql -c backend/wrangler.staging.jsonc
```

Verify each file and record the receipt before merging. If the PR changes or
the merge is abandoned, reconcile the already-applied schema; never blindly
reapply these files on the next attempt. After merge, verify the staging Worker
build and run the SHA-gated staging acceptance for the merge commit.

`--env staging` does not select staging. The production and staging configs
define no `env` section. Wrangler warns and keeps the config you passed, so
`-c backend/wrangler.staging.jsonc` is what targets staging.

## Release to production (GitHub Action)

Releases are a manually triggered workflow: **Actions → “Release to production”
→ Run workflow**.

Inputs:

| Input | Default | Meaning |
| --- | --- | --- |
| `sha` | current `develop` HEAD | Exact commit to release. Must be reachable from `develop`; always supply the pinned SHA for the procedure above. |
| `dry_run` | `false` | Run every gate, check the Railway and smoke-bot credentials with read-only calls, and print the plan; push and tag nothing. A bad or missing secret fails the dry run. |

What the Action does:

1. Confirms the commit is on `develop`.
2. Confirms `main` is an ancestor of that commit (fast-forward only; never a
   force push), and that `main` does not already point at it. Releasing the
   commit `main` is on fails with "Nothing to release".
3. Waits for required GitHub Actions checks on that exact commit. The Action's
   own run is excluded from the wait. Pest
   (browser), the MCP e2e job, and `application` must be present; browser and
   `application` must be `success`, and MCP e2e must be `success` or
   `skipped` (path filter). Other checks on the commit must also succeed,
   except Railway preview/deploy statuses (`artfct - …`) and the explicitly
   advisory GitHub Actions agent-review jobs. Advisory reviews do not block
   release when absent, pending, failed, or cancelled. Pending required checks
   time out as failure. When GitHub retried a check, only the latest attempt
   per name counts.
4. Unless `dry_run`: creates an annotated tag `release-YYYYMMDD-HHMM` (UTC)
   locally, then atomically fast-forwards `main` and publishes that tag
   (`git push --atomic origin <sha>:main refs/tags/<tag>` — never force), and
   opens a GitHub Release whose notes list PRs since the previous `release-*`
   tag. Atomic push avoids leaving `main` advanced when the tag is rejected.
   Advancing `main` can trigger a production Workers Build separately.
5. Polls Railway until production `web`, `queue`, and `scheduler` show
   `SUCCESS` for that commit.
6. Smoke-tests `https://artfct.dev/up` and `https://artfct.dev/mcp`
   (`initialize` + `tools/list` against the tool catalog in
   `app/Mcp/Servers/ArtfctServer.php`).
7. Writes a job summary with rollback pointers (previous release tag/commit).
   A passing app smoke is not proof of the serving Worker version; complete
   the Worker verification and rollback receipts above.

For the release owner, an optional local dry run of the gates and credentials
(no push) requires Railway and smoke-bot tokens already available through
authorized local credential setup. Agents use the Action dry-run instead:

```sh
GITHUB_TOKEN=$(gh auth token) \
  node scripts/release/release.mjs --sha "$release_sha" --dry-run
```

Automated tests for the gates and poller:

```sh
node --test scripts/release/*.test.mjs
```

## Release readiness CI check

`.github/workflows/ci.yml` still runs on pushes to `main` and on pull
requests into `main`/`develop`. The named check **“Release readiness: OpenAPI,
contract and hosted MCP checks”** is part of that workflow, so a fast-forward
push to `main` still creates it. Railway production `web` waits on check suites
(`checkSuites: true` in `.railway/production.ts`); do not remove the `main`
push trigger or the `release_readiness` job, or production web deploys will
hang.

## Request an advisory PR review

Normal PRs and pushes run the same deterministic CI as before. A triage-or-higher
repository user can request additional review on an open, non-draft, same-repo
PR by adding one or both GitHub labels:

- `review:primary`: Artfct PR Review, using Claude or its configured OpenCode
  fallback.
- `review:specialists`: Artfct Specialist Review, using the configured
  frontend/backend/security reviewers (requires `OPENCODE_REVIEW_ENABLED=true`).

A maintainer creates these two repository labels once if missing. The Claude
provider retains its own requester write-permission check. Use the PR's Labels
menu or `gh pr edit <PR> --add-label 'review:primary'` (or
`'review:specialists'`). The label-added event, not the continued presence of
the label, requests review of the PR head at that moment. After another push
(or after marking a draft ready), remove and re-add the appropriate label to
review the new head. Re-running an old Actions run
reviews its original head; do not treat that as review of a newer commit.
Other labels and bot-sent label events do not request agent work. The existing
`@claude` mention workflow remains available for ad-hoc requests.

Keep the agent review check names out of GitHub required status checks; keep
`application`, `secrets`, `rust` and the release readiness gates intact.
These CI reviews are advisory, not a substitute for the independent reviewer
and disposition of findings required by `AGENTS.md` for big changes.

## First-time / one-shot notes

If `main` is not an ancestor of `develop` (merge commits from the old
develop→main release PR flow), the Action will refuse to push and tell you to
sync `main` into `develop` first. After the Action itself is on `main` (one
last conventional promotion of this workflow, or a tiny workflow-only PR into
`main`), stop opening develop→main release PRs and use the Action only.

## Secrets

Repo secrets used by the Action (set by a repo admin; not committed):

- `RAILWAY_API_TOKEN_PRODUCTION` — a Railway **project token** created for the
  `production` environment (Project settings → Tokens). It is exposed to the
  script as `RAILWAY_API_TOKEN` and sent in the `Project-Access-Token` header.
  The dry run checks that the token is bound to the production project and
  environment. Staging acceptance reads `RAILWAY_API_TOKEN_STAGING` the same
  way. To run the scripts locally with an account token instead, set
  `RAILWAY_API_TOKEN_KIND=bearer`.
- `ARTFCT_SMOKE_BOT_TOKEN` — bot Bearer token that can call production MCP
  `initialize` / `tools/list`.
- `RELEASE_PUSH_TOKEN` (optional) — fine-grained PAT or similar that can push
  to `main` and create tags/releases if branch protection blocks
  `github.token`.

Never print these values. The workflow masks them with `::add-mask::`.
