//! Production-path storage checks for an isolated local Wrangler Worker.
//!
//! These tests are ignored by default. They require all of
//! `ARTFCT_INTEGRATION_BASE_URL`, `ARTFCT_INTEGRATION_TOKEN`,
//! `ARTFCT_INTEGRATION_PERSIST_TO`, `ARTFCT_WRANGLER_BIN`, and
//! `ARTFCT_ARTIFACT_TOKEN_SECRET`, and `ARTFCT_GOVERNANCE_SECRET`, then run with:
//! `cargo test -p artfct-backend --test storage_integration -- --ignored`.
//!
//! The token secret is required rather than optional on purpose: it is what
//! the Worker verifies isolated-origin links with, so a run without it can
//! only silently skip the one test that proves a signed link opens. The stack
//! that owns these variables (`scripts/mcp-e2e-stack.sh`) always sets it.

use std::{env, error::Error, fs, process::Command, sync::OnceLock};

use ring::{digest, hmac};
use serde_json::{json, Value};

#[derive(Clone)]
enum DbTarget {
    Wrangler {
        persist_to: String,
        wrangler: String,
    },
    Postgres {
        database_url: String,
        storage_url: Option<String>,
    },
}

fn pg_handle() -> &'static tokio::runtime::Handle {
    static HANDLE: OnceLock<tokio::runtime::Handle> = OnceLock::new();
    HANDLE.get_or_init(|| {
        let (tx, rx) = std::sync::mpsc::channel();
        std::thread::spawn(move || {
            let rt = tokio::runtime::Builder::new_multi_thread()
                .worker_threads(1)
                .enable_all()
                .build()
                .expect("pg helper runtime");
            let _ = tx.send(rt.handle().clone());
            loop {
                std::thread::park();
            }
        });
        rx.recv().expect("pg helper runtime handle")
    })
}

fn pg_block_on<F>(fut: F) -> F::Output
where
    F: std::future::Future + Send + 'static,
    F::Output: Send + 'static,
{
    let handle = pg_handle();
    std::thread::spawn(move || handle.block_on(fut))
        .join()
        .expect("pg helper thread panicked")
}

fn pg_pool(database_url: &str) -> Result<&'static sqlx::PgPool, Box<dyn Error>> {
    static POOL: OnceLock<sqlx::PgPool> = OnceLock::new();
    if let Some(pool) = POOL.get() {
        return Ok(pool);
    }
    let url = database_url.to_string();
    let pool = pg_block_on(async move {
        let options: sqlx::postgres::PgConnectOptions = url.parse()?;
        sqlx::postgres::PgPoolOptions::new()
            .max_connections(4)
            .after_connect(|conn, _| {
                Box::pin(async move {
                    sqlx::query("SET search_path TO artfct_engine")
                        .execute(conn)
                        .await?;
                    Ok(())
                })
            })
            .connect_with(options)
            .await
    })?;
    let _ = POOL.set(pool);
    Ok(POOL.get().expect("pool initialized"))
}

fn pg_row_to_json(row: &sqlx::postgres::PgRow) -> Result<Value, Box<dyn Error>> {
    use sqlx::{Column, Row, TypeInfo, ValueRef};
    let mut map = serde_json::Map::with_capacity(row.columns().len());
    for (idx, col) in row.columns().iter().enumerate() {
        let raw = row.try_get_raw(idx)?;
        let value = if raw.is_null() {
            Value::Null
        } else {
            match col.type_info().name() {
                "BOOL" => Value::Bool(row.try_get::<bool, _>(idx)?),
                "INT2" => Value::from(row.try_get::<i16, _>(idx)?),
                "INT4" => Value::from(row.try_get::<i32, _>(idx)?),
                "INT8" => Value::from(row.try_get::<i64, _>(idx)?),
                "FLOAT4" => Value::from(f64::from(row.try_get::<f32, _>(idx)?)),
                "FLOAT8" => Value::from(row.try_get::<f64, _>(idx)?),
                "JSON" | "JSONB" => row.try_get::<sqlx::types::Json<Value>, _>(idx)?.0,
                _ => Value::String(row.try_get::<String, _>(idx)?),
            }
        };
        map.insert(col.name().to_string(), value);
    }
    Ok(Value::Object(map))
}

#[derive(Clone)]
struct Context {
    base: String,
    token: String,
    org: String,
    db: DbTarget,
    /// `ARTFCT_ARTIFACT_TOKEN_SECRET` on the live engine: the key it
    /// verifies `<artifact_id>.<expires_at>.<hmac>` link tokens with.
    token_secret: String,
    /// The Worker's `ARTFCT_ARTIFACT_ORIGIN_SUFFIX`, defaulting to the
    /// production `.artfct.dev` exactly as `artifact_origin_suffix` does.
    origin_suffix: String,
    /// `ARTFCT_GOVERNANCE_SECRET` configured on the isolated local Worker.
    governance_secret: String,
    /// `ARTFCT_INTEGRATION_MEMBER_TOKEN`: a plain Member of `org`. Optional,
    /// because a stack that predates the sharing tests does not mint one; a
    /// test that needs it skips with `Ok(())`.
    member_token: Option<String>,
    /// `ARTFCT_INTEGRATION_MEMBER2_TOKEN`: a second plain Member of `org`, the
    /// non-owner viewer in the private-visibility test.
    member2_token: Option<String>,
    /// `ARTFCT_INTEGRATION_OTHER_ORG_TOKEN`: an admin of the second seeded
    /// org, for cross-org refusals and the public + edit write.
    other_org_token: Option<String>,
    /// `ARTFCT_LIMITS_WRITE_SECRET`: the shared secret the internal
    /// org-settings and owner-backfill endpoints require.
    limits_secret: Option<String>,
    /// `ARTFCT_INTEGRATION_APP_ORIGIN`: the one origin an isolated artifact
    /// response may be framed by.
    app_origin: Option<String>,
}

fn optional_env(name: &str) -> Option<String> {
    env::var(name).ok().filter(|value| !value.is_empty())
}

fn require_context() -> Result<Context, Box<dyn Error>> {
    context().ok_or_else(|| {
        "storage integration env is unset; run via scripts/mcp-e2e-stack.sh (or set ARTFCT_INTEGRATION_*)"
            .into()
    })
}

fn require_member_pair(context: &Context) -> Result<(&str, &str), Box<dyn Error>> {
    match (
        context.member_token.as_deref(),
        context.member2_token.as_deref(),
    ) {
        (Some(owner), Some(viewer)) => Ok((owner, viewer)),
        _ => Err(
            "ARTFCT_INTEGRATION_MEMBER_TOKEN and ARTFCT_INTEGRATION_MEMBER2_TOKEN are required for this test"
                .into(),
        ),
    }
}

fn require_member_and_other_org(context: &Context) -> Result<(&str, &str), Box<dyn Error>> {
    match (
        context.member_token.as_deref(),
        context.other_org_token.as_deref(),
    ) {
        (Some(owner), Some(other)) => Ok((owner, other)),
        _ => Err(
            "ARTFCT_INTEGRATION_MEMBER_TOKEN and ARTFCT_INTEGRATION_OTHER_ORG_TOKEN are required for this test"
                .into(),
        ),
    }
}

fn require_sharing_actors(context: &Context) -> Result<(&str, &str, &str), Box<dyn Error>> {
    match (
        context.member_token.as_deref(),
        context.member2_token.as_deref(),
        context.other_org_token.as_deref(),
    ) {
        (Some(owner), Some(viewer), Some(other)) => Ok((owner, viewer, other)),
        _ => Err(
            "ARTFCT_INTEGRATION_MEMBER_TOKEN, MEMBER2_TOKEN and OTHER_ORG_TOKEN are required for this test"
                .into(),
        ),
    }
}

fn require_limits_secret(context: &Context) -> Result<&str, Box<dyn Error>> {
    context
        .limits_secret
        .as_deref()
        .ok_or_else(|| "ARTFCT_LIMITS_WRITE_SECRET is required for this test".into())
}

fn require_member_token(context: &Context) -> Result<&str, Box<dyn Error>> {
    context
        .member_token
        .as_deref()
        .ok_or_else(|| "ARTFCT_INTEGRATION_MEMBER_TOKEN is required for this test".into())
}

fn context() -> Option<Context> {
    let pg_url = optional_env("ARTFCT_INTEGRATION_DATABASE_URL");
    let common = [
        "ARTFCT_INTEGRATION_BASE_URL",
        "ARTFCT_INTEGRATION_TOKEN",
        "ARTFCT_ARTIFACT_TOKEN_SECRET",
        "ARTFCT_GOVERNANCE_SECRET",
    ];
    let wrangler_names = ["ARTFCT_INTEGRATION_PERSIST_TO", "ARTFCT_WRANGLER_BIN"];
    let any_common = common.iter().any(|name| env::var_os(name).is_some());
    let any_wrangler = wrangler_names
        .iter()
        .any(|name| env::var_os(name).is_some());
    if !any_common && !any_wrangler && pg_url.is_none() {
        return None;
    }
    for name in common {
        assert!(
            env::var_os(name).is_some(),
            "storage integration requires {name}"
        );
    }
    let db = if let Some(database_url) = pg_url {
        assert!(
            !any_wrangler,
            "set either ARTFCT_INTEGRATION_DATABASE_URL or Wrangler vars, not both"
        );
        DbTarget::Postgres {
            database_url,
            storage_url: optional_env("ARTFCT_INTEGRATION_STORAGE_URL"),
        }
    } else {
        assert!(
            env::var_os(wrangler_names[0]).is_some() && env::var_os(wrangler_names[1]).is_some(),
            "storage integration requires ARTFCT_INTEGRATION_PERSIST_TO and ARTFCT_WRANGLER_BIN (or ARTFCT_INTEGRATION_DATABASE_URL)"
        );
        DbTarget::Wrangler {
            persist_to: env::var(wrangler_names[0]).expect("persistence path is configured"),
            wrangler: env::var(wrangler_names[1]).expect("Wrangler binary is configured"),
        }
    };
    let base = env::var(common[0]).expect("base URL is configured");
    assert!(
        !base.to_ascii_lowercase().contains("artfct.dev"),
        "refusing storage integration against production"
    );
    Some(Context {
        base: base.trim_end_matches('/').to_string(),
        token: env::var(common[1]).expect("token is configured"),
        org: env::var("ARTFCT_INTEGRATION_ORG").unwrap_or_else(|_| "default".to_string()),
        db,
        token_secret: env::var(common[2]).expect("artifact token secret is configured"),
        governance_secret: env::var(common[3]).expect("governance secret is configured"),
        origin_suffix: env::var("ARTFCT_ARTIFACT_ORIGIN_SUFFIX")
            .ok()
            .filter(|value| !value.is_empty())
            .unwrap_or_else(|| ".artfct.dev".to_string()),
        member_token: optional_env("ARTFCT_INTEGRATION_MEMBER_TOKEN"),
        member2_token: optional_env("ARTFCT_INTEGRATION_MEMBER2_TOKEN"),
        other_org_token: optional_env("ARTFCT_INTEGRATION_OTHER_ORG_TOKEN"),
        limits_secret: optional_env("ARTFCT_LIMITS_WRITE_SECRET"),
        app_origin: optional_env("ARTFCT_INTEGRATION_APP_ORIGIN"),
    })
}

fn sha256(bytes: &[u8]) -> String {
    digest::digest(&digest::SHA256, bytes)
        .as_ref()
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
}

fn unique_html(label: &str) -> Vec<u8> {
    format!(
        "<!doctype html><html><body><h1>{label}-{}</h1></body></html>",
        std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .expect("clock is after epoch")
            .as_nanos()
    )
    .into_bytes()
}

fn permanent_payload(bytes: &[u8], provenance: Value) -> Value {
    permanent_payload_with_tier(bytes, provenance, "public")
}

fn permanent_payload_with_tier(bytes: &[u8], provenance: Value, tier: &str) -> Value {
    let hash = sha256(bytes);
    json!({
        "mode": "permanent", "tier": tier, "title": "Storage integration",
        "description": "Storage integration", "thumbnail": "https://example.com/thumbnail.png",
        "preview_blurred": false,
        "manifest": {"entrypoint": "index.html", "external_origins": [], "files": [{
            "path": "index.html", "content_type": "text/html; charset=utf-8", "size_bytes": bytes.len(), "sha256": hash
        }]},
        "provenance": provenance
    })
}

/// The isolated origin `isolated_artifact_hostname` in backend/src/lib.rs and
/// `ArtifactAccessLink::isolatedHostname` in Laravel both build for one
/// artifact: `<tenant-slug>--<artifact-id><suffix>`.
fn isolated_origin(tenant_slug: &str, artifact_id: &str, suffix: &str) -> String {
    format!("{tenant_slug}--{artifact_id}{suffix}")
}

/// `<artifact_id>.<expires_at_unix>.<hmac_sha256_hex>` over
/// `<artifact_id>.<expires_at_unix>` — the token `mint_access_token` in
/// backend/src/lib.rs mints and `ArtifactAccessLink::mintToken` mirrors, built
/// here with the same key so the live Worker's `verify_access_token` is what
/// decides whether it is valid.
fn mint_access_token(secret: &str, artifact_id: &str, expires_at_unix: i64) -> String {
    let message = format!("{artifact_id}.{expires_at_unix}");
    let key = hmac::Key::new(hmac::HMAC_SHA256, secret.as_bytes());
    let signature: String = hmac::sign(&key, message.as_bytes())
        .as_ref()
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect();
    format!("{message}.{signature}")
}

/// How many times a request is re-sent after a connection-level failure.
/// Five attempts, backing off 200ms, 400ms, 800ms and 1.6s, is past the
/// observed drop, which clears on the next request; a real outage still
/// fails the test after about three seconds.
const TRANSPORT_ATTEMPTS: u32 = 5;

/// Whether `error` is a connection-level failure — nothing the server
/// actually said — rather than a response it sent. `wrangler dev --local`
/// serves behind a proxy that intermittently drops a connection (the dev
/// session's log shows `Uncaught Error: Network connection lost.`; this side
/// sees `hyper::Error(IncompleteMessage)`), and the request that never got a
/// response is safe to repeat because every endpoint this suite uses is
/// idempotent by design: content-addressed creates, uploads, and deletes.
fn is_transport_failure(error: &reqwest::Error) -> bool {
    error.status().is_none() && !error.is_builder() && !error.is_decode()
}

async fn backoff(attempt: u32) {
    tokio::time::sleep(std::time::Duration::from_millis(200 * u64::from(attempt))).await;
}

/// Sends `request` until it answers or `TRANSPORT_ATTEMPTS` is exhausted.
/// How many times a request that hit the per-token rate limit is re-sent.
const RATE_LIMIT_RETRIES: u32 = 2;

async fn execute_with_retry(
    client: &reqwest::Client,
    request: &reqwest::Request,
) -> Result<reqwest::Response, reqwest::Error> {
    let mut attempt = 1;
    let mut rate_limited = 0;
    loop {
        let clone = request
            .try_clone()
            .expect("every body in this suite is buffered and therefore cloneable");
        match client.execute(clone).await {
            // The Worker allows 60 creates and version publishes per token per
            // minute, and this whole suite shares one token. A 429 here is the
            // limit working, not a failure: wait out the window and re-send.
            Ok(response)
                if response.status() == reqwest::StatusCode::TOO_MANY_REQUESTS
                    && rate_limited < RATE_LIMIT_RETRIES =>
            {
                rate_limited += 1;
                tokio::time::sleep(std::time::Duration::from_secs(61)).await;
            }
            Ok(response) => return Ok(response),
            Err(error) if attempt < TRANSPORT_ATTEMPTS && is_transport_failure(&error) => {
                backoff(attempt).await;
                attempt += 1;
            }
            Err(error) => return Err(error),
        }
    }
}

/// The client this suite makes every request with. A transport-level failure
/// re-sends the request instead of failing the test.
///
/// The retry used to cover one PUT in one test (`expired_incomplete_bundle_is_
/// cleaned_up`), which is why the rest of the suite kept failing on an
/// `IncompleteMessage` that landed on whichever request followed a
/// `wrangler d1 execute` CLI access to the same persisted database. Hosting it
/// in the client covers every call site, including body reads that are cut off
/// after the response headers arrived.
#[derive(Clone)]
struct RetryingClient {
    inner: reqwest::Client,
}

impl RetryingClient {
    fn new() -> Self {
        Self {
            inner: reqwest::Client::new(),
        }
    }

    fn get(&self, url: impl reqwest::IntoUrl) -> RetryingRequest {
        RetryingRequest {
            client: self.inner.clone(),
            builder: self.inner.get(url),
        }
    }

    fn options(&self, url: impl reqwest::IntoUrl) -> RetryingRequest {
        RetryingRequest {
            client: self.inner.clone(),
            builder: self.inner.request(reqwest::Method::OPTIONS, url),
        }
    }

    fn post(&self, url: impl reqwest::IntoUrl) -> RetryingRequest {
        RetryingRequest {
            client: self.inner.clone(),
            builder: self.inner.post(url),
        }
    }

    fn patch(&self, url: impl reqwest::IntoUrl) -> RetryingRequest {
        RetryingRequest {
            client: self.inner.clone(),
            builder: self.inner.patch(url),
        }
    }

    fn put(&self, url: impl reqwest::IntoUrl) -> RetryingRequest {
        RetryingRequest {
            client: self.inner.clone(),
            builder: self.inner.put(url),
        }
    }

    fn delete(&self, url: impl reqwest::IntoUrl) -> RetryingRequest {
        RetryingRequest {
            client: self.inner.clone(),
            builder: self.inner.delete(url),
        }
    }
}

/// One request under construction. Mirrors the `reqwest::RequestBuilder`
/// methods this suite uses, and builds the request once in `send` so a retry
/// re-executes an identical clone rather than rebuilding the chain.
struct RetryingRequest {
    client: reqwest::Client,
    builder: reqwest::RequestBuilder,
}

impl RetryingRequest {
    fn bearer_auth(mut self, token: &str) -> Self {
        self.builder = self.builder.bearer_auth(token);
        self
    }

    fn header(mut self, name: reqwest::header::HeaderName, value: &str) -> Self {
        self.builder = self.builder.header(name, value);
        self
    }

    fn json<T: serde::Serialize + ?Sized>(mut self, value: &T) -> Self {
        self.builder = self.builder.json(value);
        self
    }

    fn body(mut self, body: Vec<u8>) -> Self {
        self.builder = self.builder.body(body);
        self
    }

    async fn send(self) -> Result<RetryingResponse, reqwest::Error> {
        let request = self.builder.build()?;
        let response = execute_with_retry(&self.client, &request).await?;

        Ok(RetryingResponse {
            client: self.client,
            request,
            response,
        })
    }
}

/// A response whose body reads also retry: a transfer cut off after the
/// headers arrived is re-read by re-executing the same request.
struct RetryingResponse {
    client: reqwest::Client,
    request: reqwest::Request,
    response: reqwest::Response,
}

impl RetryingResponse {
    fn status(&self) -> reqwest::StatusCode {
        self.response.status()
    }

    fn headers(&self) -> &reqwest::header::HeaderMap {
        self.response.headers()
    }

    fn header(&self, name: &str) -> Option<&reqwest::header::HeaderValue> {
        self.response.headers().get(name)
    }

    fn error_for_status(self) -> Result<Self, reqwest::Error> {
        let Self {
            client,
            request,
            response,
        } = self;

        Ok(Self {
            client,
            request,
            response: response.error_for_status()?,
        })
    }

    async fn bytes(
        self,
    ) -> Result<impl AsRef<[u8]> + std::ops::Deref<Target = [u8]>, reqwest::Error> {
        let Self {
            client,
            request,
            mut response,
        } = self;
        let mut attempt = 1;
        loop {
            match response.bytes().await {
                Ok(bytes) => return Ok(bytes),
                Err(error) if attempt < TRANSPORT_ATTEMPTS && is_transport_failure(&error) => {
                    backoff(attempt).await;
                    attempt += 1;
                    response = execute_with_retry(&client, &request).await?;
                }
                Err(error) => return Err(error),
            }
        }
    }

    async fn text(self) -> Result<String, reqwest::Error> {
        let Self {
            client,
            request,
            mut response,
        } = self;
        let mut attempt = 1;
        loop {
            match response.text().await {
                Ok(text) => return Ok(text),
                Err(error) if attempt < TRANSPORT_ATTEMPTS && is_transport_failure(&error) => {
                    backoff(attempt).await;
                    attempt += 1;
                    response = execute_with_retry(&client, &request).await?;
                }
                Err(error) => return Err(error),
            }
        }
    }

    async fn json<T: serde::de::DeserializeOwned>(self) -> Result<T, reqwest::Error> {
        let Self {
            client,
            request,
            mut response,
        } = self;
        let mut attempt = 1;
        loop {
            match response.json::<T>().await {
                Ok(value) => return Ok(value),
                Err(error) if attempt < TRANSPORT_ATTEMPTS && is_transport_failure(&error) => {
                    backoff(attempt).await;
                    attempt += 1;
                    response = execute_with_retry(&client, &request).await?;
                }
                Err(error) => return Err(error),
            }
        }
    }
}

fn response_header(response: &RetryingResponse, name: &str) -> String {
    response
        .header(name)
        .and_then(|value| value.to_str().ok())
        .unwrap_or_default()
        .to_string()
}

fn bundle_payload(files: &[(&str, &[u8], &str)], entrypoint: &str) -> Value {
    json!({
        "mode": "permanent", "tier": "public", "title": "Bundle",
        "description": "Bundle", "thumbnail": "https://example.com/thumbnail.png",
        "preview_blurred": false,
        "manifest": {"entrypoint": entrypoint, "external_origins": [], "files": files.iter().map(|(path, bytes, content_type)| json!({"path": path, "content_type": content_type, "size_bytes": bytes.len(), "sha256": sha256(bytes)})).collect::<Vec<_>>()},
        "provenance": {"agent": "integration", "agent_raw": "integration", "agent_version": "1", "model": null, "session_id": "integration", "tool": "cli", "repo_url": null, "branch": null, "commit_sha": null, "dirty": null, "source_path": null, "client": "integration", "client_version": "1", "sources": {"agent": "self_reported", "agent_raw": "self_reported", "agent_version": "client_info", "model": "absent", "session_id": "process", "tool": "config", "repo_url": "absent", "branch": "absent", "commit_sha": "absent", "dirty": "absent", "source_path": "absent"}}
    })
}

/// RUB-465: permanent creates require an org row. When the limits secret is
/// available, push default limits (which INSERT OR IGNORE the org) before the
/// first create against a fresh Worker D1.
async fn ensure_org_provisioned(
    context: &Context,
    client: &RetryingClient,
) -> Result<(), Box<dyn Error>> {
    let Some(secret) = context.limits_secret.as_deref() else {
        return Ok(());
    };
    let (status, body) = internal_post(
        context,
        client,
        secret,
        "/v1/internal/org-limits",
        json!({
            "org": context.org,
            "storage_bytes": 5_368_709_120u64,
            "artifacts_per_month": 1000,
            "bundle_ceiling_bytes": 10_485_760,
            "read_only": false,
        }),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "org-limits provision failed: {body}"
    );
    Ok(())
}

async fn create_and_upload_bundle(
    context: &Context,
    client: &RetryingClient,
    files: &[(&str, &[u8], &str)],
    entrypoint: &str,
) -> Result<String, Box<dyn Error>> {
    ensure_org_provisioned(context, client).await?;
    let response = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&bundle_payload(files, entrypoint))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::CREATED);
    let body: Value = response.json().await?;
    let id = body["id"]
        .as_str()
        .ok_or("create response omitted id")?
        .to_string();
    let published_url =
        reqwest::Url::parse(body["url"].as_str().ok_or("create response omitted url")?)?;
    assert_eq!(published_url.path(), format!("/p/{id}/"));
    assert_eq!(
        published_url.join("app.js")?.path(),
        format!("/p/{id}/app.js")
    );
    for hash in body["missing_files"]
        .as_array()
        .ok_or("missing_files omitted")?
    {
        let hash = hash.as_str().ok_or("invalid missing hash")?;
        let (_, bytes, content_type) = files
            .iter()
            .find(|(_, bytes, _)| sha256(bytes) == hash)
            .ok_or("missing local file")?;
        let upload = client
            .put(format!("{}/v1/artifacts/{id}/files/{hash}", context.base))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, content_type)
            .body(bytes.to_vec())
            .send()
            .await?;
        assert_eq!(upload.status(), reqwest::StatusCode::NO_CONTENT);
    }
    Ok(id)
}

fn content_type_for(path: &str) -> &'static str {
    match std::path::Path::new(path)
        .extension()
        .and_then(|value| value.to_str())
    {
        Some("html") => "text/html; charset=utf-8",
        Some("css") => "text/css",
        Some("js") => "application/javascript",
        Some("woff2") => "font/woff2",
        _ => "application/octet-stream",
    }
}

/// Publishes every file under `directory` as one permanent bundle the way the
/// hosted `deploy_artifact` tool does: create with the manifest, then upload
/// only the files the Worker reports missing. Returns the published URL and
/// how many files were uploaded.
async fn deploy_directory(
    context: &Context,
    client: &RetryingClient,
    directory: &std::path::Path,
) -> Result<(String, usize), Box<dyn Error>> {
    ensure_org_provisioned(context, client).await?;
    let mut collected = Vec::new();
    collect_files(directory, directory, &mut collected)?;
    let files: Vec<(&str, &[u8], &str)> = collected
        .iter()
        .map(|(path, bytes)| (path.as_str(), bytes.as_slice(), content_type_for(path)))
        .collect();
    let response = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&bundle_payload(&files, "index.html"))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::CREATED);
    let body: Value = response.json().await?;
    let id = body["id"].as_str().ok_or("create response omitted id")?;
    let url = body["url"]
        .as_str()
        .ok_or("create response omitted url")?
        .to_string();
    let missing = body["missing_files"]
        .as_array()
        .ok_or("missing_files omitted")?;
    for hash in missing {
        let hash = hash.as_str().ok_or("invalid missing hash")?;
        let (_, bytes, content_type) = files
            .iter()
            .find(|(_, bytes, _)| sha256(bytes) == hash)
            .ok_or("missing local file")?;
        let upload = client
            .put(format!("{}/v1/artifacts/{id}/files/{hash}", context.base))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, content_type)
            .body(bytes.to_vec())
            .send()
            .await?;
        assert_eq!(upload.status(), reqwest::StatusCode::NO_CONTENT);
    }
    Ok((url, missing.len()))
}

async fn create_and_upload(
    context: &Context,
    client: &RetryingClient,
    bytes: &[u8],
    provenance: Value,
) -> Result<(String, String), Box<dyn Error>> {
    create_and_upload_payload(context, client, bytes, permanent_payload(bytes, provenance)).await
}

async fn create_and_upload_payload(
    context: &Context,
    client: &RetryingClient,
    bytes: &[u8],
    payload: Value,
) -> Result<(String, String), Box<dyn Error>> {
    ensure_org_provisioned(context, client).await?;
    let hash = sha256(bytes);
    let created = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&payload)
        .send()
        .await?;
    assert_eq!(created.status(), reqwest::StatusCode::CREATED);
    let body: Value = created.json().await?;
    let id = body["id"].as_str().ok_or("create response omitted id")?;
    let missing_files = body["missing_files"]
        .as_array()
        .ok_or("create response omitted missing_files")?;
    if missing_files.iter().any(|missing| missing == &hash) {
        let upload = client
            .put(format!("{}/v1/artifacts/{id}/files/{hash}", context.base))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
            .body(bytes.to_vec())
            .send()
            .await?;
        assert_eq!(upload.status(), reqwest::StatusCode::NO_CONTENT);
    }
    Ok((id.to_string(), hash))
}

