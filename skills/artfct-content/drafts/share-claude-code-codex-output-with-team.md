---
slug: share-claude-code-codex-output-with-team
title: Share Claude Code or Codex output with your team
description: Claude Code and Codex can export or share a session. Here is when that is enough, and how to share finished output so any teammate or agent can open it.
date: 2026-12-17
tag: workflows
published: true
surface: feature-showcase
register: glean-formal
target: share claude code output with team
---

It depends on what the output is. Code belongs in a pull request. A conversation transcript belongs in an export or shared session. A page to view inside one tool fits a built-in artifact. Finished work that teammates and their agents on other tools need to find, open, and reuse belongs in a shared library such as Artfct.

## Which option fits what Claude Code or Codex made?

Terminal coding agents produce several kinds of work in a single afternoon: repository diffs, debugging transcripts, architecture notes, comparison tables, verification reports, and interactive HTML mockups. Treating every output the same way either clutters Git history or strands finished work inside one person's terminal.

**A pull request** fits code, tests, configuration, and repository documentation. Every engineer already reviews diffs there, and the history stays tied to the commit. Pull requests are a poor fit for exploratory reports, visual mockups, or tables that a product manager or designer needs to open without cloning a branch.

**Export or session share** fits the conversation itself. In Claude Code, `/export` copies the transcript to the clipboard or saves it to a plain-text or Markdown file (`/export session-notes.md`), and `/copy` grabs the last response. Teams on hosted Claude cloud sessions can also adjust session visibility so colleagues in the same workspace can review a session link. In Codex, `/export` writes the interactive session to Markdown, and local rollouts stay on disk under `~/.codex/sessions/` as JSONL files. Exporting is useful when another engineer needs the exact debugging trail, but a transcript is noisy for non-engineering readers and stays invisible to a teammate's agent in a different product.

**A built-in Claude artifact** fits a standalone page or diagram you want to preview alongside a chat in Claude. It requires a Claude account to manage and stays inside Anthropic's ecosystem, so a colleague running Codex or Cursor cannot search it from their own session.

**A static web host** fits a public marketing page or standalone HTML file you are willing to deploy manually. It adds a separate upload step, usually leaves access control outside your team workspace, and gives connected AI tools no way to search or cite the page later.

