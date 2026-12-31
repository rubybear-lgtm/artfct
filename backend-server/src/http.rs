use std::collections::HashMap;
use std::io::Write;
use std::net::SocketAddr;
use std::sync::Arc;
use std::time::Duration;

use artfct_backend_core::events::{self, SignedEvent};
use artfct_backend_core::{
    BodyError, BodySource, EngineEnv, EngineRequest, EngineResponse, EventSink, HttpMethod,
    RequestBody,
};
use axum::body::{Body, HttpBody};
use axum::extract::{ConnectInfo, Extension, State};
use axum::http::{HeaderMap, HeaderName, HeaderValue, Method, StatusCode, Uri};
use axum::response::{IntoResponse, Response};
use axum::routing::get;
use axum::Router;
use chrono::{SecondsFormat, Utc};
use tokio::sync::{Notify, RwLock};

use crate::proxy::{TrustedProxies, TRUSTED_PROXIES_ENV};

use crate::pg::{PgAuthStore, PgSqlDb};
use crate::storage::ObjectStoreBlobStore;

struct AxumBody(Body);

#[async_trait::async_trait]
impl BodySource for AxumBody {
    async fn read(self: Box<Self>, max_bytes: usize) -> Result<Vec<u8>, BodyError> {
        let mut body = self.0;
        let mut bytes = Vec::new();
        while let Some(frame) =
            std::future::poll_fn(|cx| std::pin::Pin::new(&mut body).poll_frame(cx)).await
        {
            let frame = frame.map_err(|e| BodyError::Failed(e.to_string()))?;
            if let Some(data) = frame.data_ref() {
                if data.len() > max_bytes - bytes.len() {
                    return Err(BodyError::TooLarge);
                }
                bytes.extend_from_slice(data);
            }
        }
        Ok(bytes)
    }
}

#[derive(Clone)]
pub struct ReqwestEventSink {
    client: reqwest::Client,
    outbox_notify: Arc<Notify>,
}

impl ReqwestEventSink {
    pub fn new() -> Self {
        let client = reqwest::Client::builder()
            .timeout(Duration::from_secs(5))
            .build()
            .expect("reqwest client builds");
        Self {
            client,
            outbox_notify: Arc::new(Notify::new()),
        }
    }

    pub fn client(&self) -> &reqwest::Client {
        &self.client
    }

    pub fn outbox_notify(&self) -> Arc<Notify> {
        self.outbox_notify.clone()
    }
}

impl Default for ReqwestEventSink {
    fn default() -> Self {
        Self::new()
    }
}

impl EventSink for ReqwestEventSink {
    fn emit(&self, url: String, _secret: String, event: SignedEvent) {
        let client = self.client.clone();
        tokio::spawn(async move {
            let result = client
                .post(&url)
                .header("Content-Type", "application/json")
                .header("X-Artfct-Timestamp", event.timestamp.to_string())
                .header("X-Artfct-Signature", event.signature)
                .body(event.body)
                .send()
                .await;
            if let Err(error) = result {
                tracing::warn!(error = %error, url = %url, "event delivery failed");
            }
        });
    }

    fn emit_audit_jsonl(&self, line: &str) {
        let stdout = std::io::stdout();
        let mut handle = stdout.lock();
        let _ = writeln!(handle, "{line}");
        let _ = handle.flush();
    }

    fn wake_outbox(&self) {
        self.outbox_notify.notify_one();
    }
}

#[derive(Clone)]
pub struct ServerEnv {
    db: PgSqlDb,
    blobs: ObjectStoreBlobStore,
    auth: PgAuthStore,
    events: ReqwestEventSink,
    vars: Arc<HashMap<String, String>>,
    trusted_proxies: Arc<TrustedProxies>,
    /// Every running engine call holds a read guard.
    in_flight: Arc<RwLock<()>>,
}

