---
slug: share-claude-code-codex-output-with-team
title: Share Claude Code or Codex output with your team
description: How to share Claude Code or Codex output with your team: a pull request for code, a session link for the transcript, and one library for finished work.
date: 2026-12-17
updated: 2026-12-30
tag: workflows
published: true
surface: feature-showcase
register: glean-formal
target: share Claude Code or Codex output with your team
---

To share Claude Code or Codex output with your team, match the method to what was made. Code goes in a pull request. A conversation goes out as a session link or an export, and both tools offer each. A finished report, spec or mockup goes to a shared library such as Artfct, where teammates and their AI tools can open and search it.

## Which option fits what Claude Code or Codex made?

One afternoon with a coding agent can produce a diff, a debugging transcript, a comparison table and a clickable mockup. Each has a different reader, so each needs a different route.

**A pull request** fits code, tests, configuration and repository documentation, because reviewers already work there. It is a poor fit for a report or mockup that a product manager should open without cloning a branch.

**A session link** fits the conversation itself, when another engineer needs to see how the agent got there. Both tools have one, with different limits:

| | Claude Code | Codex |
| --- | --- | --- |
| What can be shared | A cloud or Remote Control session. [`/remote-control`](https://code.claude.com/docs/en/remote-control) connects a running terminal session | A local thread, from the ChatGPT desktop app for macOS |
| What the link shows | The conversation, including later messages until sharing stops | A read-only snapshot that later messages do not change |
| Commands and tool output | Included | Left out, although file changes and diffs can appear |
| Who can open it | On Team and Enterprise, members of the organization, who also need access to any private repository a cloud session used. On Pro, Max and Ultra, anyone with the link who is signed in to Claude | In a workspace, its signed-in members, or only invited people and groups. On a personal account, anyone with the link |
| Source | [Claude Code documentation](https://code.claude.com/docs/en/share-sessions) | [Codex documentation](https://learn.chatgpt.com/docs/get-started-with-chatgpt) |

A Claude Code link can expose file contents and credentials that appeared along the way. Codex redacts known secret patterns, but messages, images and diffs can still hold sensitive details. In both cases, read the shared view before sending it.

**An export** fits a session you cannot share by link, or a reader who cannot open the link. `/export` saves the conversation as plain text in Claude Code and as [Markdown in Codex](https://learn.chatgpt.com/docs/developer-commands).

**A Claude artifact** fits a team that works mainly in Claude. On a paid Claude plan, Claude Code can publish a page, update it at the same link, and [share it](https://code.claude.com/docs/en/artifacts) with the organization or, where allowed, publicly. The page stays in Claude's own library, which other vendors' tools do not index (see [Artfct vs your AI tool's own sharing](https://artfct.dev/blog/artfct-vs-your-ai-tools-own-sharing)).

**A shared library** fits finished work that people need to open and other agents need to find. With [Artfct](https://artfct.dev), an agent in Claude Code or Codex publishes an HTML page or Markdown document to one team workspace. A revision keeps the same link.

## How do the options compare?

| What you want to share | Who needs it | Best option |
| --- | --- | --- |
| Code changes, tests and repository docs | Engineers reviewing a diff | Pull request |
| Debugging steps or prompt history | Another engineer picking up the problem | Session link or `/export` |
| An interactive page for people who use Claude | Colleagues in the same Claude organization | Claude artifact |
| Finished reports, specs, mockups or tables | Teammates and agents across several AI tools | Shared library (Artfct) |

For the line between raw chat history and a finished deliverable, see [what is an AI artifact](https://artfct.dev/blog/what-is-an-ai-artifact).

## How do you share Claude Code or Codex output through Artfct?

Sharing finished output across tools takes one install of [the Artfct plugin](https://artfct.dev/blog/artfct-plugin-v1-5) per agent and a browser sign-in. There is nothing to host yourself and no API key to paste. A free Artfct account covers one person; shared team workspaces require a paid plan or a 90-day trial ([plans and pricing](https://artfct.dev/#plans)).

1. **Connect Claude Code and Codex to the same workspace.** Follow the [Claude Code setup guide](https://artfct.dev/connect/connect-claude-code) and the [Codex setup guide](https://artfct.dev/connect/connect-codex). Each one installs a plugin and opens a browser sign-in.
2. **Publish the finished output.** Ask Claude Code or Codex to publish the report, mockup, table, or decision brief to Artfct. The agent saves the deliverable and returns a team-scoped link that opens in any browser after sign-in.
3. **Update in place when the work changes.** The owner, or a teammate who has been given edit access, publishes a revision to the same link. A link already pasted in Slack or a pull request then opens the latest version, and earlier versions stay in the history.
4. **Let the next agent search and cite it.** A colleague asks their own connected agent, in Codex or Claude Code for example, to check what the team already published. The agent finds the link and reads the text directly, so it can build on that work instead of starting over ([stopping AI tools from contradicting each other](https://artfct.dev/blog/stop-ai-tools-contradicting-each-other)). Teams running verification workflows use the same pattern to keep proof attached to pull requests, as described in [artfct-pstack](https://artfct.dev/blog/artfct-pstack).

## What about teammates using Cursor, ChatGPT, Claude app, or VS Code?

Anyone on the team can open a published page in a browser, whichever AI tool they use. To let their own tool search the library as well, they connect it to the same workspace. There are documented setup guides for [Cursor](https://artfct.dev/connect/connect-cursor), [ChatGPT](https://artfct.dev/connect/connect-chatgpt), the [Claude app](https://artfct.dev/connect/connect-claude), [VS Code](https://artfct.dev/connect/connect-vscode) and [Antigravity](https://artfct.dev/connect/connect-antigravity), with the rest on the [setup hub](https://artfct.dev/connect).

## Artfct vs. Artifacts (tryartifacts.com)

The names are close, and both connect to coding agents over remote MCP, but they do different jobs.

**Artifacts (`tryartifacts.com`)** is a collaborative workspace for editable files, such as spreadsheets, slide decks and documents, that teammates change in the browser.

**Artfct (`artfct.dev`)** is a versioned, searchable library for finished work, such as HTML reports, dashboards, mockups and verification proof. Pages are read-only in the browser, and people respond in comments.

Choose Artifacts when a team needs to edit office-style files together. Choose Artfct when finished pages from several AI tools need one place where people and agents can find them.

## Which other cross-tool workflows use the same pattern?

For teams working across editor and autonomous coding agents, see [sharing GitHub Copilot output with your team](https://artfct.dev/blog/share-github-copilot-output-with-team). Once several tools are producing finished work, see how to set up [AI artifact management](https://artfct.dev/blog/ai-artifact-management) across the team.

## What this does not do

- Artfct does not replace session sharing or live pair debugging. It holds finished output, not terminal scrollback.
- Each teammate connects their own tools with their own browser sign-in. One person's approval does not connect a colleague's terminal.
- Search covers what has been published to the library. It does not read chats or files left in other tools.
- Single-page HTML artifacts are capped at 1 MB, and multi-file bundles are capped at 500 files and 8 MB (or the plan ceiling where lower). General office documents and binary media files are out of scope.
- Team administrators can disable public links across the workspace, in which case requests for public sharing are refused.

## Questions

### Can I share a Codex session with a teammate?

Yes, as a read-only snapshot. In the ChatGPT desktop app for macOS, open the local Codex thread, select **Share**, and copy the link. The snapshot does not update as the thread continues, and it does not give anyone access to the project or computer. A teammate cannot fork the thread from it, but can attach the snapshot to a new thread. From the terminal, `/export` saves the full conversation as Markdown instead.

### How do I share a Claude Code session with a teammate?

For a cloud or Remote Control session, select **Share** at the top of the session, choose **Team** or **Public**, whichever the plan offers, and copy the link. If the session is running in a terminal, run `/remote-control` in it first. That starts a Remote Control session with the conversation so far, which can then be shared. Remote Control needs a paid Claude plan and a claude.ai sign-in, and on Team and Enterprise an Owner must turn it on. Without it, use `/export` to save the conversation, or `/copy` for the last response. Setting the session back to **Private** stops sharing.

### Can two people use the same Claude Code session?

A shared link lets a teammate read a Claude Code session, and Anthropic's documentation describes it only as reading. It covers cloud and Remote Control sessions, and `/remote-control` turns a running terminal session into one of those. To hand the work over, share the branch along with the transcript or a short written summary, and let the teammate start a session of their own.

### Can someone without Claude open a shared Claude Code session?

No. Opening a session link requires signing in to Claude. An exported transcript can be sent to anyone as a file, and a Claude artifact that has been shared publicly opens without an account.

### Can Claude Code read what Codex made, and the other way around?

Partly. The Codex terminal can [import recent Claude Code chats](https://learn.chatgpt.com/docs/import) with `/import`, up to 50 from the last 30 days, which suits one person moving between the two tools on their own machine. Work committed to a shared repository is visible to both. For reports and other finished output, connect both tools to one Artfct workspace, and either agent can find and read what the other published.

### Should I share the transcript or the result?

Share the transcript when the reasoning, failed attempts or tool logs are the point, such as an unfinished bug investigation. Share the result when a teammate needs the decision, table or mockup, because it is faster to read and easier for another agent to cite.
