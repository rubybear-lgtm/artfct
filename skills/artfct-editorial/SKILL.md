---
name: artfct-editorial
description: "Use when crafting flagship Artfct pages, launch briefs, or interactive team tools: structure, concrete numbers, visual hierarchy, and artfct:search discoverability."
---

# Editorial Craft for Flagship Artfct Pages

Use this brief when building a kept team page, launch brief, interactive tool, or flagship report that people will revisit and share.

## Structure and voice

- **Lead with the answer.** Open with a single plain-language takeaway, the date or version scope, and the primary visual or decision.
- **Concrete numbers over adjectives.** Name the latency, count, owner, or commit instead of vague qualifiers ("significantly faster", "seamless").
- **One idea per section.** Use scannable sentence-case headings, short paragraphs, and crisp tables where comparisons matter.

## Visual discipline

- Follow `get_guidance` topic `design` for team design-system lookup, `/__artfct/fonts/` pairings, and the 3-state `light-dark()` theme contract.
- Use whitespace and hairline borders (`1px solid var(--line)`) to group related controls; avoid nested boxes inside boxes.
- Keep interactive controls obvious: real `<button>` and `<select>` elements, visible `:focus-visible` outlines, clear loading and error states.

## Searchability and longevity

- Include `<meta name="description" content="...">` and `<meta name="artfct:search" content="...">` summarizing key entities, metrics, and decisions so visual or DB-backed pages stay findable via `search_artifacts`.
- Separate static chrome (`index.html`, `styles.css`, `app.js`) from live data (`data.json` or `/__artfct/db/`) so future updates touch data instead of rewriting layout.