impl ServerEnv {
    pub fn new(
        db: PgSqlDb,
        blobs: ObjectStoreBlobStore,
        auth: PgAuthStore,
        events: ReqwestEventSink,
        vars: HashMap<String, String>,
    ) -> Self {
        let trusted_proxies = vars
            .get(TRUSTED_PROXIES_ENV)
            .map(String::as_str)
            .unwrap_or_default()
            .parse()
            .unwrap_or_else(|error| panic!("{TRUSTED_PROXIES_ENV}: {error}"));
        Self {
            db,
            blobs,
            auth,
            events,
            vars: Arc::new(vars),
            trusted_proxies: Arc::new(trusted_proxies),
            in_flight: Arc::default(),
        }
    }

    pub fn from_process_env(db: PgSqlDb, blobs: ObjectStoreBlobStore, auth: PgAuthStore) -> Self {
        Self::new(
            db,
            blobs,
            auth,
            ReqwestEventSink::new(),
            std::env::vars().collect(),
        )
    }

    /// Waits for running engine calls, including those whose client has left.
    /// Call it once the server has stopped accepting requests.
    pub async fn wait_until_idle(&self) {
        drop(self.in_flight.write().await);
    }

    /// Delivers due `event_outbox` rows, signing each attempt with a fresh
    /// `X-Artfct-Timestamp`. Deletes an outbox row only on HTTP 2xx.
    pub async fn flush_outbox_once(&self) -> usize {
        let (Some(url), Some(secret)) = (
            self.var(events::EVENT_URL_ENV).filter(|v| !v.is_empty()),
            self.var(events::EVENT_SECRET_ENV).filter(|v| !v.is_empty()),
        ) else {
            return 0;
        };

        let now = Utc::now();
        let now_iso = now.to_rfc3339_opts(SecondsFormat::Millis, true);
        let due = match events::fetch_due_outbox_events(&self.db, &now_iso, 50).await {
            Ok(rows) => rows,
            Err(error) => {
                tracing::warn!(error = %error, "failed to read event_outbox");
                return 0;
            }
        };

        let mut delivered = 0usize;
        for row in due {
            let attempt_now = Utc::now();
            let signed =
                events::sign_unsigned_body(&secret, attempt_now.timestamp(), &row.unsigned_body);
            let res = self
                .events
                .client()
                .post(&url)
                .header("Content-Type", "application/json")
                .header("X-Artfct-Timestamp", signed.timestamp.to_string())
                .header("X-Artfct-Signature", signed.signature)
                .body(signed.body)
                .send()
                .await;

            match res {
                Ok(resp) if resp.status().is_success() => {
                    if let Err(error) = events::delete_outbox_event(&self.db, &row.event_id).await {
                        tracing::warn!(event_id = %row.event_id, error = %error, "failed to delete delivered outbox row");
                    } else {
                        delivered += 1;
                    }
                }
                Ok(resp) => {
                    let status = resp.status();
                    let delay = events::outbox_backoff_secs(row.attempts);
                    let next_iso = (Utc::now() + chrono::Duration::seconds(delay))
                        .to_rfc3339_opts(SecondsFormat::Millis, true);
                    tracing::warn!(event_id = %row.event_id, status = %status, retry_in_secs = delay, "outbox delivery non-2xx");
                    let _ = events::record_outbox_failure(&self.db, &row.event_id, &next_iso).await;
                }
                Err(error) => {
                    let delay = events::outbox_backoff_secs(row.attempts);
                    let next_iso = (Utc::now() + chrono::Duration::seconds(delay))
                        .to_rfc3339_opts(SecondsFormat::Millis, true);
                    tracing::warn!(event_id = %row.event_id, error = %error, retry_in_secs = delay, "outbox delivery failed");
                    let _ = events::record_outbox_failure(&self.db, &row.event_id, &next_iso).await;
                }
            }
        }
        delivered
    }

