---
slug: share-claude-code-codex-output-with-team
title: Share Claude Code or Codex output with your team
description: Claude Code and Codex can export or share a session. Here is when that is enough, and how to share finished output so any teammate or agent can open it.
date: 2026-12-17
updated: 2026-12-29
tag: workflows
published: true
surface: feature-showcase
register: glean-formal
target: share claude code output with team
---

To share Claude Code or Codex outputs with your team, share the finished output—not a live co-driven session. A live local terminal session stays with the person who started it; when Claude Code offers a cloud or Remote Control share link, teammates get read-only access to that conversation, within plan and organization limits. Put code in a pull request, export or use the vendor's session-share link when teammates need the transcript, and publish finished reports, specs, or mockups to a shared library such as Artfct so people and agents in other tools can open and search them.

## Which option fits what Claude Code or Codex made?

Terminal coding agents produce several kinds of work in a single afternoon: repository diffs, debugging transcripts, architecture notes, comparison tables, verification reports, and interactive HTML mockups. Treating every output the same way either clutters Git history or strands finished work inside one person's terminal.

**A pull request** fits code, tests, configuration, and repository documentation. Every engineer already reviews diffs there, and the history stays tied to the commit. Pull requests are a poor fit for exploratory reports, visual mockups, or tables that a product manager or designer needs to open without cloning a branch.

