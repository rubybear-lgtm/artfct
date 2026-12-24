//! First-party curated font library served under `/__artfct/fonts/` (RUB-680).
//!
//! Serves four SIL OFL 1.1 open-licensed variable Latin `.woff2` families and
//! their `@font-face` stylesheets directly from the engine so artifacts use
//! intentional typography under `external_origins: []` with zero third-party
//! requests. Requests under `/__artfct/fonts/` are matched strictly against a
//! static allowlist and never fall through to artifact R2/blob storage.

use crate::runtime::{EngineRequest, EngineResponse, HttpMethod};

pub(crate) const FONTS_PATH_PREFIX: &str = "/__artfct/fonts/";
const FONTS_CACHE_CONTROL: &str = "public, max-age=31536000, immutable";
const FONTS_CSP: &str = "default-src 'none'; sandbox";

const NEWSREADER_WOFF2: &[u8] = include_bytes!("../assets/fonts/newsreader-latin.woff2");
const NEWSREADER_ITALIC_WOFF2: &[u8] =
    include_bytes!("../assets/fonts/newsreader-latin-italic.woff2");
const INSTRUMENT_SANS_WOFF2: &[u8] = include_bytes!("../assets/fonts/instrument-sans-latin.woff2");
const MANROPE_WOFF2: &[u8] = include_bytes!("../assets/fonts/manrope-latin.woff2");
const JETBRAINS_MONO_WOFF2: &[u8] = include_bytes!("../assets/fonts/jetbrains-mono-latin.woff2");

const NEWSREADER_CSS: &str = concat!(
    "@font-face {\n",
    "  font-family: 'Newsreader';\n",
    "  font-style: normal;\n",
    "  font-weight: 200 800;\n",
    "  font-display: swap;\n",
    "  src: url('/__artfct/fonts/newsreader-latin.woff2') format('woff2');\n",
    "}\n",
    "@font-face {\n",
    "  font-family: 'Newsreader';\n",
    "  font-style: italic;\n",
    "  font-weight: 200 800;\n",
    "  font-display: swap;\n",
    "  src: url('/__artfct/fonts/newsreader-latin-italic.woff2') format('woff2');\n",
    "}\n",
);

const INSTRUMENT_SANS_CSS: &str = concat!(
    "@font-face {\n",
    "  font-family: 'Instrument Sans';\n",
    "  font-style: normal;\n",
    "  font-weight: 400 700;\n",
    "  font-display: swap;\n",
    "  src: url('/__artfct/fonts/instrument-sans-latin.woff2') format('woff2');\n",
    "}\n",
);

const MANROPE_CSS: &str = concat!(
    "@font-face {\n",
    "  font-family: 'Manrope';\n",
    "  font-style: normal;\n",
    "  font-weight: 200 800;\n",
    "  font-display: swap;\n",
    "  src: url('/__artfct/fonts/manrope-latin.woff2') format('woff2');\n",
    "}\n",
);

const JETBRAINS_MONO_CSS: &str = concat!(
    "@font-face {\n",
    "  font-family: 'JetBrains Mono';\n",
    "  font-style: normal;\n",
    "  font-weight: 100 800;\n",
    "  font-display: swap;\n",
    "  src: url('/__artfct/fonts/jetbrains-mono-latin.woff2') format('woff2');\n",
    "}\n",
);

struct FontAsset {
    content_type: &'static str,
    bytes: &'static [u8],
}

pub(crate) fn is_fonts_path(path: &str) -> bool {
    path.starts_with(FONTS_PATH_PREFIX) || path == "/__artfct/fonts"
}

fn lookup_asset(filename: &str) -> Option<FontAsset> {
    match filename {
        "newsreader.css" => Some(FontAsset {
            content_type: "text/css; charset=utf-8",
            bytes: NEWSREADER_CSS.as_bytes(),
        }),
        "instrument-sans.css" => Some(FontAsset {
            content_type: "text/css; charset=utf-8",
            bytes: INSTRUMENT_SANS_CSS.as_bytes(),
        }),
        "manrope.css" => Some(FontAsset {
            content_type: "text/css; charset=utf-8",
            bytes: MANROPE_CSS.as_bytes(),
        }),
        "jetbrains-mono.css" => Some(FontAsset {
            content_type: "text/css; charset=utf-8",
            bytes: JETBRAINS_MONO_CSS.as_bytes(),
        }),
        "newsreader-latin.woff2" => Some(FontAsset {
            content_type: "font/woff2",
            bytes: NEWSREADER_WOFF2,
        }),
        "newsreader-latin-italic.woff2" => Some(FontAsset {
            content_type: "font/woff2",
            bytes: NEWSREADER_ITALIC_WOFF2,
        }),
        "instrument-sans-latin.woff2" => Some(FontAsset {
            content_type: "font/woff2",
            bytes: INSTRUMENT_SANS_WOFF2,
        }),
        "manrope-latin.woff2" => Some(FontAsset {
            content_type: "font/woff2",
            bytes: MANROPE_WOFF2,
        }),
        "jetbrains-mono-latin.woff2" => Some(FontAsset {
            content_type: "font/woff2",
            bytes: JETBRAINS_MONO_WOFF2,
        }),
        _ => None,
    }
}