**A shared library over MCP** fits finished work that needs a stable link for people and a search path for agents across vendors. With [Artfct](https://artfct.dev), an agent in Claude Code, Codex, Cursor, the Claude app, or ChatGPT publishes a self-contained HTML page, Markdown document, or multi-file deliverable to one team workspace. Artifacts are shared with the team by default—never public unless explicitly requested and allowed by team policy—and publishing a revision updates the same link while checking the current version so a teammate's edit is never overwritten.

## How do the options compare?

| What you want to share | Who needs it | Best option |
| --- | --- | --- |
| Code changes, tests, and repo docs | Engineers reviewing a diff | Pull request |
| Debugging steps or prompt history | Another engineer picking up a session | `/export` or native session share |
| A quick interactive preview inside Claude | You or teammates already in Claude | Built-in Claude artifact |
| A standalone public page outside your team | External visitors without team search | Static web host |
| Finished reports, specs, mockups, or tables | Teammates and agents across Claude Code, Codex, Cursor, or ChatGPT | Shared library over MCP (Artfct) |

For the line between raw chat history and a finished deliverable, see [what is an AI artifact](https://artfct.dev/blog/what-is-an-ai-artifact).

## How do you share Claude Code or Codex output through Artfct?

Sharing finished output across tools takes one plugin install per agent and a single browser sign-in—nothing to host yourself and no API key to paste.

1. **Connect Claude Code and Codex to the same workspace.** Follow the [Claude Code setup guide](https://artfct.dev/connect/connect-claude-code) (`/plugin marketplace add artfct-dev/artfct-plugin`, then `/plugin install artfct@artfct` and sign in from `/mcp`) and the [Codex setup guide](https://artfct.dev/connect/connect-codex) (`codex plugin marketplace add artfct-dev/artfct-plugin`, `codex plugin add artfct@artfct`, then `codex mcp login artfct`).
2. **Publish the finished output.** Ask Claude Code or Codex to publish the report, mockup, table, or decision brief to Artfct. The agent saves the deliverable and returns a team-scoped link that opens in any browser after sign-in.
3. **Update in place when the work changes.** When a teammate or another agent revises the deliverable, it checks the current version first and publishes the update to the same URL. The link pasted in Slack, a pull request, or a spec stays current, and earlier versions remain available in history.
4. **Let the next agent search and cite it.** When search is enabled on the workspace, a colleague in Codex, Claude Code, Cursor, or ChatGPT asks their agent to check what the team already published. The agent finds the link and reads the text directly, rather than rebuilding the same analysis from scratch. Teams running verification workflows use the same pattern to keep proof attached to pull requests, as described in [artfct-pstack](https://artfct.dev/blog/artfct-pstack).

## What about teammates using Cursor, ChatGPT, Claude app, or VS Code?

Most teams do not stop at terminal agents. Every tool on the [agent setup hub](https://artfct.dev/connect) connects to the same team workspace so non-engineering teammates and other editors can open, search, and cite what Claude Code or Codex published:

| Tool | How it connects | Setup guide |
| --- | --- | --- |
| **Cursor** | Local Artfct plugin or one-click MCP install | [Connect Cursor](https://artfct.dev/connect/connect-cursor) |
| **ChatGPT** | Custom MCP server in ChatGPT Plugins (OAuth) | [Connect ChatGPT](https://artfct.dev/connect/connect-chatgpt) |
| **Claude app & Cowork** | Artfct plugin from `artfct-dev/artfct-plugin` | [Connect Claude app](https://artfct.dev/connect/connect-claude) |
| **VS Code (Copilot)** | Install plugin from source (`https://github.com/artfct-dev/artfct-plugin`) | [Connect VS Code](https://artfct.dev/connect/connect-vscode) |
| **Antigravity** | `agy plugin install https://github.com/artfct-dev/artfct-plugin` | [Connect Antigravity](https://artfct.dev/connect/connect-antigravity) |

## Which other cross-tool workflows use the same pattern?

For teams working across other tool pairings, see the dedicated guides for [sharing Cursor output with teammates in ChatGPT](https://artfct.dev/blog/share-cursor-output-with-chatgpt-team), [sharing work between ChatGPT and Claude](https://artfct.dev/blog/share-work-between-chatgpt-and-claude), and [sharing VS Code Copilot and Antigravity output](https://artfct.dev/blog/share-copilot-antigravity-agent-output).

## What this does not do

- Artfct does not replace vendor session sharing or live pair debugging. It holds finished outputs, not raw terminal scrollback or in-progress chat turns.
- It is not a model memory store or a shared brain. It stores and retrieves finished work rather than changing how a model reasons.
- Each teammate connects their own tools with their own browser sign-in. One person's approval does not connect a colleague's terminal.
- Team search requires workspace indexing to be enabled; without indexing enabled, links still open in the browser, while agent search reports that search is not enabled yet.
- Single-page HTML artifacts are capped at 1 MB, and multi-file bundles are capped at 500 files and 8 MB (or the plan ceiling where lower). Arbitrary office documents and binary media files are out of scope.
- Team administrators can disable public links across the workspace, in which case requests for public sharing are refused.

## Questions

### How do I share a Claude Code session with a teammate?

Use `/export` inside Claude Code to copy the conversation to your clipboard or write it to a Markdown file (for example, `/export handoff.md`), or use `/copy` if only the last response is needed. On supported hosted team sessions, a team can also share the session link inside its organization. When teammates need to open a finished report, mockup, or spec without wading through the transcript, publish the finished output to Artfct and share the resulting link instead.

### Can someone without Claude open a shared Claude Code session?

A native Claude cloud session link is tied to Claude's workspace and access rules, whereas an exported Markdown file can be sent anywhere as plain text. If a colleague without Claude needs to open a rendered HTML report, dashboard, or mockup—or let their own Codex or Cursor agent search it—publish the output to Artfct, where teammates sign in to the team workspace in a browser or open a public link when team policy allows it.

### How do I share Codex output with my team?

For code changes, open a pull request as usual. For a session transcript, run `/export` inside the Codex terminal session or pull the rollout log from `~/.codex/sessions/`. For finished reports, tables, or visual handoffs that teammates need to read and reference across tools, connect Codex with the Artfct plugin and publish the deliverable to your team workspace.

### How can a teammate's AI agent read what my agent made?

Connect both tools to the same Artfct workspace and make sure workspace indexing is enabled. Once one agent publishes a team-shared artifact, a teammate's agent in Claude Code, Codex, Cursor, or ChatGPT can find it by topic and read its text—even if the two agents come from different vendors.

### Should I share the transcript or the result?

Share the transcript when the reasoning, failed attempts, or tool logs are the point—such as handing off an unfinished bug investigation to another engineer. Share the finished result when teammates need the decision, table, report, or mockup itself, because a standalone artifact is faster for people to read and safer for another agent to cite.
