//! First-party artifact viewer runtime served at `/__artfct/runtime.js` (RUB-684).
//!
//! Provides:
//! - `artfct.use('db')`: frozen, null-degrading client for `/__artfct/db/`
//! - `artfct.hot`: same-origin `sessionStorage` snapshot survival across freshness reloads
//! - `data-theme` synchronization from `ARTFCT_APP_ORIGIN`
//!
//! Strictly pins `event.origin === ARTFCT_APP_ORIGIN` (from `app_frame_ancestor`)
//! and never relaxes `script-src 'self'`.

use crate::artifact_origin::app_frame_ancestor;
use crate::runtime::{EngineEnv, EngineRequest, EngineResponse, HttpMethod};

pub(crate) const RUNTIME_JS_PATH: &str = "/__artfct/runtime.js";
const RUNTIME_CACHE_CONTROL: &str = "public, max-age=300";

const RUNTIME_BODY: &str = r#"(function () {
  'use strict';
  var DB_BASE = '/__artfct/db';
  var HOT_KEY = 'artfct:hot:v1:' + (window.location && window.location.pathname ? window.location.pathname : '/');
  var MAX_HOT_BYTES = 65536;
  var snapshotFn = null;
  var readyCallbacks = [];
  var restoredSnapshot = null;
  var restoredRead = false;

  function readRestored() {
    if (restoredRead) return restoredSnapshot;
    restoredRead = true;
    try {
      var raw = window.sessionStorage.getItem(HOT_KEY);
      if (raw !== null) {
        window.sessionStorage.removeItem(HOT_KEY);
        restoredSnapshot = JSON.parse(raw);
      }
    } catch (_) {
      restoredSnapshot = null;
    }
    return restoredSnapshot;
  }

  function applyTheme(theme) {
    var root = document.documentElement;
    if (!root) return;
    if (theme === 'light' || theme === 'dark') {
      root.dataset.theme = theme;
    } else if (theme === 'system') {
      delete root.dataset.theme;
    }
  }

  window.addEventListener('message', function (event) {
    if (!event || event.origin !== ARTFCT_APP_ORIGIN) return;
    var data = event.data;
    if (!data || typeof data !== 'object') return;

    if (data.type === 'artfct:theme') {
      applyTheme(data.theme);
      return;
    }

    if (data.type === 'artfct:before-reload') {
      if (typeof snapshotFn === 'function') {
        try {
          var state = snapshotFn();
          if (state !== undefined) {
            var encoded = JSON.stringify(state);
            if (typeof encoded === 'string' && encoded.length <= MAX_HOT_BYTES) {
              window.sessionStorage.setItem(HOT_KEY, encoded);
            }
          }
        } catch (_) {
          // Never block reload on snapshot errors.
        }
      }
      if (event.source && typeof event.source.postMessage === 'function') {
        try {
          event.source.postMessage({ type: 'artfct:snapshot-ready' }, ARTFCT_APP_ORIGIN);
        } catch (_) {
          // Ignore detached parent.
        }
      }
    }
  });

  function withVersion(path, ifVersion) {
    if (ifVersion === null || ifVersion === undefined) return path;
    var sep = path.indexOf('?') >= 0 ? '&' : '?';
    return path + sep + 'if_version=' + encodeURIComponent(String(ifVersion));
  }

  function fetchSession() {
    return window
      .fetch(DB_BASE + '/session', { headers: { 'X-Artfct-Db': '1' } })
      .then(function (res) {
        if (!res.ok) return null;
        return res.json().then(function (data) {
          if (!data || !data.token) return null;
          return data;
        });
      })
      .catch(function () {
        return null;
      });
  }

  function buildDbClient(session) {
    var token = session.token;
    var role = session.role || 'reader';
    var canWrite = role === 'writer';
    var refreshing = null;

    function refreshToken() {
      if (!refreshing) {
        refreshing = fetchSession().then(
          function (next) {
            refreshing = null;
            if (next && next.token) {
              token = next.token;
              return true;
            }
            return false;
          },
          function () {
            refreshing = null;
            return false;
          }
        );
      }
      return refreshing;
    }

    function send(method, path, body, ifVersion) {
      var headers = {
        Authorization: 'Bearer ' + token,
        'Content-Type': 'application/json',
        'X-Artfct-Db': '1',
      };
      return window.fetch(DB_BASE + withVersion(path, ifVersion), {
        method: method,
        headers: headers,
        body: body === undefined ? undefined : JSON.stringify(body),
      });
    }

    function req(method, path, body, ifVersion) {
      return send(method, path, body, ifVersion).then(function (res) {
        if (res.status === 401) {
          return refreshToken().then(function (ok) {
            if (!ok) return res;
            return send(method, path, body, ifVersion);
          });
        }
        return res;
      }).then(function (res) {
        return res.json().catch(function () { return null; }).then(function (payload) {
          return { ok: res.ok, status: res.status, data: payload };
        });
      });
    }

    return Object.freeze({
      role: role,
      isOwner: Boolean(session.is_owner),
      sharing: session.sharing || 'team',
      canWrite: canWrite,
      get: function (collection, id) {
        return req('GET', '/' + encodeURIComponent(collection) + '/' + encodeURIComponent(id));
      },
      list: function (collection, opts) {
        var params = [];
        if (opts && opts.limit) params.push('limit=' + encodeURIComponent(String(opts.limit)));
        if (opts && opts.cursor) params.push('cursor=' + encodeURIComponent(String(opts.cursor)));
        if (opts && opts.indexEq !== undefined && opts.indexEq !== null) {
          params.push('index_eq=' + encodeURIComponent(String(opts.indexEq)));
        }
        var qs = params.length ? '?' + params.join('&') : '';
        return req('GET', '/' + encodeURIComponent(collection) + qs);
      },
      set: function (collection, id, data, ifVersion) {
        return req('PUT', '/' + encodeURIComponent(collection) + '/' + encodeURIComponent(id), data, ifVersion);
      },
      update: function (collection, id, patch, ifVersion) {
        return req('PATCH', '/' + encodeURIComponent(collection) + '/' + encodeURIComponent(id), patch, ifVersion);
      },
      delete: function (collection, id, ifVersion) {
        return req('DELETE', '/' + encodeURIComponent(collection) + '/' + encodeURIComponent(id), undefined, ifVersion);
      },
      batch: function (writes) {
        return req('POST', '/batch', { writes: writes });
      },
    });
  }

  function useCapability(name) {
    if (name !== 'db') {
      return Promise.resolve(null);
    }
    return fetchSession().then(function (data) {
      if (!data) return null;
      return buildDbClient(data);
    });
  }

  var hot = Object.freeze({
    snapshot: function (fn) {
      snapshotFn = typeof fn === 'function' ? fn : null;
    },
    ready: function (fn) {
      if (typeof fn !== 'function') return;
      readyCallbacks.push(fn);
      fn(readRestored());
    },
  });

  window.artfct = Object.freeze({
    use: useCapability,
    hot: hot,
  });
})();
"#;

