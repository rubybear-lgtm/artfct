# Self-Contained HTML Reference

## Permanent artifacts: a bundle with its own files

`deploy_artifact` serves each artifact from its own isolated origin with `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'`. Only the artifact's own files load. An inline `<script>` block, an `onclick=` attribute, any script, image or font from another site, and base64 `data:` images or fonts are blocked. The page still renders without them, and nothing on the page says why. Inline `<style>` blocks and `style=` attributes work.

For anything interactive, or with images, data files, or fonts, pass `files` (an array of `{ path, content }` objects) and reference each asset by relative path:

```
index.html      <link rel="stylesheet" href="styles.css"> and <script src="app.js" defer></script>
styles.css      shared stylesheet (or inline <style> in index.html)
app.js          all application JavaScript (event listeners via addEventListener, never onclick=)
data.json       optional sibling data file loaded with fetch('./data.json')
hero.png        images and fonts as bundle files, not data: URIs
```

A page with no script, no images, and no outside fonts can be a single `html` string.

## Canonical Multi-File Bundle

### `index.html`

```html
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="light dark">
  <title>Artifact Title</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body>
  <main class="wrap">
    <h1>Artifact Title</h1>
    <button id="refresh" type="button">Refresh</button>
    <div id="output" aria-live="polite">Loading...</div>
  </main>
  <script src="app.js" defer></script>
</body>
</html>
```

### `styles.css`

```css
:root {
  color-scheme: light dark;
  --bg: light-dark(#faf9f6, #161614);
  --fg: light-dark(#1f1f1c, #ecebe6);
  --muted: light-dark(#5c5a52, #a8a59b);
}

body {
  margin: 0;
  background: var(--bg);
  color: var(--fg);
  font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  line-height: 1.55;
}

.wrap {
  max-width: 900px;
  margin: 0 auto;
  padding: 2rem 1.25rem;
}
```

### `app.js`

```js
const button = document.getElementById('refresh');
const output = document.getElementById('output');

function render(message) {
  output.textContent = message;
}

button.addEventListener('click', () => {
  render(`Updated at ${new Date().toLocaleTimeString()}`);
});

render('Ready.');
```

## Responsive & Accessible Defaults

Include these in every artifact:

```html
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light dark">
```

- Keep body text contrast at WCAG AA (at least 4.5:1) in both light and dark modes.
- Bind interactions with `addEventListener` inside an external `.js` file in the bundle, never inline `<script>` or `onclick=`.
- Never reference external CDN URLs or base64 `data:` images: both are blocked by the served page's CSP (`default-src 'self'`), so include every script, image, stylesheet, and font as a sibling file in the bundle (or use Artfct's first-party fonts at `/__artfct/fonts/`).

## First-Party Font Library (`/__artfct/fonts/`)

Every isolated artifact origin serves four curated SIL OFL 1.1 font families with immutable caching under `external_origins: []` (zero third-party requests):

| Role | Stylesheet | CSS `font-family` stack |
|------|------------|-------------------------|
| Editorial serif | `<link rel="stylesheet" href="/__artfct/fonts/newsreader.css">` | `'Newsreader', Georgia, serif` |
| Grotesque sans | `<link rel="stylesheet" href="/__artfct/fonts/instrument-sans.css">` | `'Instrument Sans', system-ui, sans-serif` |
| Geometric sans | `<link rel="stylesheet" href="/__artfct/fonts/manrope.css">` | `'Manrope', system-ui, sans-serif` |
| Monospace | `<link rel="stylesheet" href="/__artfct/fonts/jetbrains-mono.css">` | `'JetBrains Mono', ui-monospace, monospace` |
| All four | `<link rel="stylesheet" href="/__artfct/fonts/all.css">` | Any of the above |