/// Handles `/__artfct/fonts/*` requests. Returns `None` for any path outside
/// the fonts prefix, and always returns a terminal response (never falling
/// through to artifact storage) for anything under `/__artfct/fonts`.
pub(crate) fn fonts_route(req: &EngineRequest) -> Option<EngineResponse> {
    if !is_fonts_path(&req.path) {
        return None;
    }

    if !matches!(req.method, HttpMethod::Get | HttpMethod::Head) {
        return Some(
            EngineResponse::empty(405)
                .with_header("Allow", "GET, HEAD")
                .with_header("Cache-Control", "no-store")
                .with_header("X-Content-Type-Options", "nosniff"),
        );
    }

    let filename = req.path.strip_prefix(FONTS_PATH_PREFIX).unwrap_or("");
    if filename == "all.css" {
        let mut combined = String::with_capacity(
            NEWSREADER_CSS.len()
                + INSTRUMENT_SANS_CSS.len()
                + MANROPE_CSS.len()
                + JETBRAINS_MONO_CSS.len(),
        );
        combined.push_str(NEWSREADER_CSS);
        combined.push_str(INSTRUMENT_SANS_CSS);
        combined.push_str(MANROPE_CSS);
        combined.push_str(JETBRAINS_MONO_CSS);
        let body = if req.method == HttpMethod::Head {
            Vec::new()
        } else {
            combined.into_bytes()
        };
        return Some(font_ok_response("text/css; charset=utf-8", body));
    }

    let Some(asset) = lookup_asset(filename) else {
        return Some(
            EngineResponse::empty(404)
                .with_header("Cache-Control", "no-store")
                .with_header("X-Content-Type-Options", "nosniff"),
        );
    };

    let body = if req.method == HttpMethod::Head {
        Vec::new()
    } else {
        asset.bytes.to_vec()
    };

    Some(font_ok_response(asset.content_type, body))
}

fn font_ok_response(content_type: &str, body: Vec<u8>) -> EngineResponse {
    EngineResponse::from_bytes(body, 200)
        .with_header("Content-Type", content_type)
        .with_header("Cache-Control", FONTS_CACHE_CONTROL)
        .with_header("Content-Security-Policy", FONTS_CSP)
        .with_header("X-Content-Type-Options", "nosniff")
        .with_header("Referrer-Policy", "no-referrer")
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::runtime::RequestBody;

    fn req(method: HttpMethod, path: &str) -> EngineRequest {
        EngineRequest {
            method,
            url: format!("https://acme--abc123def4567--prod.artfct.dev{path}"),
            path: path.to_string(),
            query: None,
            headers: Vec::new(),
            body: RequestBody::new(Vec::new()),
            peer_ip: None,
        }
    }

    fn get_req(path: &str) -> EngineRequest {
        req(HttpMethod::Get, path)
    }

    fn header<'a>(res: &'a EngineResponse, name: &str) -> Option<&'a str> {
        res.headers
            .iter()
            .find(|(k, _)| k.eq_ignore_ascii_case(name))
            .map(|(_, v)| v.as_str())
    }

    #[test]
    fn serves_all_curated_stylesheets_and_woff2_binaries_with_immutable_headers() {
        for css in [
            "newsreader.css",
            "instrument-sans.css",
            "manrope.css",
            "jetbrains-mono.css",
            "all.css",
        ] {
            let res = fonts_route(&get_req(&format!("/__artfct/fonts/{css}")))
                .expect("font stylesheet must match");
            assert_eq!(res.status, 200, "{css}");
            assert_eq!(
                header(&res, "Content-Type"),
                Some("text/css; charset=utf-8")
            );
            assert_eq!(header(&res, "Cache-Control"), Some(FONTS_CACHE_CONTROL));
            assert_eq!(header(&res, "Content-Security-Policy"), Some(FONTS_CSP));
            assert_eq!(header(&res, "X-Content-Type-Options"), Some("nosniff"));
            let text = std::str::from_utf8(&res.body).expect("utf-8 css");
            assert!(text.contains("@font-face"), "{css}");
            assert!(!text.contains("https://"), "no external origins in {css}");
        }

        for woff in [
            "newsreader-latin.woff2",
            "newsreader-latin-italic.woff2",
            "instrument-sans-latin.woff2",
            "manrope-latin.woff2",
            "jetbrains-mono-latin.woff2",
        ] {
            let res = fonts_route(&get_req(&format!("/__artfct/fonts/{woff}")))
                .expect("woff2 must match");
            assert_eq!(res.status, 200, "{woff}");
            assert_eq!(header(&res, "Content-Type"), Some("font/woff2"));
            assert_eq!(header(&res, "Cache-Control"), Some(FONTS_CACHE_CONTROL));
            assert!(res.body.starts_with(b"wOF2"), "{woff} must be valid WOFF2");
        }
    }

    #[test]
    fn refuses_path_traversal_and_unknown_filenames_without_fallthrough() {
        for bad in [
            "/__artfct/fonts",
            "/__artfct/fonts/",
            "/__artfct/fonts/../index.html",
            "/__artfct/fonts/%2e%2e/secret",
            "/__artfct/fonts/unknown.woff2",
            "/__artfct/fonts/subdir/manrope.css",
        ] {
            let res = fonts_route(&get_req(bad)).expect("must intercept and never fall through");
            assert_eq!(res.status, 404, "{bad}");
        }
    }

    #[test]
    fn rejects_non_get_methods_and_ignores_unrelated_paths() {
        let post = fonts_route(&req(HttpMethod::Post, "/__artfct/fonts/manrope.css"))
            .expect("must intercept POST");
        assert_eq!(post.status, 405);

        assert!(fonts_route(&get_req("/p/abc123/")).is_none());
        assert!(fonts_route(&get_req("/__artfct/db/cards")).is_none());
    }
}