fn d1_row(context: &Context, sql: &str) -> Result<Value, Box<dyn Error>> {
    match &context.db {
        DbTarget::Wrangler {
            persist_to,
            wrangler,
        } => {
            let working_directory = env!("CARGO_MANIFEST_DIR").to_string();
            let output = Command::new(wrangler)
                .current_dir(&working_directory)
                .args([
                    "d1",
                    "execute",
                    "artfct-artifacts",
                    "--local",
                    "--persist-to",
                    persist_to,
                    "--command",
                    sql,
                    "--json",
                ])
                .output()
                .map_err(|error| {
                    format!(
                        "failed to launch Wrangler executable {wrangler} from {working_directory}: {error}"
                    )
                })?;
            if !output.status.success() {
                return Err(format!(
                    "Wrangler D1 query failed: {}",
                    String::from_utf8_lossy(&output.stderr)
                )
                .into());
            }
            let value: Value = serde_json::from_slice(&output.stdout)?;
            value
                .as_array()
                .and_then(|items| items.first())
                .and_then(|item| item.get("results"))
                .and_then(Value::as_array)
                .and_then(|rows| rows.first())
                .cloned()
                .ok_or_else(|| format!("Wrangler D1 query returned no row: {value}").into())
        }
        DbTarget::Postgres { database_url, .. } => {
            let pool = pg_pool(database_url)?;
            let query_sql = sql.to_string();
            let row =
                pg_block_on(async move { sqlx::query(&query_sql).fetch_optional(pool).await })?;
            let row = row.ok_or_else(|| format!("Postgres query returned no row: {sql}"))?;
            pg_row_to_json(&row)
        }
    }
}

fn anonymous_viewer_keys(artifact_id: &str) -> Result<Vec<Option<String>>, Box<dyn Error>> {
    let repository_root = std::path::Path::new(env!("CARGO_MANIFEST_DIR"))
        .parent()
        .ok_or("backend directory has no repository parent")?;
    let expression = format!(
        "echo json_encode(App\\Models\\ArtifactUsageEvent::query()->where('artifact_id', '{artifact_id}')->orderBy('id')->pluck('viewer_key')->all());"
    );
    let output = Command::new("php")
        .current_dir(repository_root)
        .args(["artisan", "tinker", "--execute", &expression])
        .output()?;

    if !output.status.success() {
        return Err(format!(
            "could not read local anonymous view events: {}",
            String::from_utf8_lossy(&output.stderr)
        )
        .into());
    }

    let stdout = String::from_utf8(output.stdout)?;
    let json_line = stdout
        .lines()
        .find(|line| line.trim_start().starts_with('['))
        .ok_or("Tinker did not return the anonymous view keys as JSON")?;

    Ok(serde_json::from_str(json_line)?)
}

fn d1_execute(context: &Context, sql: &str) -> Result<(), Box<dyn Error>> {
    match &context.db {
        DbTarget::Wrangler {
            persist_to,
            wrangler,
        } => {
            let working_directory = env!("CARGO_MANIFEST_DIR").to_string();
            let output = Command::new(wrangler)
                .current_dir(&working_directory)
                .args([
                    "d1",
                    "execute",
                    "artfct-artifacts",
                    "--local",
                    "--persist-to",
                    persist_to,
                    "--command",
                    sql,
                ])
                .output()
                .map_err(|error| {
                    format!(
                        "failed to launch Wrangler executable {wrangler} from {working_directory}: {error}"
                    )
                })?;
            if output.status.success() {
                Ok(())
            } else {
                Err(format!(
                    "Wrangler D1 execute failed: {}",
                    String::from_utf8_lossy(&output.stderr)
                )
                .into())
            }
        }
        DbTarget::Postgres { database_url, .. } => {
            let pool = pg_pool(database_url)?;
            let exec_sql = sql.to_string();
            pg_block_on(async move { sqlx::query(&exec_sql).execute(pool).await })?;
            Ok(())
        }
    }
}

struct ObjectProbeOutput {
    status: std::process::ExitStatus,
    stderr: Vec<u8>,
}

/// Reads an object directly from the backing store (R2 via Wrangler or
/// S3/MinIO/file via `object_store`), bypassing the engine's metadata and HTTP
/// routes. This is the direct storage proof required by RUB-317.
fn r2_object_get(
    context: &Context,
    content_hash: &str,
) -> Result<ObjectProbeOutput, Box<dyn Error>> {
    match &context.db {
        DbTarget::Wrangler {
            persist_to,
            wrangler,
        } => {
            let working_directory = env!("CARGO_MANIFEST_DIR").to_string();
            let object_path = format!("artfct-blobs/blobs/{content_hash}");
            let output = Command::new(wrangler)
                .current_dir(&working_directory)
                .args([
                    "r2",
                    "object",
                    "get",
                    &object_path,
                    "--local",
                    "--persist-to",
                    persist_to,
                    "--pipe",
                ])
                .output()
                .map_err(|error| format!("failed to launch Wrangler R2 read: {error}"))?;
            Ok(ObjectProbeOutput {
                status: output.status,
                stderr: output.stderr,
            })
        }
        DbTarget::Postgres { storage_url, .. } => {
            let raw = storage_url
                .as_deref()
                .ok_or("ARTFCT_INTEGRATION_STORAGE_URL is required for direct blob probes")?;
            let exists = if let Some(path) = raw.strip_prefix("file://") {
                std::path::Path::new(path)
                    .join("blobs")
                    .join(content_hash)
                    .exists()
            } else if let Some(rest) = raw.strip_prefix("s3://") {
                let (bucket, prefix) = match rest.split_once('/') {
                    Some((b, p)) => (b, p.trim_matches('/')),
                    None => (rest, ""),
                };
                let mut builder =
                    object_store::aws::AmazonS3Builder::from_env().with_bucket_name(bucket);
                if env::var("AWS_ALLOW_HTTP")
                    .ok()
                    .is_some_and(|v| v == "true" || v == "1")
                {
                    builder = builder.with_allow_http(true);
                }
                let store = builder.build()?;
                let key_path = if prefix.is_empty() {
                    format!("blobs/{content_hash}")
                } else {
                    format!("{prefix}/blobs/{content_hash}")
                };
                let key = object_store::path::Path::from(key_path);
                use object_store::ObjectStore as _;
                pg_block_on(async move {
                    match store.head(&key).await {
                        Ok(_) => Ok::<bool, object_store::Error>(true),
                        Err(object_store::Error::NotFound { .. }) => Ok(false),
                        Err(err) => Err(err),
                    }
                })?
            } else {
                return Err(format!("unsupported ARTFCT_INTEGRATION_STORAGE_URL: {raw}").into());
            };
            #[cfg(unix)]
            let status = {
                use std::os::unix::process::ExitStatusExt;
                std::process::ExitStatus::from_raw(if exists { 0 } else { 1 << 8 })
            };
            #[cfg(not(unix))]
            let status = Command::new(if exists { "cmd" } else { "cmd" })
                .args(["/C", if exists { "exit 0" } else { "exit 1" }])
                .status()?;
            Ok(ObjectProbeOutput {
                status,
                stderr: if exists {
                    Vec::new()
                } else {
                    format!("object blobs/{content_hash} not found").into_bytes()
                },
            })
        }
    }
}

