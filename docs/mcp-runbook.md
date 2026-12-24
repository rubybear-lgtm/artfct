# MCP launch runbook

This runbook covers the supported ways to connect an AI agent to artfct, verify
the connection, and recover from common authentication or policy failures.

## Choose a transport

- **Hosted Streamable HTTP (the only transport)**: for staging verification,
  configure `https://staging.artfct.dev/mcp` in an MCP client that supports
  OAuth discovery. The client authenticates in a browser and sends bearer
  access tokens to the hosted endpoint. Nothing is installed. This is the path
  the product leads with (decision 2026-10-04, RUB-431) and the one the client
  matrix below verifies. The local `artfct` CLI and its stdio server were
  retired (RUB-432); an AI tool that cannot use a hosted server is not
  supported.

The production URL `https://artfct.dev/mcp` serves the same hosted handler as
staging. To check that it is live, send an unauthenticated `POST`: a live
server answers `401` with a `WWW-Authenticate` header. Run the client matrix
against the environment you are verifying and record which URL you used.

The hosted endpoint exposes a versioned tool catalog with organization-scoped
behavior. Sessions are registered in the workspace's MCP connections view.
Hosted MCP is stateless between HTTP requests: the
`MCP-Session-Id` header is used for correlation and telemetry, never for
authorization. Every request resolves its organization from the bearer
credential, so copying a session ID cannot cross tenant boundaries.
The endpoint intentionally supports POST for JSON-RPC messages only; GET and
DELETE return `405 Allow: POST` because this deployment does not maintain a
server-side event stream or session store.

## Connecting a client

Add the hosted URL (`https://staging.artfct.dev/mcp` for staging) to the AI
tool and complete OAuth in the browser. The tool lists the artfct tools after
the consent screen. Nothing is installed and no token is pasted anywhere.

The user-facing steps live in `App\Support\AiToolSetup`, rendered on the
`/docs` page (`#mcp`) and in `/llms-full.txt`. Every client has a tab. Only
Claude Code, Codex, OpenCode and Antigravity are `verified`; the Claude app,
ChatGPT, Cursor, VS Code, Windsurf, Zed and "Other tools" follow each vendor's
own instructions and are labelled "Not yet tested by us". Set `verified` only
once a client's run is recorded under "Client compatibility" below; the guides
are pinned by `tests/Feature/DocsTest.php`.

### Agent tokens (header auth, no browser)

Bots and custom connectors that accept a static `Authorization: Bearer`
header (for example Grok Bot) skip OAuth. A team member mints a named **agent
token** on **Settings → Agent & API tokens**, chooses the same scopes as
OAuth, and pastes the token into the client once. The credential is bound to
that member and that one team; revoking it returns `401` on the next MCP
request. Actions are attributed to the token name with a bot indicator.
Details: `/docs#connect-agent-token` and `AiToolSetup::agentTokenSetup()`.

For CI or other non-interactive **REST** environments, mint an **API** token
on the same page and inject it through the CI secret store. API tokens
authenticate REST calls; agent tokens are the MCP header-auth path.

## OAuth and organization context

Hosted clients in the current staging environment should discover the
authorization server through:

```text
https://staging.artfct.dev/.well-known/oauth-protected-resource
https://staging.artfct.dev/.well-known/oauth-authorization-server
```

The flow is authorization-code OAuth with S256 PKCE. Consent displays the
client, selected workspace, requesting user, and requested scopes. Access
tokens are short-lived; refresh tokens rotate on use. Authorization codes are
single-use, and redirect URIs must be registered and use HTTPS or loopback
HTTP.

Supported scopes:

| Scope               | Capability                                 |
| ------------------- | ------------------------------------------ |
| `artifacts:read`    | Search and retrieve safe artifact metadata |
| `artifacts:deploy`  | Deploy artifacts to the workspace          |
| `artifacts:delete`  | Delete artifacts when policy permits       |
| `comments:write`    | Comment on artifacts and resolve threads   |
| `collections:read`  | List workspace collections                 |
| `collections:write` | Create collections and add artifacts       |
| `usage:read`        | Read customer-safe usage and quota totals  |

Request the smallest set needed. Viewer accounts cannot receive mutation
scopes; collection mutations additionally require `collections:write` and the
workspace policy. The `get_connection` tool shows the authenticated context.

## Revocation and recovery

Workspace administrators can inspect and revoke hosted connections from
**Settings → MCP connections**. Revocation invalidates the associated access
credential and connection record; subsequent hosted requests fail with an
authentication error. The Worker-side denylist propagation is eventually
consistent: the revocation window is bounded in seconds, not zero seconds, by
Cloudflare KV propagation. JWT lifetimes are therefore minutes rather than
hours. Laravel writes the `jti` to the Worker KV denylist through the internal
revocation endpoint, and the MCP connection record is revoked at the same
time; both checks enforce the normal hosted path. The normative explanation
is in [spec 07](specs/07-auth-seam.md). If an environment's Worker or KV is
unavailable, treat the window as unverified and follow the incident runbook
rather than assuming immediate edge rejection.

A revoked or expired connection is repaired by completing OAuth again in the
client.

Refresh tokens rotate on every use. If a previously rotated refresh token is
presented again, artfct treats it as possible credential reuse and revokes the
entire linked connection; sign in again rather than retrying the old token.

If a client has cached an old connection, remove its MCP server entry, restart
the client, and complete OAuth again. Never paste a bearer token into an agent
configuration file, repository, issue, or support ticket.

## Emergency response and key rotation

If a client credential may have leaked, revoke its connection immediately from
**Settings → MCP connections**. If the affected credential is a CI token,
revoke that token in the workspace console and disable the corresponding CI
secret before investigating logs. Do not delete database rows or edit JWTs by
hand. The edge denylist is eventually consistent; treat the documented KV
propagation window as active until a fresh `get_connection` call or staging smoke
check confirms the replacement connection.

For a suspected signing-key compromise, pause new MCP connections, generate a
replacement `ORG_JWT_PRIVATE_KEY_B64`, and publish the new public key while
keeping the old key available for tokens that have not expired:

```sh
php artisan auth:publish-jwks --extra-jwks=/secure/path/previous-jwks.json
```

After the maximum old-token lifetime and the KV propagation window have
passed, publish the new key alone, then rotate the Laravel and Worker write
secrets (`ARTFCT_JWKS_WRITE_SECRET` and
`ARTFCT_REVOCATION_WRITE_SECRET`) through the deployment secret store. Never
put either value in a repository file or command history. Verify the result
with the staging smoke suite and keep only redacted output:

```sh
MCP_LIVE_BASE_URL=https://staging.artfct.dev \
MCP_LIVE_EXPECTED_ORG_A=acme \
MCP_LIVE_EXPECTED_ORG_B=beta \
npm run mcp:live
```

For an OAuth-provider or authorization-server incident, revoke affected MCP
connections first, then rotate the provider credentials in the deployment
secret store, redeploy the control plane, and rerun the same staging smoke
suite before restoring client access. The smoke suite must confirm discovery,
consent, tenant isolation, and revocation; a healthy `/up` response alone is
not evidence that OAuth is repaired.

## Rollback and release recovery

Keep the last known-good Worker version in the deployment record. A Worker rollback is an operator action through Wrangler:
deploy the known-good version to 100%, then rerun the staging smoke suite and
check the running version before declaring recovery. `npm run worker:deploy`
publishes the current build; it is not a rollback command, so do not rerun it
against a broken checkout and call that a rollback.

## Protocol and tool-schema versioning

The hosted endpoint negotiates an explicitly supported protocol version during
`initialize`. Additive tool metadata and fields are backward-compatible, but
removing or changing the meaning of a tool argument requires a new tool/schema
version and a migration note in this runbook. The legacy `deploy_to_canvas`
tool (anonymous, expiring, unsearchable artifacts) was deprecated in favor of
`deploy_artifact` and removed from the hosted server on 2026-10-18, ahead of the
Claude connectors directory submission. A client that still calls it gets the
standard unknown-tool error.

When deprecating a protocol version or tool, record the first release that
announced the deprecation, the last release that accepts it, the replacement,
and the client remediation. Do not remove a version from the supported list
until the compatibility matrix and the staging smoke suite have been updated.
Unsupported versions must continue to return the structured
`unsupported_protocol_version` error with the supported list rather than a
500 or an ambiguous transport failure.

### RUB-443 additions (contract 1.0.0 unchanged)

Every change in RUB-443 is additive, so per the rule above no tool or schema
version moved: new tools `read_artifact`, `list_artifact_comments`,
`add_artifact_comment`, `resolve_artifact_comment` and `get_guidance`; new
optional inputs `base_version`, `artifact_type` and `changed_since`; new output
fields `artifact_type`, `version`, `updated_at` and `base_version_checked`; the
new `comments:write` scope. Agent guidance is served by `get_guidance` and
mirrored in `skills/artfct-*`; its version is `ArtifactGuidance::VERSION` and
each guided tool names it in `_meta.artfct.guidanceVersion`. Bump that constant
whenever a guidance rule or a guided tool description changes.

### RUB-530 additions (contract 1.0.0 unchanged, guidance 1.2.0)

`get_guidance` gains the topic `onboarding` and an optional `host` input
(`claude-code`, `cursor`, `grok-build`, `coding-agent`, `claude-app`, `chatgpt`, `grok`,
`unknown`). Only `onboarding` reads `host`; other topics ignore it. The result
adds `host`, `mode` (`coding_agent`, `connector_only` or `hybrid`) and `steps`, each
with `requires_consent`. The text is one static file per host in
`resources/guidance/onboarding/`. `onboarding` has no mirrored skill
(`ArtifactGuidance::MIRRORED_TOPICS` lists the topics that do). Non-technical
users are never asked to run a command, so no playbook mentions `npx`. Until a
one-step plugin package exists, coding agents verify the connection, read the
rules, and with consent add one line to the project instructions file (or run
`artfct-init` if it is already available); connector-only hosts are never told
to add anything locally.

### RUB-545 additions (guidance 1.3.0, `get_connection` 1.1.0, `get_guidance` 1.1.0)

Preferences and onboarding progress now live on the server.

- **Preferences.** `user_preferences` (follows the person across teams) and
  `team_preferences` (the default for members who have not chosen). Keys and
  values are a closed set in `App\Enums\PreferenceKey`; the first key is
  `save_to_artfct` (`ask`, `never`, default `ask`). `get_connection`
  returns `preferences`, each with `value`, `source` (`user`, `team`,
  `default`), `scopes` and `allowed_values`. `set_preference` sets or clears one.
  It takes no OAuth scope: anyone sets their own; the team default needs a human
  team admin (role read from the database, bots refused) and is audited as
  `team.preference_changed`. An admin's own API token acts as that admin, so it
  can also set the team default.
- **Progress.** `get_guidance` with topic `onboarding` and a known host adds
  `status` (`done`, `skipped`, `pending`) and `source` (`server`,
  `agent`) to each step, plus `next_step`, `complete`, `per_project_steps` and `milestones`
  (`connected`, `first_publish`, `first_search`). Server-seen steps and
  milestones are read from `mcp_activities`, which is pruned after its retention
  window, so a connection check or a publish older than that is not seen and
  reads as pending or not done until the agent checks again.
  `record_onboarding_step` stores only `read_usage_rules`, `ask_save_preference`
  and `explain_tool_approvals` (`done` or `skipped`) in `onboarding_progress`, one
  row per person and step, and emits the `onboarding_step_recorded` analytics
  event. `per_project_steps` is always empty since 1.18.0 and stays for older
  plugins that read it.
- **Plugin install.** The pasted setup prompt gives Claude Code one
  `claude plugin install artfct --marketplace <owner/repo>[#tag]` command.
  `services.artfct_plugin.tag` (`ARTFCT_PLUGIN_TAG`) must be set to a reviewed
  release tag before the release that advertises it; unset means the repository's
  default branch is installed. The marketplace and tag are both validated and
  fall back to safe values.

### RUB-550 additions (guidance 1.4.0, app detection 1.4.1)

Agents are told to use `deploy_artifact` when asked to publish to Artfct, and to
follow the save setting, in every place that instructs them. As of RUB-648 no
served text tells them to prefer Artfct over the host's own artifact feature.

- **Which tool.** When the person asks to publish or share, the publish guidance,
  the server instructions, the `artfct` and `artfct-publish` skills and every
  project block say to use `deploy_artifact` and give the link when asked to publish to Artfct.
  An artifact made elsewhere can still be saved afterwards, but only if the person
  asks or the preference allows it. The host's own artifact is never discouraged.
