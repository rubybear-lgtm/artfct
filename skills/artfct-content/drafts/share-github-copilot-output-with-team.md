---
slug: share-github-copilot-output-with-team
title: Share GitHub Copilot output with your team
description: GitHub Copilot in VS Code, Copilot in the terminal, and Antigravity produce reports, mockups, and proofs outside code diffs. Share finished output on one link.
date: 2026-12-17
tag: workflows
published: true
surface: feature-showcase
register: glean-formal
target: share github copilot output with team
---

To share output from GitHub Copilot in VS Code, Copilot in the terminal, or Antigravity, keep code in pull requests and publish everything else—such as audit reports, test evidence, and UI mockups—to a shared library such as Artfct. Reviewers open one link, and other connected agents can search and cite the work.

## Why do editor and background agent outputs get missed?

Modern coding workflows split work across tools. One engineer uses GitHub Copilot in VS Code for interactive edits, another runs an autonomous audit or UI prototype in Antigravity, and a third reviews or ships from Claude Code. Each agent produces valuable artifacts that are not source code: test evidence reports, schema comparisons, interactive HTML previews, and rollout checklists.

Left in local scratch folders or long pull-request threads, that work is hard to review and easy for the next agent to miss. After the pull request merges, few people go back to look for it.

## How do teams share output from Copilot and Antigravity?

Different outputs call for different channels:

- **Git commits and pull requests.** Right for source code, tests, migrations, and versioned repository docs. Checking exploratory HTML mockups, audit tables, or verification screenshots into Git bloats repository history and excludes non-engineering readers.
- **Pull request comments.** Right for short review notes. They cannot render an interactive HTML page, and a report posted as a comment is easy to lose in a long thread. Agents can search pull requests through GitHub, but only where they have repository access.
- **Chat exports and local scratch files.** Helpful for debugging a single session, but raw transcripts are noisy to read and stay isolated on one developer's machine.
- **A shared team library (Artfct).** Every connected agent—VS Code Copilot, Antigravity, Claude Code, Codex, Cursor, or ChatGPT—publishes finished deliverables to one team workspace and receives a versioned browser link. Reviewers open the rendered page in any browser, and another agent finds and reads it later without anyone copying and pasting.

| Output type | Where it fits best | Why |
| --- | --- | --- |
| Code changes and unit tests | Pull request | Reviewed inline and merged into Git |
| Short review feedback on a diff | PR comment | Tied to the exact lines changed |
| Interactive mockups, audits, and verification proof | Shared team library (Artfct) | Renders in a browser, keeps version history, searchable by other agents |
| Raw debugging trail | Local export | Captures intermediate tool turns without cluttering team docs |

## How does Artfct compare to PR comments, Gists, and Copilot Spaces?

GitHub already offers several places to store notes and context around code, and each serves a distinct role alongside a shared artifact library:

| Option | Primary job | Renders interactive HTML | Cross-tool agent search | Versioning and access |
| --- | --- | --- | --- | --- |
| **GitHub PR comments** | Line-level code review discussion | No (Markdown and static images) | Scoped to GitHub repositories and tools with repository access | Tied to the pull request thread and repository permissions |
| **GitHub Gists** | Quick code snippets and single-file notes | No (raw or Markdown preview, not hosted interactive pages) | Not indexed across external AI tools by default | Git-backed revisions; public or secret links rather than workspace team roles |
| **GitHub Copilot Spaces** | Curated repository files, docs, and instructions that ground Copilot answers | No (input context hub rather than a rendered deliverable viewer) | Built for GitHub Copilot inside GitHub rather than external vendors such as Claude or ChatGPT | Personal or GitHub organization sharing; linked repository files stay current |
| **Artfct** | Finished, standalone deliverables (reports, dashboards, mockups, verification proofs) | Yes (HTML pages and multi-file bundles open on isolated per-artifact origins) | Yes, across connected MCP clients (VS Code Copilot, Copilot in the terminal, Antigravity, Claude, Codex, ChatGPT, and Cursor) | Versioned updates on one link; private, team, or admin-controlled public access |

