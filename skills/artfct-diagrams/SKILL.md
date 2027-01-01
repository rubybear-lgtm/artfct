---
name: artfct-diagrams
description: "Use when authoring inline SVG architecture diagrams, state machines, or sequence flows in Artfct pages: viewBox sizing, currentColor theming, accessible figures, and strict CSP safety."
---

# Diagrams in Artfct Pages

Use hand-authored inline SVG for architecture maps, state machines, sequence flows, and system boundaries.

## Authoring rules

- **Explicit `viewBox`.** Always declare `viewBox="0 0 <w> <h>"` with `width="100%"`, and set `height: auto` in CSS (`style="height: auto"`; `height="auto"` is not a valid SVG attribute and logs a console error), so the diagram scales cleanly across `360px`, `720px`, and desktop viewports.
- **Theme-aware strokes and fills.** Use `currentColor` and CSS custom properties (`var(--ink)`, `var(--muted)`, `var(--surface)`, `var(--line)`, `var(--accent)`) so the SVG adapts automatically to light and dark themes. Never hardcode light-only `#000` text on transparent backgrounds.
- **CSP and safety.** Never put `<script>` or `<foreignObject>` inside `<svg>`. Use plain `<text>`, `<tspan>`, `<rect>`, `<path>`, `<line>`, and `<marker>` elements.
- **Labeled relationships.** Every arrow needs a short verb label (`reads`, `validates`, `writes`) and a clear `<marker>` arrowhead. Keep line crossings minimal and align boxes on a consistent 8px or 16px grid.
- **Accessible wrapper.** Wrap every diagram in `<figure>` with a descriptive `<figcaption>`, and put `role="img"` plus an explicit `aria-label` (or `<title>`) on the `<svg>` element.

## Minimal pattern

```html
<figure class="diagram">
    <svg
        viewBox="0 0 640 180"
        width="100%"
        style="height: auto"
        role="img"
        aria-label="Request flow from browser to engine to storage"
    >
        <defs>
            <marker
                id="arrow"
                viewBox="0 0 10 10"
                refX="9"
                refY="5"
                markerWidth="6"
                markerHeight="6"
                orient="auto-start-reverse"
            >
                <path d="M 0 1 L 10 5 L 0 9 z" fill="currentColor" />
            </marker>
        </defs>
        <rect
            x="20"
            y="56"
            width="150"
            height="64"
            rx="8"
            fill="var(--surface)"
            stroke="var(--line)"
            stroke-width="1.5"
        />
        <text
            x="95"
            y="93"
            text-anchor="middle"
            fill="currentColor"
            font-size="14"
        >
            Browser
        </text>
        <line
            x1="170"
            y1="88"
            x2="245"
            y2="88"
            stroke="currentColor"
            stroke-width="1.5"
            marker-end="url(#arrow)"
        />
        <text
            x="207"
            y="78"
            text-anchor="middle"
            fill="var(--muted)"
            font-size="12"
        >
            HTTPS
        </text>
        <rect
            x="250"
            y="56"
            width="150"
            height="64"
            rx="8"
            fill="var(--surface)"
            stroke="var(--accent)"
            stroke-width="1.5"
        />
        <text
            x="325"
            y="93"
            text-anchor="middle"
            fill="currentColor"
            font-size="14"
        >
            Engine
        </text>
    </svg>
    <figcaption>
        Isolated artifact origins route directly through the engine.
    </figcaption>
</figure>
```