fn count_value(context: &Context, sql: &str, key: &str) -> Result<i64, Box<dyn Error>> {
    Ok(d1_row(context, sql)?[key]
        .as_i64()
        .ok_or_else(|| format!("D1 result field {key} was not an integer"))?)
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn an_expired_lock_from_a_crashed_holder_is_reclaimed() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("expired-lock");
    let hash = sha256(&bytes);

    d1_execute(
        &context,
        &format!(
            "INSERT INTO blob_locks (content_hash, owner, expires_at) VALUES ('{hash}', 'crashed-holder', '2000-01-01T00:00:00Z')"
        ),
    )?;

    let (id, _) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE id = '{id}'"),
            "count"
        )?,
        1,
        "an expired lease must not block a new artifact"
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM blob_locks WHERE content_hash = '{hash}'"),
            "count"
        )?,
        0,
        "a completed operation must release its reclaimed lease"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn an_active_lock_reports_contention_without_writing_an_artifact(
) -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("active-lock");
    let hash = sha256(&bytes);

    d1_execute(
        &context,
        &format!(
            "INSERT INTO blob_locks (content_hash, owner, expires_at) VALUES ('{hash}', 'live-holder', '2099-01-01T00:00:00Z')"
        ),
    )?;

    let response = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&permanent_payload(&bytes, json!({})))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::SERVICE_UNAVAILABLE);
    let error: Value = response.json().await?;
    assert_eq!(error["error"]["code"], "internal_error");
    assert_eq!(error["error"]["details"]["retryable"], true);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE content_hash = '{hash}'"),
            "count"
        )?,
        0,
        "contention must fail before the artifact row is written"
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM blob_locks WHERE content_hash = '{hash}' AND owner = 'live-holder'"),
            "count"
        )?,
        1,
        "a live holder's lease must not be released by another caller"
    );
    d1_execute(
        &context,
        &format!("DELETE FROM blob_locks WHERE content_hash = '{hash}'"),
    )?;
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn permanent_roundtrip_stores_d1_and_r2() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("roundtrip");
    let (id, hash) = create_and_upload(&context, &client, &bytes, json!({"agent": "integration", "repo_url": "https://github.com/example/repo", "commit_sha": "abcdef123456", "sources": {"agent": "self_reported"}})).await?;
    let preview = client
        .get(format!("{}/p/{id}", context.base))
        .send()
        .await?;
    assert_eq!(preview.status(), reqwest::StatusCode::OK);
    assert_eq!(preview.bytes().await?.as_ref(), bytes.as_slice());
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        1
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker and Laravel event receiver"]
async fn caller_written_request_headers_change_real_anonymous_view_keys(
) -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    for name in [
        "ARTFCT_VISITOR_KEY_SECRET",
        "ARTFCT_WORKER_EVENT_SECRET",
        "ARTFCT_WORKER_EVENT_URL",
    ] {
        assert!(env::var_os(name).is_some(), "{name} must be configured");
    }
    // The Worker reads CF-Connecting-IP, which Cloudflare writes. The native
    // server takes the address from the socket and must ignore that header.
    let expected_keys = match context.db {
        DbTarget::Wrangler { .. } => 3,
        DbTarget::Postgres { .. } => 2,
    };
    let client = RetryingClient::new();
    let bytes = unique_html("anonymous-view-ranking");
    let (artifact_id, _) = create_and_upload(&context, &client, &bytes, json!({})).await?;

    let views: Result<Vec<Option<String>>, Box<dyn Error>> = async {
        let requests = [
            ("198.51.100.10", "RUB-423-test/1"),
            ("198.51.100.11", "RUB-423-test/1"),
            ("198.51.100.10", "RUB-423-test/2"),
        ];

        for (ip, user_agent) in requests {
            let response = client
                .get(format!("{}/p/{artifact_id}", context.base))
                .header(
                    reqwest::header::HeaderName::from_static("cf-connecting-ip"),
                    ip,
                )
                .header(reqwest::header::USER_AGENT, user_agent)
                .send()
                .await?;
            if response.status() != reqwest::StatusCode::OK {
                return Err(
                    format!("anonymous artifact view returned {}", response.status()).into(),
                );
            }
            if response.bytes().await?.as_ref() != bytes.as_slice() {
                return Err("anonymous artifact view returned unexpected bytes".into());
            }
        }

        let deadline = std::time::Instant::now() + std::time::Duration::from_secs(20);
        loop {
            let keys = anonymous_viewer_keys(&artifact_id)?;
            if keys.len() >= expected_keys {
                // Give an event that should not exist time to arrive.
                tokio::time::sleep(std::time::Duration::from_secs(2)).await;
                break anonymous_viewer_keys(&artifact_id);
            }
            if std::time::Instant::now() >= deadline {
                break Err(format!(
                    "timed out waiting for {} anonymous view events; received {}",
                    expected_keys,
                    keys.len()
                )
                .into());
            }
            tokio::time::sleep(std::time::Duration::from_millis(500)).await;
        }
    }
    .await;

    let cleanup = client
        .delete(format!("{}/v1/artifacts/{artifact_id}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(cleanup.status(), reqwest::StatusCode::NO_CONTENT);

    let keys = views?;
    assert!(keys.iter().all(Option::is_some));
    let distinct_keys: std::collections::HashSet<&str> =
        keys.iter().filter_map(Option::as_deref).collect();
    assert_eq!(
        distinct_keys.len(),
        expected_keys,
        "User-Agent varies the anonymous key everywhere, CF-Connecting-IP only on the Worker"
    );

    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn signed_link_opens_the_artifact_on_its_isolated_origin() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("isolated-origin");
    let (id, _) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    let other_bytes = unique_html("isolated-origin-other");
    let (other_id, _) = create_and_upload(&context, &client, &other_bytes, json!({})).await?;
    // Public artifacts open on their own isolated origin without a token
    // (RUB-438), so the token checks below run against team-shared ones.
    for team_id in [&id, &other_id] {
        d1_execute(
            &context,
            &format!("UPDATE artifacts SET tier = 'secure' WHERE id = '{team_id}'"),
        )?;
    }
    let expires_at_unix = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)?
        .as_secs() as i64
        + 3600;
    let token = mint_access_token(&context.token_secret, &id, expires_at_unix);
    let origin = isolated_origin(&context.org, &id, &context.origin_suffix);
    let path = format!("{}/p/{id}", context.base);

    // 1. The link opens. This is the assertion RUB-365 is about: not the tab a
    //    click asks for, but the artifact body served on the origin the link
    //    names. The isolated hostname resolves nowhere from this machine and
    //    terminates no TLS locally, so it travels in the `Host` header instead
    //    of the URL authority — the Worker's decision is a function of that
    //    header alone.
    let opened = client
        .get(format!("{path}?token={token}"))
        .header(reqwest::header::HOST, origin.as_str())
        .send()
        .await?;
    assert_eq!(
        opened.status(),
        reqwest::StatusCode::OK,
        "the signed link did not open {origin}{path}"
    );
    let opened_policy = response_header(&opened, "content-security-policy");
    assert_eq!(
        opened.bytes().await?.as_ref(),
        bytes.as_slice(),
        "the isolated origin served something other than the artifact body"
    );
    assert!(
        opened_policy.starts_with("default-src 'self';"),
        "a 200 on the isolated host has to be the authorized branch's per-artifact policy, not \
         the shared-origin one that is also served there: {opened_policy}"
    );

    // 2. A token minted for a different artifact is not a credential for this
    //    one, even with host and tenant both matching.
    let other_token = mint_access_token(&context.token_secret, &other_id, expires_at_unix);
    let wrong_token = client
        .get(format!("{path}?token={other_token}"))
        .header(reqwest::header::HOST, origin.as_str())
        .send()
        .await?;
    assert_eq!(
        wrong_token.status(),
        reqwest::StatusCode::FORBIDDEN,
        "a token for {other_id} must not open {id}"
    );

    // 3. The host's artifact id must name the artifact being served: this
    //    artifact's own valid token presented on another artifact's origin.
    let wrong_artifact_origin = isolated_origin(&context.org, &other_id, &context.origin_suffix);
    let wrong_artifact = client
        .get(format!("{path}?token={token}"))
        .header(reqwest::header::HOST, wrong_artifact_origin.as_str())
        .send()
        .await?;
    assert_eq!(
        wrong_artifact.status(),
        reqwest::StatusCode::FORBIDDEN,
        "{wrong_artifact_origin} is not {id}'s origin"
    );

    // 4. ...and the host's tenant must be the org that owns the artifact: a
    //    token valid for this artifact, on a host naming another tenant.
    let wrong_tenant_origin = isolated_origin(
        &format!("{}-other", context.org),
        &id,
        &context.origin_suffix,
    );
    let wrong_tenant = client
        .get(format!("{path}?token={token}"))
        .header(reqwest::header::HOST, wrong_tenant_origin.as_str())
        .send()
        .await?;
    assert_eq!(
        wrong_tenant.status(),
        reqwest::StatusCode::FORBIDDEN,
        "{wrong_tenant_origin} does not name the org that owns {id}"
    );

    // 5. A non-isolated host keeps the shared-origin behaviour the isolated
    //    check must not have tightened. `artfct.dev` is no artifact's origin,
    //    so the isolated branch never runs: a public artifact is still served
    //    with no credential at all, under the policy it had before isolated
    //    origins existed. (Back to public: the token checks above needed it
    //    team-shared.)
    d1_execute(
        &context,
        &format!("UPDATE artifacts SET tier = 'public' WHERE id = '{id}'"),
    )?;
    let shared = client
        .get(&path)
        .header(reqwest::header::HOST, "artfct.dev")
        .send()
        .await?;
    assert_eq!(shared.status(), reqwest::StatusCode::OK);
    let shared_policy = response_header(&shared, "content-security-policy");
    assert_eq!(shared.bytes().await?.as_ref(), bytes.as_slice());
    assert!(
        shared_policy.starts_with("default-src 'self' https:;"),
        "the shared origin must keep the policy it had before isolated origins: {shared_policy}"
    );

    // 6. ...and the credential that behaviour demands is still demanded: a
    //    secure artifact on the shared origin is refused without an org token
    //    (404, the same as a missing artifact, so the URL never confirms that
    //    an id exists), and serves with one.
    let secure_bytes = unique_html("isolated-origin-secure");
    let (secure_id, _) = create_and_upload_payload(
        &context,
        &client,
        &secure_bytes,
        permanent_payload_with_tier(&secure_bytes, json!({}), "secure"),
    )
    .await?;
    let secure_path = format!("{}/p/{secure_id}", context.base);
    let uncredentialed = client
        .get(&secure_path)
        .header(reqwest::header::HOST, "artfct.dev")
        .send()
        .await?;
    assert_eq!(
        uncredentialed.status(),
        reqwest::StatusCode::NOT_FOUND,
        "a secure artifact on the shared origin still requires an org credential"
    );
    let credentialed = client
        .get(&secure_path)
        .bearer_auth(&context.token)
        .header(reqwest::header::HOST, "artfct.dev")
        .send()
        .await?;
    assert_eq!(credentialed.status(), reqwest::StatusCode::OK);
    assert_eq!(
        credentialed.bytes().await?.as_ref(),
        secure_bytes.as_slice()
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn signed_entrypoint_cookie_authorizes_bundle_subresources() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let index = b"<!doctype html><script src=\"assets/app.js\"></script>";
    let script = b"console.log('bundle');";
    let id = create_and_upload_bundle(
        &context,
        &client,
        &[
            ("index.html", index, "text/html; charset=utf-8"),
            ("assets/app.js", script, "application/javascript"),
        ],
        "index.html",
    )
    .await?;
    // Team-shared, so the cookie is what authorizes the subresources (a
    // public artifact would open on its isolated origin without one).
    d1_execute(
        &context,
        &format!("UPDATE artifacts SET tier = 'secure' WHERE id = '{id}'"),
    )?;
    let expires_at_unix = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)?
        .as_secs() as i64
        + 3600;
    let token = mint_access_token(&context.token_secret, &id, expires_at_unix);
    let origin = isolated_origin(&context.org, &id, &context.origin_suffix);
    let entrypoint = client
        .get(format!("{}/p/{id}?token={token}", context.base))
        .header(reqwest::header::HOST, origin.as_str())
        .send()
        .await?;
    assert_eq!(entrypoint.status(), reqwest::StatusCode::OK);
    let cookie = response_header(&entrypoint, "set-cookie");
    assert!(cookie.starts_with("artfct_access="));
    let cookie = cookie
        .split(';')
        .next()
        .ok_or("set-cookie omitted the access cookie")?;

    let asset = client
        .get(format!("{}/p/{id}/assets/app.js", context.base))
        .header(reqwest::header::HOST, origin.as_str())
        .header(reqwest::header::COOKIE, cookie)
        .send()
        .await?;
    assert_eq!(asset.status(), reqwest::StatusCode::OK);
    assert_eq!(asset.bytes().await?.as_ref(), script);

    let without_cookie = client
        .get(format!("{}/p/{id}/assets/app.js", context.base))
        .header(reqwest::header::HOST, origin.as_str())
        .send()
        .await?;
    assert_eq!(
        without_cookie.status(),
        reqwest::StatusCode::FORBIDDEN,
        "subresources must remain forbidden without the host-only access cookie"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn six_megabyte_permanent_file_succeeds() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = vec![b'x'; 6 * 1024 * 1024];
    let (id, _) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    assert_eq!(
        client
            .get(format!("{}/p/{id}", context.base))
            .send()
            .await?
            .status(),
        reqwest::StatusCode::OK
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn reposting_identical_content_keeps_one_artifact_and_one_blob() -> Result<(), Box<dyn Error>>
{
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("duplicate");
    let (first, hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    let (second, second_hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    assert_eq!(first, second);
    assert_eq!(hash, second_hash);
    // New artifacts get a random 13-character stable id (RUB-437).
    assert_eq!(first.len(), 13);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE id = '{first}'"),
            "count"
        )?,
        1,
        "a re-post of identical bytes names the same artifact, so it must not add a row"
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE id = '{first}' AND content_hash != '{hash}'"),
            "count"
        )?,
        1,
        "artifact content_hash stores the canonical bundle id, not a file SHA"
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        1
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        1,
        "one artifact referencing the bundle once must leave the refcount at one"
    );
    Ok(())
}

/// Every copy of a template starts with the same bytes. A pull must be the
/// caller's own page, with the title and sharing they asked for. Asking again
/// for the same thing is a retry and returns the page the first try made.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn template_pulls_with_identical_bytes_are_separate_artifacts() -> Result<(), Box<dyn Error>>
{
    let context = require_context()?;
    let client = RetryingClient::new();
    let (first_user, second_user) = require_member_pair(&context)?;
    ensure_org_provisioned(&context, &client).await?;
    let bytes = unique_html("template-pull");
    let hash = sha256(&bytes);
    let mut ids = Vec::new();
    for (token, title, sharing) in [
        (first_user, "First deck", "team"),
        (second_user, "First deck", "team"),
        (second_user, "First deck", "private"),
        (second_user, "Second deck", "private"),
        (second_user, "Second deck", "private"),
    ] {
        let mut payload = sharing_payload(&bytes, sharing, "edit");
        payload["title"] = json!(title);
        payload["provenance"]["tool"] = json!("pull_template");
        let (status, body) = send_json(
            client
                .post(format!("{}/v1/artifacts", context.base))
                .json(&payload),
            token,
        )
        .await?;
        assert_eq!(status, reqwest::StatusCode::CREATED, "pull failed: {body}");
        let id = body["id"].as_str().ok_or("create omitted id")?.to_string();
        if body["missing_files"]
            .as_array()
            .is_some_and(|files| !files.is_empty())
        {
            let upload = client
                .put(format!("{}/v1/artifacts/{id}/files/{hash}", context.base))
                .bearer_auth(token)
                .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
                .body(bytes.clone())
                .send()
                .await?;
            assert_eq!(upload.status(), reqwest::StatusCode::NO_CONTENT);
        }
        let (status, stored) = artifact_metadata_as(&context, &client, token, &id).await?;
        assert_eq!(status, reqwest::StatusCode::OK, "metadata failed: {stored}");
        assert_eq!(stored["title"], title, "the pull keeps its own title");
        assert_eq!(stored["sharing"], sharing, "the pull keeps its own sharing");
        ids.push(id);
    }
    assert_eq!(ids[3], ids[4], "a repeated pull returns the same artifact");
    ids.pop();
    let distinct: std::collections::HashSet<_> = ids.iter().collect();
    assert_eq!(distinct.len(), 4, "each different pull is its own artifact");
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        4,
        "each artifact holds its own reference to the shared file"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn concurrent_identical_creates_keep_one_artifact_and_one_reference(
) -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("concurrent");

    // Six at once rather than two. A sequential re-post is closed by the
    // pre-flight existence check; what this exercises is the window where
    // several creates pass that check before any of them inserts. Then the
    // unique index refuses all but one, and the losers have to return the
    // winner's artifact rather than a 500 -- a re-post that fails depending on
    // timing is exactly the flakiness this is meant to rule out.
    let results = {
        let (a, b, c, d, e, f) = tokio::join!(
            create_and_upload(&context, &client, &bytes, json!({})),
            create_and_upload(&context, &client, &bytes, json!({})),
            create_and_upload(&context, &client, &bytes, json!({})),
            create_and_upload(&context, &client, &bytes, json!({})),
            create_and_upload(&context, &client, &bytes, json!({})),
            create_and_upload(&context, &client, &bytes, json!({})),
        );

        [a, b, c, d, e, f]
    };

    let mut ids = std::collections::HashSet::new();
    let mut hash = String::new();
    for (index, result) in results.into_iter().enumerate() {
        let (id, bundle_hash) =
            result.map_err(|error| format!("concurrent create {} failed: {error}", index + 1))?;
        ids.insert(id);
        hash = bundle_hash;
    }
    assert_eq!(
        ids.len(),
        1,
        "every concurrent create must name the same artifact"
    );
    let id = ids
        .into_iter()
        .next()
        .expect("at least one create returned");

    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE id = '{id}'"),
            "count"
        )?,
        1,
        "six concurrent posts of identical bytes must leave exactly one row"
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        1,
        "and exactly one reference, however many creates lost the race"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn concurrent_deletes_leave_no_artifact_and_no_orphan_blob() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("concurrent-delete");
    let (id, hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    create_and_upload(&context, &client, &bytes, json!({})).await?;
    let left = client
        .delete(format!("{}/v1/artifacts/{id}", context.base))
        .bearer_auth(&context.token)
        .send();
    let right = client
        .delete(format!("{}/v1/artifacts/{id}", context.base))
        .bearer_auth(&context.token)
        .send();
    let (left, right) = tokio::join!(left, right);
    // Exactly one delete removes the artifact; the other finds nothing left.
    // Both answering 204 was only possible while a duplicate row survived the
    // first -- which is the false success RUB-371 describes, and why the old
    // assertion in this test had to change rather than the code.
    let mut no_content = 0;
    let mut not_found = 0;
    for status in [left?.status(), right?.status()] {
        if status == reqwest::StatusCode::NO_CONTENT {
            no_content += 1;
        }
        if status == reqwest::StatusCode::NOT_FOUND {
            not_found += 1;
        }
    }
    assert_eq!(no_content, 1, "one delete should have removed the artifact");
    assert_eq!(
        not_found, 1,
        "the other should report nothing left to delete, not a second success"
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        0
    );
    assert_eq!(
        client
            .get(format!("{}/v1/blobs/{hash}", context.base))
            .bearer_auth(&context.token)
            .send()
            .await?
            .status(),
        reqwest::StatusCode::NOT_FOUND
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn deleting_a_permanent_artifact_stops_serving_it() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("delete-stops-serving");
    let (id, _hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;

    // Serving first, so the 404 below means the delete did something rather
    // than the artifact never having been reachable at all.
    let serving = client
        .get(format!("{}/p/{id}", context.base))
        .send()
        .await?;
    assert_eq!(serving.status(), reqwest::StatusCode::OK);

    let delete = client
        .delete(format!("{}/v1/artifacts/{id}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(delete.status(), reqwest::StatusCode::NO_CONTENT);

    // The assertion RUB-371 asks for. A DELETE that reported success must stop
    // the artifact serving; before the fix a duplicate row kept answering here
    // while the response said the artifact was gone.
    let after = client
        .get(format!("{}/p/{id}", context.base))
        .send()
        .await?;
    assert_eq!(
        after.status(),
        reqwest::StatusCode::NOT_FOUND,
        "a DELETE that answered 204 left the artifact serving"
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE id = '{id}'"),
            "count"
        )?,
        0,
        "no row for the deleted id may survive, not even a revoked or duplicate one"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn create_delete_create_delete_returns_refcount_to_zero() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("refcount-cycle");

    // Two full cycles over the same bytes. The second create must succeed -- the
    // first delete removed the row, so its id is free again, which the unique
    // index is partial on revocation to allow -- and each delete must bring the
    // refcount back to zero. An inflated count left the blob unreclaimable
    // forever, which is the half of RUB-371 that outlives the duplicate row.
    for cycle in 1..=2 {
        let (id, hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;

        let delete = client
            .delete(format!("{}/v1/artifacts/{id}", context.base))
            .bearer_auth(&context.token)
            .send()
            .await?;
        assert_eq!(
            delete.status(),
            reqwest::StatusCode::NO_CONTENT,
            "cycle {cycle}"
        );
        assert_eq!(
            count_value(
                &context,
                &format!("SELECT COUNT(*) AS count FROM blobs WHERE content_hash = '{hash}'"),
                "count"
            )?,
            0,
            "cycle {cycle}: the blob row should be gone once its last reference went"
        );
    }
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn create_raced_with_final_delete_keeps_live_blob() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("create-delete-race");
    let (id, hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;

    let delete = client
        .delete(format!("{}/v1/artifacts/{id}", context.base))
        .bearer_auth(&context.token)
        .send();
    let create = create_and_upload(&context, &client, &bytes, json!({}));
    let (deleted, created) = tokio::join!(delete, create);
    assert_eq!(deleted?.status(), reqwest::StatusCode::NO_CONTENT);
    let (created_id, created_hash) = created?;
    assert_eq!(created_hash, hash);

    // Ids are random since RUB-437, so the re-post either deduped onto the
    // artifact before the delete removed it, or landed after the delete and
    // minted a fresh id. Only the second leaves a live artifact; that is the
    // case where the blob must survive. In the first case the blob may go.
    if created_id == id {
        return Ok(());
    }
    let id = created_id;
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE id = '{id}'"),
            "count"
        )?,
        1
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        1
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM files WHERE content_hash = '{hash}'"),
            "count"
        )?,
        1
    );
    let blob = client
        .get(format!("{}/v1/blobs/{hash}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?
        .error_for_status()?
        .bytes()
        .await?;
    assert_eq!(blob.as_ref(), bytes.as_slice());
    assert_eq!(
        client
            .get(format!("{}/p/{id}", context.base))
            .send()
            .await?
            .status(),
        reqwest::StatusCode::OK
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn delete_once_keeps_shared_blob_and_delete_last_removes_it() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let shared = unique_html("delete-shared");
    let extra = unique_html("delete-extra");
    let shared_hash = sha256(&shared);

    // Two genuinely different bundles that share one file's blob. Posting the
    // same bundle twice no longer yields two artifacts -- that is the
    // idempotency RUB-371 fixes -- so the shared reference this test is about
    // has to come from two artifacts whose manifests differ while one file's
    // bytes are identical.
    let (first, _) = create_and_upload(&context, &client, &shared, json!({})).await?;
    let second = create_and_upload_bundle(
        &context,
        &client,
        &[
            ("index.html", shared.as_slice(), "text/html; charset=utf-8"),
            ("extra.txt", extra.as_slice(), "text/plain; charset=utf-8"),
        ],
        "index.html",
    )
    .await?;
    assert_ne!(
        first, second,
        "distinct manifests must get distinct artifact ids"
    );

    // Deleting one sharer drops one reference. The blob must survive, the
    // deleted artifact must stop serving, and the other must be untouched.
    let response = client
        .delete(format!("{}/v1/artifacts/{first}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::NO_CONTENT);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{shared_hash}'"),
            "count"
        )?,
        1,
        "the surviving artifact still references this blob"
    );
    assert_eq!(
        client
            .get(format!("{}/p/{first}", context.base))
            .send()
            .await?
            .status(),
        reqwest::StatusCode::NOT_FOUND
    );
    assert_eq!(
        client
            .get(format!("{}/p/{second}", context.base))
            .send()
            .await?
            .status(),
        reqwest::StatusCode::OK,
        "deleting one sharer must not disturb the other"
    );

    // Deleting the last sharer removes the last reference, so the blob goes too.
    let response = client
        .delete(format!("{}/v1/artifacts/{second}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::NO_CONTENT);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM blobs WHERE content_hash = '{shared_hash}'"),
            "count"
        )?,
        0
    );
    assert_eq!(
        client
            .get(format!("{}/v1/blobs/{shared_hash}", context.base))
            .bearer_auth(&context.token)
            .send()
            .await?
            .status(),
        reqwest::StatusCode::NOT_FOUND
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker and local R2 storage"]
async fn gdpr_erasure_removes_bytes_from_r2() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let shared = unique_html("erasure-shared");
    let first_only = unique_html("erasure-first-only");
    let second_only = unique_html("erasure-second-only");
    let shared_hash = sha256(&shared);
    let first_only_hash = sha256(&first_only);
    let second_only_hash = sha256(&second_only);

    // The artifacts have distinct manifests but share one content-addressed
    // blob. Each also owns a unique object so the first deletion proves that
    // R2 removes only unreferenced bytes.
    let first = create_and_upload_bundle(
        &context,
        &client,
        &[
            ("index.html", shared.as_slice(), "text/html; charset=utf-8"),
            (
                "first.txt",
                first_only.as_slice(),
                "text/plain; charset=utf-8",
            ),
        ],
        "index.html",
    )
    .await?;
    let second = create_and_upload_bundle(
        &context,
        &client,
        &[
            ("index.html", shared.as_slice(), "text/html; charset=utf-8"),
            (
                "second.txt",
                second_only.as_slice(),
                "text/plain; charset=utf-8",
            ),
        ],
        "index.html",
    )
    .await?;
    assert_ne!(first, second);

    for hash in [&shared_hash, &first_only_hash, &second_only_hash] {
        let object = r2_object_get(&context, hash)?;
        assert!(
            object.status.success(),
            "R2 object blobs/{hash} should exist before erasure: {}",
            String::from_utf8_lossy(&object.stderr)
        );
    }

    let first_delete = client
        .delete(format!(
            "{}/v1/internal/orgs/{}/governance/artifacts/{first}",
            context.base, context.org
        ))
        .header(
            reqwest::header::AUTHORIZATION,
            &format!("Bearer {}", context.governance_secret),
        )
        .send()
        .await?;
    assert_eq!(first_delete.status(), reqwest::StatusCode::NO_CONTENT);
    assert_eq!(
        client
            .get(format!("{}/v1/blobs/{shared_hash}", context.base))
            .bearer_auth(&context.token)
            .send()
            .await?
            .status(),
        reqwest::StatusCode::OK,
        "shared HTTP content must remain after erasing one artifact"
    );
    assert!(
        r2_object_get(&context, &shared_hash)?.status.success(),
        "direct R2 read of a shared object must still succeed"
    );
    assert!(
        !r2_object_get(&context, &first_only_hash)?.status.success(),
        "direct R2 read of the first artifact's unique object must fail after erasure"
    );

    let second_delete = client
        .delete(format!(
            "{}/v1/internal/orgs/{}/governance/artifacts/{second}",
            context.base, context.org
        ))
        .header(
            reqwest::header::AUTHORIZATION,
            &format!("Bearer {}", context.governance_secret),
        )
        .send()
        .await?;
    assert_eq!(second_delete.status(), reqwest::StatusCode::NO_CONTENT);
    assert_eq!(
        client
            .get(format!("{}/v1/blobs/{shared_hash}", context.base))
            .bearer_auth(&context.token)
            .send()
            .await?
            .status(),
        reqwest::StatusCode::NOT_FOUND,
        "the final erasure must remove the shared blob from the HTTP path"
    );
    for hash in [&shared_hash, &second_only_hash] {
        let object = r2_object_get(&context, hash)?;
        assert!(
            !object.status.success(),
            "direct R2 read of erased object blobs/{hash} must fail"
        );
    }

    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker and local R2 storage"]
async fn orphan_sweep_retries_zero_ref_blob_after_r2_recovers() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("orphan-sweep-retry");
    let (id, hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;

    // Reproduce the persisted state left by a failed R2 delete: the artifact
    // and file reference are gone, while the zero-ref metadata row and object
    // remain available for sweep-orphans.
    d1_execute(
        &context,
        &format!("DELETE FROM files WHERE content_hash = '{hash}'"),
    )?;
    d1_execute(
        &context,
        &format!("DELETE FROM artifacts WHERE id = '{id}'"),
    )?;
    d1_execute(
        &context,
        &format!("UPDATE blobs SET ref_count = 0 WHERE content_hash = '{hash}'"),
    )?;
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        0,
        "the retry key must remain in D1 at ref_count zero"
    );
    assert!(
        r2_object_get(&context, &hash)?.status.success(),
        "the simulated failed delete leaves the R2 object for a later sweep"
    );

    let sweep = client
        .post(format!(
            "{}/v1/internal/orgs/{}/governance/sweep-orphans",
            context.base, context.org
        ))
        .header(
            reqwest::header::AUTHORIZATION,
            &format!("Bearer {}", context.governance_secret),
        )
        .send()
        .await?;
    assert_eq!(sweep.status(), reqwest::StatusCode::OK);
    let body: Value = sweep.json().await?;
    assert!(body["removed"].as_u64().unwrap_or_default() >= 1);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        0,
        "a successful retry removes the D1 metadata after R2"
    );
    assert!(
        !r2_object_get(&context, &hash)?.status.success(),
        "a successful retry removes the orphaned R2 object"
    );

    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn provenance_columns_and_complete_json_survive() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("provenance");
    let (id, _) = create_and_upload(&context, &client, &bytes, json!({"agent": "integration-agent", "repo_url": "https://github.com/example/provenance", "commit_sha": "0123456789abcdef", "sources": {"agent": "process", "repo_url": "process", "commit_sha": "process"}, "unknown_tail": {"retained": true}})).await?;
    let row = d1_row(&context, &format!("SELECT p.agent, p.repo_url, p.commit_sha, p.payload FROM provenance p JOIN artifacts a ON a.row_id = p.artifact_row_id WHERE a.id = '{id}' ORDER BY a.row_id DESC LIMIT 1"))?;
    assert_eq!(row["agent"], "integration-agent");
    assert_eq!(row["repo_url"], "https://github.com/example/provenance");
    assert_eq!(row["commit_sha"], "0123456789abcdef");
    let payload: Value =
        serde_json::from_str(row["payload"].as_str().ok_or("payload was not text")?)?;
    assert_eq!(payload["unknown_tail"]["retained"], true);
    assert_eq!(payload["sources"]["repo_url"], "process");
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn export_writes_byte_identical_blobs() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("export");
    let (_, hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    let response: Value = client
        .get(format!("{}/v1/orgs/{}/export", context.base, context.org))
        .bearer_auth(&context.token)
        .send()
        .await?
        .error_for_status()?
        .json()
        .await?;
    let url = response["blobs"][&hash]
        .as_str()
        .ok_or("export omitted this test's blob URL")?;
    let exported = client
        .get(url)
        .bearer_auth(&context.token)
        .send()
        .await?
        .error_for_status()?
        .bytes()
        .await?;
    assert_eq!(exported.as_ref(), bytes.as_slice());
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn export_metadata_round_trips() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("worker-export");
    let (_, hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    let metadata: Value = client
        .get(format!("{}/v1/orgs/{}/export", context.base, context.org))
        .bearer_auth(&context.token)
        .send()
        .await?
        .error_for_status()?
        .json()
        .await?;
    assert!(metadata["artifacts"].is_array());
    let blob_url = metadata["blobs"][&hash]
        .as_str()
        .ok_or("export omitted the uploaded blob")?;
    let blob = client
        .get(blob_url)
        .bearer_auth(&context.token)
        .send()
        .await?
        .error_for_status()?
        .bytes()
        .await?;
    assert_eq!(blob.as_ref(), bytes.as_slice());
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn permanent_mode_requires_auth() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let response = RetryingClient::new()
        .post(format!("{}/v1/artifacts", context.base))
        .json(&json!({"mode": "permanent"}))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::UNAUTHORIZED);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker and scoped JWT fixtures"]
async fn direct_worker_artifact_writes_enforce_role_and_oauth_scopes() -> Result<(), Box<dyn Error>>
{
    let context = require_context()?;
    let read_token = env::var("ARTFCT_INTEGRATION_READ_TOKEN")?;
    let deploy_token = env::var("ARTFCT_INTEGRATION_DEPLOY_TOKEN")?;
    let client = RetryingClient::new();
    let bytes = unique_html("scope-enforcement");
    let payload = permanent_payload(&bytes, json!({"agent": "scope-integration"}));

    let denied_create = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&read_token)
        .json(&payload)
        .send()
        .await?;
    assert_eq!(denied_create.status(), reqwest::StatusCode::FORBIDDEN);

    let created = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&deploy_token)
        .json(&payload)
        .send()
        .await?;
    assert_eq!(created.status(), reqwest::StatusCode::CREATED);
    let created: Value = created.json().await?;
    let artifact_id = created["id"].as_str().ok_or("create response omitted id")?;
    let missing_files = created["missing_files"]
        .as_array()
        .ok_or("create response omitted missing_files")?;
    let hash = sha256(&bytes);
    assert!(missing_files.iter().any(|missing| missing == &hash));

    let denied_upload = client
        .put(format!(
            "{}/v1/artifacts/{artifact_id}/files/{hash}",
            context.base
        ))
        .bearer_auth(&read_token)
        .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
        .body(bytes.clone())
        .send()
        .await?;
    assert_eq!(denied_upload.status(), reqwest::StatusCode::FORBIDDEN);

    let uploaded = client
        .put(format!(
            "{}/v1/artifacts/{artifact_id}/files/{hash}",
            context.base
        ))
        .bearer_auth(&deploy_token)
        .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
        .body(bytes)
        .send()
        .await?;
    assert_eq!(uploaded.status(), reqwest::StatusCode::NO_CONTENT);

    let denied_delete = client
        .delete(format!("{}/v1/artifacts/{artifact_id}", context.base))
        .bearer_auth(&read_token)
        .send()
        .await?;
    assert_eq!(denied_delete.status(), reqwest::StatusCode::FORBIDDEN);

    let cleanup = client
        .delete(format!("{}/v1/artifacts/{artifact_id}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(cleanup.status(), reqwest::StatusCode::NO_CONTENT);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn anonymous_free_tool_endpoints_are_gone() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();

    // An anonymous create (no `mode: permanent`, no credential) is refused.
    let created = client
        .post(format!("{}/v1/artifacts", context.base))
        .json(&json!({
            "tier": "secure",
            "body_ciphertext_b64": "ZXBoZW1lcmFsLWludGVncmF0aW9u",
            "body_iv_b64": "AAAAAAAAAAAAAAAA",
            "title": "Anonymous create"
        }))
        .send()
        .await?;
    assert_eq!(created.status(), reqwest::StatusCode::UNPROCESSABLE_ENTITY);

    // The old ephemeral id shape no longer resolves, and the anonymous TTL
    // update and delete routes do not exist for it.
    let preview = client
        .get(format!("{}/p/abcdefghij", context.base))
        .send()
        .await?;
    assert_eq!(preview.status(), reqwest::StatusCode::NOT_FOUND);
    let patched = client
        .patch(format!("{}/v1/artifacts/abcdefghij", context.base))
        .json(&json!({"ttl_minutes": 1}))
        .send()
        .await?;
    assert_eq!(patched.status(), reqwest::StatusCode::NOT_FOUND);
    let deleted = client
        .delete(format!("{}/v1/artifacts/abcdefghij", context.base))
        .send()
        .await?;
    assert_eq!(deleted.status(), reqwest::StatusCode::BAD_REQUEST);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker and Node/Vite"]
async fn real_vite_build_deploys_and_renders() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let fixture =
        std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/fixtures/vite-react");
    let output_dir = tempfile::tempdir()?;
    let build = Command::new("npm")
        .args(["exec", "--", "vite", "build", "--outDir"])
        .arg(output_dir.path())
        .current_dir(&fixture)
        .output()?;
    assert!(
        build.status.success(),
        "Vite build failed: {}",
        String::from_utf8_lossy(&build.stderr)
    );
    let (url, _) = deploy_directory(&context, &RetryingClient::new(), output_dir.path()).await?;
    let preview = RetryingClient::new().get(&url).send().await?;
    assert_eq!(preview.status(), reqwest::StatusCode::OK);
    let index = preview.text().await?;
    assert!(index.contains("assets/"));
    let mut built_files = Vec::new();
    collect_files(output_dir.path(), output_dir.path(), &mut built_files)?;
    assert!(
        built_files.iter().any(|(path, _)| path.ends_with(".html")),
        "Vite output omitted HTML"
    );
    assert!(
        built_files.iter().any(|(path, _)| path.ends_with(".js")),
        "Vite output omitted JavaScript"
    );
    assert!(
        built_files.iter().any(|(path, _)| path.ends_with(".css")),
        "Vite output omitted CSS"
    );
    assert!(
        built_files.iter().any(|(path, _)| path.ends_with(".woff2")),
        "Vite output omitted WOFF2 font"
    );
    for (relative, _) in built_files {
        let file_url = if relative == "index.html" {
            url.clone()
        } else {
            format!("{}/{}", url.trim_end_matches('/'), relative)
        };
        let response = RetryingClient::new().get(file_url).send().await?;
        assert_eq!(response.status(), reqwest::StatusCode::OK, "{relative}");
        assert_eq!(
            response
                .headers()
                .get("x-content-type-options")
                .and_then(|value| value.to_str().ok()),
            Some("nosniff")
        );
        let expected_type = match std::path::Path::new(&relative)
            .extension()
            .and_then(|value| value.to_str())
        {
            Some("html") => "text/html",
            Some("css") => "text/css",
            Some("js") => "application/javascript",
            Some("woff2") => "font/woff2",
            _ => "application/octet-stream",
        };
        assert!(
            response
                .headers()
                .get("content-type")
                .and_then(|value| value.to_str().ok())
                .is_some_and(|value| value.starts_with(expected_type)),
            "{relative} content type"
        );
        if relative.ends_with(".js") {
            assert!(
                response
                    .bytes()
                    .await?
                    .windows(b"vite-react-bundle".len())
                    .any(|window| window == b"vite-react-bundle"),
                "built JS marker missing"
            );
        }
    }
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn incomplete_bundle_returns_404() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let index = b"<script src=\"app.js\"></script>";
    let app = b"console.log('bundle')";
    let response = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&bundle_payload(
            &[
                ("index.html", index, "text/html"),
                ("app.js", app, "application/javascript"),
            ],
            "index.html",
        ))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::CREATED);
    let body: Value = response.json().await?;
    let id = body["id"].as_str().ok_or("missing id")?;
    assert_eq!(
        client
            .get(format!("{}/p/{id}", context.base))
            .send()
            .await?
            .status(),
        reqwest::StatusCode::NOT_FOUND
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn nested_bundle_asset_uses_manifest_content_type() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let index = b"<h1>bundle</h1>";
    let app = b"console.log('bundle')";
    let id = create_and_upload_bundle(
        &context,
        &client,
        &[
            ("index.html", index, "text/html"),
            ("assets/app.js", app, "application/javascript"),
        ],
        "index.html",
    )
    .await?;
    assert_eq!(
        count_value(
            &context,
            &format!(
                "SELECT COUNT(*) AS count FROM artifacts WHERE id = '{id}' AND expires_at IS NULL"
            ),
            "count"
        )?,
        1,
        "completed permanent bundles must not expire"
    );
    let response = client
        .get(format!("{}/p/{id}/assets/app.js", context.base))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::OK);
    assert!(response
        .headers()
        .get("content-type")
        .and_then(|v| v.to_str().ok())
        .is_some_and(|v| v.starts_with("application/javascript")));
    assert_eq!(
        response
            .headers()
            .get("x-content-type-options")
            .and_then(|v| v.to_str().ok()),
        Some("nosniff")
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn expired_incomplete_bundle_is_cleaned_up() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let index = b"<h1>expired</h1>";
    let script = b"console.log('expired')";
    let index_hash = sha256(index);
    let script_hash = sha256(script);
    let response = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&bundle_payload(
            &[
                ("index.html", index, "text/html"),
                ("app.js", script, "application/javascript"),
            ],
            "index.html",
        ))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::CREATED);
    let body: Value = response.json().await?;
    let id = body["id"].as_str().ok_or("missing id")?;
    let first_upload = client
        .put(format!(
            "{}/v1/artifacts/{id}/files/{index_hash}",
            context.base
        ))
        .bearer_auth(&context.token)
        .body(index.to_vec())
        .send()
        .await?;
    assert_eq!(first_upload.status(), reqwest::StatusCode::NO_CONTENT);
    assert_eq!(count_value(&context, &format!("SELECT COUNT(*) AS count FROM files f JOIN artifacts a ON a.row_id = f.artifact_row_id WHERE a.id = '{id}'"), "count")?, 1);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{index_hash}'"),
            "count"
        )?,
        1
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{script_hash}'"),
            "count"
        )?,
        1
    );
    let row_id = d1_row(
        &context,
        &format!(
            "SELECT row_id FROM artifacts WHERE id = '{id}' AND expires_at IS NOT NULL LIMIT 1"
        ),
    )?["row_id"]
        .as_str()
        .ok_or("artifact row id was not text")?
        .to_string();
    let update = format!("UPDATE artifacts SET expires_at = '2000-01-01T00:00:00Z' WHERE row_id = '{row_id}' AND id = '{id}'");
    d1_execute(&context, &update)?;
    let upload = client
        .put(format!(
            "{}/v1/artifacts/{id}/files/{script_hash}",
            context.base
        ))
        .bearer_auth(&context.token)
        .body(script.to_vec())
        .send()
        .await?;
    assert_eq!(upload.status(), reqwest::StatusCode::NOT_FOUND);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE id = '{id}'"),
            "count"
        )?,
        0
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM provenance WHERE artifact_row_id = '{row_id}'"),
            "count"
        )?,
        0
    );
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM files WHERE artifact_row_id = '{row_id}'"),
            "count"
        )?,
        0
    );
    assert_eq!(count_value(&context, &format!("SELECT COUNT(*) AS count FROM blobs WHERE content_hash IN ('{index_hash}', '{script_hash}')"), "count")?, 0);
    for hash in [index_hash, script_hash] {
        assert_eq!(
            client
                .get(format!("{}/v1/blobs/{hash}", context.base))
                .bearer_auth(&context.token)
                .send()
                .await?
                .status(),
            reqwest::StatusCode::NOT_FOUND
        );
    }
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn same_hash_paths_share_one_blob_and_manifest_types() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    // Run-unique bytes: identical across the two paths so the sharing assertion
    // means something, but never bytes an earlier run already stored. This suite
    // shares one persisted D1/R2 store across every run in the same stack, and a
    // re-post of identical content is idempotent, so fixed bytes would make the
    // create report no missing files (and this test fail) on the second run.
    let bytes = format!(
        "same bytes {}",
        std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)?
            .as_nanos()
    )
    .into_bytes();
    let hash = sha256(&bytes);
    let response = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&bundle_payload(
            &[
                ("index.html", bytes.as_slice(), "text/html"),
                ("assets/app.js", bytes.as_slice(), "application/javascript"),
            ],
            "index.html",
        ))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::CREATED);
    let body: Value = response.json().await?;
    assert_eq!(body["missing_files"], json!([hash]));
    let id = body["id"].as_str().ok_or("missing id")?.to_string();
    let upload = client
        .put(format!("{}/v1/artifacts/{id}/files/{hash}", context.base))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "text/html")
        .body(bytes.to_vec())
        .send()
        .await?;
    assert_eq!(upload.status(), reqwest::StatusCode::NO_CONTENT);
    assert_eq!(count_value(&context, &format!("SELECT COUNT(*) AS count FROM files f JOIN artifacts a ON a.row_id = f.artifact_row_id WHERE a.id = '{id}'"), "count")?, 2);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT ref_count AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        2
    );
    let index_response = client
        .get(format!("{}/p/{id}", context.base))
        .send()
        .await?;
    assert_eq!(index_response.status(), reqwest::StatusCode::OK);
    assert!(index_response
        .headers()
        .get("content-type")
        .and_then(|v| v.to_str().ok())
        .is_some_and(|v| v.starts_with("text/html")));
    let script_response = client
        .get(format!("{}/p/{id}/assets/app.js", context.base))
        .send()
        .await?;
    assert_eq!(script_response.status(), reqwest::StatusCode::OK);
    assert!(script_response
        .headers()
        .get("content-type")
        .and_then(|v| v.to_str().ok())
        .is_some_and(|v| v.starts_with("application/javascript")));
    client
        .delete(format!("{}/v1/artifacts/{id}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?
        .error_for_status()?;
    assert_eq!(count_value(&context, &format!("SELECT COUNT(*) AS count FROM files f JOIN artifacts a ON a.row_id = f.artifact_row_id WHERE a.id = '{id}'"), "count")?, 0);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM blobs WHERE content_hash = '{hash}'"),
            "count"
        )?,
        0
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker and Node/Vite"]
async fn redeploying_changed_bundle_uploads_one_file() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let fixture =
        std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/fixtures/vite-react");
    let output_dir = tempfile::tempdir()?;
    let build = Command::new("npm")
        .args(["exec", "--", "vite", "build", "--outDir"])
        .arg(output_dir.path())
        .current_dir(&fixture)
        .output()?;
    assert!(
        build.status.success(),
        "Vite build failed: {}",
        String::from_utf8_lossy(&build.stderr)
    );
    let mut initial_files = Vec::new();
    collect_files(output_dir.path(), output_dir.path(), &mut initial_files)?;
    let client = RetryingClient::new();
    // The Vite build is deterministic and this store is shared with every
    // earlier run in the same stack, so the build has to be revised into
    // something no run has published before it is first deployed. Otherwise the
    // second deploy's changed index.html is already stored and the CLI reports
    // zero uploads -- an already-populated store, not a failed upload.
    let revision = output_dir.path().join("index.html");
    let mut html = fs::read_to_string(&revision)?;
    html.push_str(&format!(
        "<!-- run {} -->",
        std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)?
            .as_nanos()
    ));
    fs::write(&revision, html)?;
    deploy_directory(&context, &client, output_dir.path()).await?;
    let changed = output_dir.path().join("index.html");
    let mut html = fs::read_to_string(&changed)?;
    html.push_str("<!-- changed -->");
    fs::write(changed, html)?;
    let (_, uploaded) = deploy_directory(&context, &client, output_dir.path()).await?;
    assert_eq!(
        uploaded,
        1,
        "only the changed index.html should be uploaded; {} files total",
        initial_files.len()
    );
    Ok(())
}