In practice, these channels complement one another rather than compete: pull request comments hold diff feedback, Copilot Spaces curate ongoing repository context for Copilot, Gists hold quick snippets, and Artfct holds finished rendered deliverables that people and agents across vendors need to open and cite.

## How do you connect VS Code Copilot, Copilot in the terminal, and Antigravity?

All three tools install the same [Artfct plugin](https://artfct.dev/blog/artfct-plugin-v1-5) ([artfct-dev/artfct-plugin](https://github.com/artfct-dev/artfct-plugin)) and sign in once through the browser. A free account covers one person; shared team workspaces require a paid plan or a 90-day trial ([plans and pricing](https://artfct.dev/#plans)).

1. **VS Code (GitHub Copilot).** Follow the [VS Code setup guide](https://artfct.dev/connect/connect-vscode) to install the plugin from source and sign in.
2. **GitHub Copilot in the terminal.** Follow the [GitHub Copilot setup guide](https://artfct.dev/connect/connect-copilot) to install the plugin from its repository and approve browser sign-in.
3. **Antigravity.** Follow the [Antigravity setup guide](https://artfct.dev/connect/connect-antigravity) to install the plugin and approve browser sign-in.

Teams running terminal agents such as Claude Code or Codex can follow [how to share Claude Code or Codex output with your team](https://artfct.dev/blog/share-claude-code-codex-output-with-team), and teams using Kiro, Windsurf, Zed, or OpenCode can connect to the same workspace from the [agent setup hub](https://artfct.dev/connect).

## How does the handoff work across editors and autonomous runs?

When an autonomous run in Antigravity finishes an audit or prototype, it publishes the finished deliverable to Artfct and drops the link into the pull request or Linear ticket. A reviewer opens the link in a browser—no local dev stack required—and leaves threaded comments directly on the artifact.

Later, an engineer in VS Code or Claude Code asks their agent to check the prior audit before making a change. The agent finds the artifact, reads its text and cites the version it used. With edit access, it can publish an update to the same link. Teams that use pstack can see the same pattern in [artfct-pstack](https://artfct.dev/blog/artfct-pstack).

## What other tool pairings share the same library?

Because Artfct sits outside any single editor or model vendor, every pairing uses the same workspace. See [how to share Claude Code or Codex output with your team](https://artfct.dev/blog/share-claude-code-codex-output-with-team). For the line between raw transcripts and finished deliverables, read [what is an AI artifact](https://artfct.dev/blog/what-is-an-ai-artifact).

## What this does not do

- Artfct does not replace Git, pull requests, or issue trackers. It holds finished outputs—reports, specs, tables, mockups, and verification proofs—that sit alongside code.
- It is not a model memory store or a shared brain. It stores and retrieves finished artifacts rather than altering model reasoning.
- Each teammate connects their own tools with their own browser sign-in; one approval does not authorize another teammate's editor.
- Search covers what has been published to the library. It does not read chats or files left in other tools.
- Single-page HTML artifacts are capped at 1 MB, and multi-file artifacts are capped at 500 files and 8 MB (or the plan ceiling where lower).

## Questions

### Does VS Code Copilot need a separate server from Antigravity or Claude Code?

No. All three tools connect to the same hosted Artfct server and read and write to the same team workspace once signed in.

### Can an autonomous Antigravity run publish an artifact for a human reviewer?

Yes. Once connected, Antigravity publishes the finished HTML report, mockup, or Markdown brief and returns a team-scoped link that any signed-in teammate can open and comment on in a browser.

### What happens when a teammate in VS Code updates an artifact that Antigravity published?

The update becomes a new version at the same link, provided the teammate has edit access. Links already pasted into pull requests or tickets open the latest version, and earlier versions stay in the history. The agent can check for a newer version before it publishes.

### Are artifacts published from coding agents visible to the public?

No. Team sharing is the default, so only signed-in workspace members can open them. Public links require explicit selection and can be disabled across the team by an administrator.

### Can agents in other editors like Cursor, Windsurf, or Zed read the same artifacts?

Yes. Any supported MCP client connected to the same Artfct workspace can search and read team-shared artifacts.