    /// Spawns a background task that drains `event_outbox` on wake-up and every
    /// 2 seconds so failed deliveries recover automatically after outages.
    pub fn spawn_outbox_worker(&self) -> tokio::task::JoinHandle<()> {
        let env = self.clone();
        let notify = self.events.outbox_notify();
        tokio::spawn(async move {
            loop {
                let _ = env.flush_outbox_once().await;
                tokio::select! {
                    _ = notify.notified() => {},
                    _ = tokio::time::sleep(Duration::from_secs(2)) => {},
                }
            }
        })
    }
}

impl EngineEnv for ServerEnv {
    type Db = PgSqlDb;
    type Blobs = ObjectStoreBlobStore;
    type Auth = PgAuthStore;
    type Events = ReqwestEventSink;

    fn var(&self, key: &str) -> Option<String> {
        self.vars.get(key).cloned()
    }

    fn db(&self) -> &Self::Db {
        &self.db
    }

    fn blobs(&self) -> &Self::Blobs {
        &self.blobs
    }

    fn auth(&self) -> &Self::Auth {
        &self.auth
    }

    fn events(&self) -> &Self::Events {
        &self.events
    }
}

pub fn build_router(env: ServerEnv) -> Router {
    Router::new()
        .route("/healthz", get(healthz))
        .fallback(handle_engine_request)
        .with_state(env)
}

async fn healthz(State(env): State<ServerEnv>) -> impl IntoResponse {
    match sqlx::query("SELECT 1").execute(env.db.pool()).await {
        Ok(_) => (
            StatusCode::OK,
            axum::Json(serde_json::json!({"status": "ok"})),
        ),
        Err(error) => {
            tracing::error!(error = %error, "healthz database check failed");
            (
                StatusCode::SERVICE_UNAVAILABLE,
                axum::Json(serde_json::json!({"status": "error"})),
            )
        }
    }
}

fn convert_method(method: &Method) -> HttpMethod {
    match *method {
        Method::GET => HttpMethod::Get,
        Method::POST => HttpMethod::Post,
        Method::PUT => HttpMethod::Put,
        Method::PATCH => HttpMethod::Patch,
        Method::DELETE => HttpMethod::Delete,
        Method::HEAD => HttpMethod::Head,
        Method::OPTIONS => HttpMethod::Options,
        ref other => HttpMethod::Other(other.as_str().to_string()),
    }
}

fn collect_headers(
    headers: &HeaderMap,
    authority: Option<&str>,
) -> (Vec<(String, String)>, String) {
    let mut header_pairs = Vec::with_capacity(headers.len());
    let mut cookies: Vec<&str> = Vec::new();
    let mut has_host = false;
    let mut host_value: Option<String> = None;

    for (name, value) in headers.iter() {
        let Ok(v) = value.to_str() else {
            continue;
        };
        let name_str = name.as_str();
        if name_str.eq_ignore_ascii_case("cookie") {
            cookies.push(v);
            continue;
        }
        if name_str.eq_ignore_ascii_case("host") {
            has_host = true;
            host_value = Some(v.to_string());
        }
        header_pairs.push((name_str.to_string(), v.to_string()));
    }
    if !cookies.is_empty() {
        header_pairs.push(("cookie".to_string(), cookies.join("; ")));
    }
    let host = host_value
        .or_else(|| authority.map(str::to_string))
        .unwrap_or_else(|| "localhost".to_string());
    if !has_host && authority.is_some() {
        header_pairs.push(("host".to_string(), host.clone()));
    }
    (header_pairs, host)
}