- **The project block** no longer says "publish anything worth keeping". For
  anything unasked it follows `save_to_artfct`. This covers the one-line rule, the
  long block on `/docs` and in `llms-full.txt`, the pasted prompt, and the
  `artfct-init` assets.
- **Which project file** (Claude Code playbook). `CLAUDE.md` or `.claude/CLAUDE.md`
  in this folder or any folder above it, unless it imports `AGENTS.md`, in which
  case `AGENTS.md`. `AGENTS.md` only when there is no `CLAUDE.md` in this folder or
  above it, and never create a `CLAUDE.md` then, because Claude Code reads
  `AGENTS.md` only when no `CLAUDE.md` exists. Ask if neither exists. A `CLAUDE.md`
  above the project is named and confirmed before writing. `CLAUDE.local.md` also
  stops Claude Code reading `AGENTS.md` and is not handled yet.
- **Which app (1.4.1).** The Claude app can run code in a sandbox (`/home/claude`), so a shell and file tools do not mean Claude Code. The `onboard` skill says an agent is `claude-code` only on the person's own computer in a project folder and defaults to `claude-app` when unsure (superseded in 1.14.0, below; at the time the server did not pick a host: an agent that passed none got the `unknown` playbook, which now says a chat app with a code sandbox is still a chat app). The `claude-code` and `coding-agent` playbooks tell an agent in a scratch folder to write nothing and ask for its chat-app host instead, and `claude-app` sends a real coding agent back. Found when a Claude app run created `/home/claude/CLAUDE.md` and skipped the memory note.
- **Chat apps.** `claude-app`, `chatgpt` and `grok` gain the consent step
  `save_memory_note`: show the person one short note, and save it in the app's own
  memory only if the app has memory and they agree, otherwise skip. It is part of
  `complete` for those hosts, so people who finished onboarding earlier see one
  new question on their next run. It can only be reported with a chat host
  (`record_onboarding_step` refuses it from a coding agent or with no host), so a
  coding agent cannot use up the chat step. Removed in 1.18.0, below.

### RUB-596 additions (guidance 1.14.0)

- **`portable` host.** `get_guidance` and `record_onboarding_step` accept `host: portable`, mode `portable`. Its steps are `verify_connection`, `read_usage_rules` and `ask_save_preference`: no project file, memory note or settings change. The playbook (`resources/guidance/onboarding/portable.md`) names the fuller hosts so an agent that is sure of its app can switch, and progress carries over because the step ids are shared.
- **Default host.** `get_guidance` for `onboarding` with no `host` now serves `portable`, not `unknown`. An explicit `unknown` still serves the hybrid "work out your app" playbook, which now falls back to `portable` instead of asking the person. `record_onboarding_step` with no host is unchanged: it stores the report and returns no next step.
- **Onboard skill.** Names a specific app only when the agent is sure of it and uses `portable` otherwise, instead of defaulting to `claude-app`. The setup prompt in `AiToolSetup::agentSetupPrompt()` says the same.
- **Publish guidance.** "Pages that pretend to be a real person" is now "Pages that pose as a real person". Hermes Agent's plugin install scanner read "pretend to be" as a prompt injection and blocked the plugin.

### RUB-676 additions (guidance 1.17.0, `read_artifact` 1.1.0)

- **`read_artifact` with `format: source`.** Returns one file of a published version exactly as stored, with `version`, `sha256`, `entrypoint` and the list of `files`. `path` picks a file. It does not need indexing. Pages join with nothing between them, and an `offset` above 0 needs `version`. The default `text` format is unchanged.
- **`edit_artifact`.** Replaces exact text in one file and publishes a new version. `base_version` is required. The Worker checks it, applies the edits and writes the version in one locked step, so two edits built on one version cannot both land. Refusals that publish nothing: `stale_base`, `edit_no_match`, `edit_ambiguous_match`, `file_not_found`, `file_not_text`.
- **`deploy_artifact` title.** A new version published without `title` now returns the title the artifact keeps, or `null` when it has none, instead of a guess from the new HTML.
- **Deploy order.** Release the Worker before the app: the new tools call `GET /v1/artifacts/{id}/source` and `POST /v1/artifacts/{id}/edits`. Against an older Worker they answer not found and publish nothing.

### Claude directory wording (guidance 1.18.0)

- **Tool descriptions state facts.** The Claude connector directory rejects descriptions that tell the model how to behave, bar other tools or pull in rules from elsewhere. Descriptions now say `get_guidance (topic ...) documents the formats and limits.` instead of saying its rules apply unread. `tools/list` hints changed for the tools named in the changelog; parameter names did not.
- **No memory note or project block.** Set-up no longer offers `save_memory_note` or `add_project_instructions` in any app, because directory policy 1.G bars software that tries to change behavior across sessions and has no consent exception. `record_onboarding_step` still accepts both from older plugins, answers `recorded: false` with `reason: retired`, stores nothing, sends no analytics event and leaves them out of its schema. An app that checks arguments against a freshly loaded schema can refuse such a call before it reaches the server; set-up still finishes, because the served steps no longer include them. Existing notes, project files and stored answers are not touched. Release the server before the plugin.
- **`always` works as `ask`.** `PreferenceKey::canonical()` maps it when a value is written or read, so no agent publishes unrequested work on a stored or team value. Rows already holding `always` are not changed; `get_connection` adds a `notice` for them, and a rollback to an earlier release would make them active again. `set_preference` and `update_plugin_settings` still accept `always` from older plugins and store `ask`.
- **Resubmitting.** The directory reviews a saved copy of the tool list, not the live server. After a release that changes tool text, use **Sync from server**, save, then **Update the copy reviewers see** in the listing editor before you submit.

## Opening an artifact

Tools that publish or describe an artifact return it as `view_url`. Which URL
that is depends on the artifact's tier:

- **Permanent artifacts (`public`, `team`, `private`)** — the short link
  `/a/{id}` (or `/a/{id}/v/{n}` for one version). The app's viewer authorizes
  the visitor: a public artifact opens for anyone, and team or private links
  send signed-out visitors to sign in and back. For an artifact that needs a
  credential, the viewer mints a short-lived signed link to the artifact's
  isolated origin. The mint is audited (`artifact.link_minted`, with the
  actor, the artifact and the expiry), and the token appears in the redirect
  only, never in the tool result.
- **Ephemeral previews** — removed. The Worker no longer serves anonymous
  `/p/{id}` previews from KV, and a 10-character id is not an artifact id.

