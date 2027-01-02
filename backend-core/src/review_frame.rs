//! The review page's highlight script (RUB-718), served at `/__artfct/review.js`.
//!
//! It is added to an artifact's HTML only when the app's review page asks for it
//! with `?artfct_review=1` on the artifact's own isolated origin. Every other
//! response is byte for byte what was published.
//!
//! The script shares its window with the artifact, so the app cannot trust
//! anything it receives from this frame. What the script does guarantee is that
//! it speaks only to, and listens only to, the parent at `ARTFCT_APP_ORIGIN`.

use crate::artifact_origin::app_frame_ancestor;
use crate::runtime::{EngineEnv, EngineRequest, EngineResponse, HttpMethod};

pub(crate) const REVIEW_JS_PATH: &str = "/__artfct/review.js";
const REVIEW_QUERY_PARAM: &str = "artfct_review";
const SCRIPT_TAG: &[u8] = b"<script src=\"/__artfct/review.js\"></script>";
const REVIEW_BODY: &str = include_str!("review_frame.js");

/// Appends the script tag when this response is the entrypoint HTML of an
/// isolated artifact that the review page asked for, and the environment names
/// the app that may talk to it. Appending leaves the published markup untouched;
/// the browser moves a trailing script into the body.
pub(crate) fn with_review_script(
    mut bytes: Vec<u8>,
    content_type: &str,
    req: &EngineRequest,
    is_isolated_entrypoint: bool,
    app_origin: Option<&str>,
) -> Vec<u8> {
    let asked = req.query_param(REVIEW_QUERY_PARAM).as_deref() == Some("1");
    if asked
        && is_isolated_entrypoint
        && app_origin.is_some()
        && content_type.starts_with("text/html")
    {
        bytes.extend_from_slice(SCRIPT_TAG);
    }
    bytes
}

pub(crate) fn render_review_js(app_origin: &str) -> String {
    let origin_literal =
        serde_json::to_string(app_origin).unwrap_or_else(|_| "\"https://artfct.dev\"".to_string());
    format!("(function (APP_ORIGIN) {{\n{REVIEW_BODY}}})({origin_literal});\n")
}

pub(crate) fn review_js_route<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> Option<EngineResponse> {
    if req.path != REVIEW_JS_PATH {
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

    // Without a configured app there is nobody the script may talk to.
    let Some(origin) = app_frame_ancestor(env) else {
        return Some(EngineResponse::empty(404).with_header("Cache-Control", "no-store"));
    };
    let body = if req.method == HttpMethod::Head {
        Vec::new()
    } else {
        render_review_js(&origin).into_bytes()
    };

    Some(
        EngineResponse::from_bytes(body, 200)
            .with_header("Content-Type", "text/javascript; charset=utf-8")
            .with_header("Cache-Control", "public, max-age=300")
            .with_header("Content-Security-Policy", "default-src 'none'")
            .with_header("X-Content-Type-Options", "nosniff")
            .with_header("Referrer-Policy", "no-referrer"),
    )
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::runtime::RequestBody;

    fn request(query: Option<&str>) -> EngineRequest {
        EngineRequest {
            method: HttpMethod::Get,
            url: String::new(),
            path: "/p/abc/".to_string(),
            query: query.map(str::to_string),
            headers: Vec::new(),
            body: RequestBody::new(Vec::new()),
            peer_ip: None,
        }
    }

    const PAGE: &[u8] = b"<h1>ok</h1>";
    const APP: Option<&str> = Some("https://artfct.dev");

    fn served(query: Option<&str>, isolated: bool, app: Option<&str>, content_type: &str) -> bool {
        let bytes = with_review_script(PAGE.to_vec(), content_type, &request(query), isolated, app);
        assert!(bytes.starts_with(PAGE));
        bytes.len() > PAGE.len()
    }

    #[test]
    fn the_script_is_added_only_for_a_review_request_on_an_isolated_html_entrypoint() {
        let html = "text/html; charset=utf-8";
        assert!(served(Some("token=t&artfct_review=1"), true, APP, html));

        assert!(!served(Some("token=t"), true, APP, html));
        assert!(!served(None, true, APP, html));
        assert!(!served(Some("artfct_review=0"), true, APP, html));
        assert!(!served(Some("artfct_review=1"), false, APP, html));
        assert!(!served(Some("artfct_review=1"), true, None, html));
        assert!(!served(Some("artfct_review=1"), true, APP, "image/svg+xml"));
    }

    #[test]
    fn the_script_is_pinned_to_the_app_origin_both_ways() {
        let js = render_review_js("https://staging.artfct.dev");
        assert!(js.ends_with("})(\"https://staging.artfct.dev\");\n"));
        assert!(js.contains("if (event.origin !== APP_ORIGIN) {"));
        assert!(js.contains("if (event.source !== window.parent) {"));
        assert!(js.contains("window.parent.postMessage(message, APP_ORIGIN)"));
        assert_eq!(js.matches("postMessage").count(), 1);
    }
}