// ── RUB-437: artifact versioning ─────────────────────────────────────────
//
// End-to-end coverage of the versioning contract against a live local Worker
// (openapi/artfct.yaml; the data-model invariants live in the header of
// migrations/0006_artifact_versions.sql). Every test uses unique bytes so a
// shared local D1/R2 cannot make one test's artifact answer another's read.

/// Whether `id` is the 13-character lowercase base36 shape a new permanent
/// artifact gets (RUB-437).
fn is_stable_id(id: &str) -> bool {
    id.len() == 13
        && id
            .chars()
            .all(|value| value.is_ascii_lowercase() || value.is_ascii_digit())
}

/// A new-version request body: the create body's bundle fields, without the
/// `mode`/`tier` a version never changes.
fn version_payload(bytes: &[u8], provenance: Value) -> Value {
    let hash = sha256(bytes);
    json!({
        "title": "Storage integration version",
        "description": "Storage integration version",
        "thumbnail": "https://example.com/thumbnail.png",
        "preview_blurred": false,
        "expected_sharing": "public",
        "manifest": {"entrypoint": "index.html", "external_origins": [], "files": [{
            "path": "index.html", "content_type": "text/html; charset=utf-8", "size_bytes": bytes.len(), "sha256": hash
        }]},
        "provenance": provenance
    })
}

async fn post_version(
    context: &Context,
    client: &RetryingClient,
    artifact_id: &str,
    bytes: &[u8],
    provenance: Value,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    let response = client
        .post(format!(
            "{}/v1/artifacts/{artifact_id}/versions",
            context.base
        ))
        .bearer_auth(&context.token)
        .json(&version_payload(bytes, provenance))
        .send()
        .await?;
    let status = response.status();
    let body: Value = response.json().await?;
    Ok((status, body))
}

async fn post_restore(
    context: &Context,
    client: &RetryingClient,
    artifact_id: &str,
    version: u32,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    let response = client
        .post(format!(
            "{}/v1/artifacts/{artifact_id}/versions/{version}/restore",
            context.base
        ))
        .bearer_auth(&context.token)
        .json(&json!({"expected_sharing": "public"}))
        .send()
        .await?;
    let status = response.status();
    let body: Value = response.json().await?;
    Ok((status, body))
}

async fn upload_version_file(
    context: &Context,
    client: &RetryingClient,
    artifact_id: &str,
    bytes: &[u8],
) -> Result<(), Box<dyn Error>> {
    let hash = sha256(bytes);
    let upload = client
        .put(format!(
            "{}/v1/artifacts/{artifact_id}/files/{hash}",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
        .body(bytes.to_vec())
        .send()
        .await?;
    assert_eq!(upload.status(), reqwest::StatusCode::NO_CONTENT);
    Ok(())
}

/// Publishes `bytes` as the artifact's next version and uploads its one file,
/// returning the create-version response body.
async fn publish_version(
    context: &Context,
    client: &RetryingClient,
    artifact_id: &str,
    bytes: &[u8],
) -> Result<Value, Box<dyn Error>> {
    let (status, body) = post_version(context, client, artifact_id, bytes, json!({})).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::CREATED,
        "unseen bytes should create a version: {body}"
    );
    assert_eq!(body["missing_files"], json!([sha256(bytes)]));
    upload_version_file(context, client, artifact_id, bytes).await?;
    Ok(body)
}

async fn artifact_metadata(
    context: &Context,
    client: &RetryingClient,
    artifact_id: &str,
) -> Result<Value, Box<dyn Error>> {
    let response = client
        .get(format!("{}/v1/artifacts/{artifact_id}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::OK);
    Ok(response.json().await?)
}

async fn org_content_read(
    context: &Context,
    client: &RetryingClient,
    artifact_id: &str,
) -> Result<Value, Box<dyn Error>> {
    let response = client
        .get(format!(
            "{}/v1/orgs/{}/artifacts/{artifact_id}/content",
            context.base, context.org
        ))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::OK);
    Ok(response.json().await?)
}

async fn version_list(
    context: &Context,
    client: &RetryingClient,
    artifact_id: &str,
) -> Result<Value, Box<dyn Error>> {
    let response = client
        .get(format!(
            "{}/v1/artifacts/{artifact_id}/versions",
            context.base
        ))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::OK);
    Ok(response.json().await?)
}

async fn get_and_read(
    client: &RetryingClient,
    url: String,
) -> Result<(reqwest::StatusCode, Vec<u8>), Box<dyn Error>> {
    let response = client.get(url).send().await?;
    let status = response.status();
    let bytes = response.bytes().await?;
    Ok((status, bytes.as_ref().to_vec()))
}

/// `(rows, max ref_count)` for one blob: a released blob is either gone or at
/// ref_count zero. `MAX` over no rows is NULL, so it coalesces to zero.
fn blob_state(context: &Context, content_hash: &str) -> Result<(i64, i64), Box<dyn Error>> {
    let row = d1_row(
        context,
        &format!(
            "SELECT COUNT(*) AS row_count, COALESCE(MAX(ref_count), 0) AS ref_count FROM blobs WHERE content_hash = '{content_hash}'"
        ),
    )?;
    Ok((
        row["row_count"]
            .as_i64()
            .ok_or("row_count was not an integer")?,
        row["ref_count"]
            .as_i64()
            .ok_or("ref_count was not an integer")?,
    ))
}

fn artifact_row_id(context: &Context, artifact_id: &str) -> Result<String, Box<dyn Error>> {
    Ok(d1_row(
        context,
        &format!("SELECT row_id FROM artifacts WHERE id = '{artifact_id}'"),
    )?["row_id"]
        .as_str()
        .ok_or("row_id was not text")?
        .to_string())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn new_artifacts_get_a_13_character_stable_id() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("stable-id");
    let created = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&permanent_payload(&bytes, json!({})))
        .send()
        .await?;
    assert_eq!(created.status(), reqwest::StatusCode::CREATED);
    let body: Value = created.json().await?;
    let id = body["id"].as_str().ok_or("create response omitted id")?;
    assert!(
        is_stable_id(id),
        "a new permanent artifact id must be 13 lowercase base36 characters, got {id}"
    );
    assert_eq!(body["version"], 1, "a new artifact starts at version 1");
    // Complete the v1 upload so the artifact does not sit pending.
    upload_version_file(&context, &client, id, &bytes).await?;
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn publishing_v2_keeps_the_id_and_serves_new_content() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let v1 = unique_html("versions-alpha");
    let v2 = unique_html("versions-beta");
    let (id, v1_hash) = create_and_upload(&context, &client, &v1, json!({})).await?;

    let published = publish_version(&context, &client, &id, &v2).await?;
    assert_eq!(published["id"].as_str(), Some(id.as_str()));
    assert_eq!(published["version"], 2, "a second publish is version 2");
    // RUB-516: updating an existing artifact is not a create.
    assert_eq!(published["created"], false);
    let expected_url = format!("{}/p/{id}/", context.base);
    assert_eq!(published["url"].as_str(), Some(expected_url.as_str()));

    // The unversioned path follows the current version...
    let (status, current) = get_and_read(&client, format!("{}/p/{id}", context.base)).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert_eq!(current, v2, "/p/{id} must serve the newest version");

    // ...and the version-addressed path keeps serving v1.
    let (status, old) = get_and_read(&client, format!("{}/p/{id}/v:1/", context.base)).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert_eq!(old, v1, "an addressed version keeps its own bytes");
    assert_ne!(v1_hash, sha256(&v2));

    let metadata = artifact_metadata(&context, &client, &id).await?;
    assert_eq!(metadata["version"], 2);
    assert_eq!(metadata["version_count"], 2);

    let content = org_content_read(&context, &client, &id).await?;
    assert_eq!(
        content["version"], 2,
        "the content read reports the served version"
    );
    assert_eq!(
        content["content"].as_str(),
        Some(String::from_utf8(v2.clone())?.as_str())
    );

    let history = version_list(&context, &client, &id).await?;
    assert_eq!(history["current_version"], 2);
    let versions = history["versions"].as_array().ok_or("versions omitted")?;
    assert_eq!(versions.len(), 2, "history lists the completed versions");
    assert_eq!(versions[0]["version"], 2);
    assert_eq!(versions[0]["current"], true);
    assert_eq!(versions[1]["version"], 1);
    assert_eq!(versions[1]["current"], false);
    Ok(())
}

/// Publishes a multi-file bundle as the artifact's next version and uploads
/// every file the Worker reports missing.
async fn publish_bundle_version(
    context: &Context,
    client: &RetryingClient,
    artifact_id: &str,
    files: &[(&str, &[u8], &str)],
    entrypoint: &str,
) -> Result<Value, Box<dyn Error>> {
    let response = client
        .post(format!(
            "{}/v1/artifacts/{artifact_id}/versions",
            context.base
        ))
        .bearer_auth(&context.token)
        .json(&json!({
            "title": "Storage integration bundle version",
            "description": "Storage integration bundle version",
            "thumbnail": "https://example.com/thumbnail.png",
            "preview_blurred": false,
            "expected_sharing": "public",
            "manifest": {"entrypoint": entrypoint, "external_origins": [], "files": files.iter().map(|(path, bytes, content_type)| json!({"path": path, "content_type": content_type, "size_bytes": bytes.len(), "sha256": sha256(bytes)})).collect::<Vec<_>>()},
            "provenance": {}
        }))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::CREATED);
    let body: Value = response.json().await?;
    for hash in body["missing_files"]
        .as_array()
        .ok_or("missing_files omitted")?
    {
        let hash = hash.as_str().ok_or("invalid missing hash")?;
        let (_, bytes, content_type) = files
            .iter()
            .find(|(_, bytes, _)| sha256(bytes) == hash)
            .ok_or("missing local file")?;
        let upload = client
            .put(format!(
                "{}/v1/artifacts/{artifact_id}/files/{hash}",
                context.base
            ))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, content_type)
            .body(bytes.to_vec())
            .send()
            .await?;
        assert_eq!(upload.status(), reqwest::StatusCode::NO_CONTENT);
    }
    Ok(body)
}

/// RUB-563: the org content read lists every file of the *current* version
/// (path, sha256, content_type, size_bytes), sorted by path, so the standalone
/// packager can fetch each one. After a new version is promoted the list must
/// be that version's bundle, not v1's.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn org_content_read_lists_the_current_versions_files() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let html = unique_html("content-files-v1");
    let script = format!("console.log('v1 {}');", sha256(&html)).into_bytes();
    let id = create_and_upload_bundle(
        &context,
        &client,
        &[
            ("index.html", html.as_slice(), "text/html; charset=utf-8"),
            ("app.js", script.as_slice(), "application/javascript"),
        ],
        "index.html",
    )
    .await?;

    let content = org_content_read(&context, &client, &id).await?;
    assert_eq!(content["version"], 1);
    assert_eq!(content["entrypoint"], "index.html");
    assert_eq!(
        content["files"],
        json!([
            {"path": "app.js", "sha256": sha256(&script), "content_type": "application/javascript", "size_bytes": script.len()},
            {"path": "index.html", "sha256": sha256(&html), "content_type": "text/html; charset=utf-8", "size_bytes": html.len()},
        ]),
        "v1 lists both files, sorted by path"
    );

    let next_html = unique_html("content-files-v2");
    let next_style = format!("body{{color:#{}}}", &sha256(&next_html)[..6]).into_bytes();
    let published = publish_bundle_version(
        &context,
        &client,
        &id,
        &[
            (
                "index.html",
                next_html.as_slice(),
                "text/html; charset=utf-8",
            ),
            ("style.css", next_style.as_slice(), "text/css"),
        ],
        "index.html",
    )
    .await?;
    assert_eq!(published["version"], 2);

    let content = org_content_read(&context, &client, &id).await?;
    assert_eq!(content["version"], 2);
    assert_eq!(
        content["files"],
        json!([
            {"path": "index.html", "sha256": sha256(&next_html), "content_type": "text/html; charset=utf-8", "size_bytes": next_html.len()},
            {"path": "style.css", "sha256": sha256(&next_style), "content_type": "text/css", "size_bytes": next_style.len()},
        ]),
        "v2 lists v2's files only; v1's app.js is gone from the current bundle"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn reposting_identical_bytes_creates_no_new_version() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("version-noop");
    let (id, hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    let row_id = artifact_row_id(&context, &id)?;
    let before = count_value(
        &context,
        &format!(
            "SELECT COUNT(*) AS count FROM artifact_versions WHERE artifact_row_id = '{row_id}'"
        ),
        "count",
    )?;
    assert_eq!(before, 1, "a new artifact records exactly its v1");

    let (status, body) = post_version(&context, &client, &id, &bytes, json!({})).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "identical bytes must not create a version: {body}"
    );
    assert_eq!(body["created"], false);
    assert_eq!(body["version"], 1);
    assert_eq!(body["missing_files"], json!([]));
    let after = count_value(
        &context,
        &format!(
            "SELECT COUNT(*) AS count FROM artifact_versions WHERE artifact_row_id = '{row_id}'"
        ),
        "count",
    )?;
    assert_eq!(
        after, before,
        "a no-op repost must not add an artifact_versions row"
    );

    // Re-posting the same bytes as a *create* also names the same artifact.
    let (same_id, same_hash) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    assert_eq!(same_id, id);
    assert_eq!(same_hash, hash);
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS count FROM artifacts WHERE id = '{id}'"),
            "count"
        )?,
        1,
        "identical bytes must not add an artifacts row"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn restore_creates_a_new_version() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let v1 = unique_html("restore-alpha");
    let v2 = unique_html("restore-beta");
    let (id, _) = create_and_upload(&context, &client, &v1, json!({})).await?;
    publish_version(&context, &client, &id, &v2).await?;

    let (status, current) = get_and_read(&client, format!("{}/p/{id}", context.base)).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert_eq!(current, v2);

    let (status, restored) = post_restore(&context, &client, &id, 1).await?;
    assert_eq!(status, reqwest::StatusCode::CREATED);
    assert_eq!(restored["version"], 3, "restoring v1 publishes a new v3");
    assert_eq!(restored["created"], false);

    let response = client
        .get(format!("{}/v1/artifacts/{id}/versions/3", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::OK);
    let version: Value = response.json().await?;
    assert_eq!(version["restored_from"], 1);
    assert_eq!(version["current"], true);

    let (status, served) = get_and_read(&client, format!("{}/p/{id}", context.base)).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert_eq!(served, v1, "restoring v1 makes its bytes current again");

    let (status, body) = post_restore(&context, &client, &id, 3).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "restoring the current version is a no-op: {body}"
    );
    assert_eq!(body["created"], false);
    assert_eq!(body["version"], 3);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker and local R2 storage"]
async fn old_version_blob_survives_the_orphan_sweep() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let v1 = unique_html("sweep-alpha");
    let v2 = unique_html("sweep-beta");
    let (id, v1_hash) = create_and_upload(&context, &client, &v1, json!({})).await?;
    publish_version(&context, &client, &id, &v2).await?;

    // v1's blob is no longer the current copy's, but invariant 3 counts every
    // version's manifest files, so it must stay positively referenced.
    let (rows, ref_count) = blob_state(&context, &v1_hash)?;
    assert_eq!(rows, 1, "v1's blob metadata must survive promotion");
    assert!(
        ref_count > 0,
        "the old version's blob must stay referenced, ref_count={ref_count}"
    );
    assert!(
        r2_object_get(&context, &v1_hash)?.status.success(),
        "v1's R2 object exists before the sweep"
    );

    let sweep = client
        .post(format!(
            "{}/v1/internal/orgs/{}/governance/sweep-orphans",
            context.base, context.org
        ))
        .header(
            reqwest::header::AUTHORIZATION,
            &format!("Bearer {}", context.governance_secret),
        )
        .send()
        .await?;
    assert_eq!(sweep.status(), reqwest::StatusCode::OK);

    let (rows, ref_count) = blob_state(&context, &v1_hash)?;
    assert_eq!(
        rows, 1,
        "the sweep must not delete a blob an old version still references"
    );
    assert!(ref_count > 0);
    assert!(
        r2_object_get(&context, &v1_hash)?.status.success(),
        "v1's R2 object must survive the sweep"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn revoking_revokes_every_version() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let v1 = unique_html("revoke-alpha");
    let v2 = unique_html("revoke-beta");
    let (id, _) = create_and_upload(&context, &client, &v1, json!({})).await?;
    publish_version(&context, &client, &id, &v2).await?;

    let revoked = client
        .patch(format!(
            "{}/v1/orgs/{}/artifacts/{id}",
            context.base, context.org
        ))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(revoked.status(), reqwest::StatusCode::OK);
    let body: Value = revoked.json().await?;
    assert_eq!(body["id"].as_str(), Some(id.as_str()));
    assert!(
        body["revoked_at"].is_string(),
        "revocation stamps revoked_at: {body}"
    );

    // Revocation is a column on the single artifact row, so it covers every
    // version by construction.
    for path in [
        format!("/p/{id}"),
        format!("/p/{id}/v:1/"),
        format!("/p/{id}/v:2/"),
    ] {
        let response = client.get(format!("{}{path}", context.base)).send().await?;
        assert_eq!(
            response.status(),
            reqwest::StatusCode::NOT_FOUND,
            "a revoked artifact must not serve {path}"
        );
    }

    let (status, _) = post_version(
        &context,
        &client,
        &id,
        &unique_html("revoke-gamma"),
        json!({}),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::NOT_FOUND,
        "publishing a version of a revoked artifact is 404, not 403"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn hard_delete_releases_every_version_blob() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let v1 = unique_html("delete-versions-alpha");
    let v2 = unique_html("delete-versions-beta");
    let (id, v1_hash) = create_and_upload(&context, &client, &v1, json!({})).await?;
    publish_version(&context, &client, &id, &v2).await?;
    let v2_hash = sha256(&v2);
    assert_ne!(v1_hash, v2_hash);
    let row_id = artifact_row_id(&context, &id)?;

    let delete = client
        .delete(format!("{}/v1/artifacts/{id}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert_eq!(delete.status(), reqwest::StatusCode::NO_CONTENT);

    assert_eq!(
        count_value(
            &context,
            &format!(
                "SELECT COUNT(*) AS count FROM artifact_versions WHERE artifact_row_id = '{row_id}'"
            ),
            "count"
        )?,
        0,
        "no version row may survive a hard delete"
    );
    assert_eq!(
        count_value(
            &context,
            &format!(
                "SELECT COUNT(*) AS count FROM version_files WHERE version_id IN (SELECT id FROM artifact_versions WHERE artifact_row_id = '{row_id}')"
            ),
            "count"
        )?,
        0,
        "no version_files row may survive a hard delete"
    );

    for hash in [&v1_hash, &v2_hash] {
        let (rows, ref_count) = blob_state(&context, hash)?;
        assert!(
            rows == 0 || ref_count == 0,
            "a hard delete must release {hash}: rows={rows} ref_count={ref_count}"
        );
    }
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn legacy_32_character_artifact_accepts_a_new_version() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let v1 = unique_html("legacy-v1");
    let v2 = unique_html("legacy-v2");
    let (stable_id, _) = create_and_upload(&context, &client, &v1, json!({})).await?;

    // A pre-versioning artifact carried a 32-character hex id. The migration's
    // backfill makes every existing row a v1, and every dependant hangs off
    // `row_id`, so renaming only the id column reproduces that shape without
    // hand-building an artifact across four tables.
    let legacy_id = sha256(&v1)[..32].to_string();
    assert_eq!(legacy_id.len(), 32);
    d1_execute(
        &context,
        &format!("UPDATE artifacts SET id = '{legacy_id}' WHERE id = '{stable_id}'"),
    )?;

    let (status, body) = post_version(&context, &client, &legacy_id, &v2, json!({})).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::CREATED,
        "a 32-character legacy id accepts a new version: {body}"
    );
    assert_eq!(body["version"], 2);
    assert_eq!(body["id"].as_str(), Some(legacy_id.as_str()));
    upload_version_file(&context, &client, &legacy_id, &v2).await?;

    let metadata = artifact_metadata(&context, &client, &legacy_id).await?;
    assert_eq!(metadata["version"], 2);
    let (status, served) = get_and_read(&client, format!("{}/p/{legacy_id}", context.base)).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert_eq!(served, v2);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn pending_v2_does_not_replace_v1_until_uploaded() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let v1 = unique_html("pending-alpha");
    let v2 = unique_html("pending-beta");
    let (id, _) = create_and_upload(&context, &client, &v1, json!({})).await?;

    let (status, body) = post_version(&context, &client, &id, &v2, json!({})).await?;
    assert_eq!(status, reqwest::StatusCode::CREATED);
    assert_eq!(body["version"], 2);
    assert_eq!(body["missing_files"], json!([sha256(&v2)]));

    // A pending version lives only on its artifact_versions row, so the current
    // copy keeps serving and the pending upload is not yet history.
    let (status, served) = get_and_read(&client, format!("{}/p/{id}", context.base)).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert_eq!(
        served, v1,
        "a pending v2 must not replace the current version"
    );
    let metadata = artifact_metadata(&context, &client, &id).await?;
    assert_eq!(metadata["version"], 1);
    assert_eq!(
        metadata["version_count"], 1,
        "a pending version is not counted in history"
    );

    upload_version_file(&context, &client, &id, &v2).await?;

    let (status, served) = get_and_read(&client, format!("{}/p/{id}", context.base)).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert_eq!(served, v2, "completing the upload promotes v2");
    let metadata = artifact_metadata(&context, &client, &id).await?;
    assert_eq!(metadata["version"], 2);
    assert_eq!(metadata["version_count"], 2);
    Ok(())
}

fn collect_files(
    root: &std::path::Path,
    current: &std::path::Path,
    files: &mut Vec<(String, Vec<u8>)>,
) -> Result<(), Box<dyn Error>> {
    for entry in fs::read_dir(current)? {
        let path = entry?.path();
        if path.is_dir() {
            collect_files(root, &path, files)?;
        } else {
            files.push((
                path.strip_prefix(root)?
                    .to_string_lossy()
                    .replace('\\', "/"),
                fs::read(path)?,
            ));
        }
    }
    Ok(())
}

// ---------------------------------------------------------------------------
// RUB-438: sharing (private/team/public), edit access and artifact ownership,
// driven against the live Worker with the extra credentials the stack mints.
// Missing optional tokens fail the test (RUB-471): a silent Ok(()) made the
// suite report green when mcp-e2e-stack failed to mint member credentials.
// ---------------------------------------------------------------------------

/// One JSON request under an explicit bearer token. The suite's own helpers all
/// use `context.token`; these tests need several identities at once.
async fn send_json(
    request: RetryingRequest,
    token: &str,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    let response = request.bearer_auth(token).send().await?;
    let status = response.status();
    let body: Value = response.json().await?;
    Ok((status, body))
}

/// `GET`s `url` with `token` and returns the status and the whole body.
async fn get_and_read_as(
    client: &RetryingClient,
    token: &str,
    url: String,
) -> Result<(reqwest::StatusCode, Vec<u8>), Box<dyn Error>> {
    let response = client.get(url).bearer_auth(token).send().await?;
    let status = response.status();
    let bytes = response.bytes().await?;
    Ok((status, bytes.as_ref().to_vec()))
}

/// A permanent create body that names sharing and edit access directly, as the
/// new contract allows, instead of the deprecated `tier` alias.
fn sharing_payload(bytes: &[u8], sharing: &str, edit_access: &str) -> Value {
    json!({
        "mode": "permanent",
        "sharing": sharing,
        "edit_access": edit_access,
        "title": "Sharing integration",
        "description": "Sharing integration",
        "thumbnail": "https://example.com/thumbnail.png",
        "preview_blurred": false,
        "manifest": {"entrypoint": "index.html", "external_origins": [], "files": [{
            "path": "index.html", "content_type": "text/html; charset=utf-8",
            "size_bytes": bytes.len(), "sha256": sha256(bytes)
        }]},
        "provenance": {}
    })
}

/// Creates a permanent artifact as `token`'s user with the given sharing, then
/// uploads its one file with the same token. Returns the artifact id.
async fn create_sharing_artifact(
    context: &Context,
    client: &RetryingClient,
    token: &str,
    bytes: &[u8],
    sharing: &str,
    edit_access: &str,
) -> Result<String, Box<dyn Error>> {
    ensure_org_provisioned(context, client).await?;
    let payload = sharing_payload(bytes, sharing, edit_access);
    let (status, body) = send_json(
        client
            .post(format!("{}/v1/artifacts", context.base))
            .json(&payload),
        token,
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::CREATED,
        "create failed: {body}"
    );
    let id = body["id"]
        .as_str()
        .ok_or("create response omitted id")?
        .to_string();
    let hash = sha256(bytes);
    if body["missing_files"]
        .as_array()
        .is_some_and(|files| files.iter().any(|file| file == &hash))
    {
        let upload = client
            .put(format!("{}/v1/artifacts/{id}/files/{hash}", context.base))
            .bearer_auth(token)
            .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
            .body(bytes.to_vec())
            .send()
            .await?;
        assert_eq!(upload.status(), reqwest::StatusCode::NO_CONTENT);
    }
    Ok(id)
}

async fn artifact_metadata_as(
    context: &Context,
    client: &RetryingClient,
    token: &str,
    artifact_id: &str,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client.get(format!("{}/v1/artifacts/{artifact_id}", context.base)),
        token,
    )
    .await
}

async fn org_list_as(
    context: &Context,
    client: &RetryingClient,
    token: &str,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client.get(format!(
            "{}/v1/orgs/{}/artifacts",
            context.base, context.org
        )),
        token,
    )
    .await
}

async fn version_list_as(
    context: &Context,
    client: &RetryingClient,
    token: &str,
    artifact_id: &str,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client.get(format!(
            "{}/v1/artifacts/{artifact_id}/versions",
            context.base
        )),
        token,
    )
    .await
}

async fn get_version_as(
    context: &Context,
    client: &RetryingClient,
    token: &str,
    artifact_id: &str,
    version: u64,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client.get(format!(
            "{}/v1/artifacts/{artifact_id}/versions/{version}",
            context.base
        )),
        token,
    )
    .await
}

async fn patch_sharing_as(
    context: &Context,
    client: &RetryingClient,
    token: &str,
    artifact_id: &str,
    body: Value,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client
            .patch(format!(
                "{}/v1/artifacts/{artifact_id}/sharing",
                context.base
            ))
            .json(&body),
        token,
    )
    .await
}

async fn post_version_as(
    context: &Context,
    client: &RetryingClient,
    token: &str,
    artifact_id: &str,
    bytes: &[u8],
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client
            .post(format!(
                "{}/v1/artifacts/{artifact_id}/versions",
                context.base
            ))
            .json(&version_payload(bytes, json!({}))),
        token,
    )
    .await
}

/// A `POST` to an internal, limits-secret-authenticated endpoint.
async fn internal_post(
    context: &Context,
    client: &RetryingClient,
    secret: &str,
    path: &str,
    body: Value,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client.post(format!("{}{path}", context.base)).json(&body),
        secret,
    )
    .await
}