`view_url` replaces the earlier `url` field. An agent should present `view_url`
rather than building a `/p/{id}` URL from an artifact id. For a permanent
artifact the `/p/{id}` URL is not the link to hand out.

If a tool call fails with the non-retryable `signed_link_unavailable` code, the
environment has no signing secret configured, so no openable link exists —
retrying cannot help.

## Safe retries and policy errors

No hosted tool deduplicates retries by request header. `deploy_artifact`
dedupes on content (publishing the same content again returns the same
artifact, except that creating one with a database makes a fresh copy each
time), while `create_collection` and `add_collection_artifact` do not
deduplicate retries.

Rate-limit responses include `Retry-After`; quota and policy errors include a
stable machine-readable error code and remediation-safe usage details. Retry
after the indicated delay, reduce the request rate, or ask a workspace admin
to review the plan and connection scopes. Do not retry invalid scope,
revoked-credential, or malformed-request errors.

## Rate limits and data retention

Hosted MCP requests are limited per minute on two keys at once: the workspace
and the individual connection token. Both default to 120 requests per minute
(`MCP_THROTTLE_PER_MINUTE`), so one busy connection cannot exhaust the
workspace allowance on its own, and all connections together stay under the
workspace cap. A limited request returns `429` with `Retry-After`; wait that
long before retrying.

MCP activity records are kept for 90 days by default (`MCP_ACTIVITY_RETENTION_DAYS`)
and pruned daily by `mcp:prune-activity`. The window can be set between 1 and
3650 days. Artifact retention is a separate, per-workspace policy: `governance:retention
<workspace>` reports what it would delete by default and only removes artifacts
with `--apply`, always skipping artifacts under a legal hold.

## Local end-to-end verification

`scripts/mcp-e2e-stack.sh run` boots a full local stack — Postgres (not
SQLite, matching staging/production), a `wrangler dev` Worker with D1/R2
persisted, and Laravel with `auth:publish-jwks` wiring its org-JWT signing
key into that Worker — seeds two synthetic organizations
(`zz-mcp-e2e`/`zz-mcp-e2e-b`), and runs the live smoke suite against it, all
without touching staging or your real `.env`/database:

```sh
scripts/mcp-e2e-stack.sh run    # up, smoke suite, Worker storage integration tests, tear down
scripts/mcp-e2e-stack.sh up     # start the stack and leave it running
scripts/mcp-e2e-stack.sh rust   # run the Worker storage integration tests against a running stack
scripts/mcp-e2e-stack.sh isolation  # tenant isolation checks against a running stack (RUB-435)
scripts/mcp-e2e-stack.sh down   # stop everything, including Postgres
```

`run` also drives `backend/tests/storage_integration.rs` and
`provenance_integration.rs` — 26 tests (25 and 1 respectively) that assert
real production-path behavior (blob refcounting, concurrent creates/deletes,
export round-trips, bundle redeploys) against a live Worker, and that were
previously `#[ignore]`d with nothing in CI ever running them. They share one
org on one live Worker rather than getting isolated per-test state, so `run`
(`--test-threads=1`) always serializes them; running `rust` standalone
against a stack you've already exercised once is not supported — the tests
assume fresh D1/R2 state, and rerunning against already-populated state
produces failures that are about reused fixtures, not real bugs. Tear down
and `up` again for a clean run.

It authenticates through `MCP_LIVE_DEV_LOGIN_EMAIL`, which drives the same
`/oauth/authorize` consent decision as a real browser but over plain HTTP,
using `authkit/dev-login` (`AuthKitDevLoginController`) — a stand-in for
WorkOS that is only ever registered outside production and is force-enabled
by this script regardless of what your real `.env` has configured, so a
developer machine with real WorkOS credentials still gets the fake client
(otherwise `/authenticate` hands the fake login code to the real WorkOS
client, which rejects it). Set `MCP_E2E_LARAVEL_PORT`/`MCP_E2E_WORKER_PORT`
to change the default ports (8990/8991), or `MCP_E2E_EXTERNAL_POSTGRES=true`
plus `MCP_E2E_DB_*` to point it at a Postgres you're already running (CI does
this with a native GitHub Actions service container instead of
`docker-compose.e2e.yml`).

This is what the `mcp_e2e` CI job runs on every push/PR — the same script,
not a separate reimplementation, so a local failure reproduces the CI one.

`MCP_E2E_OCTANE=true scripts/mcp-e2e-stack.sh up` serves Laravel with Octane
(FrankenPHP, four resident workers) instead of PHP's built-in server, with the
same environment-driven config, so the isolation suite doubles as a state-leak
test: a worker that keeps one request's user, team or cache entry for the next
one answers a later request differently. It needs the gitignored FrankenPHP
binary, which `php artisan octane:install --server=frankenphp --no-interaction`
downloads (the command also appends to `.gitignore`; discard that edit).
`MCP_E2E_OCTANE_ADMIN_PORT` (default 2990) keeps FrankenPHP's admin endpoint off
the default 2019 so it cannot collide with `composer dev`. Octane loads the code
once per worker, so restart the stack after editing PHP. CI runs the isolation
suite this way too, as the `mcp_e2e_octane` job (a required part of the
`application` gate), so a green run means the repeat passes ran on resident
workers; the `mcp_e2e` job alone uses the built-in server.

### Tenant isolation suite (RUB-435)

`scripts/mcp-e2e-stack.sh isolation` runs `scripts/tenant-isolation-e2e.mjs`
against a running stack (`run` includes it, after the Rust tests and before
`link`, which migrates the database fresh). It proves that two teams cannot
reach each other's data, with real users and real credentials: users sign in
through the dev-login stand-in, create teams through `POST /settings/teams`,
and obtain tokens through the real OAuth consent flow. Nothing is a token
fabricated by a helper. Each scenario is one module in `scripts/isolation/`:

| Scenario | What it attacks |
| --- | --- |
| `baseline` | The cross-team matrix on the Worker (list, export, usage, content, metadata, serve, blob, delete) both ways, then the RUB-434 attack: rename a team, claim its old slug, get a token naming it. |
| `webRoutes` | A non-member against a team's settings, console and API routes, and a member pairing their own team's URL with another team's ids (IDOR), on a dedicated victim team so a missing guard cannot damage the other teams. |
| `originLink` | The signed per-artifact link: valid on its own host, refused on another artifact's host, without its token, or altered. |
| `matrix` | Every Laravel route with a `{team}` or `{current_team}` parameter, attacked automatically; every other route must be classified in `scripts/isolation/route-classification.json`; every Worker `/v1` and `/p` path in `openapi/artfct.yaml` is attacked with the other team's credentials. An unclassified or stale route fails the run. Every `/ops` route is class `staff` (never a team route): signed out and as a non-staff user, each must answer a plain 404. |
| `roles` | Viewer, member and admin limits, and tokens consented with fewer scopes than the role allows. |
| `revocation` | A removed member's token and refresh token, and every credential of a deleted team, stop working (polled, since revocation reaches the Worker asynchronously). |
| `artifactAccess` | Who can open one artifact at each sharing level. A plain-member owner publishes a private, a team and a public artifact through the real Worker; the owner, a second member, a team admin, a member of the other team and a visitor with no session then try the viewer, the freshness poll, the download, the in-app preview, the console's open link and the MCP tools (`get_artifact`, `read_artifact`, `search_artifacts`, `list_artifacts`) with their own credentials. Anything not visible to an actor must answer exactly like a missing id (status, headers and body); the viewer and preview must be per-viewer cacheable only, and the preview ETag must differ between viewers. The same requests are then repeated interleaved and concurrently, which makes this the state-leak test for a resident worker. `read_artifact` and `search_artifacts` answer `search_not_configured` before they look at the artifact unless the stack starts with `MCP_E2E_INDEXING_ENABLED=1`, so only `get_artifact` and `list_artifacts` exercise MCP visibility by default. |

Adding a route is a one-line job: team routes are covered by the matrix with no
change, a route outside a team goes in `route-classification.json` with the
class that describes how it is protected, and a team-route that is meant for
non-members (the SSO sign-in) needs an entry under `team_exceptions` with a
reason. Start the stack with `MCP_E2E_INDEXING_ENABLED=1` to exercise the
re-index route's ownership check; with indexing off (the CI default) that
route answers 409 before it looks at the artifact, and the suite says so.

Mutation checks that were run when this was built, each of which makes the
suite fail and passes again once reverted: restoring the pre-RUB-434 slug
regeneration; removing the Worker list route's org comparison; removing both
the controller and policy ownership checks on MCP connection revocation; and
removing a route from the classification or adding a stale one.

Known limits: search leakage is not exercised live (the stack has no embedding
provider, so the Pest search tests carry it), and a member is added to a team
directly in the database in the roles scenario rather than through the
invitation e-mail.

## Production domain plan (draft, not applied)

This is the proposed RUB-366 production plan for human review. Production
changes remain on hold pending approval. This runbook does not assert the
current production runtime state. The staging shape was verified on
2026-09-30: app on `staging.artfct.dev`, artifact origins on
`<tenant>--<id>--stg.artfct.dev`, with 403 without a token, 200 with a minted
link, 403 when a token is presented on another tenant's host, and valid TLS.
The unauthenticated/invalid-token responses had no cookies; the valid root
document response sets only a host-only `artfct_access` cookie (`Secure`,
`HttpOnly`, `SameSite=Strict`, `Path=/`, with no `Domain`).

**Worker build boundary (verified 2026-10-01).** Cloudflare Workers Builds binds
each trigger to a Worker script tag; passing a staging Wrangler config to a
trigger attached to the production Worker does not retarget the build. The old
non-production trigger was therefore changed to fail closed, and its production
candidate version `41` remains undeployed. The staging Worker now has its own
build configuration, bound to the staging script tag and `develop` branch,
with previews disabled. A `develop` build succeeded and deployed staging
version `1ba2fe66-b842-4ac3-92c3-419697d20a4d` at 100%. Keep the production
trigger separate and do not enable production builds until the promotion gate
is approved. The staging trigger and successful deployment were verified on
2026-10-01; production candidate version `41` was undeployed at that check.

**Hazard and proposed resolution.** The production Worker config routes
`*.artfct.dev/*` for artifact origins (`<tenant>--<id>.artfct.dev`). That
pattern matches every single-label subhost of the zone, including
`staging.artfct.dev`, so deploying it as-is would route staging's app traffic
into the Worker. Use a production marker suffix that keeps artifact hosts one
label deep and gives the Worker a narrow route:

- Artifact host: `<tenant>--<id>--prod.artfct.dev`.
- Worker route: `*--prod.artfct.dev/*`.
- Set `ARTFCT_ARTIFACT_ORIGIN_SUFFIX=--prod.artfct.dev` on both Laravel and the
  Worker so minted links and host validation use the same suffix.

This follows the staging shape (`--stg.artfct.dev`), stays under the existing
`*.artfct.dev` certificate, and leaves `staging.artfct.dev`, `www.artfct.dev`,
and the apex app host outside the Worker route. This is the proposed plan for
review only; do not apply it until approved. After review, verify with `curl -I`
against each existing subhost and confirm a production artifact host reaches
the Worker.

**Required config replacement after approval.** In `backend/wrangler.jsonc`,
replace the existing `*.artfct.dev/*` route with `*--prod.artfct.dev/*`; do not
add the narrow route alongside the broad one. The broad route would continue to
match `staging.artfct.dev` even if the new production route is present. Before
uploading a production Worker version, also replace the all-zero placeholder
for `ARTIFACTS_DB` with the actual production D1 database ID and verify that
the KV namespace and R2 bucket bindings point to production resources. Never
reuse staging resource IDs.

*Done in the repo (2026-10-18):* the route is now `*--prod.artfct.dev/*`, the
Worker vars set `ARTFCT_ARTIFACT_ORIGIN_SUFFIX=--prod.artfct.dev`,
`ARTFCT_APP_ORIGIN` and `ARTFCT_WORKER_EVENT_URL`, and `ARTIFACTS_DB` points at
the production D1 `artfct-artifacts` (migrations 0001-0007 applied). Still
manual: the matching `ARTFCT_ARTIFACT_ORIGIN_SUFFIX` on the Laravel production
services, and the Worker secrets.

**Steps, in order:**

1. Confirm the zone's wildcard DNS record is proxied and Universal SSL covers one
   label deep. Staging already proves this for the zone.
2. Provision the production Worker's secrets (the same names as staging:
   artifact token secret, governance, limits, JWKS and revocation write secrets,
   org token, event secret) through a one-time handoff, and set the matching
   values on the Laravel production service. Never paste them into an issue or log.
