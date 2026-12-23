---
slug: artfct-pstack
title: artfct-pstack: pstack proof your whole team can see
description: How we use pstack at Artfct to build Artfct—and why publishing verification artifacts with artfct-pstack is the natural next step for agent-first teams.
date: 2026-12-08
tag: launches
published: true
surface: feature-showcase
register: artfct-terse
target: artfct-pstack
---

Your Agent makes it, Artfct keeps it. Here is how we use pstack to build Artfct—and how artfct-pstack brings shared verification artifacts to agent-first teams.

## Why did we stop trusting "tests pass"?

If you ship software with AI agents, you know the moment. Pull requests arrive faster than anyone can read them. The diff looks clean, unit tests are green, and the agent politely tells you everything works.

Then you open the real app. A toast never fires, or a modal clips straight off the screen on mobile.

In [All Code Is Slop (Except Mine)](https://www.youtube.com/watch?v=O_zcc6Xl12g), Lauren Tan (`poteto`) names what actually changed: once coding agents make generating code cheap, software engineering shifts from typing lines of code to building a high-trust environment where agents produce reliable work by default.

Lauren Tan draws that environment as an inverted **Trust Pyramid**. Clean architecture and strict boundaries sit at the wide base. Types, compilers, and lint rules sit above that. Active runtime and formal verification sit next, and prose instructions like `AGENTS.md` stay as small as possible at the tip. Every time you correct an agent, you push that lesson down into a deterministic check instead of adding another line to a prompt file.

Once those guardrails carry syntax and structure, human code review changes shape. It shrinks to **inspecting verification artifacts**—UI recordings, screenshots, statecharts, decision trails, and proofs. In Lauren Tan's workflow, roughly **70% of daily token spend** goes to verification rather than initial code generation.

If 70% of your tokens go into verification—and verification artifacts are what engineers actually review—those artifacts are not throwaway scratch files. They are your team's record of engineering trust.

```figure
pstack-pyramid
```

## How do we use pstack to build Artfct?

We build Artfct across Claude Code, Codex, Antigravity, OMP, and Cursor, so we brought [pstack](https://github.com/cursor/plugins/tree/main/pstack) straight into our own repository.

Following the Trust Pyramid, we keep our repository rules tight around four habits: cut dead weight before adding code (**subtract-before-you-add**), fix root causes instead of papering over symptoms (**fix-root-causes**), keep diffs small enough to hold in your head (**minimize-reader-load**), and never call work done without exercising the real behavior (**prove-it-works**).

Then we gave our agents hands. A repository verification skill teaches any agent to boot an isolated worktree, verify built assets and Chromium are ready, and drive real browser and MCP journeys. Beside it sit three user-centric feature maps—covering our landing page, collections, and version restore flows—giving agents a shared vocabulary of the product so they never guess where a screen lives.

Within the first week, code review felt completely different. Pull requests stopped arriving with "tests pass" and started arriving with real browser proof. Zero-context reviews caught subtle edge cases before merge, and every proof bundle landed in Artfct as one clean link instead of polluting git with temporary screenshots.

## Where the proof got stuck—and why Artfct is the natural next step

Running pstack across a multi-agent team exposed one gap in the default setup: **pstack treats its most valuable output as local files.**

By default, `decisions.tsv` stays out of git to keep history clean, feature maps sit inside one tool's folder, and captures stay on whichever laptop ran the session (see [where pstack artifacts live](https://artfct.dev/blog/where-pstack-artifacts-live) for the full path map). That works fine when one engineer works in one tool.

For an agent-first team, it throws away the compounding half of that 70% verification investment. The next morning, a teammate's Codex session cannot see yesterday's proof from Claude Code. A reviewer cannot inspect behavioral evidence without asking whose laptop still has the screenshot. Even built-in sharing inside one AI tool stops at that vendor's boundary ([Artfct vs your AI tool's own sharing](https://artfct.dev/blog/artfct-vs-your-ai-tools-own-sharing)).

That is why **`artfct-pstack`** ([artfct-dev/artfct-pstack](https://github.com/artfct-dev/artfct-pstack)) is a natural evolution of pstack for agent-first teams. It is agent-agnostic, carries pstack's 62 skills and playbooks, and adds publishing so verification artifacts move from local scratch paths into Artfct—a **team knowledge base for every AI tool**. In Claude Code the skills are namespaced (`/artfct-pstack:poteto-mode`, `/artfct-pstack:poteto-help`, `/artfct-pstack:publish-evidence`); Codex uses the same names without a leading slash; Cursor and Antigravity keep the bare skill names (`/poteto-mode`, `/publish-evidence`).

When a verification or show-me-your-work run finishes with Artfct connected, publishing gathers `decisions.tsv` (or `.audit/<task-slug>.tsv`), any `verify-*` feature maps, and the evidence files the log points to, scrubs secrets, and publishes one team-shared bundle titled `[pstack] <task-slug> evidence`. Other runs publish whenever you call the publish skill. Re-runs update the same link in place instead of piling up duplicates ([one link that keeps a version history](https://artfct.dev/blog/one-link-that-keeps-its-history)).

Through [the Artfct plugin](https://artfct.dev/blog/artfct-plugin-v1-5), every connected agent searches that library before touching related code ([finding the report your team already wrote](https://artfct.dev/blog/finding-what-your-ai-already-made)), and every teammate reviews behavioral proof in a browser. **Your Agent makes it, Artfct keeps it.**

```figure
pstack-pipeline
```

## How do you set up artfct-pstack in your repo?

Install `artfct-plugin` (v1.5.0) first for the Artfct connection, then `artfct-pstack`. In Claude Code:

```bash
/plugin marketplace add artfct-dev/artfct-plugin
/plugin install artfct@artfct
/plugin marketplace add artfct-dev/artfct-pstack
/plugin install artfct-pstack@artfct-pstack
```

Approve the Artfct sign-in page when it opens (no password or token to paste), then run the namespaced setup skills:

```bash
/artfct-pstack:setup-artfct
/artfct-pstack:setup-pstack-omp
```

`/artfct-pstack:setup-artfct` checks your connection. `/artfct-pstack:setup-pstack-omp` detects your host, lets you pick a model pack—`defaults`, `big-labs`, `chinese-labs`, `free`, or `free+big` (where free seats handle parallel swarm and panel work while a paid flagship handles code and judgment)—plus a reasoning budget (`large`, `medium`, or `small`), and writes native role routing (including `task.perCallModel: on` on OMP).

Once it is set up, try:

- `/artfct-pstack:poteto-mode fix the scroll drift, repro first then verify`
- `/artfct-pstack:poteto-help`
- `/artfct-pstack:publish-evidence`

Other tools follow the same two-repo pattern:

- **Codex:** `codex plugin marketplace add artfct-dev/artfct-plugin`, then `codex plugin add artfct@artfct`, followed by `codex plugin marketplace add artfct-dev/artfct-pstack` and `codex plugin add artfct-pstack@artfct-pstack`. Then run `artfct-pstack:setup-artfct` and `artfct-pstack:setup-pstack-omp`. Try `artfct-pstack:poteto-mode`, `artfct-pstack:poteto-help`, and `artfct-pstack:publish-evidence`.
- **Claude app and Cowork:** **Customize > Plugins > Add > Add marketplace**, enter `artfct-dev/artfct-plugin`, add the Artfct plugin, run `/artfct:onboard`, and repeat with `artfct-dev/artfct-pstack`.
- **Antigravity:** `agy plugin install https://github.com/artfct-dev/artfct-plugin`, then install `artfct-pstack` from `https://github.com/artfct-dev/artfct-pstack` or a local checkout.
- **Cursor:** Copy `artfct-plugin` into `~/.cursor/plugins/local/artfct`, reload Cursor, and run `/onboard` for the native plugin package (14 skills, grounding rule, Librarian, and hosted MCP server). For `artfct-pstack`, run `git clone https://github.com/artfct-dev/artfct-pstack` and `cursor-agent --plugin-dir ./artfct-pstack`, or copy `skills/` into `.cursor/skills/` (`benny` needs its merge step).
- **OMP, OpenClaw, Hermes, and GitHub Copilot:** see the [artfct-pstack README](https://github.com/artfct-dev/artfct-pstack/blob/fb1f017bf685aaf90579796c94a24befb6839a6d/README.md), the [artfct-plugin README](https://github.com/artfct-dev/artfct-plugin/blob/main/README.md), and [artfct.dev/connect](https://artfct.dev/connect).

## Safe defaults and supported tools

Sharing defaults stay conservative:

| Setting | Default |
| --- | --- |
| Who can open it | Your team only; never public unless you ask. |
| Secrets | Denylisted filenames are skipped and text is scanned for token patterns before anything leaves your machine. |
| Agent instructions | `AGENTS.md` and `CLAUDE.md` are never published. |
| Re-runs | A new version of the same bundle at the same link. |

Screenshots and binary captures ship as-is after the denylist—a terminal screenshot can show a token, so the skill flags when one is included.

Because `artfct-pstack` is built as a portable plugin, the same 62 skills work across Claude Code, Codex, Antigravity, OMP, OpenClaw, Hermes, GitHub Copilot, and Cursor (for running upstream pstack outside Cursor, see [using pstack without Cursor](https://artfct.dev/blog/pstack-without-cursor)). In Codex, the add-on loads skills while `artfct-plugin` provides the Artfct connection; in Cursor, `artfct-pstack` loads locally alongside the native `artfct-plugin` package. For the full per-client breakdown across all 15 tracked tools, see the [supported-clients matrix](https://github.com/artfct-dev/artfct-pstack/blob/fb1f017bf685aaf90579796c94a24befb6839a6d/skills/setup-artfct/references/supported-clients.md).

## What this does not do

- **No publishing without Artfct connected.** Runs still work like plain pstack and files stay local.
- **`benny` needs Cursor Automations.** The triage automation ships as content; its live runtime needs Cursor Automations.
- **Pinned mode is OMP-only.** Pinned mode and OMP dialogs skip with a one-line note elsewhere.
- **Local Cursor plugins vs. Cloud Agents.** Local Cursor installs (`~/.cursor/plugins/local/artfct` and `--plugin-dir ./artfct-pstack`) run in desktop Cursor; hosted Cloud Agents load only plugins installed for an account or team.

## What is the difference between artfct-pstack and pstack?

[pstack](https://github.com/cursor/plugins/tree/main/pstack) is Lauren Tan's (`poteto`) MIT-licensed plugin in `cursor/plugins/pstack`. Official pstack runs in Cursor and Claude Code and keeps verification outputs (`decisions.tsv`, feature maps, and captures) on local paths.

`artfct-pstack` ([artfct-dev/artfct-pstack](https://github.com/artfct-dev/artfct-pstack)) is Artfct's own adaptation and integration of pstack's 62 skills and playbooks under the same MIT license (`LICENSE` and `NOTICE`), built and maintained by Artfct rather than as a generic community port. It adds `/artfct-pstack:setup-artfct`, `/artfct-pstack:setup-pstack-omp`, and `/artfct-pstack:publish-evidence` (Claude Code / app forms; Codex uses the `artfct-pstack:` prefix without a leading slash) so proof publishes to a shared Artfct workspace. It is an independent add-on—not official pstack, not a rebrand, and not endorsed by Cursor or Lauren Tan.

## Questions

### Why do artifacts matter so much in pstack?

In Lauren Tan's Trust Pyramid, deterministic guardrails handle syntax and architecture so human review shrinks to inspecting behavioral artifacts—recordings, screenshots, statecharts, decision trails, and proofs. Publishing those artifacts to Artfct lets your whole team and every connected agent review and build on them.

### Is artfct-pstack a community port of pstack?

No. `artfct-pstack` is Artfct's own MIT-licensed adaptation and integration of Lauren Tan's pstack workflow in `artfct-dev/artfct-pstack`, built to publish pstack evidence into shared Artfct workspaces. It is not official pstack and is not endorsed by Cursor or Lauren Tan.

### How does Artfct use pstack internally?

We enforce pstack's four core habits in our repository rules, maintain a verification skill paired with three browser feature maps (landing page, collections, and version restore), and publish verification proof to Artfct instead of committing temporary screenshots to git.

### Do I need artfct-pstack to use pstack?

No. Official pstack works on its own. Add `artfct-pstack` when you want each run's proof published to a shared team library.

### Which plugin do I install first?

Install `artfct-plugin` first (see [the Artfct plugin post](https://artfct.dev/blog/artfct-plugin-v1-5)), then `artfct-pstack`, then run `/artfct-pstack:setup-artfct` and `/artfct-pstack:setup-pstack-omp` in Claude Code (or `artfct-pstack:setup-artfct` and `artfct-pstack:setup-pstack-omp` in Codex).

### What does it cost?

Both plugins are free and MIT licensed. Publishing requires an Artfct workspace, and the Team plan is free to try for 90 days.

## Try it

Verification should outlive the session that ran it. **Your Agent makes it, Artfct keeps it.**

[Start a Team trial, free for 90 days](https://artfct.dev/login?screen_hint=sign-up), and grab `artfct-pstack` on [GitHub](https://github.com/artfct-dev/artfct-pstack).

*Last updated 2026-12-08 (America/Chicago). Facts checked 2026-12-08 (America/Chicago) against [All Code Is Slop (Except Mine)](https://www.youtube.com/watch?v=O_zcc6Xl12g), [artfct-dev/artfct-plugin](https://github.com/artfct-dev/artfct-plugin) v1.5.0, [artfct-dev/artfct-pstack](https://github.com/artfct-dev/artfct-pstack) `v0.1.6`, and `rubybear-lgtm/artfct` `main`.*