/// The `user_id` claim of an org JWT, decoded without verifying the signature:
/// these tests minted the token themselves and only compare identities.
fn token_user_id(token: &str) -> Result<String, Box<dyn Error>> {
    use base64::Engine as _;

    let payload = token.split('.').nth(1).ok_or("token is not a JWT")?;
    let decoded = base64::engine::general_purpose::URL_SAFE_NO_PAD.decode(payload)?;
    let claims: Value = serde_json::from_slice(&decoded)?;
    Ok(claims["user_id"]
        .as_str()
        .ok_or("token has no user_id")?
        .to_string())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn private_artifact_is_hidden_from_other_members() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    // The owner is a plain member, not the admin, so "the owner sees it" and
    // "an admin sees it" are two different rules; the viewer is a third user.
    let (owner_token, viewer_token) = require_member_pair(&context)?;
    let client = RetryingClient::new();
    let bytes = unique_html("private-hiding");
    let id =
        create_sharing_artifact(&context, &client, owner_token, &bytes, "private", "view").await?;

    // A different non-admin member is neither owner nor viewer: private is a
    // 404 on every read path, never a 403 that would confirm it exists.
    let (status, _) = artifact_metadata_as(&context, &client, viewer_token, &id).await?;
    assert_eq!(status, reqwest::StatusCode::NOT_FOUND);

    let (status, list) = org_list_as(&context, &client, viewer_token).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert!(
        !list["artifacts"]
            .as_array()
            .ok_or("list omitted artifacts")?
            .iter()
            .any(|artifact| artifact["id"] == id),
        "a private artifact must not appear in another member's org list"
    );

    let (status, _) = version_list_as(&context, &client, viewer_token, &id).await?;
    assert_eq!(status, reqwest::StatusCode::NOT_FOUND);

    let (status, _) =
        get_and_read_as(&client, viewer_token, format!("{}/p/{id}/", context.base)).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::NOT_FOUND,
        "a private artifact must not be served to a non-owner member"
    );

    // The owner and an admin both see it.
    let (status, _) = artifact_metadata_as(&context, &client, owner_token, &id).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "the owner sees their own artifact"
    );
    let (status, _) = artifact_metadata_as(&context, &client, &context.token, &id).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "a team admin sees a private artifact"
    );
    let (status, list) = org_list_as(&context, &client, owner_token).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert!(
        list["artifacts"]
            .as_array()
            .ok_or("list omitted artifacts")?
            .iter()
            .any(|artifact| artifact["id"] == id),
        "the owner's org list contains their private artifact"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn private_artifact_is_never_served_anonymously() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("private-anonymous");
    let id = create_sharing_artifact(&context, &client, &context.token, &bytes, "private", "view")
        .await?;

    let (status, body) = get_and_read(&client, format!("{}/p/{id}/", context.base)).await?;
    assert_ne!(
        status,
        reqwest::StatusCode::OK,
        "a private artifact must never be served with no credential: {}",
        String::from_utf8_lossy(&body)
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn sharing_change_takes_effect_on_next_request() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let owner_token = require_member_token(&context)?;
    let client = RetryingClient::new();
    let bytes = unique_html("sharing-downgrade");
    let id =
        create_sharing_artifact(&context, &client, owner_token, &bytes, "public", "view").await?;

    // A public artifact is served with no credential, and the response is
    // uncached, so a later downgrade cannot be outlived by a cache.
    let served = client
        .get(format!("{}/p/{id}/", context.base))
        .send()
        .await?;
    assert_eq!(served.status(), reqwest::StatusCode::OK);
    assert_eq!(
        response_header(&served, "cache-control"),
        "private, no-store"
    );
    assert_eq!(served.bytes().await?.as_ref(), bytes.as_slice());

    let (status, body) = patch_sharing_as(
        &context,
        &client,
        owner_token,
        &id,
        json!({"sharing": "team"}),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "sharing change failed: {body}"
    );
    assert_eq!(body["sharing"], "team");
    assert_eq!(body["previous_sharing"], "public");

    // The downgrade is live on the very next request: no credential, no body.
    let (status, _) = get_and_read(&client, format!("{}/p/{id}/", context.base)).await?;
    assert_ne!(
        status,
        reqwest::StatusCode::OK,
        "a downgraded artifact is no longer anonymous"
    );

    // The team artifact still serves to its member, under the same no-store
    // policy.
    let served = client
        .get(format!("{}/p/{id}/", context.base))
        .bearer_auth(owner_token)
        .send()
        .await?;
    assert_eq!(served.status(), reqwest::StatusCode::OK);
    assert_eq!(
        response_header(&served, "cache-control"),
        "private, no-store"
    );
    assert_eq!(served.bytes().await?.as_ref(), bytes.as_slice());
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn only_owner_or_admin_can_change_sharing() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let (owner_token, viewer_token, other_org_token) = require_sharing_actors(&context)?;
    let client = RetryingClient::new();
    let bytes = unique_html("sharing-permission");
    let id =
        create_sharing_artifact(&context, &client, owner_token, &bytes, "team", "view").await?;

    // A plain member who is not the owner may not change it.
    let (status, _) = patch_sharing_as(
        &context,
        &client,
        viewer_token,
        &id,
        json!({"sharing": "private"}),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::FORBIDDEN);

    // Another org's admin cannot even see it: 404, not 403.
    let (status, _) = patch_sharing_as(
        &context,
        &client,
        other_org_token,
        &id,
        json!({"sharing": "private"}),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::NOT_FOUND);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn public_sharing_off_downgrades_and_refuses_public() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let secret = require_limits_secret(&context)?;
    let client = RetryingClient::new();
    let bytes = unique_html("public-off");
    let id = create_sharing_artifact(&context, &client, &context.token, &bytes, "public", "view")
        .await?;

    // Turning public off downgrades every live public artifact in the same
    // call and names the ones it moved.
    let (status, body) = internal_post(
        &context,
        &client,
        secret,
        "/v1/internal/org-settings",
        json!({"org": context.org.clone(), "public_sharing_allowed": false}),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "settings write failed: {body}"
    );
    assert!(
        body["downgraded"]
            .as_array()
            .ok_or("downgraded omitted")?
            .iter()
            .any(|downgraded| downgraded == &id),
        "the live public artifact must be listed as downgraded"
    );

    // Choosing public is refused with the stable code while it is off.
    let refused_bytes = unique_html("public-off-refused");
    let (status, body) = send_json(
        client
            .post(format!("{}/v1/artifacts", context.base))
            .json(&sharing_payload(&refused_bytes, "public", "view")),
        &context.token,
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::FORBIDDEN,
        "public must be refused while the team has it off: {body}"
    );
    assert_eq!(body["error"]["code"], "public_sharing_disabled");

    // Re-enable so the rest of the suite sees the default.
    let (status, _) = internal_post(
        &context,
        &client,
        secret,
        "/v1/internal/org-settings",
        json!({"org": context.org.clone(), "public_sharing_allowed": true}),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn team_edit_lets_members_publish_versions() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let (owner_token, publisher_token) = require_member_pair(&context)?;
    let client = RetryingClient::new();
    let bytes = unique_html("team-edit-v1");
    let id =
        create_sharing_artifact(&context, &client, owner_token, &bytes, "team", "view").await?;

    // team + view: another member may see it but not version it.
    let (status, _) = post_version_as(
        &context,
        &client,
        publisher_token,
        &id,
        &unique_html("team-edit-v2"),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::FORBIDDEN);

    // The owner opens editing to the team.
    let (status, body) = patch_sharing_as(
        &context,
        &client,
        owner_token,
        &id,
        json!({"edit_access": "edit"}),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "edit_access change failed: {body}"
    );
    assert_eq!(body["edit_access"], "edit");

    let (status, body) = post_version_as(
        &context,
        &client,
        publisher_token,
        &id,
        &unique_html("team-edit-v2"),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::CREATED,
        "team + edit lets a member publish a version: {body}"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn public_edit_allows_another_org_to_publish_a_version() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let (owner_token, other_org_token) = require_member_and_other_org(&context)?;
    let client = RetryingClient::new();
    let bytes = unique_html("public-edit-v1");
    let id =
        create_sharing_artifact(&context, &client, owner_token, &bytes, "public", "edit").await?;

    // public + edit is the one cross-org write: any signed-in account may
    // publish a version.
    let v2 = unique_html("public-edit-v2");
    let (status, body) = post_version_as(&context, &client, other_org_token, &id, &v2).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::CREATED,
        "public + edit lets another org publish: {body}"
    );
    let version = body["version"].as_u64().ok_or("version omitted")?;

    // A novel file means the version starts pending; upload it as the same
    // other-org editor (the cross-org Public + edit upload path) so it
    // completes and history can be read back.
    let missing = body["missing_files"]
        .as_array()
        .cloned()
        .unwrap_or_default();
    assert!(
        !missing.is_empty(),
        "a novel file must be reported missing on a new version: {body}"
    );
    for hash in &missing {
        let hash = hash.as_str().ok_or("missing_files entry is not a string")?;
        let upload = client
            .put(format!("{}/v1/artifacts/{id}/files/{hash}", context.base))
            .bearer_auth(other_org_token)
            .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
            .body(v2.clone())
            .send()
            .await?;
        assert_eq!(
            upload.status(),
            reqwest::StatusCode::NO_CONTENT,
            "cross-org upload failed"
        );
    }

    // The version records the other-org user as its author. The owner reads it
    // back, because the version read path is same-org.
    let other_user = token_user_id(other_org_token)?;
    let (status, version_body) =
        get_version_as(&context, &client, &context.token, &id, version).await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "version read failed: {version_body}"
    );
    assert_eq!(
        version_body["created_by"].as_str(),
        Some(other_user.as_str()),
        "the version must record the cross-org publisher"
    );

    // public + view grants no such thing.
    let view_bytes = unique_html("public-view-v1");
    let view_id = create_sharing_artifact(
        &context,
        &client,
        owner_token,
        &view_bytes,
        "public",
        "view",
    )
    .await?;
    let (status, _) = post_version_as(
        &context,
        &client,
        other_org_token,
        &view_id,
        &unique_html("public-view-v2"),
    )
    .await?;
    assert!(
        status == reqwest::StatusCode::FORBIDDEN || status == reqwest::StatusCode::NOT_FOUND,
        "public + view must not let another org publish a version: {status}"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn owner_backfill_sets_owners() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let secret = require_limits_secret(&context)?;
    let client = RetryingClient::new();
    let bytes = unique_html("owner-backfill");
    let id =
        create_sharing_artifact(&context, &client, &context.token, &bytes, "team", "view").await?;

    // Simulate an artifact published before owners were recorded.
    d1_execute(
        &context,
        &format!("UPDATE artifacts SET user_id = NULL WHERE id = '{id}'"),
    )?;

    let owner = "e2e-backfill-owner";
    let (status, body) = internal_post(
        &context,
        &client,
        secret,
        &format!("/v1/internal/orgs/{}/owner-backfill", context.org),
        json!({"owner_user_id": owner}),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "owner backfill failed: {body}"
    );
    assert!(
        body["updated"].as_u64().ok_or("updated omitted")? >= 1,
        "the ownerless artifact must be counted: {body}"
    );

    let row = d1_row(
        &context,
        &format!("SELECT user_id FROM artifacts WHERE id = '{id}'"),
    )?;
    assert_eq!(row["user_id"].as_str(), Some(owner));
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn isolated_origin_frames_only_for_the_app() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("isolated-framing");
    let id = create_sharing_artifact(&context, &client, &context.token, &bytes, "public", "view")
        .await?;
    let expires_at_unix = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)?
        .as_secs() as i64
        + 3600;
    let token = mint_access_token(&context.token_secret, &id, expires_at_unix);
    let origin = isolated_origin(&context.org, &id, &context.origin_suffix);
    let path = format!("{}/p/{id}", context.base);

    let framed = client
        .get(format!("{path}?token={token}"))
        .header(reqwest::header::HOST, origin.as_str())
        .send()
        .await?;
    assert_eq!(framed.status(), reqwest::StatusCode::OK);
    let csp = response_header(&framed, "content-security-policy");
    assert_eq!(framed.bytes().await?.as_ref(), bytes.as_slice());
    match context.app_origin.as_deref() {
        Some(app_origin) => assert!(
            csp.contains(&format!("frame-ancestors {app_origin};")),
            "the app origin must be the one origin allowed to frame an isolated artifact: {csp}"
        ),
        None => assert!(
            !csp.contains("frame-ancestors 'none'"),
            "with a configured app origin an isolated response must not claim to be unframable: \
             {csp}"
        ),
    }

    // A public artifact is anonymous on its own origin, token or not.
    let anonymous = client
        .get(&path)
        .header(reqwest::header::HOST, origin.as_str())
        .send()
        .await?;
    assert_eq!(
        anonymous.status(),
        reqwest::StatusCode::OK,
        "a public artifact is served with no token on its isolated origin"
    );
    assert_eq!(anonymous.bytes().await?.as_ref(), bytes.as_slice());
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn old_public_links_and_the_public_read_lead_to_the_viewer() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("short-link-public");
    let (public_id, _) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    let team_bytes = unique_html("short-link-team");
    let (team_id, _) = create_and_upload_payload(
        &context,
        &client,
        &team_bytes,
        permanent_payload_with_tier(&team_bytes, json!({}), "secure"),
    )
    .await?;

    // A browser opening an old public link lands on the viewer...
    let no_redirects = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .build()?;
    let navigation = no_redirects
        .get(format!("{}/p/{public_id}/", context.base))
        .header("Sec-Fetch-Dest", "document")
        .send()
        .await?;
    assert_eq!(navigation.status(), reqwest::StatusCode::FOUND);
    let location = navigation
        .headers()
        .get(reqwest::header::LOCATION)
        .and_then(|value| value.to_str().ok())
        .unwrap_or_default()
        .to_string();
    assert!(
        location.ends_with(&format!("/a/{public_id}")),
        "unexpected Location {location}"
    );

    // ...while a programmatic fetch still receives the artifact.
    let fetched = no_redirects
        .get(format!("{}/p/{public_id}/", context.base))
        .send()
        .await?;
    assert_eq!(fetched.status(), reqwest::StatusCode::OK);
    assert_eq!(fetched.bytes().await?.as_ref(), bytes.as_slice());

    // The public read answers for the public artifact only, with no credential.
    let public = no_redirects
        .get(format!("{}/v1/public/artifacts/{public_id}", context.base))
        .send()
        .await?;
    assert_eq!(public.status(), reqwest::StatusCode::OK);
    let body: Value = public.json().await?;
    assert_eq!(body["id"], public_id.as_str());
    assert_eq!(body["sharing"], "public");
    for hidden in [team_id.as_str(), "zzzzzzzzzzzzz"] {
        let response = no_redirects
            .get(format!("{}/v1/public/artifacts/{hidden}", context.base))
            .send()
            .await?;
        assert_eq!(
            response.status(),
            reqwest::StatusCode::NOT_FOUND,
            "{hidden} must look missing"
        );
    }
    Ok(())
}

// ---------------------------------------------------------------------------
// Spec 20: the artifact database on an isolated origin.
// ---------------------------------------------------------------------------

const DB_MANIFEST: &str = r#"{"collections":{"cards":{"index":"column"}},
    "seed":[{"collection":"cards","doc_id":"seed1","body":{"column":"todo","title":"Start here"}}]}"#;

/// `{id}.{exp}.{viewer}.{p|m}.{hmac}` — the five-part access token Laravel
/// mints for a named viewer, built with the same key so the live Worker's
/// verifier decides.
fn viewer_access_token(
    secret: &str,
    artifact_id: &str,
    expires_at_unix: i64,
    viewer: &str,
    scope: &str,
) -> String {
    let message = format!("{artifact_id}.{expires_at_unix}.{viewer}.{scope}");
    let key = hmac::Key::new(hmac::HMAC_SHA256, secret.as_bytes());
    let signature: String = hmac::sign(&key, message.as_bytes())
        .as_ref()
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect();
    format!("{message}.{signature}")
}

fn header_name(name: &'static str) -> reqwest::header::HeaderName {
    reqwest::header::HeaderName::from_static(name)
}

fn one_hour_from_now() -> Result<i64, Box<dyn Error>> {
    Ok(std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)?
        .as_secs() as i64
        + 3600)
}

/// Deploys a team-shared artifact whose manifest declares a `cards`
/// collection with one seed row. `edit_access` is set directly in D1.
async fn deploy_db_artifact(
    context: &Context,
    client: &RetryingClient,
    label: &str,
    edit_access: &str,
) -> Result<String, Box<dyn Error>> {
    let bytes = unique_html(label);
    let mut payload = permanent_payload(&bytes, json!({}));
    payload["manifest"]["db"] = serde_json::from_str(DB_MANIFEST)?;
    let (id, _) = create_and_upload_payload(context, client, &bytes, payload).await?;
    d1_execute(
        context,
        &format!(
            "UPDATE artifacts SET tier = 'secure', edit_access = '{edit_access}' WHERE id = '{id}'"
        ),
    )?;
    Ok(id)
}

/// One request header the db guard reads: the legitimate same-origin value,
/// none at all, or a specific (hostile) value. `reqwest`'s `header()` appends,
/// so a negative case must replace the default rather than add to it; sending
/// both would hand the Worker `"same-origin, same-site"` and make every
/// negative test pass for the wrong reason.
#[derive(Clone, Default)]
enum HeaderChoice {
    #[default]
    Default,
    Omit,
    Value(String),
}

impl HeaderChoice {
    fn resolve(&self, default: Option<String>) -> Option<String> {
        match self {
            Self::Default => default,
            Self::Omit => None,
            Self::Value(value) => Some(value.clone()),
        }
    }
}

#[derive(Clone, Default)]
struct DbHeaders {
    sec_fetch_site: HeaderChoice,
    origin: HeaderChoice,
    content_type: HeaderChoice,
    request_header: HeaderChoice,
}

/// A same-origin db request the way the artifact's own page would send it.
fn db_request(
    client: &RetryingClient,
    method: &str,
    context: &Context,
    id: &str,
    path_and_query: &str,
) -> RetryingRequest {
    db_request_with(
        client,
        method,
        context,
        id,
        path_and_query,
        &DbHeaders::default(),
    )
}

fn origin_scheme(context: &Context) -> &'static str {
    if matches!(context.db, DbTarget::Postgres { .. }) && context.base.starts_with("http://") {
        "http"
    } else {
        "https"
    }
}

fn db_request_with(
    client: &RetryingClient,
    method: &str,
    context: &Context,
    id: &str,
    path_and_query: &str,
    headers: &DbHeaders,
) -> RetryingRequest {
    let host = isolated_origin(&context.org, id, &context.origin_suffix);
    let url = format!("{}/__artfct/db/{path_and_query}", context.base);
    let mut request = match method {
        "GET" => client.get(url),
        "PUT" => client.put(url),
        "PATCH" => client.patch(url),
        "DELETE" => client.delete(url),
        _ => client.post(url),
    }
    .header(reqwest::header::HOST, host.as_str());
    if let Some(value) = headers.sec_fetch_site.resolve(Some("same-origin".into())) {
        request = request.header(header_name("sec-fetch-site"), &value);
    }
    if let Some(value) = headers.request_header.resolve(Some("1".into())) {
        request = request.header(header_name("x-artfct-db"), &value);
    }
    if let Some(value) = headers
        .origin
        .resolve(Some(format!("{}://{host}", origin_scheme(context))))
    {
        request = request.header(reqwest::header::ORIGIN, &value);
    }
    if let Some(value) = headers
        .content_type
        .resolve(Some("application/json".into()))
    {
        request = request.header(reqwest::header::CONTENT_TYPE, &value);
    }
    request
}