pub(crate) fn render_runtime_js(app_origin: &str) -> String {
    let origin_literal =
        serde_json::to_string(app_origin).unwrap_or_else(|_| "\"https://artfct.dev\"".to_string());
    format!("var ARTFCT_APP_ORIGIN = {origin_literal};\n{RUNTIME_BODY}")
}

pub(crate) fn runtime_js_route<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> Option<EngineResponse> {
    if req.path != RUNTIME_JS_PATH {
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

    let origin = app_frame_ancestor(env).unwrap_or_else(|| "https://artfct.dev".to_string());
    let body = if req.method == HttpMethod::Head {
        Vec::new()
    } else {
        render_runtime_js(&origin).into_bytes()
    };

    Some(
        EngineResponse::from_bytes(body, 200)
            .with_header("Content-Type", "text/javascript; charset=utf-8")
            .with_header("Cache-Control", RUNTIME_CACHE_CONTROL)
            .with_header("Content-Security-Policy", "default-src 'none'")
            .with_header("X-Content-Type-Options", "nosniff")
            .with_header("Referrer-Policy", "no-referrer"),
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn renders_runtime_with_pinned_origin_and_capabilities() {
        let js = render_runtime_js("https://staging.artfct.dev");
        assert!(js.contains("var ARTFCT_APP_ORIGIN = \"https://staging.artfct.dev\";"));
        assert!(js.contains("event.origin !== ARTFCT_APP_ORIGIN"));
        assert!(js.contains("artfct:before-reload"));
        assert!(js.contains("artfct:snapshot-ready"));
        assert!(js.contains("artfct:theme"));
        assert!(js.contains("window.artfct = Object.freeze"));
    }
}