**Export or session share** fits the conversation itself. In Claude Code, `/export` saves the conversation as plain text, and `/copy` copies the last response. Claude Code cloud sessions can also be [shared by link](https://code.claude.com/docs/en/share-sessions).

In Codex, `/export` saves the conversation as Markdown, and session logs stay on disk under `~/.codex/sessions/`.

Check a session before sharing it, because it can include file contents, command output and any credentials that appeared along the way. A transcript helps an engineer who needs the debugging trail, but it is slow reading for everyone else.

**A built-in Claude artifact** fits a team that works mainly in Claude. Claude Code can publish a page, update it at the same link, and [share it](https://code.claude.com/docs/en/artifacts) with the organization or, where allowed, with anyone who has the link. The limit is reach: it sits in Claude's own library, so it is not part of a search shared with teammates' agents in Codex or Cursor (see [Artfct vs your AI tool's own sharing](https://artfct.dev/blog/artfct-vs-your-ai-tools-own-sharing)).

**A static web host** fits a public page the team is willing to deploy itself. It adds a separate upload step, and access control and search across the team's other work have to be set up separately.

**A shared library** fits finished work that needs a stable link for people and a way for agents from different vendors to find it. With [Artfct](https://artfct.dev), an agent in Claude Code, Codex, Cursor, the Claude app or ChatGPT publishes an HTML page, Markdown document or multi-file page to one team workspace. Artifacts are visible to the team by default. A revision keeps the same link, and an agent can check that it is working from the latest version before it publishes.

## How do the options compare?

| What you want to share | Who needs it | Best option |
| --- | --- | --- |
| Code changes, tests, and repo docs | Engineers reviewing a diff | Pull request |
| Debugging steps or prompt history | Another engineer picking up a session | `/export` or native session share |
| An interactive page for people who use Claude | Colleagues in the same Claude organization, or anyone with a public link | Built-in Claude artifact |
| A standalone public page outside your team | External visitors without team search | Static web host |
| Finished reports, specs, mockups, or tables | Teammates and agents across Claude Code, Codex, Cursor, or ChatGPT | Shared library (Artfct) |

For the line between raw chat history and a finished deliverable, see [what is an AI artifact](https://artfct.dev/blog/what-is-an-ai-artifact).

## How do you share Claude Code or Codex output through Artfct?

Sharing finished output across tools takes one install of [the Artfct plugin](https://artfct.dev/blog/artfct-plugin-v1-5) per agent and a browser sign-in—nothing to host yourself and no API key to paste. A free Artfct account covers one person; shared team workspaces require a paid plan or a 90-day trial ([plans and pricing](https://artfct.dev/#plans)).

1. **Connect Claude Code and Codex to the same workspace.** Follow the [Claude Code setup guide](https://artfct.dev/connect/connect-claude-code) and the [Codex setup guide](https://artfct.dev/connect/connect-codex). Each one installs a plugin and opens a browser sign-in.
2. **Publish the finished output.** Ask Claude Code or Codex to publish the report, mockup, table, or decision brief to Artfct. The agent saves the deliverable and returns a team-scoped link that opens in any browser after sign-in.
3. **Update in place when the work changes.** The owner, or a teammate who has been given edit access, publishes a revision to the same link. A link already pasted in Slack or a pull request then opens the latest version, and earlier versions stay in the history.
4. **Let the next agent search and cite it.** A colleague in Codex, Claude Code, Cursor, or ChatGPT asks their agent to check what the team already published. The agent finds the link and reads the text directly, rather than rebuilding the same analysis from scratch or contradicting earlier team decisions ([stopping AI tools from contradicting each other](https://artfct.dev/blog/stop-ai-tools-contradicting-each-other)). Teams running verification workflows use the same pattern to keep proof attached to pull requests, as described in [artfct-pstack](https://artfct.dev/blog/artfct-pstack).

## What about teammates using Cursor, ChatGPT, Claude app, or VS Code?

Many teams do not stop at terminal agents. Every tool on the [agent setup hub](https://artfct.dev/connect) connects to the same team workspace so non-engineering teammates and other editors can open, search, and cite what Claude Code or Codex published:

| Tool | How it connects | Setup guide |
| --- | --- | --- |
| **Cursor** | Local Artfct plugin or one-click install | [Connect Cursor](https://artfct.dev/connect/connect-cursor) |
| **ChatGPT** | Custom MCP server in ChatGPT Plugins | [Connect ChatGPT](https://artfct.dev/connect/connect-chatgpt) |
| **Claude app & Cowork** | Artfct plugin from `artfct-dev/artfct-plugin` | [Connect Claude app](https://artfct.dev/connect/connect-claude) |
| **VS Code (Copilot)** | Install plugin from source (`https://github.com/artfct-dev/artfct-plugin`) | [Connect VS Code](https://artfct.dev/connect/connect-vscode) |
| **Antigravity** | Artfct plugin install via `agy` | [Connect Antigravity](https://artfct.dev/connect/connect-antigravity) |

## Artfct vs. Artifacts (tryartifacts.com)

Teams evaluating MCP publishing tools for Claude Code or Codex sometimes encounter both **Artfct** (`artfct.dev`) and **Artifacts** (`tryartifacts.com`). Both connect to coding agents over remote MCP so outputs leave the terminal, but they solve different problems.

**Artifacts (`tryartifacts.com`)** is a collaborative workspace for structured, editable files—such as spreadsheets with live formulas, slide decks, documents, and boards—where teammates edit items directly in the browser, mention an agent for revisions, and export to office formats.

**Artfct (`artfct.dev`)** is a versioned, searchable team library for finished deliverables—self-contained HTML reports, dashboards, interactive mockups, verification proofs, and multi-file web bundles. Pages open read-only on isolated per-artifact origins, updates keep one stable link with version history and threaded comments, and connected agents across vendors search the library before starting related work. Artfct is intentionally not a collaborative document editor.

Choose Artifacts (`tryartifacts.com`) when a team needs live co-editing on structured office files; choose Artfct when a team needs a governed, cross-tool library of finished web deliverables and verification evidence.

## Which other cross-tool workflows use the same pattern?

For teams working across editor and autonomous coding agents, see [sharing GitHub Copilot output with your team](https://artfct.dev/blog/share-github-copilot-output-with-team).

## What this does not do

- Artfct does not replace vendor session sharing or live pair debugging. It holds finished outputs, not raw terminal scrollback or in-progress chat turns.
- It is not a model memory store or a shared brain. It stores and retrieves finished work rather than changing how a model reasons.
- Each teammate connects their own tools with their own browser sign-in. One person's approval does not connect a colleague's terminal.
- Search covers what has been published to the library. It does not read chats or files left in other tools.
- Single-page HTML artifacts are capped at 1 MB, and multi-file bundles are capped at 500 files and 8 MB (or the plan ceiling where lower). General office documents and binary media files are out of scope.
- Team administrators can disable public links across the workspace, in which case requests for public sharing are refused.

## Questions

### Can I share a Codex session with a teammate?

Official Codex documentation does not describe a share link for a live Codex session with a teammate. You can export the conversation as Markdown with `/export` in the Codex terminal, or copy a session log from `~/.codex/sessions/` on the machine that ran it. In ChatGPT Enterprise, sharing a Codex Cloud environment shares the prepared setup, not another person's task or session. When teammates need a finished report, mockup, or spec rather than the transcript, publish that output to a shared library such as Artfct.

### Can two people use the same Claude Code session?

Claude Code lets you [share a cloud or Remote Control session](https://code.claude.com/docs/en/share-sessions) so teammates can read the conversation, within plan and organization limits. That is viewing a shared session link, not two people driving the same live terminal session together. The session still belongs to the person who started it. When teammates need the finished report, mockup, or decision rather than the transcript, publish that output and share its link.

### How do I share a Claude Code session with a teammate?

Use `/export` inside Claude Code to copy the conversation or save it as a plain-text file, or `/copy` for the last response only. A Claude Code cloud session can also be [shared by link](https://code.claude.com/docs/en/share-sessions). When teammates need a finished report, mockup or spec rather than the conversation, publish that output and share its link instead.

### Can someone without Claude open a shared Claude Code session?

Not through a session link, which requires signing in to Claude. An exported transcript can be sent to anyone as a file. For a finished page, a Claude artifact shared publicly opens without a Claude account where the plan and administrator allow it. Publishing to Artfct suits teams that also want Codex or Cursor to be able to search that page.

### How do I share Codex output with my team?

For code changes, open a pull request as usual. For a session transcript, run `/export` inside the Codex terminal session or pull the rollout log from `~/.codex/sessions/`. For finished reports, tables, or visual handoffs that teammates need to read and reference across tools, connect Codex with the Artfct plugin and publish the deliverable to your team workspace.

### How can a teammate's AI agent read what my agent made?

Connect both tools to the same Artfct workspace. Once one agent publishes a team-shared artifact, a teammate's agent in Claude Code, Codex, Cursor, or ChatGPT can find it by topic and read its text—even if the two agents come from different vendors.

### Should I share the transcript or the result?

Share the transcript when the reasoning, failed attempts, or tool logs are the point—such as handing off an unfinished bug investigation to another engineer. Share the finished result when teammates need the decision, table, report, or mockup itself, because a standalone artifact is faster for people to read and easier for another agent to cite.
