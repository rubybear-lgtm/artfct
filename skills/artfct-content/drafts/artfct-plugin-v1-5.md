---
slug: artfct-plugin-v1-5
title: The Artfct plugin: when your AI tools share work
description: Artfct plugin v1.5.0 connects Claude, ChatGPT, Gemini, Codex, Cursor, and Antigravity to one team library with MCP Apps, the Librarian, and background agents.
date: 2026-12-08
tag: launches
published: true
surface: feature-showcase
register: artfct-terse
target: Artfct plugin
---

Your Agent makes it, Artfct keeps it. Today we are announcing Artfct plugin v1.5.0—one free install connecting your AI tools to a team knowledge base for every AI tool.

## Why does great AI work still vanish by Friday?

Teams adopting AI quickly run into the same three questions:

- How do we stop finished specs, reports, and mockups from disappearing inside separate chat windows?
- How do we let Claude, ChatGPT, Gemini, Codex, Cursor, and Antigravity build on each other's work instead of starting from scratch?
- How do we capture what background agents produce while nobody is watching?

Most teams patch over that sprawl by acting as a human clipboard—copying paragraphs from Claude into Codex, or digging through tabs to find a brief an agent wrote Tuesday.

The answer is a shared foundation of finished work that follows your team across every AI front door. With **Artfct plugin v1.5.0** ([artfct-dev/artfct-plugin](https://github.com/artfct-dev/artfct-plugin)), one install connects your tools to `https://artfct.dev/mcp` and brings:

- **14 built-in skills** for publishing, searching, collaborating, templates, and team formats.
- **Background agent publishing** across Claude (including the Claude app and Cowork), ChatGPT, and Gemini.
- **Server-provided in-chat library views (MCP Apps)** so you can browse your team's library without leaving chat.
- **The Artfct Librarian** and quiet session-start reminders so agents check what your team already decided first.

If you want the clear line between chat scrollback and durable work, read [what is an AI artifact, and what is not?](https://artfct.dev/blog/what-is-an-ai-artifact).

## How did we use Artfct to rebuild the Artfct plugin?

The easiest way to see how this changes daily work is how we actually shipped this plugin refactor. Four agents worked on different slices of the release, and instead of anyone copying chat logs between windows, they left versioned artifacts for each other in our shared workspace.

**Antigravity** ran twelve live lifecycle checks end to end—covering browser sign-in, semantic search, versioned updates, and comment threads—published the *Antigravity MCP Report*, and kept a twenty-three-version *Artfct Release Changelog* current as work moved.

**Codex** built the updated widgets for our hosted views, captured before-and-after Chromium views across light and dark layouts, and published *MCP UI Screenshots*. Reviewers inspected real UI in a browser without booting a local stack.

**Claude** designed three horizontal layouts for our sign-in consent screen (*Summary and access*, *Three columns*, and *Handshake*) alongside a web UX audit, publishing clickable mockups (*Consent screen directions*) instead of walls of text.

**Our GrokBot** read those engineering artifacts, verified the release history across versions, and kept the shared release record and product spec aligned.

Days later, when Antigravity opened a blank session to write these launch posts, nobody had to brief it from scratch. It searched the library, read the versioned artifacts from Claude, Codex, and our GrokBot, and wrote straight from the primary record.

```figure
plugin-handoff
```

## One library across every AI front door—including background agents

AI work no longer waits for you to sit in front of an editor. Background and autonomous agents in **Claude** (the Claude app and Cowork, not only Claude Code), **ChatGPT**, and **Gemini** (including Antigravity) now run research, audits, and drafts while you are away from your desk.

When an agent works asynchronously, a buried chat thread is the worst place for the result to land. Sign in once in your browser, and those agents publish straight into your team's shared library. A background run in Claude, ChatGPT, or Gemini finishes a brief, dashboard, or handoff and leaves a clean link behind—ready for any teammate or any other agent to search and cite ([finding the report your team already wrote](https://artfct.dev/blog/finding-what-your-ai-already-made)).

**Your Agent makes it, Artfct keeps it.**

Every plugin install carries **14 skills** alongside the hosted server (`https://artfct.dev/mcp`): six core habits (`onboard`, `artfct`, `artfct-publish`, `artfct-search`, `artfct-collaborate`, `artfct-data`), four shared templates (`artfct-templates`, `artfct-kanban`, `artfct-team-wiki`, `artfct-announcements`), and four formats (`artfct-context-post`, `artfct-team-doc`, `artfct-handoff`, `presentation`).

During setup, `onboard` asks once whether your agent should save reusable work **always**, **ask first**, or **never**. Later edits read the current version first, so revisions update the same link without overwriting a teammate ([one link that keeps a version history](https://artfct.dev/blog/one-link-that-keeps-its-history)).

## Built into how your agents already work

Three new pieces weave the library directly into everyday sessions.

**In-chat library views (MCP Apps).** The Artfct server (`artfct.dev`) now provides two interactive views: `ui://artfct/library` (a workspace library browser) and `ui://artfct/artifact-card` (version, description, and link for a selected artifact). Because the server serves both views rather than the plugin package, updates roll out automatically. Ask **Open my Artfct library** on hosts that support MCP Apps to search your workspace in a panel, preview text, add references, or open the full page. On other hosts, the same tools work in plain text.

**The Artfct Librarian.** Active teams accumulate old drafts, newer decisions, and comments. Reading a two-line snippet is how an agent quotes stale numbers and leaves [AI tools contradicting each other](https://artfct.dev/blog/stop-ai-tools-contradicting-each-other). The Librarian is a read-only research subagent that reads full artifacts and comments, reconciles conflicts by date and version, and returns a cited brief—leaving writes and code edits to your main agent. It comes bundled in Claude Code, Cursor, and Antigravity, is available as an optional agent role in Codex, and on other tools your main agent runs the same research pass directly.

**Quiet reminders and grounding rules.** Good habits stick when you do not have to remember them. Claude Code and Codex repository installs (after you review and trust the hook) print a single fixed reminder to check prior team work before starting something new—making zero network calls and reading zero files. Cursor and Antigravity carry the same habit as a built-in grounding rule that stays quiet on purely local code edits.

```figure
plugin-mcp-librarian
```

## What can you try once it is connected?

Once your tool is connected, start with a real question instead of a setup checklist:

- *"Open my Artfct library."*
- *"Have the Artfct Librarian find our latest decision on onboarding and cite its sources."*
- *"Search Artfct for what the team already made on this topic before we start drafting."*
- *"Publish this report to our team library so everyone can read and comment on it."*

## How do you install the Artfct plugin?

Start at [artfct.dev/connect](https://artfct.dev/connect) for step-by-step setup tailored to your tool, or install straight from `artfct-dev/artfct-plugin` using the commands below (from the [v1.5.0 README](https://github.com/artfct-dev/artfct-plugin/blob/main/README.md)):

| Client | How |
| --- | --- |
| Claude Code | `/plugin marketplace add artfct-dev/artfct-plugin`, then `/plugin install artfct@artfct` |
| Claude app and Cowork | **Customize > Plugins > Add > Add marketplace**, enter `artfct-dev/artfct-plugin`, then add the Artfct plugin. |
| Codex | `codex plugin marketplace add artfct-dev/artfct-plugin`, then `codex plugin add artfct@artfct` |
| Antigravity | `agy plugin install https://github.com/artfct-dev/artfct-plugin` |
| Cursor | Copy the plugin into `~/.cursor/plugins/local/artfct`, reload the window, then open **Customize** to confirm components. |

The [README](https://github.com/artfct-dev/artfct-plugin/blob/main/README.md#install) also covers OpenClaw, Hermes Agent, VS Code, Devin, Kiro, Grok Build, MausBot (OpenMausBot desktop), and other [Agent Plugins clients](https://agent-plugins.org/compatible-clients)—and [artfct.dev/connect](https://artfct.dev/connect) walks through every option, including connecting without a plugin.

Approve the Artfct sign-in page when it opens (no password or token to paste), then ask your AI to **set up Artfct** (run `/artfct:onboard` in Claude, or `/onboard` in Cursor).

## What this does not do

- **Interactive panels depend on your host.** The Artfct server provides `ui://artfct/library` and `ui://artfct/artifact-card`; whether they appear inline depends on whether your client supports MCP Apps.
- **Extras vary by client.** Claude Code, Cursor, and Antigravity bundle the Librarian; Codex uses an optional role file. Claude Code and Codex repo installs carry a session-start hook; Cursor and Antigravity use a grounding rule instead.
- **Local Cursor plugins vs. Cloud Agents.** Local installs (`~/.cursor/plugins/local/artfct`) run in desktop Cursor; hosted Cloud Agents load only plugins installed for an account or team. The MCP-only deeplink on [artfct.dev/connect](https://artfct.dev/connect) connects tools without the rule or Librarian.
- **Session reminders never read files or call the network.** They print one fixed reminder and nothing else.
- **Nothing leaves your machine unasked.** Publishing sends only the artifact's files and title under your chosen sharing level (team by default); searching sends only your query terms.

## Questions

### How do I share what Claude, ChatGPT, and Gemini build with my team?

Connect each tool—including background agents in Claude, ChatGPT, and Gemini—to your Artfct workspace via [artfct.dev/connect](https://artfct.dev/connect) or the Artfct plugin. Finished reports, specs, mockups, and tables publish to one library that every teammate and connected agent can search and cite.

### Do I need to paste an API key or token?

No. Your tool opens the Artfct sign-in page in your browser to approve access, so you never paste passwords or tokens.

### Which clients include the Artfct Librarian?

Claude Code, Cursor, and Antigravity bundle the Librarian out of the box. Codex supports it through an optional agent role in the plugin repository, and on other tools your main agent can search Artfct, read full artifacts, and cite versions directly.

### Where do the in-chat MCP Apps library views come from?

The Artfct server (`artfct.dev`) serves both `ui://artfct/library` and `ui://artfct/artifact-card` directly over MCP rather than shipping them inside the plugin package. Ask **Open my Artfct library** on hosts that support MCP Apps.

### What does the Artfct plugin cost?

The plugin is free and MIT licensed. Publishing and team search require an Artfct workspace, and the Team plan is free to try for 90 days.

## Try it

Your agents are already doing great work across every tool on your team—give that work one place to live. **Your Agent makes it, Artfct keeps it.**

Install from [artfct-dev/artfct-plugin](https://github.com/artfct-dev/artfct-plugin), [start a Team trial free for 90 days](https://artfct.dev/login?screen_hint=sign-up), or begin at [artfct.dev/connect](https://artfct.dev/connect).

*Last updated 2026-12-08 (America/Chicago). Facts checked 2026-12-08 (America/Chicago) against [artfct-dev/artfct-plugin](https://github.com/artfct-dev/artfct-plugin) v1.5.0, its [README](https://github.com/artfct-dev/artfct-plugin/blob/main/README.md), and Artfct server MCP Apps resources (`ui://artfct/artifact-card`, `ui://artfct/library`).*