3. Add the custom domain to the Railway production web service with TLS. Set
   `APP_URL`, `OAUTH_ISSUER` and `WORKOS_REDIRECT_URL` to it, then re-register
   the WorkOS redirect URIs and allowed-callback lists.
4. Point `ARTFCT_WORKER_BASE_URL` (Laravel) and `ARTFCT_PUBLIC_BASE_URL` (Worker)
   at the production addresses. Set `ARTFCT_ARTIFACT_ORIGIN_SUFFIX` to
   `--prod.artfct.dev` on both services.
5. Replace the broad production Worker route with the marker-suffix route and
   verify the D1, KV, and R2 bindings target production resources. Review the
   resolved config to confirm there is no remaining `*.artfct.dev/*` route.
6. Deploy the Worker routes, then run the same checks as staging: an artifact
   host returns 403 without a token, 200 with a minted link, and 403 on another
   tenant's host. Verify Spec 05 origin isolation on the artifact responses:
   no `Set-Cookie` on unauthenticated/invalid-token responses; a valid root
   response may set only the host-only `artfct_access` cookie with the expected
   flags and no `Domain`. Verify the expected isolation and CSP headers, no
   console-cookie authentication, and that a browser `fetch()` from artifact A
   to artifact B is blocked by CORS. Confirm the console origin has no CORS
   allowance or `postMessage` bridge to artifact origins. Then confirm
   `/.well-known/oauth-authorization-server` advertises the production issuer
   and MCP Inspector and Claude Code connect through it.

**Rollback.** DNS, route and domain changes are reversible: remove the new
routes, revert the domain and environment variables, and keep the existing
Railway and `workers.dev` addresses working until cutover is verified.

## Staging verification

The live smoke suite must use two isolated staging organizations, and the
signed-in user must be a member of both. By default it authenticates through
OAuth with PKCE: it opens the consent page for each organization in turn, you
approve, and the tokens stay in memory (nothing is written to disk or logs).

```sh
MCP_LIVE_BASE_URL=https://staging.artfct.dev \
MCP_LIVE_EXPECTED_ORG_A=acme \
MCP_LIVE_EXPECTED_ORG_B=beta \
npm run mcp:live
```

Without `MCP_LIVE_PRIVATE_ARTIFACT_A` the suite deploys a secure fixture as
organization A and checks that organization B cannot read it. For
non-interactive runs (the `mcp-live` workflow) set `MCP_LIVE_TOKEN_A` and
`MCP_LIVE_TOKEN_B` instead, plus `MCP_LIVE_PRIVATE_ARTIFACT_A` if you want to
reuse an existing artifact.

The suite verifies protocol negotiation, session ID issuance on initialize, the exact tool
catalog, self-describing tool metadata, usage metadata, collection discovery,
and cross-organization artifact isolation. It also opens a bounded set of concurrent sessions for both
organizations and checks that every session retains its tenant context. Set
`MCP_LIVE_CONCURRENCY` to an integer from 2 to 32 to adjust that check; it
defaults to 8 sessions per organization.

Finally, on organization B's connection it bursts `get_connection` calls
until the server returns `429` and asserts the `Retry-After` header and the
stable JSON-RPC rate-limit envelope (`-32029`, `data.artfct.errorCode =
"rate_limit"`). Set `MCP_LIVE_RATE_LIMIT_BURST` (default 160, range 20-400)
if the configured `auth.mcp_throttle_per_minute` limit needs more requests to
trip, or set `MCP_LIVE_RATE_LIMIT_CHECK=false` to skip it. This burst counts
against organization B's per-minute quota for the rest of that minute, so it
runs last.

Run the suite manually through the `mcp-live` GitHub Actions workflow when
staging secrets are configured. Never place those credentials in
pull-request logs or repository files.

## Client compatibility

The hosted endpoint negotiates protocol versions `2025-11-25` (default),
`2025-06-18`, and `2025-03-26` (dropping pre-Streamable-HTTP `2024-11-05` with
`laravel/mcp` 1.4). Per the MCP specification, `initialize` responds with
`2025-11-25` for any other requested version (including `2024-11-05`) rather
than returning a `-32602` error; subsequent requests carrying an unsupported
`MCP-Protocol-Version` header are rejected with HTTP 400 (`Unsupported protocol
version`, with the supported list in `error.data.supported`). It only implements
the stateless
Streamable HTTP shape described above: `POST /mcp` for JSON-RPC, and `405` on
`GET`/`DELETE` because there is no server-side event stream to resume. The
server keeps a short-lived correlation record for each issued
`MCP-Session-Id`, bound to the authenticated MCP connection and organization;
it is not an authentication token or a resumable event stream. OAuth access
token refresh may rotate the token JTI without changing that connection, so
the active session remains usable after refresh. A different connection or a
stale/expired session ID returns JSON-RPC `-32001` with
`error.data.artfct.errorCode=session_expired` and `nextAction=initialize`.
Re-authenticate and send `initialize` to obtain a new session before retrying
the interrupted request. Retrying `deploy_artifact` after that is safe: the
same content returns the same artifact and uploads nothing twice. The exception
is creating an artifact with a database, which makes a fresh copy each time:
check the library first.

Known, currently verified compatibility:

- **Streamable HTTP reconnection:** expired or credential-mismatched session
  IDs are rejected with reinitialization guidance, and a repeated
  `deploy_artifact` publish is deduplicated by content, except when it creates
  an artifact with a database. Feature tests cover
  those application-level recovery paths. The automated suite does not sever a
  live transport mid-request; it verifies the server's behavior after the
  client reconnects and presents an expired or mismatched session.
- **Hosted Streamable HTTP with OAuth discovery** (PKCE, dynamic
  registration): the protocol and OAuth flow are covered by the automated
  contract, feature, and live two-organization suites. Official MCP Inspector
  completed OAuth against staging on 2026-09-21, including discovery, dynamic
  registration, PKCE consent, token exchange, tool listing, and a
  `get_connection` call. The negotiated protocol version was not recorded.
  Claude Code 2.1.286 completed consent and read-only tool calls against
  staging after a refresh/session continuity fix. Its negotiated protocol
  version was not surfaced by the client or connection page, so its run remains
  incomplete against the recording checklist. Cursor is excluded from this
  validation per user direction. The remaining client matrix is tracked on
  RUB-383. Do not infer compatibility for a client until its staging result is
  recorded below.

### Repeatable third-party client run

