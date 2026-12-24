# Viewer Runtime (`/__artfct/runtime.js`, `data-theme`, `artfct.hot`)

Covers the viewer-to-iframe contract shipped in `RUB-684`:

1. **Theme sync (`artfct:theme`):** Opening `/a/{id}` in `show.tsx` subscribes to `useTheme()` and posts `{ type: 'artfct:theme', theme }` to `new URL(frameUrl).origin` on iframe load and on every theme toggle. Inside the iframe, `/__artfct/runtime.js` sets `document.documentElement.dataset.theme` (`light` | `dark`) or removes it (`system`), while ignoring messages from any origin other than `ARTFCT_APP_ORIGIN`.
2. **Same-origin reload survival (`artfct.hot`):** Before the 45s freshness poll calls `router.reload()`, `show.tsx` posts `{ type: 'artfct:before-reload' }` to `new URL(frameUrl).origin` and awaits `{ type: 'artfct:snapshot-ready' }` with a 150ms fallback timeout. The artifact stores its bounded JSON snapshot in its own `sessionStorage` (`artfct:hot:v1:<pathname>`), leaving the parent viewer's `sessionStorage` untouched.
3. **Graceful DB degradation (`artfct.use('db')`):** Calling `artfct.use('db')` on a non-DB artifact or `artfct.use('unknown')` resolves to `null` without throwing.
