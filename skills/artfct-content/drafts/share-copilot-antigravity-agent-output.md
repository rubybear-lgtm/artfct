---
slug: share-copilot-antigravity-agent-output
title: Share VS Code Copilot and Antigravity output
description: Copilot in VS Code, Antigravity, and Claude Code produce reports, mockups, and proofs outside code diffs. Share finished output across tools on one link.
date: 2026-12-17
tag: workflows
published: true
surface: feature-showcase
register: glean-formal
target: share vs code copilot antigravity output
---

Engineering teams increasingly mix editor agents such as GitHub Copilot in VS Code with autonomous or terminal agents such as Antigravity and Claude Code. Code diffs belong in pull requests, while the architecture notes, verification proofs, dashboards, and UI mockups those agents produce need a shared MCP library such as Artfct so teammates and other agents can open, review, and cite them on one link.

## Why do editor and background agent outputs get lost?

Modern coding workflows split work across tools. One engineer uses GitHub Copilot in VS Code for interactive edits, another runs an autonomous audit or UI prototype in Antigravity, and a third reviews or ships from Claude Code. Each agent produces valuable artifacts that are not source code: test evidence reports, schema comparisons, interactive HTML previews, and rollout checklists.

Leaving those deliverables inside local scratch directories or long pull-request comment threads makes them hard to review and invisible to the next agent. Once a PR merges—or an autonomous session finishes—the context disappears into closed threads.

## How do teams share output from Copilot, Antigravity, and Claude Code?

Different outputs call for different channels:

- **Git commits and pull requests.** Right for source code, tests, migrations, and versioned repository docs. Checking exploratory HTML mockups, audit tables, or verification screenshots into Git bloats repository history and excludes non-engineering readers.
- **Pull request comments.** Useful for short inline review notes, but comments get buried once a PR merges, cannot render interactive HTML pages, and are not searchable across repositories from another agent.
- **Chat exports and local scratch files.** Helpful for debugging a single session, but raw transcripts are noisy to read and stay isolated on one developer's machine.
- **A shared team library (Artfct).** Every connected agent—VS Code Copilot, Antigravity, Claude Code, Codex, Cursor, or ChatGPT—publishes finished deliverables to one team workspace and receives a versioned browser link. Reviewers open the rendered page in any browser, and another agent finds and reads it later without anyone copying and pasting.

| Output type | Where it fits best | Why |
| --- | --- | --- |
| Code changes and unit tests | Pull request | Reviewed inline and merged into Git |
| Short review feedback on a diff | PR comment | Tied to the exact lines changed |
| Interactive mockups, audits, and verification proof | Shared MCP library (Artfct) | Renders in a browser, keeps version history, searchable by other agents |
| Raw debugging trail | Local export | Captures intermediate tool turns without cluttering team docs |

## How do you connect VS Code, Antigravity, and Claude Code to one workspace?

All three tools install the same `artfct-dev/artfct-plugin` package (which bundles the 14 Artfct skills alongside the hosted server at `https://artfct.dev/mcp`) and authenticate with a single browser sign-in:

1. **VS Code (GitHub Copilot).** Follow the [VS Code setup guide](https://artfct.dev/connect/connect-vscode): open the command palette, run **Chat: Install Plugin from Source**, enter `https://github.com/artfct-dev/artfct-plugin`, start the `artfct` server, approve the browser sign-in, and switch Copilot Chat to Agent mode.
2. **Antigravity.** Follow the [Antigravity setup guide](https://artfct.dev/connect/connect-antigravity): run `agy plugin install https://github.com/artfct-dev/artfct-plugin`, start `agy`, open `/mcp`, select `artfct`, and approve the sign-in in the browser.
3. **Claude Code.** Follow the [Claude Code setup guide](https://artfct.dev/connect/connect-claude-code): run `/plugin marketplace add artfct-dev/artfct-plugin`, then `/plugin install artfct@artfct`, reload plugins, and authenticate `artfct` from `/mcp`.

Teams using Kiro, Windsurf, Zed, OpenCode, or GitHub Copilot in the terminal can connect to the same workspace from the [agent setup hub](https://artfct.dev/connect).

## How does the handoff work across editors and autonomous runs?

When an autonomous run in Antigravity finishes an audit or prototype, it publishes the finished deliverable to Artfct and drops the link into the pull request or Linear ticket. A reviewer opens the link in a browser—no local dev stack required—and leaves threaded comments directly on the artifact.

Later, an engineer in VS Code Copilot or Claude Code asks their agent to check the prior audit before making a change. With workspace indexing enabled, the agent finds the artifact, reads its text, cites the exact version, and publishes updates to the same link without overwriting a teammate's edit. Teams running structured verification workflows use the same pattern in [artfct-pstack](https://artfct.dev/blog/artfct-pstack).

## What other tool pairings share the same library?

Because Artfct sits outside any single editor or model vendor, every pairing uses the same workspace. See [how to share Claude Code or Codex output with your team](https://artfct.dev/blog/share-claude-code-codex-output-with-team), [how to share Cursor output with teammates in ChatGPT](https://artfct.dev/blog/share-cursor-output-with-chatgpt-team), and [how to share work between ChatGPT and Claude](https://artfct.dev/blog/share-work-between-chatgpt-and-claude). For the line between raw transcripts and finished deliverables, read [what is an AI artifact](https://artfct.dev/blog/what-is-an-ai-artifact).

## What this does not do

- Artfct does not replace Git, pull requests, or issue trackers. It holds finished outputs—reports, specs, tables, mockups, and verification proofs—that sit alongside code.
- It is not a model memory store or a shared brain. It stores and retrieves finished artifacts rather than altering model reasoning.
- Each teammate connects their own tools with their own browser sign-in; one approval does not authorize another teammate's editor.
- Team search requires workspace indexing to be enabled; without indexing enabled, links still open in the browser while agent search reports that search is not enabled yet.
- Single-page HTML artifacts are capped at 1 MB, and multi-file bundles are capped at 500 files and 8 MB (or the plan ceiling where lower).

## Questions

### Does VS Code Copilot need a separate server from Antigravity or Claude Code?

No. All three tools connect to the same hosted OAuth MCP server (`https://artfct.dev/mcp`) and read and write to the same team workspace once signed in.

### Can an autonomous Antigravity run publish an artifact for a human reviewer?

Yes. Once connected, Antigravity publishes the finished HTML report, mockup, or Markdown brief and returns a team-scoped link that any signed-in teammate can open and comment on in a browser.

### What happens when a teammate in VS Code updates an artifact that Antigravity published?

Publishing the update creates a new version at the exact same URL while checking the current version so a teammate's newer edit is never overwritten. Links already pasted into pull requests or tickets stay current, and earlier versions remain available in history.

### Are artifacts published from coding agents visible to the public?

No. Team sharing is the default, so only signed-in workspace members can open them. Public links require explicit selection and can be disabled across the team by an administrator.

### Can agents in other editors like Cursor, Windsurf, or Zed read the same artifacts?

Yes. Any remote HTTP MCP client connected to the same Artfct workspace can search and read team-shared artifacts when indexing is enabled.