async fn handle_engine_request(
    State(env): State<ServerEnv>,
    connect_info: Option<Extension<ConnectInfo<SocketAddr>>>,
    method: Method,
    uri: Uri,
    headers: HeaderMap,
    body: Body,
) -> Response {
    let (header_pairs, host) = collect_headers(&headers, uri.authority().map(|a| a.as_str()));
    let peer_ip = connect_info.map(|Extension(ConnectInfo(addr))| {
        let forwarded_for = headers
            .get_all("x-forwarded-for")
            .iter()
            .map(|value| value.to_str().unwrap_or_default());
        env.trusted_proxies
            .client_ip(addr.ip(), forwarded_for)
            .to_string()
    });
    let scheme = env
        .var("ARTFCT_PUBLIC_BASE_URL")
        .and_then(|base| base.split_once("://").map(|(s, _)| s.to_ascii_lowercase()))
        .filter(|s| s == "https" || s == "http")
        .unwrap_or_else(|| "https".to_string());
    let path = uri.path().to_string();
    let query = uri.query().map(str::to_string);
    let path_and_query = uri
        .path_and_query()
        .map(|pq| pq.as_str())
        .unwrap_or(path.as_str());
    let full_url = format!("{scheme}://{host}{path_and_query}");

    let engine_req = EngineRequest {
        method: convert_method(&method),
        url: full_url,
        path,
        query,
        headers: header_pairs,
        body: RequestBody::new(AxumBody(body)),
        peer_ip,
    };
    // hyper drops this future when the client disconnects. The engine call has
    // its own task so that it still reaches the code that releases its locks.
    let in_flight = env.in_flight.clone().read_owned().await;
    let engine_call = tokio::spawn(async move {
        let _in_flight = in_flight;
        artfct_backend_core::handle_request(engine_req, &env).await
    });
    match engine_call.await {
        Ok(engine_res) => into_axum_response(engine_res),
        Err(error) => {
            tracing::error!(error = %error, "engine call failed");
            StatusCode::INTERNAL_SERVER_ERROR.into_response()
        }
    }
}

fn into_axum_response(response: EngineResponse) -> Response {
    let status = StatusCode::from_u16(response.status).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR);
    let mut headers = HeaderMap::new();
    for (name, value) in response.headers {
        if let (Ok(h_name), Ok(h_value)) = (
            HeaderName::from_bytes(name.as_bytes()),
            HeaderValue::from_str(&value),
        ) {
            headers.append(h_name, h_value);
        }
    }
    (status, headers, response.body).into_response()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn coalesces_multiple_cookie_headers_and_uses_authority_fallback() {
        let mut headers = HeaderMap::new();
        headers.append(
            HeaderName::from_static("cookie"),
            HeaderValue::from_static("other=1"),
        );
        headers.append(
            HeaderName::from_static("cookie"),
            HeaderValue::from_static("artfct_access=tok1"),
        );
        headers.append(
            HeaderName::from_static("cookie"),
            HeaderValue::from_static("artfct_access=tok2"),
        );

        let (pairs, host) = collect_headers(&headers, Some("org--abc.artfct.test"));
        assert_eq!(host, "org--abc.artfct.test");
        let cookie_values: Vec<&str> = pairs
            .iter()
            .filter(|(k, _)| k.eq_ignore_ascii_case("cookie"))
            .map(|(_, v)| v.as_str())
            .collect();
        assert_eq!(
            cookie_values,
            vec!["other=1; artfct_access=tok1; artfct_access=tok2"]
        );
        let host_values: Vec<&str> = pairs
            .iter()
            .filter(|(k, _)| k.eq_ignore_ascii_case("host"))
            .map(|(_, v)| v.as_str())
            .collect();
        assert_eq!(host_values, vec!["org--abc.artfct.test"]);
    }

    #[test]
    fn prefers_explicit_host_header_over_authority() {
        let mut headers = HeaderMap::new();
        headers.insert(
            HeaderName::from_static("host"),
            HeaderValue::from_static("explicit.artfct.test"),
        );
        let (pairs, host) = collect_headers(&headers, Some("authority.artfct.test"));
        assert_eq!(host, "explicit.artfct.test");
        let host_values: Vec<&str> = pairs
            .iter()
            .filter(|(k, _)| k.eq_ignore_ascii_case("host"))
            .map(|(_, v)| v.as_str())
            .collect();
        assert_eq!(host_values, vec!["explicit.artfct.test"]);
    }
}
