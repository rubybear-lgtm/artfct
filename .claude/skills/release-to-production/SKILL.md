---
name: release-to-production
description: >
  Ship work to production through the standard pipeline: babysit each PR's CI
  until green, obtain approval, apply staging D1 migrations before merge when
  needed, and verify on staging when warranted. Only when Ruben authorizes the
  exact production release, run its dry-run gates, manual Worker and D1 steps,
  and Release to production Action, then confirm both deploys. Use when asked to
  "release to production", "ship this", "release this PR", "get this live",
  or "cut a production release".
metadata:
  internal: true
---

# Release to production

Standard path: feature branch, PR into `develop`, CI loop until green,
approval, pre-merge staging migrations if authorized, merge, staging acceptance
when warranted, then explicit production release authorization and pinned-SHA
dry-run. Only after those gates: manual Worker and D1 steps, Release to
production Action, and verification of both Worker and Railway deploys. The
Action has no Wrangler step; its fast-forward of `main` can separately trigger
the production Workers Build. Full reference: `RELEASING.md`, `STAGING.md`.

## Phase 0 — Intake

1. Resolve scope: one PR number/branch, or the whole `develop` queue.
2. `git fetch origin develop main --tags`. Record `develop` HEAD. When the scoped PR merges, record the actual
   resulting `develop` commit as the release candidate SHA.

## Phase 1 — PR CI loop (every PR targets `develop`)

1. Open the PR against `develop`, never `main`:
   `gh pr create --base develop --title "<scope>: <change>" --body "..."`.
   UI changes need before/after screenshots in the body; big changes
   (~300+ lines, migrations, auth/security, billing, public API/MCP) need the
   independent agent review round before merge.
2. Push. The pre-push hook runs the full workspace suite (Rust, PHP+frontend,
   Pest). Fix local failures first; `--no-verify` is for docs-only pushes,
   and say so when used.
3. Watch checks: `gh pr checks <PR> --watch --interval 30`.
4. On failure, find the run (`gh run list --branch <branch>`) and read the
   failure: `gh run view <run-id> --log-failed`. Fix it on the branch, push,
   go back to step 3. Loop until green. Never merge red, never
   close-and-reopen to reset CI.
5. Green means (mirrors `scripts/release/ci-checks.mjs`): `Pest (browser)`
   success, `MCP local end-to-end (Postgres + Worker + hosted OAuth)`
   success or skipped, `application` success, and every other required check
   success. `artfct - …` / Railway statuses and explicitly advisory agent
   review jobs are ignored by the release gate; required review dispositions
   still apply under `AGENTS.md`.
6. Multiple PRs in flight: babysit each branch independently, serialize the
   merges. Before merging a PR that is conflicted or stale,
   `git fetch origin develop`, sync it (`git merge origin/develop`), push, and
   re-run the loop — merging PR A never re-validates PR B.

Green CI is not permission to merge. First check the PR against **Ready to
approve** under "Pull request approval and release ledger" in `AGENTS.md`, then
merge only when Ruben asks for that merge, or when the PR is small and low-risk
and Ada has approved it under that section's delegation. Otherwise stop and
report that the PR is ready for approval.

**Migration gate before merge:** A push to `develop` can deploy the staging
Worker before its D1 schema is ready. For a PR adding migrations, first obtain
explicit authorization for the shared staging mutation. Follow the "D1
migration reconciliation" and "Staging (before merge)" sections in
`RELEASING.md` from the reviewed PR head: confirm target and schema
compatibility, back up staging D1, apply only confirmed-unapplied migrations
with the staging config, and record verified receipts. If anything is
partially applied or uncertain, stop. Do not merge until this gate is complete.

Merge with `gh pr merge <PR> --merge` (repo history uses merge commits). After
the merge, the PR author records the merge SHA in the release ledger.

## Phase 2 — Staging acceptance (only when warranted)

Default is isolated CI. Staging is warranted when the change touches hosted
MCP/OAuth, auth/session/WorkOS, billing, Worker data-plane contracts,
migrations with deploy side effects, Railway IaC, or sharing/privacy/token
paths (`scripts/staging/policy.mjs` classifies this).

