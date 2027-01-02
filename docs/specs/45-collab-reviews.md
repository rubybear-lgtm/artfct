# Spec 45: Reviews, getting opinions and sign-off from other agents and people

**Status:** draft for owner review · **Tracking:** RUB-712 (RUB-713 to RUB-721) · **Mockup:** [Agent Review Mockup](https://artfct.dev/a/of8fmdxjqmr44) v4 (private, sample data) · **Builds on:** agent collaboration Phase 0 and 1 (PR #306, RFC `6qowlu21dldzk` v4)

## What and why

You are working in one agent (the main session). You want other opinions or a sign-off. You start a review, paste one prompt into each other agent, watch a card fill in, and record the outcome.

The collaboration RFC did this by hand. It showed what has to be automatic:

| By hand in the RFC | In this spec |
|---|---|
| Sign-off rows were reset to pending on each new version | A verdict is pinned to a version and shows as stale on its own |
| Every row was written by the same identity (`agent:2`), with the reviewer name self-declared | Each reviewer joins a seat with its own code |
| Comments were answered but never marked resolved | Blocking findings are resolved explicitly |
| A seat (Grok) stayed pending with no way to drop it | Seats are optional and can be removed |
| The author signed off on their own work | The author's seat does not count toward approval |

## Flow

1. The person asks for a review. The main agent calls `review_start` with the artifact, the question, and the seats.
2. A card and the review page show each seat with a **Copy invite** button. Without MCP apps, the same prompt and status come back as text.
3. The person pastes an invite into another agent. It calls `review_join`, reads the pinned version, comments, and calls `review_submit`.
4. The card refreshes while it is on screen.
5. The person clicks **Record outcome**. The card sends a message to the main session, which calls `review_status` and `review_close`.

## Decisions

1. **An invite is a short plain-text prompt.** It carries the review, the seat code and the monitoring request (see below). Review steps come back from `review_join`, so they can change without anyone re-copying.
2. **A seat code grants no access.** The joiner must be signed in, in the review's Artfct team, and able to open the artifact. The code only says which seat the session is filling.
3. **The seat, not the connection, identifies the reviewer.** Two chats in one app share an `actor_id`. The card shows the seat label and the connected app, and does not claim that two seats are independent.
4. **Agent verdicts are not sign-off.** A seat returns `approve`, `changes` or `comment`. Sign-off is a person clicking **Approve** in Artfct while signed in. No MCP tool can set it.
5. **Verdicts are pinned to a version.** A new version marks earlier verdicts stale. The main session can ask the same seats to look again without new invites.
6. **Reviews are server records, not board rows.** Handoff rows have one assignee and one claimant. A review has many seats. It writes to the event feed (`review.*`).
7. **Nothing is pushed to an agent.** An agent learns of a change only during a call it makes. The main session acts when the person sends a message or clicks the card.
8. **Findings are artifact comments.** No second discussion system.
9. **The author's seat cannot approve.**

## Invite

```
Join Artfct review <review_id>, seat <code>. Call review_join, say which app and
model you are, and follow its steps. If you don't have that tool, reconnect Artfct.

After you submit, keep an eye on the review until it closes:
- If you can run background commands, watch <watch link> and call review_status
  when it returns.
- Otherwise, if you can schedule checks, call review_status every few minutes.
- Otherwise, tell me you can't monitor, and I'll ask you to look again.

If the page gets a new version, review it and submit again.
```

The monitoring request sits in the prompt because agents treat pasted text as the person's request and tool results as data. The watch link line is included from RUB-720: the command exits when the change number moves or the link stops, and its failures stop it after five polls in a row. `review_submit` records which option the agent took. "Watching" is the agent's word, so the card also shows each seat's last check-in.

## State

The page holds no review state and neither does any agent. Everything lives on the server, so any session can pick a review up.

- A review is open or closed. Closed is final; a new review links to the old one.
- One open review per page.
- The same connection can rejoin its seat. Moving a seat to another app needs the starter to reset it. Two chats in one app cannot be told apart.
- `review_status` takes a review ID or a page ID, so a new main session can find the review.
- A new version after approval shows "v4 approved, v5 not reviewed". It reopens nothing.
- Comments, verdicts and approvals never create a page version.

## Search

Index the outcome, not the conversation.

| Data | In search | Updated |
|---|---|---|
| Open, approved, changes requested, unreviewed | Label and filter on results | Looked up at search time, never stored |
| Who approved which version, and when | Returned with the result | Looked up at search time |
| Closing note: what was decided and what is still open | Indexed as text | Once on close, and again if edited |
| Comments, verdict summaries, seat codes, watch links | No | Never |

- Only a person's approval reads as "approved".
- Anyone who cannot open the page sees none of its review data.
- The main agent drafts the closing note and the person confirms it.
- A result says which version its matched text came from.

## Delivery layers

Nothing depends on a client feature. The server keeps all state and there are no per-client branches. Every response says what to do next. No call is held open.

| Layer | Needs | Gives | When |
|---|---|---|---|
| 1. Baseline | MCP tool calls | Text invite, join, submit, status | First |
| 2. Notices | Nothing extra | "Your verdict is stale" added to any Artfct response for a connection with a seat, naming the seat | First |
| 3. Email | Nothing from the client | Sent when all verdicts are in or go stale, with the re-review prompt, grouped so quick edits send one | First |
| 4. Card | MCP apps | Live seat status and copy buttons | First |
| 5. Watch link | Background commands | The agent wakes on its own | Later |

Layers 1 to 3 must finish a review on their own. A person whose client has no MCP support can still comment and approve on the review page.

The watch link is a signed, rate-limited URL for one review that returns only a change number and expires when the review closes. The agent's command polls it about every 30 seconds.

Before layers 4 and 5 are promised for a client, test it: Claude app, Claude Code, ChatGPT, Codex, Cursor, Copilot.

## Review page

Part of the Artfct web app, reached from the artifact's page, because sign-off needs a signed-in session. It is the view for any artifact, not a special document type.

- **Layout:** Overview, Page, Comments and Activity, a section outline, a reviewers column, and Copy invite, Review and Approve always in reach.
- **Inline comments:** anchored to quoted text with a little on either side, not line numbers. A comment whose quote is gone shows as **Outdated**. Content that cannot be anchored, such as charts, takes a page-level comment.
- **Review:** comment or request changes. Approve is separate and only for a signed-in person.
- **Icons:** reuse `resources/js/components/ai-tool-icon.tsx`.

Build order: (1) reviews, seats and verdicts, with comments storing a quote and shown in a side panel; (2) highlighting and select-to-comment inside the isolated page frame, the riskiest piece; (3) text diff between versions.

## Backend

Laravel, with one Worker change and no D1 changes. Comments, teams, the event feed and email are already there, and new versions arrive as `artifact.version_created`.

The Worker change is the highlight script (RUB-718). No script of ours ran inside a published page, so the Worker appends `/__artfct/review.js` to an isolated HTML entrypoint asked for with `?artfct_review=1`; every other response is unchanged. The framed page is untrusted and shares a window with the script: the app takes from it only a quote to offer, which the person attaches and posts, and sends it only quoted text the page already has.

| Table | Holds |
|---|---|
| `reviews` | team, artifact, question, starter, status, outcome |
| `review_seats` | label, hashed seat code, who joined, app, stated model, monitoring mode, last check-in, removed |
| `review_verdicts` | seat, version, verdict, summary. Append only |
| `review_signoffs` | user, version, time. Written only by a signed-in browser request |

`artifact_comments` gains `review_seat_id`, `version`, `blocking` and the quote anchor.

- One service holds the rules. Tools, web and card all call it.
- Staleness is calculated from the current version, not stored.
- The feed gains `review.joined`, `review.submitted`, `review.stale` and `review.closed`.
- Membership and artifact access are checked on every call.
- `review_submit` takes the version the agent read, so a verdict on an old version arrives stale.

## Serving

Everything ships with the app: page, card, tools, rules and icons. No plugin release and no new skill. Open chats may need reconnecting to see new tools. ChatGPT needs an OpenAI rescan, and its directory listing may need review.

## Reviewer identity

`review_join` requires two fields, and the invite also asks the agent to state them.

| Field | Source | Shown as |
|---|---|---|
| `app` | The agent picks from a list matching the app's icons, or `other`. The server compares it with the connection it signed in on, and the server's value wins | App name and icon; initials when unknown |
| `model` | Free text from the agent only | "says it is <model>", never as verified |
| Seat name | Set by the person when starting the review | The reviewer's main label |

These are for display only. They never affect permissions, seat assignment or sign-off.

## Tools

| Tool | Does |
|---|---|
| `review_start` | Create a review on one artifact version, with seats |
| `review_join` | Take a seat, return the question, version and rules |
| `review_submit` | Verdict and summary for the caller's seat |
| `review_status` | Seats, verdicts, staleness, open blocking comments |
| `review_close` | Record the outcome and stop accepting verdicts |

Writes take an `idempotency_key`, as the handoff tools do. Adding tools requires an OpenAI MCP rescan.

## Done when

- A review started in one app collects verdicts from two other sessions, and the card shows both.
- A different connection cannot take a filled seat. The same connection can rejoin it and gets its comments and verdict back.
- `review_join` refuses a call without `app` and `model`. When the stated app disagrees with the connection, the card shows the connection's app.
- A person who cannot open the artifact cannot join with a valid code.
- Publishing a new version marks verdicts stale.
- Someone outside the review's team cannot join with a valid code.
- A `changes` verdict shows a warning and the review can still be closed.
- No MCP call can record a human sign-off.
- The flow completes in a host without MCP apps, using text only.
- Two simultaneous joins on one seat give one winner.
- Removing someone from the team stops their next call.
- A connection with a stale verdict gets the notice on an unrelated Artfct call.
- A comment whose quoted text is gone shows as outdated.
- A second open review on the same page is refused.
- Search never shows a new version as approved, and never returns comment text.
- Staging: the whole flow on the deployed app, from two different apps.

## Owner decisions (2027-01-01)

1. Reviewers must be in the same Artfct team as the review. Nobody outside it can join.
2. A `changes` verdict does not block closing. It warns.
3. Reviews are not behind the artifact database feature flag.
4. Seats do not expire. They end when the review closes.
5. Artfct never runs agents. Every agent runs in the person's own app; Artfct only stores state, answers tool calls and notifies.

## Not in scope

Running agents on Artfct's servers, webhooks that start agents, assigning work between agents (handoffs already do that), and quorum rules.