/// Exchanges the host-only access cookie for a db bearer token.
async fn db_session(
    context: &Context,
    client: &RetryingClient,
    id: &str,
    viewer: &str,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    let access = viewer_access_token(&context.token_secret, id, one_hour_from_now()?, viewer, "m");
    let response = db_request(client, "GET", context, id, "session")
        .header(reqwest::header::COOKIE, &format!("artfct_access={access}"))
        .send()
        .await?;
    let status = response.status();
    Ok((status, response.json().await?))
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_round_trip_respects_viewer_roles() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "db-roles", "view").await?;

    // A named member of a view-only artifact is a reader, never a writer.
    let (status, session) = db_session(&context, &client, &id, "member-r").await?;
    assert_eq!(status, reqwest::StatusCode::OK, "{session}");
    assert_eq!(session["role"], "reader");
    let reader_token = session["token"].as_str().ok_or("no token")?.to_string();

    // The seed row written at deploy is readable.
    let seeded = db_request(&client, "GET", &context, &id, "cards/seed1")
        .bearer_auth(&reader_token)
        .send()
        .await?;
    assert_eq!(seeded.status(), reqwest::StatusCode::OK);
    let seeded: Value = seeded.json().await?;
    assert_eq!(seeded["data"]["title"], "Start here");
    assert_eq!(seeded["version"], 1);

    let denied = db_request(&client, "PUT", &context, &id, "cards/c1")
        .bearer_auth(&reader_token)
        .body(br#"{"column":"todo"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(
        denied.status(),
        reqwest::StatusCode::FORBIDDEN,
        "a reader must not write"
    );

    // Edit access turns a named member into a writer.
    d1_execute(
        &context,
        &format!("UPDATE artifacts SET edit_access = 'edit' WHERE id = '{id}'"),
    )?;
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    assert_eq!(session["role"], "writer");
    let writer = session["token"].as_str().ok_or("no token")?.to_string();

    let created = db_request(&client, "PUT", &context, &id, "cards/c1")
        .bearer_auth(&writer)
        .body(br#"{"column":"todo","title":"One"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(created.status(), reqwest::StatusCode::OK);
    let created: Value = created.json().await?;
    assert_eq!(created["version"], 1);

    let updated = db_request(&client, "PUT", &context, &id, "cards/c1?if_version=1")
        .bearer_auth(&writer)
        .body(br#"{"column":"doing","title":"One"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(updated.status(), reqwest::StatusCode::OK);
    assert_eq!(updated.json::<Value>().await?["version"], 2);

    let stale = db_request(&client, "PUT", &context, &id, "cards/c1?if_version=1")
        .bearer_auth(&writer)
        .body(br#"{"column":"done"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(stale.status(), reqwest::StatusCode::CONFLICT);
    assert_eq!(
        stale.json::<Value>().await?["current"]["data"]["column"],
        "doing"
    );

    let by_column = db_request(&client, "GET", &context, &id, "cards?index_eq=doing")
        .bearer_auth(&writer)
        .send()
        .await?;
    let by_column: Value = by_column.json().await?;
    assert_eq!(by_column["documents"].as_array().map(Vec::len), Some(1));

    let patched = db_request(&client, "PATCH", &context, &id, "cards/c1")
        .bearer_auth(&writer)
        .body(br#"{"title":"Renamed"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(patched.status(), reqwest::StatusCode::OK);
    let read = db_request(&client, "GET", &context, &id, "cards/c1")
        .bearer_auth(&writer)
        .send()
        .await?
        .json::<Value>()
        .await?;
    assert_eq!(read["data"]["title"], "Renamed");
    assert_eq!(read["data"]["column"], "doing");
    assert_eq!(read["updated_by"], "member-w");

    // Undeclared collections, forged server fields and non-objects are refused.
    for (path, body, expected) in [
        (
            "notes/n1",
            r#"{"a":1}"#,
            reqwest::StatusCode::UNPROCESSABLE_ENTITY,
        ),
        (
            "cards/c2",
            r#"{"updated_by":"someone-else"}"#,
            reqwest::StatusCode::UNPROCESSABLE_ENTITY,
        ),
        (
            "cards/c2",
            r#"[1,2]"#,
            reqwest::StatusCode::UNPROCESSABLE_ENTITY,
        ),
    ] {
        let response = db_request(&client, "PUT", &context, &id, path)
            .bearer_auth(&writer)
            .body(body.as_bytes().to_vec())
            .send()
            .await?;
        assert_eq!(response.status(), expected, "{path} {body}");
    }

    // An atomic batch: one invalid write applies none of them.
    let bad_batch = db_request(&client, "POST", &context, &id, "batch")
        .bearer_auth(&writer)
        .body(br#"{"writes":[{"op":"set","collection":"cards","doc_id":"b1","data":{"column":"todo"}},{"op":"set","collection":"nope","doc_id":"b2","data":{}}]}"#.to_vec())
        .send()
        .await?;
    assert_eq!(
        bad_batch.status(),
        reqwest::StatusCode::UNPROCESSABLE_ENTITY
    );
    let missing = db_request(&client, "GET", &context, &id, "cards/b1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(
        missing.status(),
        reqwest::StatusCode::NOT_FOUND,
        "a failed batch applied a write"
    );

    // Rows survive a republish of the page: they are keyed by the stable id.
    let still_there = db_request(&client, "GET", &context, &id, "cards/c1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(still_there.status(), reqwest::StatusCode::OK);
    Ok(())
}

/// The adversarial one. Spec 20 is not done without it: artifact B must not
/// be able to cause a write to artifact A, whatever it holds.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn cross_artifact_write_is_blocked() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let a = deploy_db_artifact(&context, &client, "db-victim", "edit").await?;
    let b = deploy_db_artifact(&context, &client, "db-attacker", "edit").await?;
    let (_, session_a) = db_session(&context, &client, &a, "member-w").await?;
    let writer_a = session_a["token"].as_str().ok_or("no token")?.to_string();
    let (_, session_b) = db_session(&context, &client, &b, "member-w").await?;
    let writer_b = session_b["token"].as_str().ok_or("no token")?.to_string();
    let host_a = isolated_origin(&context.org, &a, &context.origin_suffix);
    let host_b = isolated_origin(&context.org, &b, &context.origin_suffix);
    let body = br#"{"column":"hacked"}"#.to_vec();

    // 1. B's own valid write token is not a credential for A.
    let wrong_token = db_request(&client, "PUT", &context, &a, "cards/seed1")
        .bearer_auth(&writer_b)
        .body(body.clone())
        .send()
        .await?;
    assert_eq!(wrong_token.status(), reqwest::StatusCode::UNAUTHORIZED);

    // 2. Even A's real token is refused when the browser says the request is
    //    not same-origin: another artifact's script on the same site.
    for site in ["same-site", "cross-site", "none"] {
        let headers = DbHeaders {
            sec_fetch_site: HeaderChoice::Value(site.into()),
            ..DbHeaders::default()
        };
        let response = db_request_with(&client, "PUT", &context, &a, "cards/seed1", &headers)
            .bearer_auth(&writer_a)
            .body(body.clone())
            .send()
            .await?;
        assert_eq!(response.status(), reqwest::StatusCode::FORBIDDEN, "{site}");
    }

    // 3. An Origin naming B is refused where no fetch metadata is present.
    let headers = DbHeaders {
        sec_fetch_site: HeaderChoice::Omit,
        origin: HeaderChoice::Value(format!("{}://{host_b}", origin_scheme(&context))),
        ..DbHeaders::default()
    };
    let from_b = db_request_with(&client, "PUT", &context, &a, "cards/seed1", &headers)
        .bearer_auth(&writer_a)
        .body(body.clone())
        .send()
        .await?;
    assert_eq!(from_b.status(), reqwest::StatusCode::FORBIDDEN);

    // 3b. ...and so is a foreign Origin that arrives with same-origin fetch
    //     metadata, which no same-origin request would ever carry.
    let headers = DbHeaders {
        origin: HeaderChoice::Value(format!("{}://{host_b}", origin_scheme(&context))),
        ..DbHeaders::default()
    };
    let stray = db_request_with(&client, "PUT", &context, &a, "cards/seed1", &headers)
        .bearer_auth(&writer_a)
        .body(body.clone())
        .send()
        .await?;
    assert_eq!(stray.status(), reqwest::StatusCode::FORBIDDEN);

    // 4. The simple-request shapes a form post or a no-cors fetch can make.
    for content_type in ["text/plain", "application/x-www-form-urlencoded"] {
        let headers = DbHeaders {
            content_type: HeaderChoice::Value(content_type.into()),
            ..DbHeaders::default()
        };
        let response = db_request_with(&client, "PUT", &context, &a, "cards/seed1", &headers)
            .bearer_auth(&writer_a)
            .body(body.clone())
            .send()
            .await?;
        assert_eq!(
            response.status(),
            reqwest::StatusCode::FORBIDDEN,
            "{content_type}"
        );
    }

    // 5. The ambient cookie alone never writes: no bearer, no write.
    let access = viewer_access_token(
        &context.token_secret,
        &a,
        one_hour_from_now()?,
        "member-w",
        "m",
    );
    let cookie_only = db_request(&client, "PUT", &context, &a, "cards/seed1")
        .header(reqwest::header::COOKIE, &format!("artfct_access={access}"))
        .body(body.clone())
        .send()
        .await?;
    assert_eq!(cookie_only.status(), reqwest::StatusCode::UNAUTHORIZED);

    // 6. Without the custom header a cross-origin caller needs a preflight.
    let host = host_a.as_str();
    let headers = DbHeaders {
        request_header: HeaderChoice::Omit,
        ..DbHeaders::default()
    };
    let no_header = db_request_with(&client, "PUT", &context, &a, "cards/seed1", &headers)
        .bearer_auth(&writer_a)
        .body(body.clone())
        .send()
        .await?;
    assert_eq!(no_header.status(), reqwest::StatusCode::FORBIDDEN);

    // 7. A preflight is refused and grants nothing.
    let preflight = client
        .options(format!("{}/__artfct/db/cards/seed1", context.base))
        .header(reqwest::header::HOST, host)
        .header(
            reqwest::header::ORIGIN,
            &format!("{}://{host_b}", origin_scheme(&context)),
        )
        .header(header_name("access-control-request-method"), "PUT")
        .send()
        .await?;
    assert_eq!(preflight.status(), reqwest::StatusCode::METHOD_NOT_ALLOWED);
    assert_eq!(
        response_header(&preflight, "access-control-allow-origin"),
        ""
    );
    assert_eq!(
        response_header(&preflight, "access-control-allow-methods"),
        ""
    );

    // 8. A forged artifact id in the body or path cannot redirect the write.
    let forged = db_request(
        &client,
        "PUT",
        &context,
        &a,
        &format!("cards/seed1?artifact_id={b}"),
    )
    .bearer_auth(&writer_a)
    .body(br#"{"column":"todo","artifact_id":"x","org_id":"y"}"#.to_vec())
    .send()
    .await?;
    assert_eq!(forged.status(), reqwest::StatusCode::OK);
    let on_b = db_request(&client, "GET", &context, &b, "cards/seed1")
        .bearer_auth(&writer_b)
        .send()
        .await?
        .json::<Value>()
        .await?;
    assert_eq!(on_b["version"], 1, "A's write leaked into B");

    // 9. The cookie-to-token exchange and reads obey the same-origin rule too.
    let cross_site = DbHeaders {
        sec_fetch_site: HeaderChoice::Value("cross-site".into()),
        ..DbHeaders::default()
    };
    let session_access = viewer_access_token(
        &context.token_secret,
        &a,
        one_hour_from_now()?,
        "member-w",
        "m",
    );
    let session = db_request_with(&client, "GET", &context, &a, "session", &cross_site)
        .header(
            reqwest::header::COOKIE,
            &format!("artfct_access={session_access}"),
        )
        .send()
        .await?;
    assert_eq!(
        session.status(),
        reqwest::StatusCode::FORBIDDEN,
        "cross-site /session"
    );
    let read = db_request_with(&client, "GET", &context, &a, "cards/seed1", &cross_site)
        .bearer_auth(&writer_a)
        .send()
        .await?;
    assert_eq!(
        read.status(),
        reqwest::StatusCode::FORBIDDEN,
        "cross-site read"
    );

    // 10. A host naming another tenant, with this artifact's id and a valid
    //     token, is not this artifact's origin.
    let other_tenant = isolated_origin(
        &format!("{}-other", context.org),
        &a,
        &context.origin_suffix,
    );
    let wrong_tenant = client
        .get(format!("{}/__artfct/db/cards/seed1", context.base))
        .header(reqwest::header::HOST, other_tenant.as_str())
        .header(header_name("sec-fetch-site"), "same-origin")
        .header(header_name("x-artfct-db"), "1")
        .header(
            reqwest::header::ORIGIN,
            &format!("{}://{other_tenant}", origin_scheme(&context)),
        )
        .bearer_auth(&writer_a)
        .send()
        .await?;
    assert_eq!(
        wrong_tenant.status(),
        reqwest::StatusCode::NOT_FOUND,
        "wrong tenant host"
    );

    // None of the refused writes changed A's row.
    let on_a = db_request(&client, "GET", &context, &a, "cards/seed1")
        .bearer_auth(&writer_a)
        .send()
        .await?
        .json::<Value>()
        .await?;
    assert_ne!(on_a["data"]["column"], "hacked");
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_without_db_manifest_has_no_endpoint_and_reserved_paths_are_refused(
) -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("db-none");
    let (id, _) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    d1_execute(
        &context,
        &format!("UPDATE artifacts SET tier = 'secure' WHERE id = '{id}'"),
    )?;
    let (status, _) = db_session(&context, &client, &id, "member-w").await?;
    assert_eq!(status, reqwest::StatusCode::NOT_FOUND);

    let page = b"<html>x</html>".to_vec();
    let mut payload = bundle_payload(
        &[("__artfct/db/x.html", &page, "text/html")],
        "__artfct/db/x.html",
    );
    payload["tier"] = json!("secure");
    ensure_org_provisioned(&context, &client).await?;
    let response = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&payload)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::UNPROCESSABLE_ENTITY);
    Ok(())
}

/// Pushes the org's limits the way Laravel does, including the spec 20 db
/// quotas, and the read-only payment state.
async fn push_db_limits(
    context: &Context,
    client: &RetryingClient,
    db_docs_per_artifact: u64,
    read_only: bool,
) -> Result<(), Box<dyn Error>> {
    push_db_limits_with_bytes(context, client, db_docs_per_artifact, 67_108_864, read_only).await
}

async fn push_db_limits_with_bytes(
    context: &Context,
    client: &RetryingClient,
    db_docs_per_artifact: u64,
    db_bytes_per_org: u64,
    read_only: bool,
) -> Result<(), Box<dyn Error>> {
    let secret = context
        .limits_secret
        .as_deref()
        .ok_or("the limits secret is required")?;
    let (status, body) = internal_post(
        context,
        client,
        secret,
        "/v1/internal/org-limits",
        json!({
            "org": context.org,
            "storage_bytes": 5_368_709_120u64,
            "artifacts_per_month": 1000,
            "bundle_ceiling_bytes": 10_485_760,
            "read_only": read_only,
            "db_docs_per_artifact": db_docs_per_artifact,
            "db_bytes_per_org": db_bytes_per_org,
        }),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "limits push failed: {body}"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_enforces_quota_read_only_and_write_rate_limit() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    if context.limits_secret.is_none() {
        return Err("the limits secret is required; refusing to pass without asserting".into());
    }
    let client = RetryingClient::new();
    start_early_in_a_minute().await?;
    let id = deploy_db_artifact(&context, &client, "db-limits", "edit").await?;
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    let writer = session["token"].as_str().ok_or("no token")?.to_string();

    // The seed row is document 1. A limit of 2 admits one more and refuses the
    // next; reads and overwrites are never refused by quota. The limits are
    // restored before anything is asserted, so a failure cannot leave the org
    // throttled for the other tests.
    push_db_limits(&context, &client, 2, false).await?;
    // A plain client, not the suite's: `RetryingClient` waits out a minute on
    // every 429, which is exactly the status these requests expect.
    let raw = reqwest::Client::new();
    let host = isolated_origin(&context.org, &id, &context.origin_suffix);
    let raw_put = |doc: &str, body: &'static str| {
        raw.put(format!("{}/__artfct/db/cards/{doc}", context.base))
            .header(reqwest::header::HOST, host.as_str())
            .header("sec-fetch-site", "same-origin")
            .header("x-artfct-db", "1")
            .header(
                reqwest::header::ORIGIN,
                format!("{}://{host}", origin_scheme(&context)),
            )
            .header(reqwest::header::CONTENT_TYPE, "application/json")
            .bearer_auth(&writer)
            .body(body)
    };
    let mut outcomes = Vec::new();
    for doc in ["q1", "q2"] {
        outcomes.push(raw_put(doc, r#"{"column":"todo"}"#).send().await?.status());
    }
    let overwrite = raw_put("q1", r#"{"column":"doing"}"#)
        .send()
        .await?
        .status();
    let read = db_request(&client, "GET", &context, &id, "cards/seed1")
        .bearer_auth(&writer)
        .send()
        .await?
        .status();

    // A read-only org (payment state) can read but not write.
    push_db_limits(&context, &client, 5000, true).await?;
    let read_only_write = raw_put("q1", r#"{"column":"done"}"#).send().await?.status();
    let read_only_read = db_request(&client, "GET", &context, &id, "cards/q1")
        .bearer_auth(&writer)
        .send()
        .await?
        .status();
    push_db_limits(&context, &client, 5000, false).await?;

    assert_eq!(
        outcomes[0],
        reqwest::StatusCode::OK,
        "the second document fits"
    );
    assert_eq!(
        outcomes[1],
        reqwest::StatusCode::TOO_MANY_REQUESTS,
        "the third document passes the 2-document limit"
    );
    assert_eq!(
        overwrite,
        reqwest::StatusCode::OK,
        "an overwrite adds no document"
    );
    assert_eq!(
        read,
        reqwest::StatusCode::OK,
        "reads are never gated by quota"
    );
    assert_eq!(read_only_write, reqwest::StatusCode::FORBIDDEN);
    assert_eq!(read_only_read, reqwest::StatusCode::OK);

    // 120 writes per viewer per artifact per minute.
    let mut limited_at = None;
    for attempt in 1..=130u32 {
        let response = raw_put("q1", r#"{"column":"todo"}"#).send().await?;
        if response.status() == reqwest::StatusCode::TOO_MANY_REQUESTS {
            limited_at = Some(attempt);
            break;
        }
    }
    let limited_at = limited_at.ok_or("130 writes never hit the write rate limit")?;
    assert!(
        (100..=125).contains(&limited_at),
        "the limit tripped at write {limited_at}, expected near 120"
    );
    Ok(())
}

/// Publishes `bytes` as the artifact's next version, carrying the same `db`
/// declaration, and uploads its file.
async fn publish_db_version(
    context: &Context,
    client: &RetryingClient,
    id: &str,
    bytes: &[u8],
) -> Result<(), Box<dyn Error>> {
    let mut payload = version_payload(bytes, json!({}));
    payload["manifest"]["db"] = serde_json::from_str(DB_MANIFEST)?;
    let response = client
        .post(format!("{}/v1/artifacts/{id}/versions", context.base))
        .bearer_auth(&context.token)
        .json(&payload)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::CREATED);
    let body: Value = response.json().await?;
    if body["missing_files"]
        .as_array()
        .is_some_and(|missing| missing.iter().any(|hash| hash == &sha256(bytes)))
    {
        upload_version_file(context, client, id, bytes).await?;
    }
    Ok(())
}

/// The write rate limit counts per wall-clock minute. A test that straddles a
/// minute boundary would see its counter reset and miscount, so tests that
/// count writes start early in a minute.
async fn start_early_in_a_minute() -> Result<(), Box<dyn Error>> {
    let seconds = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)?
        .as_secs()
        % 60;
    if seconds > 30 {
        tokio::time::sleep(std::time::Duration::from_secs(61 - seconds)).await;
    }
    Ok(())
}

fn org_db_bytes(context: &Context) -> Result<i64, Box<dyn Error>> {
    let sql = match context.db {
        DbTarget::Wrangler { .. } => format!(
            "SELECT COALESCE(SUM(LENGTH(CAST(body AS BLOB))), 0) AS n FROM artifact_docs WHERE org_id = '{}'",
            context.org
        ),
        DbTarget::Postgres { .. } => format!(
            "SELECT COALESCE(SUM(octet_length(body))::BIGINT, 0) AS n FROM artifact_docs WHERE org_id = '{}'",
            context.org
        ),
    };
    count_value(context, &sql, "n")
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_rows_survive_republish_and_seed_is_written_once() -> Result<(), Box<dyn Error>>
{
    let context = require_context()?;
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "db-republish", "edit").await?;
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    let writer = session["token"].as_str().ok_or("no token")?.to_string();

    // A live row, and an edit to the seeded row.
    let put = |doc: &str, body: &'static str| {
        db_request(&client, "PUT", &context, &id, &format!("cards/{doc}"))
            .bearer_auth(&writer)
            .body(body.as_bytes().to_vec())
    };
    assert_eq!(
        put("c1", r#"{"column":"todo"}"#).send().await?.status(),
        reqwest::StatusCode::OK
    );
    let removed = db_request(&client, "DELETE", &context, &id, "cards/seed1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(removed.status(), reqwest::StatusCode::OK);

    publish_db_version(&context, &client, &id, &unique_html("db-republish-v2")).await?;

    let (status, session) = db_session(&context, &client, &id, "member-w").await?;
    assert_eq!(status, reqwest::StatusCode::OK, "{session}");
    let writer = session["token"].as_str().ok_or("no token")?.to_string();
    let live = db_request(&client, "GET", &context, &id, "cards/c1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(
        live.status(),
        reqwest::StatusCode::OK,
        "a live row must survive a republish"
    );
    let seeded = db_request(&client, "GET", &context, &id, "cards/seed1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(
        seeded.status(),
        reqwest::StatusCode::NOT_FOUND,
        "a republish must not bring back a seed row a user deleted"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_rows_are_deleted_with_the_artifact() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "db-delete", "edit").await?;
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    let writer = session["token"].as_str().ok_or("no token")?.to_string();
    db_request(&client, "PUT", &context, &id, "cards/c1")
        .bearer_auth(&writer)
        .body(br#"{"column":"todo"}"#.to_vec())
        .send()
        .await?;
    let rows = format!("SELECT COUNT(*) AS n FROM artifact_docs WHERE artifact_id = '{id}'");
    let rate = format!("SELECT COUNT(*) AS n FROM artifact_db_rate WHERE artifact_id = '{id}'");
    assert!(
        count_value(&context, &rows, "n")? >= 2,
        "seed row plus the written row"
    );
    assert!(count_value(&context, &rate, "n")? >= 1);

    let deleted = client
        .delete(format!("{}/v1/artifacts/{id}", context.base))
        .bearer_auth(&context.token)
        .send()
        .await?;
    assert!(deleted.status().is_success(), "{}", deleted.status());
    assert_eq!(
        count_value(&context, &rows, "n")?,
        0,
        "rows outlived the artifact"
    );
    assert_eq!(count_value(&context, &rate, "n")?, 0);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_byte_quota_covers_overwrite_and_patch_growth() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    if context.limits_secret.is_none() {
        return Err("the limits secret is required; refusing to pass without asserting".into());
    }
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "db-bytes", "edit").await?;
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    let writer = session["token"].as_str().ok_or("no token")?.to_string();
    let raw = reqwest::Client::new();
    let host = isolated_origin(&context.org, &id, &context.origin_suffix);
    let send = |method: reqwest::Method, doc: &str, body: String| {
        raw.request(method, format!("{}/__artfct/db/cards/{doc}", context.base))
            .header(reqwest::header::HOST, host.as_str())
            .header("sec-fetch-site", "same-origin")
            .header("x-artfct-db", "1")
            .header(
                reqwest::header::ORIGIN,
                format!("{}://{host}", origin_scheme(&context)),
            )
            .header(reqwest::header::CONTENT_TYPE, "application/json")
            .bearer_auth(&writer)
            .body(body)
    };

    // Room for a tiny document and a little more, then nothing.
    let small = r#"{"column":"todo"}"#;
    let created = send(reqwest::Method::PUT, "g1", small.into())
        .send()
        .await?;
    let headroom = org_db_bytes(&context)? + 200;
    push_db_limits_with_bytes(&context, &client, 5000, headroom as u64, false).await?;
    let big = format!(r#"{{"column":"todo","note":"{}"}}"#, "x".repeat(400));
    let overwrite = send(reqwest::Method::PUT, "g1", big.clone())
        .send()
        .await?
        .status();
    let patch = send(
        reqwest::Method::PATCH,
        "g1",
        format!(r#"{{"note":"{}"}}"#, "y".repeat(400)),
    )
    .send()
    .await?
    .status();
    let shrink = send(reqwest::Method::PUT, "g1", small.into())
        .send()
        .await?
        .status();
    let refused: Value = send(reqwest::Method::PUT, "g1", big.clone())
        .send()
        .await?
        .json()
        .await?;
    push_db_limits_with_bytes(&context, &client, 5000, 67_108_864, false).await?;
    assert_eq!(refused["error"]["code"], "quota_exceeded");

    assert_eq!(created.status(), reqwest::StatusCode::OK);
    assert_eq!(
        overwrite,
        reqwest::StatusCode::TOO_MANY_REQUESTS,
        "overwrite growth must be gated"
    );
    assert_eq!(
        patch,
        reqwest::StatusCode::TOO_MANY_REQUESTS,
        "PATCH growth must be gated"
    );
    assert_eq!(
        shrink,
        reqwest::StatusCode::OK,
        "a write that does not grow is never gated"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_if_version_is_atomic_and_rate_limit_counts_parallel_writes(
) -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    start_early_in_a_minute().await?;
    let id = deploy_db_artifact(&context, &client, "db-atomic", "edit").await?;
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    let writer = session["token"].as_str().ok_or("no token")?.to_string();
    let raw = reqwest::Client::new();
    let host = isolated_origin(&context.org, &id, &context.origin_suffix);
    let base = context.base.clone();
    let scheme = origin_scheme(&context);
    let put = move |doc: String, query: String, body: String| {
        let raw = raw.clone();
        let host = host.clone();
        let base = base.clone();
        let writer = writer.clone();
        async move {
            raw.put(format!("{base}/__artfct/db/cards/{doc}{query}"))
                .header(reqwest::header::HOST, host.as_str())
                .header("sec-fetch-site", "same-origin")
                .header("x-artfct-db", "1")
                .header(reqwest::header::ORIGIN, format!("{scheme}://{host}"))
                .header(reqwest::header::CONTENT_TYPE, "application/json")
                .bearer_auth(&writer)
                .body(body)
                .send()
                .await
                .map(|response| response.status())
        }
    };

    // Two concurrent writes that both expect version 1: exactly one wins.
    let first = put(
        "seed1".into(),
        "?if_version=1".into(),
        r#"{"column":"a"}"#.into(),
    );
    let second = put(
        "seed1".into(),
        "?if_version=1".into(),
        r#"{"column":"b"}"#.into(),
    );
    let (first, second) = tokio::join!(first, second);
    let mut statuses = [first?, second?];
    statuses.sort();
    assert_eq!(
        statuses,
        [reqwest::StatusCode::OK, reqwest::StatusCode::CONFLICT],
        "both concurrent if_version=1 writes must not succeed"
    );

    // 150 parallel writes against a 120-a-minute budget: the counter is
    // atomic, so exactly 120 are admitted (one is already spent above).
    let mut tasks = tokio::task::JoinSet::new();
    for n in 0..150 {
        tasks.spawn(put("p1".into(), String::new(), format!(r#"{{"n":{n}}}"#)));
    }
    let mut admitted = 0;
    let mut limited = 0;
    while let Some(result) = tasks.join_next().await {
        match result?? {
            reqwest::StatusCode::OK => admitted += 1,
            reqwest::StatusCode::TOO_MANY_REQUESTS => limited += 1,
            other => return Err(format!("unexpected status {other}").into()),
        }
    }
    assert_eq!(admitted + limited, 150);
    assert_eq!(
        admitted, 118,
        "120 per minute, two already spent on the if_version race (admitted {admitted}, limited {limited})"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_system_renderer_session_is_read_only() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "db-system", "edit").await?;
    let access = viewer_access_token(
        &context.token_secret,
        &id,
        one_hour_from_now()?,
        "system",
        "p",
    );
    let response = db_request(&client, "GET", &context, &id, "session")
        .header(reqwest::header::COOKIE, &format!("artfct_access={access}"))
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::OK);
    let session: Value = response.json().await?;
    assert_eq!(
        session["role"], "reader",
        "the renderer must never be a writer"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_batch_delete_patch_and_token_checks() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "db-misc", "edit").await?;
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    let writer = session["token"].as_str().ok_or("no token")?.to_string();

    // A successful batch applies every write; a stale if_version applies none.
    let ok = db_request(&client, "POST", &context, &id, "batch")
        .bearer_auth(&writer)
        .body(br#"{"writes":[{"op":"set","collection":"cards","doc_id":"b1","data":{"column":"todo"}},{"op":"set","collection":"cards","doc_id":"b2","data":{"column":"todo"}}]}"#.to_vec())
        .send()
        .await?;
    assert_eq!(ok.status(), reqwest::StatusCode::OK);
    assert_eq!(ok.json::<Value>().await?["applied"], 2);
    let stale = db_request(&client, "POST", &context, &id, "batch")
        .bearer_auth(&writer)
        .body(br#"{"writes":[{"op":"set","collection":"cards","doc_id":"b3","data":{"column":"todo"}},{"op":"set","collection":"cards","doc_id":"b1","data":{"column":"done"},"if_version":9}]}"#.to_vec())
        .send()
        .await?;
    assert_eq!(stale.status(), reqwest::StatusCode::CONFLICT);
    let b3 = db_request(&client, "GET", &context, &id, "cards/b3")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(
        b3.status(),
        reqwest::StatusCode::NOT_FOUND,
        "a conflicting batch applied a write"
    );

    // DELETE removes the row, and a retried DELETE still succeeds.
    let first = db_request(&client, "DELETE", &context, &id, "cards/b1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(first.json::<Value>().await?["deleted"], true);
    let gone = db_request(&client, "GET", &context, &id, "cards/b1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(gone.status(), reqwest::StatusCode::NOT_FOUND);
    let again = db_request(&client, "DELETE", &context, &id, "cards/b1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(again.status(), reqwest::StatusCode::OK);
    assert_eq!(again.json::<Value>().await?["deleted"], false);

    // Two unconditional PATCHes to different fields of one document both land:
    // an unconditional write is last-write-wins, never a 409.
    let raw = reqwest::Client::new();
    let host = isolated_origin(&context.org, &id, &context.origin_suffix);
    let base = context.base.clone();
    let scheme = origin_scheme(&context);
    let patch = |body: &'static str| {
        let (raw, host, base, writer) = (raw.clone(), host.clone(), base.clone(), writer.clone());
        async move {
            raw.patch(format!("{base}/__artfct/db/cards/b2"))
                .header(reqwest::header::HOST, host.as_str())
                .header("sec-fetch-site", "same-origin")
                .header("x-artfct-db", "1")
                .header(reqwest::header::ORIGIN, format!("{scheme}://{host}"))
                .header(reqwest::header::CONTENT_TYPE, "application/json")
                .bearer_auth(&writer)
                .body(body)
                .send()
                .await
                .map(|response| response.status())
        }
    };
    let (left, right) = tokio::join!(patch(r#"{"left":1}"#), patch(r#"{"right":2}"#));
    assert_eq!(
        (left?, right?),
        (reqwest::StatusCode::OK, reqwest::StatusCode::OK)
    );
    let merged: Value = db_request(&client, "GET", &context, &id, "cards/b2")
        .bearer_auth(&writer)
        .send()
        .await?
        .json()
        .await?;
    assert_eq!(merged["data"]["left"], 1);
    assert_eq!(merged["data"]["right"], 2);

    // Expired, tampered and role-swapped tokens are refused over HTTP.
    let tampered = format!("{writer}x");
    let bad = db_request(&client, "GET", &context, &id, "cards/b2")
        .bearer_auth(&tampered)
        .send()
        .await?;
    assert_eq!(
        bad.status(),
        reqwest::StatusCode::UNAUTHORIZED,
        "tampered token"
    );
    let swapped = writer.replace(".writer.", ".reader.");
    let forged = db_request(&client, "GET", &context, &id, "cards/b2")
        .bearer_auth(&swapped)
        .send()
        .await?;
    assert_eq!(
        forged.status(),
        reqwest::StatusCode::UNAUTHORIZED,
        "role-swapped token"
    );
    let past = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)?
        .as_secs()
        - 60;
    let rest = writer
        .split_once('.')
        .map(|(_, rest)| rest)
        .unwrap_or_default();
    let expired = format!("{past}.{rest}");
    let old = db_request(&client, "GET", &context, &id, "cards/b2")
        .bearer_auth(&expired)
        .send()
        .await?;
    assert_eq!(
        old.status(),
        reqwest::StatusCode::UNAUTHORIZED,
        "expired token"
    );
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_deploys_of_identical_bytes_are_separate_artifacts(
) -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let bytes = unique_html("db-no-dedupe");
    let payload = || -> Result<Value, Box<dyn Error>> {
        let mut payload = permanent_payload(&bytes, json!({}));
        payload["manifest"]["db"] = serde_json::from_str(DB_MANIFEST)?;
        Ok(payload)
    };
    let (first, _) = create_and_upload_payload(&context, &client, &bytes, payload()?).await?;
    let (second, _) = create_and_upload_payload(&context, &client, &bytes, payload()?).await?;
    assert_ne!(
        first, second,
        "a second pull of the same template must not return the first artifact and its live rows"
    );
    Ok(())
}

async fn push_org_db_gate(
    context: &Context,
    client: &RetryingClient,
    enabled: bool,
) -> Result<(), Box<dyn Error>> {
    let secret = context
        .limits_secret
        .as_deref()
        .ok_or("the limits secret is required")?;
    let (status, body) = internal_post(
        context,
        client,
        secret,
        "/v1/internal/org-settings",
        json!({
            "org": context.org,
            "public_sharing_allowed": true,
            "artifact_db_enabled": enabled,
        }),
    )
    .await?;
    assert_eq!(
        status,
        reqwest::StatusCode::OK,
        "settings push failed: {body}"
    );
    Ok(())
}

/// The environment flag releases the database; an org can still be turned off.
/// While off, the endpoint is a 404 and neither a deploy nor a new version may
/// declare `db`, so nothing accumulates behind the flag.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn artifact_db_org_gate_turns_the_endpoint_and_deploys_off() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    if context.limits_secret.is_none() {
        return Err("the limits secret is required; refusing to pass without asserting".into());
    }
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "db-gate", "edit").await?;
    let (before, _) = db_session(&context, &client, &id, "member-w").await?;

    // Everything below runs with the org off; the gate is restored before any
    // assertion so a failure cannot leave the org dark for the other tests.
    push_org_db_gate(&context, &client, false).await?;
    let (session_off, _) = db_session(&context, &client, &id, "member-w").await?;
    let plain = unique_html("db-gate-plain");
    let plain_created = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&permanent_payload(&plain, json!({})))
        .send()
        .await?
        .status();
    let with_db = unique_html("db-gate-with-db");
    let mut payload = permanent_payload(&with_db, json!({}));
    payload["manifest"]["db"] = serde_json::from_str(DB_MANIFEST)?;
    let deploy_off = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&payload)
        .send()
        .await?
        .status();
    let mut version = version_payload(&unique_html("db-gate-v2"), json!({}));
    version["manifest"]["db"] = serde_json::from_str(DB_MANIFEST)?;
    let version_off = client
        .post(format!("{}/v1/artifacts/{id}/versions", context.base))
        .bearer_auth(&context.token)
        .json(&version)
        .send()
        .await?
        .status();
    push_org_db_gate(&context, &client, true).await?;
    let (session_on, _) = db_session(&context, &client, &id, "member-w").await?;
    let deploy_on = client
        .post(format!("{}/v1/artifacts", context.base))
        .bearer_auth(&context.token)
        .json(&payload)
        .send()
        .await?
        .status();

    assert_eq!(before, reqwest::StatusCode::OK);
    assert_eq!(
        session_off,
        reqwest::StatusCode::NOT_FOUND,
        "an off org has no endpoint"
    );
    assert_eq!(
        plain_created,
        reqwest::StatusCode::CREATED,
        "artifacts without db are unaffected"
    );
    assert_eq!(
        deploy_off,
        reqwest::StatusCode::FORBIDDEN,
        "an off org may not deploy db"
    );
    assert_eq!(
        version_off,
        reqwest::StatusCode::FORBIDDEN,
        "nor publish a db version"
    );
    assert_eq!(
        session_on,
        reqwest::StatusCode::OK,
        "turning the org back on restores it"
    );
    assert_eq!(deploy_on, reqwest::StatusCode::CREATED);
    Ok(())
}

// ---------------------------------------------------------------------------
// Spec 20: the agent API, `/v1/artifacts/{id}/db/...`, authenticated by an
// org credential (what the MCP `db_*` tools call).
// ---------------------------------------------------------------------------

fn agent_request(
    client: &RetryingClient,
    method: &str,
    context: &Context,
    token: &str,
    id: &str,
    path_and_query: &str,
) -> RetryingRequest {
    let url = format!("{}/v1/artifacts/{id}/db/{path_and_query}", context.base);
    let request = match method {
        "GET" => client.get(url),
        "PUT" => client.put(url),
        "PATCH" => client.patch(url),
        "DELETE" => client.delete(url),
        _ => client.post(url),
    };
    request
        .bearer_auth(token)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn agent_db_api_reads_and_writes_with_an_org_credential() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "agent-db", "edit").await?;

    // The declared collections come first, so an agent knows what exists.
    let schema = agent_request(&client, "GET", &context, &context.token, &id, "schema")
        .send()
        .await?;
    assert_eq!(schema.status(), reqwest::StatusCode::OK);
    let schema: Value = schema.json().await?;
    assert_eq!(schema["collections"]["cards"]["index"], "column");

    let seeded: Value = agent_request(&client, "GET", &context, &context.token, &id, "cards/seed1")
        .send()
        .await?
        .json()
        .await?;
    assert_eq!(seeded["data"]["title"], "Start here");

    let written = agent_request(&client, "PUT", &context, &context.token, &id, "cards/a1")
        .body(br#"{"column":"todo","title":"From an agent"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(written.status(), reqwest::StatusCode::OK);
    let read: Value = agent_request(&client, "GET", &context, &context.token, &id, "cards/a1")
        .send()
        .await?
        .json()
        .await?;
    assert_eq!(read["data"]["title"], "From an agent");
    assert!(
        read["updated_by"]
            .as_str()
            .is_some_and(|by| by.starts_with("agent:")),
        "an agent's writes are attributed to it: {read}"
    );

    // The page sees the agent's card: one database, two doors.
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    let writer = session["token"].as_str().ok_or("no token")?.to_string();
    let from_page: Value = db_request(&client, "GET", &context, &id, "cards/a1")
        .bearer_auth(&writer)
        .send()
        .await?
        .json()
        .await?;
    assert_eq!(from_page["data"]["column"], "todo");

    let listed: Value = agent_request(
        &client,
        "GET",
        &context,
        &context.token,
        &id,
        "cards?index_eq=todo",
    )
    .send()
    .await?
    .json()
    .await?;
    assert!(listed["documents"]
        .as_array()
        .is_some_and(|docs| docs.len() >= 2));

    let patched = agent_request(&client, "PATCH", &context, &context.token, &id, "cards/a1")
        .body(br#"{"column":"done"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(patched.status(), reqwest::StatusCode::OK);
    let deleted = agent_request(&client, "DELETE", &context, &context.token, &id, "cards/a1")
        .send()
        .await?;
    assert_eq!(deleted.status(), reqwest::StatusCode::OK);
    let batch = agent_request(&client, "POST", &context, &context.token, &id, "batch")
        .body(br#"{"writes":[{"op":"set","collection":"cards","doc_id":"a2","data":{"column":"todo"}}]}"#.to_vec())
        .send()
        .await?;
    assert_eq!(batch.status(), reqwest::StatusCode::OK);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn agent_db_api_enforces_scope_role_and_org() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let read_only = optional_env("ARTFCT_INTEGRATION_READ_TOKEN")
        .ok_or("ARTFCT_INTEGRATION_READ_TOKEN is required; refusing to pass without asserting")?;
    let member = require_member_token(&context)?.to_string();
    let id = deploy_db_artifact(&context, &client, "agent-db-authz", "view").await?;

    // A credential without a data scope reads nothing and writes nothing.
    let no_scope = agent_request(&client, "GET", &context, &read_only, &id, "schema")
        .send()
        .await?;
    assert_eq!(
        no_scope.status(),
        reqwest::StatusCode::FORBIDDEN,
        "no data:read scope"
    );
    let no_write_scope = agent_request(&client, "PUT", &context, &read_only, &id, "cards/x")
        .body(br#"{"column":"todo"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(no_write_scope.status(), reqwest::StatusCode::FORBIDDEN);

    // A plain member who does not own a view-only artifact may read, not write.
    let member_read = agent_request(&client, "GET", &context, &member, &id, "cards/seed1")
        .send()
        .await?;
    assert_eq!(member_read.status(), reqwest::StatusCode::OK);
    let member_write = agent_request(&client, "PUT", &context, &member, &id, "cards/m1")
        .body(br#"{"column":"todo"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(
        member_write.status(),
        reqwest::StatusCode::FORBIDDEN,
        "reader cannot write"
    );

    // The same member may write once the artifact allows edits.
    d1_execute(
        &context,
        &format!("UPDATE artifacts SET edit_access = 'edit' WHERE id = '{id}'"),
    )?;
    let member_edit = agent_request(&client, "PUT", &context, &member, &id, "cards/m1")
        .body(br#"{"column":"todo"}"#.to_vec())
        .send()
        .await?;
    assert_eq!(member_edit.status(), reqwest::StatusCode::OK);

    // Another org's admin cannot see this artifact's data at all.
    if let Some(other_org) = context.other_org_token.as_deref() {
        let other = agent_request(&client, "GET", &context, other_org, &id, "cards/seed1")
            .send()
            .await?;
        assert_eq!(
            other.status(),
            reqwest::StatusCode::NOT_FOUND,
            "another org's admin"
        );
    }
    // No credential at all.
    let anonymous = client
        .get(format!("{}/v1/artifacts/{id}/db/schema", context.base))
        .send()
        .await?;
    assert_eq!(anonymous.status(), reqwest::StatusCode::UNAUTHORIZED);
    // An artifact that declares no database has no agent endpoint either.
    let bytes = unique_html("agent-db-none");
    let (plain, _) = create_and_upload(&context, &client, &bytes, json!({})).await?;
    let none = agent_request(&client, "GET", &context, &context.token, &plain, "schema")
        .send()
        .await?;
    assert_eq!(none.status(), reqwest::StatusCode::NOT_FOUND);
    Ok(())
}

/// Spec 20: editing a database page by publishing a version must not take the
/// database offline. A version that leaves `db` out keeps the declaration;
/// only an explicit `null` turns it off.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn version_publish_keeps_the_db_declaration_unless_told_to_remove_it(
) -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let id = deploy_db_artifact(&context, &client, "db-carry", "edit").await?;
    let (_, session) = db_session(&context, &client, &id, "member-w").await?;
    let writer = session["token"].as_str().ok_or("no token")?.to_string();
    db_request(&client, "PUT", &context, &id, "cards/c1")
        .bearer_auth(&writer)
        .body(br#"{"column":"todo"}"#.to_vec())
        .send()
        .await?;

    // 1. A version with no `db` key: the board's rows and endpoint survive.
    let edited = unique_html("db-carry-edit");
    let (status, body) = post_version(&context, &client, &id, &edited, json!({})).await?;
    assert_eq!(status, reqwest::StatusCode::CREATED, "{body}");
    if body["missing_files"]
        .as_array()
        .is_some_and(|missing| !missing.is_empty())
    {
        upload_version_file(&context, &client, &id, &edited).await?;
    }
    let (after, session) = db_session(&context, &client, &id, "member-w").await?;
    assert_eq!(
        after,
        reqwest::StatusCode::OK,
        "the endpoint went offline: {session}"
    );
    let writer = session["token"].as_str().ok_or("no token")?.to_string();
    let row = db_request(&client, "GET", &context, &id, "cards/c1")
        .bearer_auth(&writer)
        .send()
        .await?;
    assert_eq!(
        row.status(),
        reqwest::StatusCode::OK,
        "a row became unreachable"
    );

    // 2. Republishing the same bytes again, still without `db`, is a no-op: the
    //    stored manifest (with the carried declaration) hashes the same.
    let (status, again) = post_version(&context, &client, &id, &edited, json!({})).await?;
    assert_eq!(status, reqwest::StatusCode::OK, "{again}");
    assert_eq!(
        again["version"], body["version"],
        "an unchanged republish made a version"
    );

    // 3. An explicit `db: null` turns the endpoint off and leaves the rows.
    let removed = unique_html("db-carry-off");
    let mut payload = version_payload(&removed, json!({}));
    payload["manifest"]["db"] = Value::Null;
    let response = client
        .post(format!("{}/v1/artifacts/{id}/versions", context.base))
        .bearer_auth(&context.token)
        .json(&payload)
        .send()
        .await?;
    assert_eq!(response.status(), reqwest::StatusCode::CREATED);
    let body: Value = response.json().await?;
    if body["missing_files"]
        .as_array()
        .is_some_and(|missing| !missing.is_empty())
    {
        upload_version_file(&context, &client, &id, &removed).await?;
    }
    let (off, _) = db_session(&context, &client, &id, "member-w").await?;
    assert_eq!(
        off,
        reqwest::StatusCode::NOT_FOUND,
        "db: null must turn the endpoint off"
    );
    let rows = count_value(
        &context,
        &format!("SELECT COUNT(*) AS n FROM artifact_docs WHERE artifact_id = '{id}'"),
        "n",
    )?;
    assert!(rows >= 2, "turning the database off must leave the rows");
    Ok(())
}

// ---------------------------------------------------------------------------
// RUB-676: exact source reads and partial edits.
// ---------------------------------------------------------------------------

async fn get_source_as(
    context: &Context,
    client: &RetryingClient,
    token: &str,
    artifact_id: &str,
    query: &str,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client.get(format!(
            "{}/v1/artifacts/{artifact_id}/source{query}",
            context.base
        )),
        token,
    )
    .await
}

async fn post_edit_as(
    context: &Context,
    client: &RetryingClient,
    token: &str,
    artifact_id: &str,
    body: Value,
) -> Result<(reqwest::StatusCode, Value), Box<dyn Error>> {
    send_json(
        client
            .post(format!("{}/v1/artifacts/{artifact_id}/edits", context.base))
            .json(&body),
        token,
    )
    .await
}

fn one_edit(base_version: u32, old_text: &str, new_text: &str) -> Value {
    json!({
        "base_version": base_version,
        "expected_sharing": "public",
        "edits": [{"old_text": old_text, "new_text": new_text}],
    })
}

/// The Markdown shape that lost its formatting in the original report, with
/// CRLF, multibyte text, trailing spaces and no final newline.
fn formatted_markdown() -> String {
    format!(
        "# Ledger {}\r\n\r\n## On develop\r\n\r\n- [#1](https://example.com/1): `pest_browser` _café_ 🦀  \r\n- **two**\r\n\r\n```sh\r\n\tnpm ci\r\n```\r\n\r\nend",
        uuid::Uuid::new_v4()
    )
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn editing_markdown_keeps_every_other_byte() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let source = formatted_markdown();
    let id = create_and_upload_bundle(
        &context,
        &client,
        &[(
            "index.md",
            source.as_bytes(),
            "text/markdown; charset=utf-8",
        )],
        "index.md",
    )
    .await?;

    let (status, read) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(status, reqwest::StatusCode::OK, "{read}");
    assert_eq!(read["content"], source);
    assert_eq!(read["sha256"], sha256(source.as_bytes()));
    assert_eq!(read["version"], 1);

    let anchor = "## On develop\r\n\r\n";
    let addition = format!("{anchor}- [#2](https://example.com/2): `new_line`\r\n");
    let (status, edited) = post_edit_as(
        &context,
        &client,
        &context.token,
        &id,
        one_edit(1, anchor, &addition),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::CREATED, "{edited}");
    assert_eq!(edited["version"], 2);
    assert_eq!(edited["changed"], true);
    assert_eq!(edited["title"], read["title"]);

    let expected = source.replacen(anchor, &addition, 1);
    let (_, after) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(after["content"], expected);
    assert_eq!(after["sha256"], sha256(expected.as_bytes()));
    assert_eq!(after["current_version"], 2);
    // The earlier version is still exactly what it was.
    let (_, before) = get_source_as(&context, &client, &context.token, &id, "?version=1").await?;
    assert_eq!(before["content"], source);
    // An edit that changes nothing publishes nothing.
    let (status, same) = post_edit_as(
        &context,
        &client,
        &context.token,
        &id,
        one_edit(2, "**two**", "**two**"),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::OK, "{same}");
    assert_eq!(same["changed"], false);
    assert_eq!(same["version"], 2);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn editing_one_file_leaves_the_rest_of_the_bundle() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let html = unique_html("edit-bundle");
    let script = format!("export const run = '{}';\n", uuid::Uuid::new_v4());
    let binary: &[u8] = &[0x89, 0x50, 0x4e, 0x47, 0xff, 0xfe, 0x00];
    let files: [(&str, &[u8], &str); 3] = [
        ("index.html", html.as_slice(), "text/html; charset=utf-8"),
        ("app.js", script.as_bytes(), "text/javascript"),
        ("logo.png", binary, "image/png"),
    ];
    let id = create_and_upload_bundle(&context, &client, &files, "index.html").await?;
    let row_id = artifact_row_id(&context, &id)?;
    let (_, before) = get_source_as(&context, &client, &context.token, &id, "?path=app.js").await?;
    assert_eq!(before["content"], script);
    let html_refs = blob_state(&context, &sha256(&html))?;

    let mut body = one_edit(1, "export const run", "export let run");
    body["path"] = json!("app.js");
    let (status, edited) = post_edit_as(&context, &client, &context.token, &id, body).await?;
    assert_eq!(status, reqwest::StatusCode::CREATED, "{edited}");
    let new_script = script.replacen("export const run", "export let run", 1);

    let (_, after) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(after["entrypoint"], "index.html");
    assert_eq!(
        after["content"].as_str().map(str::as_bytes),
        Some(&html[..])
    );
    for file in after["files"].as_array().ok_or("files omitted")? {
        let path = file["path"].as_str().ok_or("path omitted")?;
        let expected = match path {
            "app.js" => sha256(new_script.as_bytes()),
            "index.html" => sha256(&html),
            "logo.png" => sha256(binary),
            other => return Err(format!("unexpected file {other}").into()),
        };
        assert_eq!(file["sha256"], expected, "{path}");
    }
    assert_eq!(after["files"].as_array().map(Vec::len), Some(3));
    // Both versions hold the unchanged file, and each side of the edit is held once.
    assert_eq!(blob_state(&context, &sha256(&html))?, (1, html_refs.1 + 1));
    assert_eq!(
        blob_state(&context, &sha256(new_script.as_bytes()))?,
        (1, 1)
    );
    assert_eq!(blob_state(&context, &sha256(script.as_bytes()))?, (1, 1));
    assert_eq!(
        count_value(
            &context,
            &format!("SELECT COUNT(*) AS n FROM version_files vf JOIN artifact_versions v ON v.id = vf.version_id WHERE v.artifact_row_id = '{row_id}' AND v.version = 2"),
            "n",
        )?,
        3
    );

    let (status, refused) =
        get_source_as(&context, &client, &context.token, &id, "?path=logo.png").await?;
    assert_eq!(status, reqwest::StatusCode::UNPROCESSABLE_ENTITY);
    assert_eq!(refused["error"]["code"], "file_not_text");
    let (status, missing) =
        get_source_as(&context, &client, &context.token, &id, "?path=gone.js").await?;
    assert_eq!(status, reqwest::StatusCode::NOT_FOUND);
    assert_eq!(missing["error"]["code"], "file_not_found");
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn a_refused_edit_publishes_nothing() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let first = format!("<p>one</p><p>two</p><p>two</p>{}", uuid::Uuid::new_v4());
    let (id, _) = create_and_upload(&context, &client, first.as_bytes(), json!({})).await?;
    let second = format!("{first}<p>three</p>");
    publish_version(&context, &client, &id, second.as_bytes()).await?;

    for (body, status, code) in [
        (one_edit(1, "one", "1"), 409, "stale_base"),
        (one_edit(9, "one", "1"), 409, "stale_base"),
        (one_edit(2, "absent", "1"), 422, "edit_no_match"),
        (one_edit(2, "<p>two</p>", "2"), 422, "edit_ambiguous_match"),
        (one_edit(2, "", "2"), 422, "validation_failed"),
        (
            json!({"base_version": 2, "edits": []}),
            422,
            "validation_failed",
        ),
        (
            // The first edit matches; the list still lands whole or not at all.
            json!({"base_version": 2, "expected_sharing": "public", "edits": [
                {"old_text": "one", "new_text": "1"}, {"old_text": "absent", "new_text": "x"}
            ]}),
            422,
            "edit_no_match",
        ),
        (
            // A mutating edit to a live public artifact without expected_sharing fails closed.
            json!({"base_version": 2, "edits": [{"old_text": "one", "new_text": "1"}]}),
            409,
            "version_conflict",
        ),
    ] {
        let (actual, response) =
            post_edit_as(&context, &client, &context.token, &id, body.clone()).await?;
        assert_eq!(actual.as_u16(), status, "{body}: {response}");
        assert_eq!(response["error"]["code"], code, "{body}");
        if code == "stale_base" {
            assert_eq!(response["error"]["details"]["live_version"], 2);
        }
    }
    let versions = version_list(&context, &client, &id).await?;
    assert_eq!(versions["versions"].as_array().map(Vec::len), Some(2));
    let (_, live) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(live["content"], second);
    Ok(())
}

/// RUB-706: overwriting or editing a live public artifact fails closed unless
/// the caller passes `expected_sharing: "public"` — even when the caller omits
/// `require_public_confirmation` or sends it as `false`, so a direct Worker API
/// caller cannot bypass the guard. Team and private artifacts stay frictionless.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn public_overwrite_without_expected_sharing_fails_closed() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let first = format!("<p>public-guard-v1</p>{}", uuid::Uuid::new_v4());
    let (id, _) = create_and_upload(&context, &client, first.as_bytes(), json!({})).await?;

    let second = format!("<p>public-guard-v2</p>{}", uuid::Uuid::new_v4());
    let mut omitted = version_payload(second.as_bytes(), json!({}));
    omitted.as_object_mut().unwrap().remove("expected_sharing");
    let mut flag_false = omitted.clone();
    flag_false["require_public_confirmation"] = json!(false);
    let mut wrong_sharing = version_payload(second.as_bytes(), json!({}));
    wrong_sharing["expected_sharing"] = json!("team");
    for payload in [omitted, flag_false, wrong_sharing] {
        let (status, body) = send_json(
            client
                .post(format!("{}/v1/artifacts/{id}/versions", context.base))
                .json(&payload),
            &context.token,
        )
        .await?;
        assert_eq!(status, reqwest::StatusCode::CONFLICT, "{payload}: {body}");
        assert_eq!(body["error"]["code"], "version_conflict", "{body}");
        assert_eq!(
            body["error"]["details"]["reason"], "public_overwrite_requires_confirmation",
            "{body}"
        );
        assert_eq!(body["error"]["details"]["live_sharing"], "public", "{body}");
        assert_eq!(
            body["error"]["details"]["live_title"], "Storage integration",
            "{body}"
        );
        assert!(
            body["error"]["message"]
                .as_str()
                .unwrap_or("")
                .contains("expected_sharing"),
            "{body}"
        );
    }

    // An explicit expected_title mismatch still fails closed, with the title
    // refusal shape.
    let mut wrong_title = version_payload(second.as_bytes(), json!({}));
    wrong_title["expected_title"] = json!("Not the live title");
    let (status, body) = send_json(
        client
            .post(format!("{}/v1/artifacts/{id}/versions", context.base))
            .json(&wrong_title),
        &context.token,
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::CONFLICT, "{body}");
    assert_eq!(body["error"]["code"], "version_conflict", "{body}");
    assert_eq!(
        body["error"]["details"]["reason"], "public_overwrite_requires_confirmation",
        "{body}"
    );
    assert_eq!(body["error"]["details"]["live_sharing"], "public", "{body}");
    assert_eq!(
        body["error"]["details"]["expected_title"], "Not the live title",
        "{body}"
    );
    assert!(
        body["error"]["message"]
            .as_str()
            .unwrap_or("")
            .contains("expected_title"),
        "{body}"
    );

    // The edit path fails closed the same way, with the flag omitted or false.
    for body in [
        json!({"base_version": 1, "edits": [{"old_text": "public-guard-v1", "new_text": "edited"}]}),
        json!({"base_version": 1, "require_public_confirmation": false, "edits": [{"old_text": "public-guard-v1", "new_text": "edited"}]}),
    ] {
        let (status, response) =
            post_edit_as(&context, &client, &context.token, &id, body.clone()).await?;
        assert_eq!(status, reqwest::StatusCode::CONFLICT, "{body}: {response}");
        assert_eq!(response["error"]["code"], "version_conflict", "{body}");
        assert_eq!(
            response["error"]["details"]["reason"], "public_overwrite_requires_confirmation",
            "{body}"
        );
        assert_eq!(
            response["error"]["details"]["live_sharing"], "public",
            "{body}"
        );
        assert_eq!(
            response["error"]["details"]["live_title"], "Storage integration",
            "{body}"
        );
    }

    // No refusal published anything.
    let versions = version_list(&context, &client, &id).await?;
    assert_eq!(versions["versions"].as_array().map(Vec::len), Some(1));
    let (_, live) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(live["content"], first);

    // The confirmed pair succeeds: a version publish and an edit, both with
    // expected_sharing: "public".
    let (status, created) =
        post_version(&context, &client, &id, second.as_bytes(), json!({})).await?;
    assert_eq!(status, reqwest::StatusCode::CREATED, "{created}");
    upload_version_file(&context, &client, &id, second.as_bytes()).await?;
    let (status, edited) = post_edit_as(
        &context,
        &client,
        &context.token,
        &id,
        one_edit(2, "public-guard-v2", "public-guard-v2-edited"),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::CREATED, "{edited}");
    assert_eq!(edited["version"], 3);
    let (_, live) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert!(live["content"]
        .as_str()
        .unwrap_or("")
        .contains("public-guard-v2-edited"));

    // Restore fails closed the same way on a live public artifact.
    let (status, response) = send_json(
        client
            .post(format!(
                "{}/v1/artifacts/{id}/versions/1/restore",
                context.base
            ))
            .json(&json!({})),
        &context.token,
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::CONFLICT, "{response}");
    assert_eq!(response["error"]["code"], "version_conflict");
    assert_eq!(
        response["error"]["details"]["reason"],
        "public_overwrite_requires_confirmation"
    );
    assert_eq!(response["error"]["details"]["live_sharing"], "public");

    // Team (stored tier "secure") and private artifacts need no confirmation.
    for tier in ["secure", "private"] {
        let bytes = format!("<p>{tier}-guard-v1</p>{}", uuid::Uuid::new_v4());
        let (tier_id, _) = create_and_upload_payload(
            &context,
            &client,
            bytes.as_bytes(),
            permanent_payload_with_tier(bytes.as_bytes(), json!({}), tier),
        )
        .await?;
        let next = format!("<p>{tier}-guard-v2</p>{}", uuid::Uuid::new_v4());
        let mut payload = version_payload(next.as_bytes(), json!({}));
        payload.as_object_mut().unwrap().remove("expected_sharing");
        let (status, body) = send_json(
            client
                .post(format!("{}/v1/artifacts/{tier_id}/versions", context.base))
                .json(&payload),
            &context.token,
        )
        .await?;
        assert_eq!(status, reqwest::StatusCode::CREATED, "{tier}: {body}");
    }
    Ok(())
}

/// A sharing change does not increment base_version. The final PUT must
/// refuse to promote a version reserved without public confirmation.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn pending_version_cannot_promote_after_sharing_becomes_public() -> Result<(), Box<dyn Error>>
{
    let context = require_context()?;
    let client = RetryingClient::new();
    let first = format!("<p>team-v1</p>{}", uuid::Uuid::new_v4());
    let (id, _) = create_and_upload_payload(
        &context,
        &client,
        first.as_bytes(),
        permanent_payload_with_tier(first.as_bytes(), json!({}), "secure"),
    )
    .await?;
    let second = format!("<p>unconfirmed-v2</p>{}", uuid::Uuid::new_v4());
    let mut payload = version_payload(second.as_bytes(), json!({}));
    payload.as_object_mut().unwrap().remove("expected_sharing");
    payload["base_version"] = json!(1);
    let (status, reserved) = send_json(
        client
            .post(format!("{}/v1/artifacts/{id}/versions", context.base))
            .json(&payload),
        &context.token,
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::CREATED, "{reserved}");
    assert_eq!(reserved["version"], 2);
    assert_eq!(reserved["missing_files"].as_array().map(Vec::len), Some(1));

    let (status, sharing) = patch_sharing_as(
        &context,
        &client,
        &context.token,
        &id,
        json!({"sharing":"public"}),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::OK, "{sharing}");
    let versions = version_list(&context, &client, &id).await?;
    assert_eq!(versions["current_version"], 1);

    let hash = sha256(second.as_bytes());
    let put = || {
        client
            .put(format!(
                "{}/v1/artifacts/{id}/files/{hash}?version=2",
                context.base
            ))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
            .body(second.clone().into_bytes())
    };
    let refusal = put().send().await?;
    assert_eq!(refusal.status(), reqwest::StatusCode::CONFLICT);
    let refusal: Value = refusal.json().await?;
    assert_eq!(
        refusal["error"]["details"]["reason"], "public_overwrite_requires_confirmation",
        "{refusal}"
    );
    let versions = version_list(&context, &client, &id).await?;
    assert_eq!(versions["current_version"], 1);
    assert_eq!(versions["versions"].as_array().map(Vec::len), Some(1));
    let versions_in_storage = d1_row(
        &context,
        &format!("SELECT COUNT(*) AS total FROM artifact_versions v JOIN artifacts a ON a.row_id = v.artifact_row_id WHERE a.id = '{id}'"),
    )?;
    assert_eq!(
        versions_in_storage["total"], 1,
        "refused reservation was not cleaned up"
    );
    let (_, live) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(live["content"], first);

    // Even moving the audience back to team cannot revive the refused PUT.
    let (status, sharing) = patch_sharing_as(
        &context,
        &client,
        &context.token,
        &id,
        json!({"sharing":"team"}),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::OK, "{sharing}");
    let stale_retry = put().send().await?;
    assert_eq!(stale_retry.status(), reqwest::StatusCode::NOT_FOUND);

    // A fresh, explicitly approved public write still succeeds.
    let (status, sharing) = patch_sharing_as(
        &context,
        &client,
        &context.token,
        &id,
        json!({"sharing":"public"}),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::OK, "{sharing}");
    let approved = format!("<p>approved-public</p>{}", uuid::Uuid::new_v4());
    let mut approved_payload = version_payload(approved.as_bytes(), json!({}));
    approved_payload["base_version"] = json!(1);
    let (status, reserved) = send_json(
        client
            .post(format!("{}/v1/artifacts/{id}/versions", context.base))
            .json(&approved_payload),
        &context.token,
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::CREATED, "{reserved}");
    upload_version_file(&context, &client, &id, approved.as_bytes()).await?;
    let (_, live) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(live["content"], approved);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn concurrent_edits_of_one_version_publish_once() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let source = format!("<p>start</p>{}", uuid::Uuid::new_v4());
    let (id, _) = create_and_upload(&context, &client, source.as_bytes(), json!({})).await?;
    let attempt = |label: &'static str| {
        post_edit_as(
            &context,
            &client,
            &context.token,
            &id,
            one_edit(1, "start", label),
        )
    };
    let (a, b, c, d) = tokio::join!(
        attempt("from-a"),
        attempt("from-b"),
        attempt("from-c"),
        attempt("from-d")
    );
    let results = [a?, b?, c?, d?];
    let landed: Vec<_> = results
        .iter()
        .filter(|(status, _)| *status == reqwest::StatusCode::CREATED)
        .collect();
    assert_eq!(landed.len(), 1, "{results:?}");
    for (status, body) in &results {
        if *status != reqwest::StatusCode::CREATED {
            // A caller that never got the lock is told to retry; the rest see
            // the version that won.
            assert!(
                body["error"]["code"] == "stale_base"
                    || *status == reqwest::StatusCode::SERVICE_UNAVAILABLE,
                "{status}: {body}"
            );
        }
    }
    let (_, live) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(live["current_version"], 2);
    assert_eq!(live["content"], landed[0].1["content"]);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn source_and_edits_follow_the_artifacts_access_rules() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    let (owner, member, other_org) = require_sharing_actors(&context)?;

    let bytes = unique_html("edit-private");
    let private =
        create_sharing_artifact(&context, &client, owner, &bytes, "private", "view").await?;
    for token in [member, other_org] {
        let (status, body) = get_source_as(&context, &client, token, &private, "").await?;
        assert_eq!(status, reqwest::StatusCode::NOT_FOUND, "{body}");
        let (status, body) =
            post_edit_as(&context, &client, token, &private, one_edit(1, "<", "x")).await?;
        assert_eq!(status, reqwest::StatusCode::NOT_FOUND, "{body}");
    }
    let (status, _) = get_source_as(&context, &client, owner, &private, "").await?;
    assert_eq!(status, reqwest::StatusCode::OK);

    // A teammate reads a view-only page but may not change it.
    let marker = format!("marker-{}", uuid::Uuid::new_v4());
    let shared_bytes = format!("<p>{marker}</p>");
    let shared = create_sharing_artifact(
        &context,
        &client,
        owner,
        shared_bytes.as_bytes(),
        "team",
        "view",
    )
    .await?;
    let (status, _) = get_source_as(&context, &client, member, &shared, "").await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    let (status, body) = post_edit_as(
        &context,
        &client,
        member,
        &shared,
        one_edit(1, &marker, "x"),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::FORBIDDEN, "{body}");
    let (status, _) = get_source_as(&context, &client, other_org, &shared, "").await?;
    assert_eq!(status, reqwest::StatusCode::NOT_FOUND);
    let (status, _) = patch_sharing_as(
        &context,
        &client,
        owner,
        &shared,
        json!({"edit_access": "edit"}),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    let (status, body) = post_edit_as(
        &context,
        &client,
        member,
        &shared,
        one_edit(1, &marker, "x"),
    )
    .await?;
    assert_eq!(status, reqwest::StatusCode::CREATED, "{body}");

    // Deleted: gone for its owner too.
    let deleted = client
        .delete(format!("{}/v1/artifacts/{shared}", context.base))
        .bearer_auth(owner)
        .send()
        .await?;
    assert!(deleted.status().is_success(), "{}", deleted.status());
    let (status, _) = get_source_as(&context, &client, owner, &shared, "").await?;
    assert_eq!(status, reqwest::StatusCode::NOT_FOUND);
    let (status, _) =
        post_edit_as(&context, &client, owner, &shared, one_edit(2, "x", "y")).await?;
    assert_eq!(status, reqwest::StatusCode::NOT_FOUND);
    Ok(())
}

#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn a_delete_raced_with_an_edit_strands_no_blob() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let client = RetryingClient::new();
    for _ in 0..4 {
        let source = format!("<p>start</p>{}", uuid::Uuid::new_v4());
        let edited = source.replacen("start", "changed", 1);
        let (id, _) = create_and_upload(&context, &client, source.as_bytes(), json!({})).await?;
        let delete = || {
            client
                .delete(format!("{}/v1/artifacts/{id}", context.base))
                .bearer_auth(&context.token)
                .send()
        };
        let (edit, first) = tokio::join!(
            post_edit_as(
                &context,
                &client,
                &context.token,
                &id,
                one_edit(1, "start", "changed"),
            ),
            delete()
        );
        edit?;
        // The delete may lose the race and be told to retry; it then succeeds.
        if !first?.status().is_success() {
            assert!(delete().await?.status().is_success());
        }
        for content in [&source, &edited] {
            assert_eq!(blob_state(&context, &sha256(content.as_bytes()))?, (0, 0));
        }
    }
    Ok(())
}

/// Sharing an artifact publicly while the team turns public sharing off must
/// end with the artifact unreadable to anonymous visitors, whichever call wins.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn sharing_raced_with_public_sharing_off_never_stays_public() -> Result<(), Box<dyn Error>> {
    let context = require_context()?;
    let secret = require_limits_secret(&context)?;
    let client = RetryingClient::new();
    let id = create_sharing_artifact(
        &context,
        &client,
        &context.token,
        &unique_html("public-off-race"),
        "team",
        "view",
    )
    .await?;
    let settings = |allowed: bool| {
        internal_post(
            &context,
            &client,
            secret,
            "/v1/internal/org-settings",
            json!({"org": context.org.clone(), "public_sharing_allowed": allowed}),
        )
    };
    // D1 runs writes one at a time, so the Worker only needs a sanity pass.
    let rounds = match context.db {
        DbTarget::Wrangler { .. } => 15,
        DbTarget::Postgres { .. } => 400,
    };
    let mut stayed_public = 0;
    let mut server_errors = 0;
    for _ in 0..rounds {
        let (status, body) = settings(true).await?;
        assert_eq!(status, reqwest::StatusCode::OK, "{body}");
        let (shared, turned_off) = tokio::join!(
            patch_sharing_as(
                &context,
                &client,
                &context.token,
                &id,
                json!({"sharing": "public"})
            ),
            settings(false)
        );
        for (status, _) in [shared?, turned_off?] {
            server_errors += i32::from(status.is_server_error());
        }
        let anonymous = client
            .get(format!("{}/v1/public/artifacts/{id}", context.base))
            .send()
            .await?;
        stayed_public += i32::from(anonymous.status().is_success());
    }
    let (status, _) = settings(true).await?;
    assert_eq!(status, reqwest::StatusCode::OK);
    assert_eq!(
        (stayed_public, server_errors),
        (0, 0),
        "(rounds left public, 5xx answers) out of {rounds}"
    );
    Ok(())
}

/// Concurrent uploads built on the same `base_version` cannot overwrite each
/// other: whichever pending version finishes uploading first promotes, and the
/// other gets 409 `stale_base` (in both v2-first and v3-first completion orders).
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn concurrent_base_version_uploads_reject_loser_in_both_orders() -> Result<(), Box<dyn Error>>
{
    let context = require_context()?;
    let client = RetryingClient::new();
    // Per-run nonce: org-scoped blob reuse would otherwise promote these
    // deterministic bytes instantly on a re-run against the same storage.
    let nonce = uuid::Uuid::new_v4();

    for upload_first_is_v2 in [true, false] {
        let initial = format!("<!doctype html><title>Race {upload_first_is_v2}</title>v1-{nonce}")
            .into_bytes();
        let id = create_and_upload_bundle(
            &context,
            &client,
            &[("index.html", &initial, "text/html; charset=utf-8")],
            "index.html",
        )
        .await?;

        let v2_bytes =
            format!("<!doctype html><title>Race {upload_first_is_v2}</title>v2-winner-{nonce}")
                .into_bytes();
        let v3_bytes =
            format!("<!doctype html><title>Race {upload_first_is_v2}</title>v3-other-{nonce}")
                .into_bytes();

        // POST both versions on base_version: 1 with expected_sharing confirmed,
        // so the race is decided by base_version alone while uploads are held back.
        let mut p2 = version_payload(&v2_bytes, json!({"agent": "test"}));
        p2["base_version"] = json!(1);
        let mut p3 = version_payload(&v3_bytes, json!({"agent": "test"}));
        p3["base_version"] = json!(1);

        let (s2, r2) = send_json(
            client
                .post(format!("{}/v1/artifacts/{id}/versions", context.base))
                .json(&p2),
            &context.token,
        )
        .await?;
        let (s3, r3) = send_json(
            client
                .post(format!("{}/v1/artifacts/{id}/versions", context.base))
                .json(&p3),
            &context.token,
        )
        .await?;
        assert_eq!(s2, reqwest::StatusCode::CREATED, "{r2}");
        assert_eq!(s3, reqwest::StatusCode::CREATED, "{r3}");

        let (
            first_hash,
            first_ver,
            first_bytes,
            second_hash,
            second_ver,
            second_bytes,
            expected_live_ver,
            expected_body,
        ) = if upload_first_is_v2 {
            (
                sha256(&v2_bytes),
                2,
                v2_bytes,
                sha256(&v3_bytes),
                3,
                v3_bytes,
                2,
                "v2-winner",
            )
        } else {
            (
                sha256(&v3_bytes),
                3,
                v3_bytes,
                sha256(&v2_bytes),
                2,
                v2_bytes,
                3,
                "v3-other",
            )
        };

        let first_put = client
            .put(format!(
                "{}/v1/artifacts/{id}/files/{first_hash}?version={first_ver}",
                context.base
            ))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
            .body(first_bytes)
            .send()
            .await?;
        assert_eq!(first_put.status(), reqwest::StatusCode::NO_CONTENT);

        let second_put = client
            .put(format!(
                "{}/v1/artifacts/{id}/files/{second_hash}?version={second_ver}",
                context.base
            ))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
            .body(second_bytes)
            .send()
            .await?;
        assert_eq!(second_put.status(), reqwest::StatusCode::CONFLICT);
        let conflict_body: Value = second_put.json().await?;
        assert_eq!(
            conflict_body["error"]["code"], "stale_base",
            "{conflict_body}"
        );
        assert_eq!(conflict_body["error"]["details"]["base_version"], 1);
        assert_eq!(
            conflict_body["error"]["details"]["live_version"],
            expected_live_ver
        );

        let (src_status, src) = get_source_as(&context, &client, &context.token, &id, "").await?;
        assert_eq!(src_status, reqwest::StatusCode::OK, "{src}");
        assert_eq!(src["version"], expected_live_ver);
        assert!(
            src["content"]
                .as_str()
                .unwrap_or("")
                .contains(expected_body),
            "winner content lost: {src}"
        );
    }

    // A failed/abandoned pending upload must NOT block a subsequent patch.
    let seed = format!("<!doctype html><title>No Lockout</title>v1-{nonce}").into_bytes();
    let id = create_and_upload_bundle(
        &context,
        &client,
        &[("index.html", &seed, "text/html; charset=utf-8")],
        "index.html",
    )
    .await?;
    let abandoned =
        format!("<!doctype html><title>No Lockout</title>abandoned-{nonce}").into_bytes();
    let mut abandoned_payload = version_payload(&abandoned, json!({"agent": "test"}));
    abandoned_payload["base_version"] = json!(1);
    abandoned_payload["mode"] = json!("patch");
    let (sa, ra) = send_json(
        client
            .post(format!("{}/v1/artifacts/{id}/versions", context.base))
            .json(&abandoned_payload),
        &context.token,
    )
    .await?;
    assert_eq!(sa, reqwest::StatusCode::CREATED, "{ra}");

    let next =
        format!("<!doctype html><title>No Lockout</title>v2-after-abort-{nonce}").into_bytes();
    let mut next_payload = version_payload(&next, json!({"agent": "test"}));
    next_payload["base_version"] = json!(1);
    next_payload["mode"] = json!("patch");
    let (sn, rn) = send_json(
        client
            .post(format!("{}/v1/artifacts/{id}/versions", context.base))
            .json(&next_payload),
        &context.token,
    )
    .await?;
    assert_eq!(sn, reqwest::StatusCode::CREATED, "{rn}");
    let next_hash = sha256(&next);
    let next_put = client
        .put(format!(
            "{}/v1/artifacts/{id}/files/{next_hash}",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
        .body(next)
        .send()
        .await?;
    assert_eq!(next_put.status(), reqwest::StatusCode::NO_CONTENT);

    // Omitted expected_sharing fails closed on a live public artifact (RUB-706).
    let guarded_bytes = b"<!doctype html><title>Guarded</title>v3".to_vec();
    let mut guarded_payload = version_payload(&guarded_bytes, json!({"agent": "test"}));
    guarded_payload
        .as_object_mut()
        .unwrap()
        .remove("expected_sharing");
    let (sg, rg) = send_json(
        client
            .post(format!("{}/v1/artifacts/{id}/versions", context.base))
            .json(&guarded_payload),
        &context.token,
    )
    .await?;
    assert_eq!(sg, reqwest::StatusCode::CONFLICT, "{rg}");
    assert_eq!(
        rg["error"]["details"]["reason"],
        "public_overwrite_requires_confirmation"
    );

    Ok(())
}

/// Overlapping/duplicate uploads of the same version never delete a live
/// promoted version, and concurrent patches with identical new bytes never
/// cross over when scoped with `?version=<N>`.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn duplicate_upload_and_identical_bytes_patches_stay_isolated() -> Result<(), Box<dyn Error>>
{
    let context = require_context()?;
    let client = RetryingClient::new();

    // 1. Duplicate upload of promoted v2 (with and without ?version=2) keeps v2 live and /source 200.
    let v1 = b"<!doctype html><title>Dup Upload</title>v1".to_vec();
    let id = create_and_upload_bundle(
        &context,
        &client,
        &[("index.html", &v1, "text/html; charset=utf-8")],
        "index.html",
    )
    .await?;
    let v2 = b"<!doctype html><title>Dup Upload</title>v2-live".to_vec();
    let v2_hash = sha256(&v2);
    let mut p2 = version_payload(&v2, json!({"agent": "test"}));
    p2["base_version"] = json!(1);
    let (s2, r2) = send_json(
        client
            .post(format!("{}/v1/artifacts/{id}/versions", context.base))
            .json(&p2),
        &context.token,
    )
    .await?;
    assert_eq!(s2, reqwest::StatusCode::CREATED, "{r2}");
    assert_eq!(r2["version"], 2);

    let (u1, u2) = tokio::join!(
        client
            .put(format!(
                "{}/v1/artifacts/{id}/files/{v2_hash}?version=2",
                context.base
            ))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
            .body(v2.clone())
            .send(),
        client
            .put(format!(
                "{}/v1/artifacts/{id}/files/{v2_hash}",
                context.base
            ))
            .bearer_auth(&context.token)
            .header(reqwest::header::CONTENT_TYPE, "text/html; charset=utf-8")
            .body(v2.clone())
            .send(),
    );
    let u1_status = u1?.status();
    let u2_status = u2?.status();
    assert!(
        u1_status == reqwest::StatusCode::NO_CONTENT
            && u2_status == reqwest::StatusCode::NO_CONTENT,
        "expected both duplicate uploads to return 204, got {u1_status} and {u2_status}"
    );
    let (src_status, src) = get_source_as(&context, &client, &context.token, &id, "").await?;
    assert_eq!(src_status, reqwest::StatusCode::OK, "{src}");
    assert_eq!(src["version"], 2);
    assert!(src["content"].as_str().unwrap_or("").contains("v2-live"));

    // 2. Two concurrent patches adding identical new bytes ("[]") to different paths
    // stay isolated via ?version=2 vs ?version=3.
    let seed = b"<!doctype html><title>Same Bytes Patch</title>v1".to_vec();
    let pid = create_and_upload_bundle(
        &context,
        &client,
        &[("index.html", &seed, "text/html; charset=utf-8")],
        "index.html",
    )
    .await?;
    let empty_arr = b"[]".to_vec();
    let empty_hash = sha256(&empty_arr);

    let patch_rows = json!({
        "title": "Same Bytes Patch",
        "description": "Same Bytes Patch",
        "thumbnail": "https://example.com/thumbnail.png",
        "preview_blurred": false,
        "expected_sharing": "public",
        "base_version": 1,
        "mode": "patch",
        "manifest": {
            "entrypoint": "index.html",
            "external_origins": [],
            "files": [{
                "path": "rows.json",
                "content_type": "application/json",
                "size_bytes": empty_arr.len(),
                "sha256": empty_hash
            }]
        },
        "provenance": {"agent": "test"}
    });
    let patch_errors = json!({
        "title": "Same Bytes Patch",
        "description": "Same Bytes Patch",
        "thumbnail": "https://example.com/thumbnail.png",
        "preview_blurred": false,
        "expected_sharing": "public",
        "base_version": 1,
        "mode": "patch",
        "manifest": {
            "entrypoint": "index.html",
            "external_origins": [],
            "files": [{
                "path": "errors.json",
                "content_type": "application/json",
                "size_bytes": empty_arr.len(),
                "sha256": empty_hash
            }]
        },
        "provenance": {"agent": "test"}
    });

    let (pr2, pr2_body) = send_json(
        client
            .post(format!("{}/v1/artifacts/{pid}/versions", context.base))
            .json(&patch_rows),
        &context.token,
    )
    .await?;
    let (pr3, pr3_body) = send_json(
        client
            .post(format!("{}/v1/artifacts/{pid}/versions", context.base))
            .json(&patch_errors),
        &context.token,
    )
    .await?;
    assert_eq!(pr2, reqwest::StatusCode::CREATED, "{pr2_body}");
    assert_eq!(pr3, reqwest::StatusCode::CREATED, "{pr3_body}");
    assert_eq!(pr2_body["version"], 2);
    assert_eq!(pr3_body["version"], 3);

    let up_v2 = client
        .put(format!(
            "{}/v1/artifacts/{pid}/files/{empty_hash}?version=2",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body(empty_arr.clone())
        .send()
        .await?;
    assert_eq!(up_v2.status(), reqwest::StatusCode::NO_CONTENT);

    let up_v3 = client
        .put(format!(
            "{}/v1/artifacts/{pid}/files/{empty_hash}?version=3",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body(empty_arr)
        .send()
        .await?;
    assert_eq!(up_v3.status(), reqwest::StatusCode::CONFLICT);
    let conflict: Value = up_v3.json().await?;
    assert_eq!(conflict["error"]["code"], "stale_base", "{conflict}");

    let (live_status, live) = get_source_as(&context, &client, &context.token, &pid, "").await?;
    assert_eq!(live_status, reqwest::StatusCode::OK, "{live}");
    assert_eq!(live["version"], 2);
    let paths: Vec<&str> = live["files"]
        .as_array()
        .unwrap()
        .iter()
        .filter_map(|f| f["path"].as_str())
        .collect();
    assert!(paths.contains(&"rows.json"), "rows.json missing: {paths:?}");
    assert!(
        !paths.contains(&"errors.json"),
        "errors.json leaked into v2: {paths:?}"
    );

    // 3. Two concurrent base_version publishes sharing an identical new file (style.css):
    // both upload their distinct file first, an unversioned upload of style.css is refused
    // with 409 version_conflict (neither promoted nor deleted), then ?version=3 promotes v3
    // and ?version=2 hits 409 stale_base.
    let sid = create_and_upload_bundle(
        &context,
        &client,
        &[("index.html", &seed, "text/html; charset=utf-8")],
        "index.html",
    )
    .await?;
    let shared_css = b"body { color: #073642; }".to_vec();
    let shared_css_hash = sha256(&shared_css);
    let file_a = b"{\"writer\":\"a\"}".to_vec();
    let file_a_hash = sha256(&file_a);
    let file_b = b"{\"writer\":\"b\"}".to_vec();
    let file_b_hash = sha256(&file_b);

    let make_shared_patch = |path: &str, hash: &str, len: usize| {
        json!({
            "title": "Shared New File Race",
            "description": "Shared New File Race",
            "thumbnail": "https://example.com/thumbnail.png",
            "preview_blurred": false,
            "expected_sharing": "public",
            "base_version": 1,
            "mode": "patch",
            "manifest": {
                "entrypoint": "index.html",
                "external_origins": [],
                "files": [
                    {
                        "path": "style.css",
                        "content_type": "text/css; charset=utf-8",
                        "size_bytes": shared_css.len(),
                        "sha256": shared_css_hash
                    },
                    {
                        "path": path,
                        "content_type": "application/json",
                        "size_bytes": len,
                        "sha256": hash
                    }
                ]
            },
            "provenance": {"agent": "test"}
        })
    };

    let (sa, ra) = send_json(
        client
            .post(format!("{}/v1/artifacts/{sid}/versions", context.base))
            .json(&make_shared_patch("a.json", &file_a_hash, file_a.len())),
        &context.token,
    )
    .await?;
    let (sb, rb) = send_json(
        client
            .post(format!("{}/v1/artifacts/{sid}/versions", context.base))
            .json(&make_shared_patch("b.json", &file_b_hash, file_b.len())),
        &context.token,
    )
    .await?;
    assert_eq!(sa, reqwest::StatusCode::CREATED, "{ra}");
    assert_eq!(sb, reqwest::StatusCode::CREATED, "{rb}");
    assert_eq!(ra["version"], 2);
    assert_eq!(rb["version"], 3);

    // Upload each writer's distinct file first.
    let up_a_distinct = client
        .put(format!(
            "{}/v1/artifacts/{sid}/files/{file_a_hash}?version=2",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body(file_a)
        .send()
        .await?;
    assert_eq!(up_a_distinct.status(), reqwest::StatusCode::NO_CONTENT);

    let up_b_distinct = client
        .put(format!(
            "{}/v1/artifacts/{sid}/files/{file_b_hash}?version=3",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body(file_b)
        .send()
        .await?;
    assert_eq!(up_b_distinct.status(), reqwest::StatusCode::NO_CONTENT);

    // Unversioned upload of the shared new file must fail closed with 409 version_conflict
    // without promoting or deleting either pending version.
    let up_ambiguous = client
        .put(format!(
            "{}/v1/artifacts/{sid}/files/{shared_css_hash}",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "text/css; charset=utf-8")
        .body(shared_css.clone())
        .send()
        .await?;
    assert_eq!(up_ambiguous.status(), reqwest::StatusCode::CONFLICT);
    let ambig_body: Value = up_ambiguous.json().await?;
    assert_eq!(
        ambig_body["error"]["code"], "version_conflict",
        "{ambig_body}"
    );

    // Writer B uploads with ?version=3 and promotes v3.
    let up_b_shared = client
        .put(format!(
            "{}/v1/artifacts/{sid}/files/{shared_css_hash}?version=3",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "text/css; charset=utf-8")
        .body(shared_css.clone())
        .send()
        .await?;
    assert_eq!(up_b_shared.status(), reqwest::StatusCode::NO_CONTENT);

    // Writer A uploads with ?version=2 and is rejected with 409 stale_base.
    let up_a_shared = client
        .put(format!(
            "{}/v1/artifacts/{sid}/files/{shared_css_hash}?version=2",
            context.base
        ))
        .bearer_auth(&context.token)
        .header(reqwest::header::CONTENT_TYPE, "text/css; charset=utf-8")
        .body(shared_css)
        .send()
        .await?;
    assert_eq!(up_a_shared.status(), reqwest::StatusCode::CONFLICT);
    let a_conflict: Value = up_a_shared.json().await?;
    assert_eq!(a_conflict["error"]["code"], "stale_base", "{a_conflict}");

    let (final_status, final_live) =
        get_source_as(&context, &client, &context.token, &sid, "").await?;
    assert_eq!(final_status, reqwest::StatusCode::OK, "{final_live}");
    assert_eq!(final_live["version"], 3);
    let final_paths: Vec<&str> = final_live["files"]
        .as_array()
        .unwrap()
        .iter()
        .filter_map(|f| f["path"].as_str())
        .collect();
    assert!(
        final_paths.contains(&"style.css"),
        "style.css missing: {final_paths:?}"
    );
    assert!(
        final_paths.contains(&"b.json"),
        "b.json missing: {final_paths:?}"
    );
    assert!(
        !final_paths.contains(&"a.json"),
        "a.json leaked into v3: {final_paths:?}"
    );

    Ok(())
}

/// Routing and authentication answer without waiting for the request body.
/// Only the native server can show this over a socket: `wrangler dev` holds any
/// early answer until the body arrives, even from a Worker that never reads it.
#[tokio::test]
#[ignore = "requires an isolated local Wrangler Worker"]
async fn an_anonymous_upload_is_refused_before_its_body_arrives() -> Result<(), Box<dyn Error>> {
    use std::io::{Read as _, Write as _};

    let context = require_context()?;
    if matches!(context.db, DbTarget::Wrangler { .. }) {
        return Ok(());
    }
    let address = context
        .base
        .split_once("://")
        .map(|(_, rest)| rest.to_string())
        .ok_or("base URL has no scheme")?;
    let hash = "a".repeat(64);
    for (path, expected) in [
        (format!("/v1/artifacts/abcdefghijklm/files/{hash}"), " 401 "),
        ("/no-such-route".to_string(), " 404 "),
    ] {
        let address = address.clone();
        let request = format!(
            "PUT {path} HTTP/1.1\r\nHost: {address}\r\nContent-Type: application/octet-stream\r\nContent-Length: 50000000\r\n\r\n{}",
            "x".repeat(1024)
        );
        let status_line = tokio::task::spawn_blocking(move || -> std::io::Result<String> {
            let mut stream = std::net::TcpStream::connect(&address)?;
            stream.set_read_timeout(Some(std::time::Duration::from_secs(4)))?;
            stream.write_all(request.as_bytes())?;
            let mut buffer = [0u8; 64];
            let read = stream.read(&mut buffer)?;
            Ok(String::from_utf8_lossy(&buffer[..read]).into_owned())
        })
        .await?
        .map_err(|error| format!("{path}: no answer before the body arrived: {error}"))?;
        assert!(
            status_line.contains(expected),
            "{path}: expected{expected}in {status_line}"
        );
    }
    Ok(())
}