- Warranted: `gh workflow run "Staging acceptance" --ref develop
  -f sha=<develop-SHA>` (read-only by default; add
  `-f authorize_mutations=true -f run_smoke=true` only for mutating smoke),
  then `gh run watch`. The SHA must be the exact commit live on staging.
- Not warranted: say so explicitly ("staging not warranted: <reason>").

Never use a Railway PR preview URL as evidence; they are not acceptance
targets (RUB-518).

## Phase 3 — Production authorization and preflight (read-only)

Ruben runs production releases. Stop and report the candidate SHA unless he
explicitly authorizes that exact production release, including D1 and Worker
steps. Merge approval is not release approval. Follow the "Production
preflight" section in `RELEASING.md`:
reconcile the release ledger, confirm no release or Worker build is in flight,
confirm the production Workers Builds trigger and target, and pin the approved
candidate as `release_sha` and the current `origin/main` baseline in a clean checkout.

Run the dry run first, explicitly naming the pinned release SHA:

```sh
gh workflow run "Release to production" --ref develop -f sha="$release_sha" -f dry_run=true
```

Watch the run to completion and verify its summary names that SHA. It evaluates
the required gates and credentials and pushes/tags nothing. If it fails, the
candidate changes, or another release starts, stop; do not run the manual
production steps. Confirm the candidate and repeat approval/preflight if
needed.

## Phase 4 — Authorized Worker, D1 and Action release

Only after Phase 3 succeeds, follow the "Production sequence (authorized
release only)" in `RELEASING.md` from the exact clean candidate checkout:

1. Back up production D1 in a unique private location outside the repository.
2. Reconcile the actual schema and per-environment receipts; apply only
   confirmed-unapplied migrations in numeric order and verify each file.
   A partially applied migration or unknown outcome blocks release. Do not
   use `d1 migrations apply` or `worker:deploy -- --apply-migrations` before
   RUB-708 repairs the production migration record.
3. Record the serving Worker version(s), then deploy with
   `npm run worker:deploy -- --deploy-triggers`. Record deployment and
   rollback IDs.
4. Recheck the production baseline and release exclusivity. Dispatch the
   real Action using **the same explicit pinned SHA**:

   ```sh
   gh workflow run "Release to production" --ref develop -f sha="$release_sha"
   ```

   The Action rechecks ancestry and required checks at that commit,
   fast-forwards `main`, creates the release tag, and verifies Laravel.
   Its push can separately trigger a production Workers Build; watch both.

Never push to `main` yourself and never force-push. If `main` is not an
ancestor of the candidate, stop and sync `main` into `develop` before a new
authorized preflight. Follow the runbook's reconciliation procedure if any
manual step fails. Do not blindly rerun migrations.

## Phase 5 — Verify the deploy (merged is not live)

From the Action's job summary confirm: `main` == released SHA,
`release-*` tag and GitHub Release exist, Railway production
`web`/`queue`/`scheduler` report `SUCCESS` for that commit, and smoke passes
on `https://artfct.dev/up` and `/mcp` (`initialize` + `tools/list`). Confirm
the serving Laravel deploy carries the SHA. Verify the production Workers
Build, if triggered, and the actual serving Worker version against the same
SHA. Record Worker build/version and smoke evidence before claiming the
release is live.

On failure, stop and coordinate with the release owner. The summary carries
Laravel rollback pointers; use the recorded prior Worker version(s) and the
"Worker rollback" section in `RELEASING.md`. An in-flight Workers Build can
overwrite a rollback. Never restore D1 automatically or rerun a migration to
recover a failed Worker deploy.

## Rules

- PRs target `develop`; only the Action writes `main`.
- One release at a time; watch (`gh run watch`) every dispatched workflow to
  completion and report the terminal state.
- Railway preview/deploy statuses are never gates and never evidence.
- Secrets (`RAILWAY_API_TOKEN_*`, `ARTFCT_SMOKE_BOT_TOKEN`) live in repo
  secrets and workflow masks; never print them, never export them locally —
  that is what `dry_run=true` on the Action is for.
