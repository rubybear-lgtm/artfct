---
slug: share-work-between-chatgpt-and-claude
title: How to share work between ChatGPT and Claude
description: Half your team uses ChatGPT and half uses Claude. Compare shared links, Claude Artifacts, and a shared library so both tools read the same work.
date: 2026-12-17
tag: workflows
published: true
surface: feature-showcase
register: glean-formal
target: share work between chatgpt and claude
---

When part of a team works in ChatGPT and the rest works in Claude, neither assistant can search or open the other's chat history. Native shared links and Claude Artifacts work inside one app, while a shared team library such as Artfct gives both tools one place to publish, search, and cite finished reports, tables, and mockups.

## Why do ChatGPT and Claude teams end up duplicating work?

Product, marketing, operations, and strategy teams rarely standardize on a single AI assistant. One teammate drafts a competitive breakdown in Claude, while a colleague opens ChatGPT the next morning to prepare a launch brief on the exact same topic.

Because ChatGPT cannot read Claude's chats and Claude cannot read ChatGPT's conversations, the second assistant starts from a blank slate. The team loses time rebuilding the same research—and worse, ships two documents with conflicting numbers and messaging.

## How do built-in sharing features compare with a shared library?

Each AI app offers built-in sharing, and each has a clear boundary:

- **ChatGPT shared conversation links.** Useful for sending a read-only snapshot of a chat thread to a colleague. The link captures the whole back-and-forth rather than a clean deliverable, cannot be updated in place when numbers change, and cannot be searched by Claude.
- **Claude Artifacts.** Useful for viewing standalone documents, diagrams, and interactive previews beside a Claude chat ([Claude Artifacts overview](https://support.anthropic.com/en/articles/9487310-what-are-artifacts-and-how-do-i-use-them)). They remain tied to Claude, so a teammate in ChatGPT cannot search or pull them into a conversation automatically.
- **Copying into a shared drive or team doc.** Keeps prose readable by humans, but breaks interactive dashboards and prototypes, requires manual re-uploading on every revision, and still leaves both AI assistants unable to find the latest version unless someone pastes it back into chat.
- **A shared team library (Artfct).** Both Claude and ChatGPT connect to the same team workspace. Either assistant publishes finished work on request and returns one team link. When search is enabled on the workspace, the other assistant can find and read that work directly without anyone copying and pasting.

| Approach | Easy for any teammate to open | Updates on the same link | Searchable from both ChatGPT and Claude |
| --- | --- | --- | --- |
| ChatGPT shared link | Yes (chat snapshot) | No | No |
| Built-in Claude Artifact | Yes (inside Claude) | Within Claude | No |
| Manual copy to docs or Slack | Yes (static text only) | Manual | No |
| Shared team library (Artfct) | Yes (browser link) | Yes (versioned) | Yes (with search enabled) |

## How do you connect both ChatGPT and Claude to Artfct?

Setup takes a normal browser sign-in in each app, with no API keys to copy and nothing to host yourself:

1. **Connect Claude (web, desktop, or Cowork).** Follow the [Claude app setup guide](https://artfct.dev/connect/connect-claude): open **Customize → Plugins → Add → Add marketplace**, enter `artfct-dev/artfct-plugin`, add the Artfct plugin, and approve the sign-in in your browser. (On plans without plugin support, add `https://artfct.dev/mcp` as a custom connector under **Customize → Connectors**.)
2. **Connect ChatGPT.** Follow the [ChatGPT setup guide](https://artfct.dev/connect/connect-chatgpt): in ChatGPT on the web, open **ChatGPT Plugins**, select `+`, choose **Add custom MCP server**, enter `https://artfct.dev/mcp` with OAuth, select **Create as a plugin**, and approve the browser sign-in.
3. **Publish finished work from either tool.** When a brief, comparison table, slide deck, or dashboard is ready, ask Claude or ChatGPT to publish it to Artfct. Team sharing is the default, so every member of the workspace can open the link.
4. **Search before starting new work.** Before drafting a follow-up in the other assistant, ask it to check Artfct for what the team already published. It brings back summaries, excerpts, and links so new work builds on the existing record.

## How do revisions and access control work across both apps?

Visibility and version history belong to the artifact rather than to whichever chat app created it. Three sharing levels exist—**private**, **team** (default), and **public** (which team administrators can turn off workspace-wide)—and access is checked on every visit ([who sees what your AI makes](https://artfct.dev/blog/who-sees-what-your-ai-makes)).

When someone revises a report from either Claude or ChatGPT, the assistant checks the current version first and publishes the update to the exact same link without overwriting a teammate's newer edit ([one link that keeps its history](https://artfct.dev/blog/one-link-that-keeps-its-history)).

## What if engineering teammates use coding tools too?

The same workspace connects coding tools alongside chat apps, so product, marketing, and engineering share one library. Teams can also read [how to share Cursor output with teammates in ChatGPT](https://artfct.dev/blog/share-cursor-output-with-chatgpt-team), [how to share Claude Code or Codex output with your team](https://artfct.dev/blog/share-claude-code-codex-output-with-team), or [how to share VS Code Copilot and Antigravity output](https://artfct.dev/blog/share-copilot-antigravity-agent-output). For the line between chat scrollback and a finished deliverable, see [what is an AI artifact](https://artfct.dev/blog/what-is-an-ai-artifact).

## What this does not do

- Artfct does not sync chat transcripts or memory notes between OpenAI and Anthropic. It shares finished artifacts—reports, tables, documents, dashboards, and mockups.
- It is not a memory feature for an AI model and not a collaborative word processor, and it does not change how ChatGPT or Claude reasons.
- Each teammate connects their own tools with their own browser sign-in. On ChatGPT Business, Enterprise, or Edu workspaces, an administrator may need to allow custom MCP servers first.
- Team search requires workspace indexing to be enabled; without indexing enabled, links still open in the browser while assistant search reports that search is not enabled yet.
- Single-page HTML artifacts are capped at 1 MB, and multi-file artifacts are capped at 500 files and 8 MB (or the plan limit where lower).

## Questions

### Can ChatGPT search an artifact that Claude published?

Yes. Once both tools are connected to the same Artfct workspace and search is enabled, ChatGPT can find team-shared artifacts published by Claude and read their text directly.

### Can Claude update a report that ChatGPT originally created?

Yes, when edit access allows it. Claude publishes the update as a new version under the same link while checking the current version so a teammate's newer edit is never overwritten.

### Does this replace Claude Artifacts or ChatGPT shared links?

No. Built-in Claude Artifacts remain convenient for quick in-chat previews, and ChatGPT shared links remain useful for sharing a raw conversation. Artfct is for finished work that teammates across both apps need to find, open, and update over time.

### Are artifacts published from ChatGPT or Claude public by default?

No. Team sharing is the default, so only signed-in members of the workspace can open them. Public links require explicit selection and can be disabled across the entire team by an administrator.

### Do both tools require copying API keys?

No. Both Claude and ChatGPT sign in through your browser, and administrators can view or revoke any connection from team settings.