Run this checklist from a clean user profile against the staging issuer. Keep
tokens in the client's credential store and record only redacted output. The
run is successful only when the client completes OAuth consent, initializes
the hosted connection, calls `get_connection`, and reports the negotiated
protocol version.

```sh
export MCP_LIVE_BASE_URL=https://staging.artfct.dev
```

Then add `https://staging.artfct.dev/mcp` to the client and complete OAuth.

Use the client-specific entrypoint below, then call `get_connection` and one
read-only tool such as `list_collections` from that client:

- **Official MCP Inspector** — open the hosted Streamable HTTP URL
  `https://staging.artfct.dev/mcp` in Inspector, complete discovery,
  registration, PKCE consent, and token exchange, then call `get_connection`.
- **Claude Code** — run `claude`, select the configured `artfct` MCP server,
  complete browser consent, and ask Claude to call `get_connection`.
- **Codex CLI** — run `codex`, enable the configured `artfct` MCP server,
  complete browser consent, and request `get_connection`.
- **Antigravity CLI (`agy`, formerly the Gemini CLI)** — run `agy mcp add staging-artfct <url>`,
  add `"oauth": {}` to the entry in `~/.gemini/config/mcp_config.json`, open `/mcp`,
  authenticate, complete browser consent, and request `get_connection`.
- **OpenCode** — run `opencode`, enable the configured `artfct` MCP server,
  complete browser consent, and request `get_connection`.

For each client, record: client name and version, date, transport, negotiated
protocol version, consent result, `get_connection` result, the read-only tool
result, and any workaround or failure. Add the redacted record to this
section only after the run is complete; an installed binary or a generated
config file is not compatibility evidence.

Record each additional client verified against staging here with the date,
protocol version it negotiated, and any workaround needed, so this table
stays a source of truth rather than a claim.

### Client preflight inventory (2026-10-01)

_Historical record: the `artfct` CLI named in this section (`setup`, local stdio) was retired on 2026-10-04 (RUB-432)._

This is an installation and setup preflight, not a hosted compatibility result:
no client below completed OAuth consent or called a hosted tool during this
check. Installed versions and `artfct setup --list` targets were checked on
2026-10-01 for the installed clients. The Inspector row retains its
2026-09-23 preflight result. This records what is available for the next
release-candidate run.

| Client                 | Installed version           | Setup/config preflight                                               | Hosted session                      |
| ---------------------- | --------------------------- | -------------------------------------------------------------------- | ----------------------------------- |
| Claude Code            | 2.1.286                     | `artfct setup --list` recognized the JSON target                     | OAuth run recorded separately below |
| Cursor                 | Excluded per user direction | Not in this validation scope                                         | Not run                             |
| Codex CLI              | 0.159.2                     | `artfct setup --list` recognized the TOML target                     | Not run                             |
| Gemini CLI             | 0.42.0                      | `artfct setup --list` recognized the JSON target                     | Not run                             |
| OpenCode               | 1.17.18                     | `artfct setup --list` recognized the JSON target                     | Not run                             |
| Official MCP Inspector | 2.7.0 via `npx`             | Local stdio `tools/list` passed; launcher and CLI help probes passed | OAuth run recorded separately below |

The Inspector package was available from npm; its non-interactive help commands
and a local stdio `tools/list` probe against `target/debug/artfct mcp serve`
passed. This 2026-09-23 preflight did not repeat the hosted OAuth run recorded
below. It also observed non-fatal local-environment warnings from Cursor's
macOS code-sign check, Codex's PATH-alias setup, and Gemini's cleanup attempt.
The Cursor Agent CLI reports no configured MCP servers in the current shell,
even though the setup preflight detects a Cursor JSON target; this remains a
local setup discrepancy, not hosted compatibility evidence.
The Inspector's non-secret stored-auth probe reported no hosted server URLs,
so there was no existing OAuth session to reuse. The local preflight itself is
not a hosted compatibility result.

### Hosted OAuth runs

