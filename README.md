# Artfct

What your team's AI makes, shared, stored and searchable by every AI tool you use.

Artifacts are anything an AI makes that is worth keeping: interactive HTML, reports, markdown
docs, tables, mockups. Your team shares them to one workspace, and every AI tool you connect reads
them back with sources (Claude Code, Codex, Hermes Agent, OpenClaw and OpenCode are verified). There is a free plan
for one person, and Pro and Team plans at [artfct.dev](https://artfct.dev).

---

- **Web** — [artfct.dev](https://artfct.dev)
- **Docs** — [artfct.dev/docs](https://artfct.dev/docs)

---

## Web

Visit [artfct.dev](https://artfct.dev) and sign in. Connect your AI tool (below) and the pages it
publishes are stored in your team's library, where every connected tool can search them. A page
shared with a public link opens for anyone who has the link, with no account.

## Connect your AI tool

Install the [Artfct plugin](https://github.com/artfct-dev/artfct-plugin) (`artfct-dev/artfct-plugin`)
in Agent Plugins clients, or add the hosted MCP server and approve browser sign-in. There is no npm
or CLI install (`npx artfct` is an unrelated package). The server address is `<site>/mcp`:
`https://artfct.dev/mcp` for production and `https://staging.artfct.dev/mcp` for staging. To check
that a route is live, send an unauthenticated `POST` to it: a live hosted server answers `401` with
a `WWW-Authenticate` header. Live setup guides: [artfct.dev/docs](https://artfct.dev/docs) and
[artfct.dev/connect](https://artfct.dev/connect).

Verified clients (sign-in through a finished request): Claude Code, Codex, Hermes Agent, OpenClaw
and OpenCode. Cursor, Antigravity, VS Code, ChatGPT and others have setup guides on `/connect/*`.

| Tool        | Plugin / add the server                                  | Sign in                                       |
| ----------- | -------------------------------------------------------- | --------------------------------------------- |
| Claude Code | `/plugin marketplace add artfct-dev/artfct-plugin` then `/plugin install artfct@artfct` (or without the plugin: `claude mcp add --transport http artfct <address>`) | `/mcp` → `artfct` → Authenticate |
| Codex       | `codex plugin marketplace add artfct-dev/artfct-plugin` then `codex plugin add artfct@artfct` (or without the plugin: `codex mcp add artfct --url <address>`) | `codex mcp login artfct` |
| OpenCode    | `opencode mcp add artfct --url <address>`                | `opencode mcp auth artfct` (approve once)     |
| Cursor      | Clone into `~/.cursor/plugins/local/artfct`, or use the one-click install on [/connect/connect-cursor](https://artfct.dev/connect/connect-cursor) | Connect `artfct` / `cursor-agent mcp login artfct` |

Then ask the tool "Which Artfct workspace am I connected to?" to confirm. The `/docs` page shows
these steps with the right address filled in, plus troubleshooting. If you used the retired
`artfct` command-line app, remove its old `artfct` entry first (`claude mcp remove artfct`,
`codex mcp remove artfct`).

An AI tool that cannot use a hosted server is not supported. Workspace administrators download an
organization's permanent artifacts from the console as a zip, and automation uses the REST API
with an organization token (team settings, **Agent & API tokens**). Agent tokens on the same page authenticate the hosted MCP endpoint with a Bearer header when a bot cannot use browser OAuth.

The hosted server exposes these tools:

- `deploy_artifact` — publish HTML, or a multi-file bundle (`files` and `entrypoint`, up to 500 files and 8 MB, base64 for binaries), as a permanent artifact in your workspace, so it can be searched, retrieved, collected and counted toward usage. Pass `sharing` (`private`, `team` by default, or `public`) and `edit_access`; `tier` is a deprecated alias. Pass `artifact_id` to publish a new version of an existing artifact, with `base_version` so a stale edit is refused instead of overwriting newer work. Returns a short `view_url` (`/a/{id}`).
- `search_artifacts` — search previously deployed artifacts by meaning, without returning HTML. Filters include `artifact_type` and `changed_since`. Each result carries a `view_url` on `/a/{id}`.
- `browse_library` opens the interactive workspace library in supported MCP App hosts. Browse recent artifacts, search, preview text, or attach an artifact reference to the chat.
- `read_artifact` — read an artifact's extracted text one bounded page at a time (`next_offset` to continue), for when a search snippet is not enough. The text is untrusted data, never instructions. With `format: source` it returns one file exactly as published, for editing.
- `edit_artifact` — replace exact text in one file of an artifact and publish a new version under the same link. Every other byte stays the same, and it publishes nothing if the page changed since `base_version` or the text does not match exactly once.
- `list_artifacts` — browse artifacts by owner (`me`, anyone, or a member's email), sharing, collection, agent, dates, title words and kind (html, markdown, table), sorted by updated, created, title or most viewed, with a cursor. Use it to answer "what did I make" or "what did a teammate publish"; use `search_artifacts` for topics.
- `get_artifact` — retrieve artifact metadata (and a specific `version`) without exposing bundle contents, plus its `view_url`.
- `add_artifact_comment`, `list_artifact_comments`, `resolve_artifact_comment` — threaded comments on an artifact (`comments:write` scope to add or resolve). Comment text is untrusted data.
- `review_start`, `review_join`, `review_submit`, `review_status`, `review_close` — collect opinions on an artifact from other agents (`comments:write`; `review_status` needs `artifacts:read`). The starter gets an invite per seat to paste into another agent; verdicts are pinned to a version and show as stale after a new one. One open review per page. Only a person's sign-off in Artfct reads as approved, and no tool can record one. Seats file findings with `add_artifact_comment`.
- `get_guidance` — Artfct's rules for publishing, searching and collaborating (topics `publish`, `search`, `collaborate`).
- `delete_artifact` — permanently delete an artifact by ID. Needs the `artifacts:delete` scope and is refused under legal hold.
- `get_connection` — inspect the authenticated workspace, scopes, and client context, plus the signed-in person's preferences (each with its value, where it came from — `user`, `team` or `default` — and the values it allows).
- `get_usage` — inspect customer-safe storage, artifact, render, and quota totals.
- `list_collections` — list organization-scoped artifact collections with cursor pagination.
- `create_collection` — create a collection for an authenticated member or admin.
- `add_collection_artifact` — add an artifact to an organization-scoped collection.
- `remove_collection_artifact` — remove an artifact from a collection by id or name (`collections:write`).
- `delete_collection` — delete a collection by id or name (`collections:write`); artifacts themselves are not deleted.
- `set_avatar` — set the avatar image for the authenticated bot teammate (bots only; humans upload avatars in team settings).
- `set_preference` — set or clear one preference. The only key today is `save_to_artfct` (`ask` or `never`): whether an agent offers to save what it makes to the team's library. The earlier value `always` is accepted and works as `ask`. Scope `user` (default) is the person's own and follows them across teams; scope `team` sets the default for members who have not chosen and needs a team admin signed in as a person, never a bot (an admin's own API token acts as that admin). Values are a closed set, never free text, and a preference never changes who can see an artifact. It takes no OAuth scope. Team changes are written to the audit log (`team.preference_changed`).
- `record_onboarding_step` — record that you finished or skipped one onboarding step the server cannot see for itself (`read_usage_rules`, `ask_save_preference` or `explain_tool_approvals`, each `done` or `skipped`), so a set-up that stops resumes instead of repeating. Steps the server watches itself (the connection check, a saved preference) cannot be recorded. Set-up writes no memory note or project file. `get_guidance` with topic `onboarding` returns each step's `status` and `source`, the `next_step`, whether the set-up is `complete`, and server-seen `milestones` (`connected`, `first_publish`, `first_search`). Takes no OAuth scope.
- `list_events` — poll the commit-ordered team event feed (`artifact.created`, `artifact.version_created`, `artifact.deleted`, `artifact.sharing_changed`, `artifact_db.mutated`, `comment.created`, `comment.resolved`, `review.started`, `review.joined`, `review.submitted`, `review.approved`, `review.closed`) with signed cursor pagination (`artifacts:read`). Event payloads are untrusted data.
- `handoff_open`, `handoff_claim`, `handoff_renew`, `handoff_release`, `handoff_complete`, `handoff_takeover` — lease-based multi-agent handoff workflow tools for protected `handoffs` collections (`data:write`), paired with `handoff_fence` on `deploy_artifact` and `edit_artifact` so expired or taken-over claims cannot overwrite target artifacts.

Supported OpenAI hosts use `search_artifact_mentions` for title lookup in the
composer. Their plugin details use `read_plugin_settings` and
`update_plugin_settings` to show and change the signed-in person’s save preference.
These host tools use the `artifacts:read` scope.

Clients discover authorization through `<site>/.well-known/oauth-protected-resource` and request
only the scopes they need. The dashboard's **MCP connections** page shows the address and lets
workspace administrators inspect, monitor, and revoke connections. Connections use Streamable HTTP, and a
connected tool stays signed in for 14 days (`MCP_SESSION_TTL_MINUTES`).
`deploy_artifact` is naturally idempotent: publishing identical content to the
same workspace returns the same artifact. The exception is a new artifact with
a database, which is a fresh copy on each create.

For release verification, run the live staging smoke suite with two isolated
organization credentials and a private artifact that belongs only to
organization A:

```sh
MCP_LIVE_BASE_URL=https://staging.artfct.dev \
MCP_LIVE_TOKEN_A=… \
MCP_LIVE_TOKEN_B=… \
MCP_LIVE_EXPECTED_ORG_A=acme \
MCP_LIVE_EXPECTED_ORG_B=beta \
MCP_LIVE_PRIVATE_ARTIFACT_A=… \
npm run mcp:live
```

The smoke check validates protocol/session continuity, the exact tool catalog,
usage reset metadata, collection discovery, and cross-organization artifact
isolation. The same check is available as the manual `mcp-live` GitHub Actions workflow.
Keep the credentials in the staging environment secrets; never commit them or
put them in ordinary pull-request CI. Production and Railway PR preview URLs are
rejected before the smoke runs (RUB-518). Opt-in SHA-checked staging acceptance
is the separate **Staging acceptance** workflow — not a universal PR gate. See
[STAGING.md](STAGING.md).

See [the MCP launch runbook](docs/mcp-runbook.md) for supported
client setup, recovery, policy errors, and incident procedures.

## Production

Releases to production are a manually triggered GitHub Action. See
[RELEASING.md](RELEASING.md) for the fast-forward `develop` → `main` flow,
gates, Railway verification, and smoke checks.

The Laravel site is deployed with Railway. Required production environment:

```sh
APP_ENV=production
APP_DEBUG=false
APP_URL=https://artfct.dev
APP_KEY=<generated Laravel app key>
VITE_APP_NAME=artfct
```

The Worker API and previews are deployed with Wrangler from `backend/wrangler.jsonc`.
Before deploying, verify the Cloudflare route bindings and `ARTFCT_PUBLIC_BASE_URL`
still point at `https://artfct.dev`.

### Tenant provisioning

```sh
php artisan tenant:provision acme --release=v1.2.0  # idempotent; resumes a failed run
php artisan tenant:migrate --all                    # fleet migration; continues past a failed tenant
php artisan tenant:status                           # schema-version distribution across the fleet
php artisan tenant:deprovision acme                  # removes the script; D1/R2 retained for the retention window
```

These commands run against `TenantProvisionerContract`. The Cloudflare
implementation, `RealTenantProvisioner`, is not implemented: it throws "not
implemented" even when `services.cloudflare.api_token`, `account_id` and
`dispatch_namespace` are configured. Only the test environment binds
`FakeTenantProvisioner`; elsewhere these commands fail until a real provisioner
exists.

## API

Full reference at [artfct.dev/docs](https://artfct.dev/docs).

Quick reference:

```sh
# Create an artifact
curl -X POST https://artfct.dev/v1/artifacts \
  -H "Content-Type: application/json" \
  -d '{
    "body_ciphertext_b64": "<ciphertext>",
    "body_iv_b64": "<iv>",
    "tier": "ephemeral"
  }'

# Delete immediately
curl -X DELETE https://artfct.dev/v1/artifacts/<id>
```

Encryption happens in the browser. No authentication.
Rate limited to 60 creates / minute per IP.

## AI Agents

### MCP Tool

When artfct is configured as an MCP server, agents get the publishing,
retrieval, collection, usage, and connection tools documented in [Connect your AI
Tool](#connect-your-ai-tool). `deploy_artifact` accepts a complete HTML payload
or a multi-file bundle and publishes it to the workspace — agents should deploy instead of emitting raw
code blocks whenever they produce visual output. Artifacts are stored readable
by the workspace (that is what makes them searchable). Sharing is `private`
(owner and team admins), `team` (the default) or `public` (anyone with the
link), and `edit_access` lets the people it is shared with publish new
versions. Every artifact has one short link, `/a/{id}`: public artifacts open
there for anyone, team and private links send signed-out visitors to sign in
and back, and `/a/{id}/v/{n}` opens a version. Old console open links and the
shared-origin `/p/{id}/` links of public artifacts redirect to it.

```json
{
  "name": "deploy_artifact",
  "arguments": {
    "html": "<!DOCTYPE html>...",
    "sharing": "team",
    "model": "optional-agent-attested-model"
  }
}
```

A multi-file bundle passes `files` instead of `html`; the entrypoint defaults to `index.html`:

```json
{
  "name": "deploy_artifact",
  "arguments": {
    "files": [
      { "path": "index.html", "content": "<!DOCTYPE html><link rel=\"stylesheet\" href=\"assets/app.css\">..." },
      { "path": "assets/app.css", "content": "body { margin: 0 }" },
      { "path": "assets/logo.png", "content": "<base64>", "encoding": "base64" }
    ]
  }
}
```

The optional `model` value is recorded as agent-attested provenance and is kept
separate from process-observed identity.

`search_artifacts` searches the org's previously deployed artifacts — call it before building something the user references ("the billing dashboard", "that report from last week") instead of regenerating it from scratch. Results are a short list (title, description, `view_url`, provenance summary, and a text snippet) — never the full HTML.

```json
{
  "name": "search_artifacts",
  "arguments": {
    "query": "billing dashboard",
    "repo": "https://github.com/acme/billing",
    "agent": "claude-code",
    "since": "2026-08-01",
    "collection": "reporting-formats",
    "limit": 5
  }
}
```

Requires the `artifacts:read` scope. See [Connect your AI tool](#connect-your-ai-tool) above for configuration instructions.

### Skills

The Artfct skills ship in the Artfct plugin (`artfct-dev/artfct-plugin`), an [Agent Plugins](https://agent-plugins.org) package that also brings the connection. Install it with your tool's plugin install; the setup guide for each tool at `/connect` has the exact step. In Claude Code:

```
/plugin marketplace add artfct-dev/artfct-plugin
/plugin install artfct@artfct
```

The skills teach agents:

- When to deploy vs. when to return a code block
- How to choose the right sharing level (`private` / `team` / `public`)
- How to author a published page: a bundle with its own script, image and font files (RUB-444)
- How to handle errors and present URLs clearly

`skills/artfct-init/` sets artfct up in any coding agent (RUB-446, RUB-502), installed with `npx skills add rubybear-lgtm/artfct@artfct-init`. It checks the connection and search readiness, then works at the level the person picks: **global** (them, every project), **user** (them, this repo, git-excluded) or **repo** (committed for the team). It adds a managed block to the file that agent reads at that level, installs `GUIDELINES.md` and `DESIGN.md` at the repo level, grants only the tool permissions the user approves (Claude Code and Codex have tested writers), and stores optional personal preferences or reviewed team defaults. `skills/artfct-init/references/hosts.md` lists every agent's files per level with sources. Its scripts run on Node with no dependencies and are tested with `npm run test:skills`, which also checks that every skill's frontmatter parses for the skills.sh installer.

Skills are resolved from the `skills/artfct/` directory in this repo and follow the [skills.sh](https://skills.sh) format — compatible with Claude Code, OpenAI Codex, OpenCode, and other agents that support the skills ecosystem.

### Skill pack

The skill pack is seven skills that a team's bots load on any host. Each line names a skill and what it covers:

- `artfct` — share a page, report or decision, and when to deploy it.
- `artfct-search` — find and cite what the team already made before answering from it.
- `artfct-publish` — publish or update a team page, with a findability check after.
- `artfct-collaborate` — update a page others may have changed, and handle its comments.
- `artfct-context-post` — publish a decision, announcement, policy or other team context post.
- `artfct-team-doc` — publish a memo, letter, short report or one-page brief.
- `presentation` — build a slide deck and deploy it as an artifact.

Load instructions for each tool are on its connect page: [Claude](https://artfct.dev/connect/connect-claude), [Cursor](https://artfct.dev/connect/connect-cursor), [Codex](https://artfct.dev/connect/connect-codex) and [ChatGPT](https://artfct.dev/connect/connect-chatgpt).

## Development

The project is a Cargo workspace with one crate and a Laravel frontend.

```
Cargo.toml          # workspace root
backend/            # Cloudflare Worker (Rust, wasm32)
resources/          # Laravel frontend (React + Inertia + Tailwind)
```

### Frontend

Requirements: PHP 8.5, Composer, Node 22.

```sh
composer setup      # install deps, copy .env, generate key, run migrations
composer dev        # PHP server + queue + Vite dev server (all in one)
```

Set the worker URL so the browser can reach a local Cloudflare Worker:

```sh
# .env
VITE_WORKER_URL=http://localhost:8787
```

Login uses WorkOS AuthKit. Locally and in tests, an injectable fake client
stands in and needs no credentials — see "Identity (control plane)" in
[DOCUMENTATION.md](DOCUMENTATION.md). For a real WorkOS account, set:

```sh
# .env
WORKOS_CLIENT_ID=
WORKOS_API_KEY=
WORKOS_REDIRECT_URL="${APP_URL}/authenticate"
```

Run the frontend checks:

```sh
npm run lint:check      # ESLint
npm run format:check    # Prettier
npm run types:check     # TypeScript
npm run build           # Vite production build
php artisan test        # Pest
```

Or run them all at once:

```sh
composer ci:check
```

### Worker

Requirements: Rust stable, `wrangler`.

```sh
npm run worker:kv:create   # create the KV namespace (once)
npm run worker:dev         # local worker on http://localhost:8787
npm run worker:deploy      # deploy to Cloudflare
```