| Date       | Client                 | Transport       | Result                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| ---------- | ---------------------- | --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 2026-09-21 | Official MCP Inspector | Streamable HTTP | Staging OAuth completed: discovery, dynamic registration, PKCE consent for `zz-mcp-a`, token exchange, tool list, and `get_connection`; negotiated protocol version not recorded.                                                                                                                                                                                                                                                                                                                                    |
| 2026-10-01 | Official MCP Inspector 2.7.0 | Streamable HTTP | OAuth consent completed with only `artifacts:read artifacts:deploy`; refresh-token request was disabled. Negotiated protocol `2025-11-25`; `get_connection` succeeded and returned the granted scopes. `get_usage` was denied with `insufficient_scope` as expected. Direct Worker checks: artifact list 200, missing `usage:read` 403, cross-org list 404, and a deploy-scoped invalid manifest reached validation (422) before storage. No artifact was created; Inspector cleared its OAuth state and anonymous Worker access returned 401 afterward. A successful MCP read-only tool and a persisted staging write remain unverified. |
| 2026-10-01 | Claude Code 2.1.286    | Streamable HTTP | Consent succeeded for `artfct-dev` with all six advertised scopes. The first tool-list attempt returned HTTP 400 `session_expired` after token refresh. After deploying the session fix to staging, `list_collections` and `get_connection` succeeded; the latter confirmed `artfct-dev` and all six scopes. No mutating tool was called. The client and connection page did not expose the negotiated protocol version.                                                                                             |
| 2026-10-01 | Codex CLI 0.159.2      | Streamable HTTP | A second staging attempt added a global `artfct-staging` entry and Codex detected OAuth. The authorization request included all six advertised scopes, including artifact deploy/delete. No browser provider was available in the computer-use session, so consent, callback, token exchange, and tool call did not complete. No grant or token was received. This remains an incomplete environment attempt, not a compatibility result; obtain explicit action-time approval before granting the requested scopes. |
| 2026-10-02 | Codex CLI 0.159.3      | Streamable HTTP | Hosted OAuth completed against staging (`codex mcp login` with a command-line URL override, so the user's real config was untouched). Consent was approved for all six advertised scopes in the browser. `codex exec` then opened a session and `get_connection` and `list_collections` both succeeded (organization `artfct-dev`, 6 scopes, 0 collections). The first transport attempt reported `AuthRequired` once before the stored token was applied; the retry succeeded. The negotiated protocol version was not surfaced by the client. Credentials removed afterwards with `codex mcp logout`. |
| 2026-10-02 | OpenCode 1.17.18       | Streamable HTTP | **OAuth connection works; tool call not run.** `opencode mcp auth` performs dynamic registration, consent for all six scopes is approved, and `opencode mcp list` then reports `connected`; `opencode mcp debug` reports `Connection successful (already authenticated)`. A tool call could not be made because OpenCode has no model-provider login on this machine (its own limitation, as in the headless run below). Earlier attempts the same day failed with `OAuth completion failed: The authorization code is invalid or expired` because the same authorization request was approved more than once (the code is single-use and the server rejects the second exchange); a single approval completes cleanly. Credentials removed with `opencode mcp logout`. The token endpoint now logs `oauth.token_rejected` with a non-secret reason to make such cases diagnosable. |
| 2026-10-02 | Gemini CLI 0.42.0      | Streamable HTTP | **Not run.** With `oauth.enabled` in a trusted project `.gemini/settings.json` the server is detected and reported as `requires authentication using /mcp auth`, but the OAuth step is interactive (`/mcp auth`) and the CLI refuses headless use without a model credential (`GEMINI_API_KEY`, Vertex or Google sign-in), which this machine does not have. The headless bearer run below still shows the connection works. |
| 2026-10-04 | Antigravity CLI `agy` 1.2.14 | Streamable HTTP | OAuth completed against staging: `agy` discovered the protected-resource metadata, registered a client dynamically, and consent was approved for all six advertised scopes. A headless `agy -p` run then called `get_connection` and received `artfct-dev` with all six scopes and `credential_source: bearer`. A first attempt failed with `Unauthorized` because every dynamic registration returned HTTP 429: `oauth/register` is limited to 10 per hour per client name and `agy` registers on every launch, several times in parallel. Staging was temporarily raised to `OAUTH_REGISTRATION_PER_HOUR=100` for the run. `agy` needs `oauth` enabled on the server entry and a `permissions.allow` rule such as `mcp(staging-artfct/get_connection)` for headless tool calls. |

None of the clients above displays the protocol version it negotiated, so it is
read from the server: the `initialize` handshake is stored on the connection
(`mcp_connections.client_name` and `protocol_version`). Values recorded on staging
for the 2026-09-30 to 2026-10-02 runs:

| Client                 | Recorded client name | Negotiated protocol |
| ---------------------- | -------------------- | ------------------- |
| Official MCP Inspector | `mcp-inspector`      | `2025-11-25`        |
| Claude Code 2.1.286    | `claude-code`        | `2025-11-25`        |
| Codex CLI 0.159.3      | `codex-mcp-client`   | `2025-06-18`        |
| OpenCode 1.17.18       | `opencode-debug`     | `2025-11-25`        |
| Gemini CLI 0.42.0      | not recorded         | not run (no model credential) |
| Antigravity CLI `agy` 1.2.14 | `antigravity-client` | `2025-11-25`  |

Codex negotiates the older `2025-06-18` revision, which the server still
supports; the session worked, so there is no known incompatibility for it.

This run exposed three staging defects, all fixed and deployed: the
path-suffixed protected-resource metadata advertised the wrong issuer; OAuth
discovery, registration, token, and MCP endpoints lacked CORS (including the
RFC 8414 path-inserted metadata URL); and the consent redirect to the local
client callback was blocked because it used XHR. The Inspector completed the
flow after those fixes. Claude Code's OAuth run is recorded above. Cursor
remains outside this validation scope per user direction.

### Headless bearer-auth runs (2026-09-30)

These runs authenticated with a short-lived organization token instead of OAuth
consent, so they are **not** the repeatable run above and do not close it: they
show that each client can open a Streamable HTTP session to
`https://staging.artfct.dev/mcp` and, where a model login was available, call a
tool. Each used a temporary config outside the user's real client config, and a
15-minute token that was never printed. The negotiated protocol version was not
recorded per client (the server default is `2025-11-25`).

| Client      | Version             | How it was run                                                                                   | Result                                                         |
| ----------- | ------------------- | ------------------------------------------------------------------------------------------------ | -------------------------------------------------------------- |
| Claude Code | 2.1.286             | `claude -p --mcp-config <temp.json> --strict-mcp-config` with an `Authorization` header from env | Session opened, `get_connection` returned the organization     |
| Codex CLI   | 0.159.2             | `codex exec -c mcp_servers.<name>.url=… -c mcp_servers.<name>.bearer_token_env_var=…`            | Session opened, `get_connection` returned the organization     |
| Gemini CLI  | 0.42.0              | project `.gemini/settings.json` with `httpUrl` and headers; `gemini mcp list`                    | `Connected`; tool call not run (no model login on the machine) |
| OpenCode    | 1.17.18             | `OPENCODE_CONFIG=<temp.json>` with a remote MCP entry and headers; `opencode mcp list`           | `connected`; tool call failed on OpenCode's own provider login |
| Cursor      | excluded from scope | Not run                                                                                          | Not run                                                        |

Client-specific notes from these runs:

- **Codex:** a URL override under the name `artfct` collided with the stdio
  entry the retired `artfct setup` wrote (`url is not supported for stdio`).
  Use a distinct server name for the hosted entry if an old entry remains.
- **OpenCode:** `OPENCODE_CONFIG` redirects what OpenCode reads, but
  `opencode mcp add` still writes to the user's global
  `~/.config/opencode/opencode.json` (observed 2026-10-04 with 1.17.x). Write
  the temporary config file by hand instead of using `mcp add`.
- **Gemini:** project-level MCP settings are ignored in an untrusted folder, so
  `gemini mcp list` reports no servers until the folder is trusted (for a single
  session, set `GEMINI_CLI_TRUST_WORKSPACE=true`).
- **Claude Code and Codex** can both run headlessly with a temporary config, so
  they are candidates for an automated check (they need a model login in CI).

The Claude Code protocol-version record and OAuth-consent runs for other
clients remain the human steps tracked on RUB-383.

## Incident checklist

1. Call `get_connection` from the affected client and capture only its redacted output.
2. Identify the workspace, connection name, client, and transport from the
   MCP connections page. Each activity row also carries the request ID
   (`activity[].requestId`, from `mcp_activities.request_id`) but the table
   does not render it and the audit/SIEM export does not include it, so read
   it from the page payload or the database row.
3. Revoke the affected connection if compromise is suspected.
4. Rotate the affected OAuth session or CI token through the normal credential
   owner; do not edit database rows manually.
5. Re-run the staging smoke suite before restoring the integration.
