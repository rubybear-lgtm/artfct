pub use artfct_backend_core::{dispatch, governance, quota, store};

#[cfg(any(target_arch = "wasm32", test))]
fn convert_method(method: worker::Method) -> artfct_backend_core::HttpMethod {
    use artfct_backend_core::HttpMethod;
    match method {
        worker::Method::Get => HttpMethod::Get,
        worker::Method::Post => HttpMethod::Post,
        worker::Method::Put => HttpMethod::Put,
        worker::Method::Patch => HttpMethod::Patch,
        worker::Method::Delete => HttpMethod::Delete,
        worker::Method::Head => HttpMethod::Head,
        worker::Method::Options => HttpMethod::Options,
        other => HttpMethod::Other(other.to_string()),
    }
}

#[cfg(target_arch = "wasm32")]
mod worker_adapter {
    use std::cell::RefCell;
    use std::rc::Rc;
    use std::sync::atomic::{AtomicBool, Ordering};
    use std::time::Duration;

    use artfct_backend_core::{
        denylist_kv_key, events, rate_limit_allows, AuthStore, BlobObject, BlobStore, BodyError,
        BodySource, DbError, EngineEnv, EngineRequest, EngineResponse, EventSink, ExecuteResult,
        RequestBody, SqlDb, SqlDialect, SqlParam, SqlStatement, JWKS_KV_KEY,
    };
    use serde_json::Value;
    use worker::wasm_bindgen::JsValue;
    use worker::wasm_bindgen_futures::{future_to_promise, JsFuture};
    use worker::{
        event, Bucket, D1Database, D1PreparedStatement, Delay, Env, Headers, Request, Response,
        Result,
    };

    const KV_BINDING: &str = "ARTIFACTS_KV";

    struct D1SqlDb(D1Database);

    fn sql_param_to_js(param: &SqlParam) -> JsValue {
        match param {
            SqlParam::Null | SqlParam::NullInt => JsValue::NULL,
            SqlParam::Text(value) => JsValue::from_str(value),
            SqlParam::Int(value) => JsValue::from_f64(*value as f64),
            SqlParam::Float(value) => JsValue::from_f64(*value),
            SqlParam::Bool(value) => JsValue::from_bool(*value),
        }
    }

    fn prepare_statement(
        db: &D1Database,
        stmt: &SqlStatement,
    ) -> std::result::Result<D1PreparedStatement, DbError> {
        let prepared = db.prepare(stmt.sql.as_ref());
        if stmt.params.is_empty() {
            return Ok(prepared);
        }
        let binds: Vec<JsValue> = stmt.params.iter().map(sql_param_to_js).collect();
        prepared.bind(&binds).map_err(|e| DbError(e.to_string()))
    }

    #[async_trait::async_trait(?Send)]
    impl SqlDb for D1SqlDb {
        fn dialect(&self) -> SqlDialect {
            SqlDialect::Sqlite
        }

        async fn query_json(&self, stmt: SqlStatement) -> std::result::Result<Vec<Value>, DbError> {
            let prepared = prepare_statement(&self.0, &stmt)?;
            prepared
                .all()
                .await
                .map_err(|e| DbError(e.to_string()))?
                .results::<Value>()
                .map_err(|e| DbError(e.to_string()))
        }

        async fn query_first_json(
            &self,
            stmt: SqlStatement,
        ) -> std::result::Result<Option<Value>, DbError> {
            let prepared = prepare_statement(&self.0, &stmt)?;
            prepared
                .first::<Value>(None)
                .await
                .map_err(|e| DbError(e.to_string()))
        }

        async fn execute(&self, stmt: SqlStatement) -> std::result::Result<ExecuteResult, DbError> {
            let prepared = prepare_statement(&self.0, &stmt)?;
            let result = prepared.run().await.map_err(|e| DbError(e.to_string()))?;
            let rows_affected = result
                .meta()
                .map_err(|e| DbError(e.to_string()))?
                .and_then(|meta| meta.changes)
                .unwrap_or(0) as u64;
            Ok(ExecuteResult { rows_affected })
        }

        async fn batch(
            &self,
            stmts: Vec<SqlStatement>,
        ) -> std::result::Result<Vec<ExecuteResult>, DbError> {
            let mut prepared = Vec::with_capacity(stmts.len());
            for stmt in &stmts {
                prepared.push(prepare_statement(&self.0, stmt)?);
            }
            let results = self
                .0
                .batch(prepared)
                .await
                .map_err(|e| DbError(e.to_string()))?;
            let mut out = Vec::with_capacity(results.len());
            for result in results {
                let rows_affected = result
                    .meta()
                    .map_err(|e| DbError(e.to_string()))?
                    .and_then(|meta| meta.changes)
                    .unwrap_or(0) as u64;
                out.push(ExecuteResult { rows_affected });
            }
            Ok(out)
        }

        async fn sleep_ms(&self, ms: u64) {
            Delay::from(Duration::from_millis(ms)).await;
        }
    }

    struct R2BlobStore(Bucket);

    #[async_trait::async_trait(?Send)]
    impl BlobStore for R2BlobStore {
        async fn head(&self, key: &str) -> std::result::Result<bool, String> {
            Ok(self.0.head(key).await.map_err(|e| e.to_string())?.is_some())
        }

        async fn get(&self, key: &str) -> std::result::Result<Option<BlobObject>, String> {
            let Some(object) = self.0.get(key).execute().await.map_err(|e| e.to_string())? else {
                return Ok(None);
            };
            let content_type = object.http_metadata().content_type;
            let Some(body) = object.body() else {
                return Ok(None);
            };
            let bytes = body.bytes().await.map_err(|e| e.to_string())?;
            Ok(Some(BlobObject {
                bytes,
                content_type,
            }))
        }

        async fn put(
            &self,
            key: &str,
            bytes: Vec<u8>,
            content_type: Option<&str>,
        ) -> std::result::Result<(), String> {
            let mut builder = self.0.put(key, bytes);
            if let Some(content_type) = content_type {
                builder = builder.http_metadata(worker::HttpMetadata {
                    content_type: Some(content_type.to_string()),
                    ..Default::default()
                });
            }
            builder.execute().await.map_err(|e| e.to_string())?;
            Ok(())
        }

        async fn delete(&self, key: &str) -> std::result::Result<(), String> {
            self.0.delete(key).await.map_err(|e| e.to_string())
        }
    }

    struct KvAuthStore<'a>(&'a Env);

    #[async_trait::async_trait(?Send)]
    impl AuthStore for KvAuthStore<'_> {
        async fn get_jwks(&self) -> std::result::Result<Option<String>, String> {
            let kv = self.0.kv(KV_BINDING).map_err(|e| e.to_string())?;
            kv.get(JWKS_KV_KEY).text().await.map_err(|e| e.to_string())
        }

        async fn put_jwks(&self, raw: &str) -> std::result::Result<(), String> {
            let kv = self.0.kv(KV_BINDING).map_err(|e| e.to_string())?;
            kv.put(JWKS_KV_KEY, raw)
                .map_err(|e| e.to_string())?
                .execute()
                .await
                .map_err(|e| e.to_string())
        }

        async fn revocation(&self, jti: &str) -> std::result::Result<Option<String>, String> {
            let kv = self.0.kv(KV_BINDING).map_err(|e| e.to_string())?;
            kv.get(&denylist_kv_key(jti))
                .text()
                .await
                .map_err(|e| e.to_string())
        }

        async fn revoke_jti(
            &self,
            jti: &str,
            value: &str,
            ttl_seconds: u64,
        ) -> std::result::Result<(), String> {
            let kv = self.0.kv(KV_BINDING).map_err(|e| e.to_string())?;
            kv.put(&denylist_kv_key(jti), value)
                .map_err(|e| e.to_string())?
                .expiration_ttl(ttl_seconds)
                .execute()
                .await
                .map_err(|e| e.to_string())
        }

        async fn check_and_increment_rate_limit(
            &self,
            key: &str,
            limit: u32,
            window_seconds: u64,
        ) -> std::result::Result<bool, String> {
            let kv = self.0.kv(KV_BINDING).map_err(|e| e.to_string())?;
            let current = kv
                .get(key)
                .text()
                .await
                .map_err(|e| e.to_string())?
                .and_then(|value| value.parse::<u32>().ok())
                .unwrap_or(0);
            if !rate_limit_allows(current, limit) {
                return Ok(false);
            }
            kv.put(key, (current + 1).to_string())
                .map_err(|e| e.to_string())?
                .expiration_ttl(window_seconds)
                .execute()
                .await
                .map_err(|e| e.to_string())?;
            Ok(true)
        }
    }

    struct WorkerEventSink<'a> {
        ctx: &'a worker::Context,
        outbox_dirty: AtomicBool,
    }

    impl<'a> WorkerEventSink<'a> {
        fn new(ctx: &'a worker::Context) -> Self {
            Self {
                ctx,
                outbox_dirty: AtomicBool::new(false),
            }
        }
    }

    impl EventSink for WorkerEventSink<'_> {
        fn emit(&self, url: String, _secret: String, event: events::SignedEvent) {
            self.ctx.wait_until(async move {
                let result: worker::Result<()> = async {
                    let headers = Headers::new();
                    headers.set("Content-Type", "application/json")?;
                    headers.set("X-Artfct-Timestamp", &event.timestamp.to_string())?;
                    headers.set("X-Artfct-Signature", &event.signature)?;
                    let mut init = worker::RequestInit::new();
                    init.with_method(worker::Method::Post)
                        .with_headers(headers)
                        .with_body(Some(JsValue::from_str(&event.body)));
                    let request = worker::Request::new_with_init(&url, &init)?;
                    worker::Fetch::Request(request).send().await?;
                    Ok(())
                }
                .await;
                if let Err(error) = result {
                    worker::console_error!("worker event send failed: {error}");
                }
            });
        }

        fn emit_audit_jsonl(&self, line: &str) {
            worker::console_log!("{line}");
        }

        fn wake_outbox(&self) {
            self.outbox_dirty.store(true, Ordering::Relaxed);
        }
    }

    async fn flush_worker_outbox(db: D1SqlDb, url: String, secret: String) {
        let now_iso = events::now_utc_iso_millis();
        let due = match events::fetch_due_outbox_events(&db, &now_iso, 50).await {
            Ok(rows) => rows,
            Err(error) => {
                worker::console_error!("worker outbox read failed: {error}");
                return;
            }
        };
        for row in due {
            let signed = events::sign_unsigned_body(
                &secret,
                events::now_utc_timestamp(),
                &row.unsigned_body,
            );
            let delivered = async {
                let headers = Headers::new();
                headers.set("Content-Type", "application/json")?;
                headers.set("X-Artfct-Timestamp", &signed.timestamp.to_string())?;
                headers.set("X-Artfct-Signature", &signed.signature)?;
                let mut init = worker::RequestInit::new();
                init.with_method(worker::Method::Post)
                    .with_headers(headers)
                    .with_body(Some(JsValue::from_str(&signed.body)));
                let request = worker::Request::new_with_init(&url, &init)?;
                let resp = worker::Fetch::Request(request).send().await?;
                Ok::<bool, worker::Error>((200..300).contains(&resp.status_code()))
            }
            .await;

            match delivered {
                Ok(true) => {
                    let _ = events::delete_outbox_event(&db, &row.event_id).await;
                }
                _ => {
                    let delay = events::outbox_backoff_secs(row.attempts);
                    let next_iso = events::utc_iso_millis_after_secs(delay);
                    let _ = events::record_outbox_failure(&db, &row.event_id, &next_iso).await;
                }
            }
        }
    }

    struct WorkerEnv<'a> {
        env: &'a Env,
        db: D1SqlDb,
        blobs: R2BlobStore,
        auth: KvAuthStore<'a>,
        events: WorkerEventSink<'a>,
    }

    impl<'a> EngineEnv for WorkerEnv<'a> {
        type Db = D1SqlDb;
        type Blobs = R2BlobStore;
        type Auth = KvAuthStore<'a>;
        type Events = WorkerEventSink<'a>;

        fn var(&self, key: &str) -> Option<String> {
            self.env.var(key).ok().map(|value| value.to_string())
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

    struct WorkerBody(Request);

    #[async_trait::async_trait(?Send)]
    impl BodySource for WorkerBody {
        async fn read(
            mut self: Box<Self>,
            max_bytes: usize,
        ) -> std::result::Result<Vec<u8>, BodyError> {
            let bytes = self
                .0
                .bytes()
                .await
                .map_err(|e| BodyError::Failed(e.to_string()))?;
            if bytes.len() > max_bytes {
                return Err(BodyError::TooLarge);
            }
            Ok(bytes)
        }
    }

    fn into_engine_request(req: Request) -> Result<EngineRequest> {
        let method = super::convert_method(req.method());
        let url = req.url()?;
        let path = url.path().to_string();
        let query = url.query().map(str::to_string);
        let url_string = url.to_string();
        let headers: Vec<(String, String)> = req.headers().entries().collect();
        let peer_ip = headers
            .iter()
            .find(|(k, _)| k.eq_ignore_ascii_case("cf-connecting-ip"))
            .map(|(_, v)| v.clone());
        Ok(EngineRequest {
            method,
            url: url_string,
            path,
            query,
            headers,
            body: RequestBody::new(WorkerBody(req)),
            peer_ip,
        })
    }

    fn from_engine_response(response: EngineResponse) -> Result<Response> {
        let headers = Headers::new();
        for (name, value) in response.headers {
            headers.append(&name, &value)?;
        }
        let worker_response = if response.body.is_empty() {
            Response::empty()?
        } else {
            Response::from_bytes(response.body)?
        };
        Ok(worker_response
            .with_status(response.status)
            .with_headers(headers))
    }

    /// A client that disconnects cancels the fetch handler, which would skip
    /// the lock release of a write in flight and block the team's next write
    /// until the lock expired. Registering the same promise with `waitUntil`
    /// lets the request run to completion.
    #[event(fetch)]
    pub async fn main(req: Request, env: Env, ctx: worker::Context) -> Result<Response> {
        console_error_panic_hook::set_once();

        let ctx = Rc::new(ctx);
        let outcome = Rc::new(RefCell::new(None));
        let request = {
            let ctx = Rc::clone(&ctx);
            let outcome = Rc::clone(&outcome);
            future_to_promise(async move {
                let response = serve(req, env, &ctx).await;
                *outcome.borrow_mut() = Some(response);
                Ok(JsValue::UNDEFINED)
            })
        };
        let detached = request.clone();
        ctx.wait_until(async move {
            let _ = JsFuture::from(detached).await;
        });
        JsFuture::from(request).await?;
        let response = outcome.borrow_mut().take();
        response.unwrap_or_else(|| Err(worker::Error::RustError("request did not finish".into())))
    }

    async fn serve(req: Request, env: Env, ctx: &worker::Context) -> Result<Response> {
        let engine_req = into_engine_request(req)?;
        // The control plane sends a random reference for write attempts.
        // Log only a validated UUID and status, never the request payload.
        let reference_id = engine_req
            .header("X-Artfct-Reference-Id")
            .filter(|value| {
                value.len() == 36
                    && value.bytes().enumerate().all(|(index, byte)| {
                        if matches!(index, 8 | 13 | 18 | 23) {
                            byte == b'-'
                        } else {
                            byte.is_ascii_hexdigit()
                        }
                    })
            })
            .map(str::to_owned);
        if let Some(reference_id) = reference_id.as_deref() {
            worker::console_log!("artifact write started reference_id={}", reference_id);
        }
        let worker_env = WorkerEnv {
            env: &env,
            db: D1SqlDb(env.d1("ARTIFACTS_DB")?),
            blobs: R2BlobStore(env.bucket("ARTIFACTS_BUCKET")?),
            auth: KvAuthStore(&env),
            events: WorkerEventSink::new(ctx),
        };
        let response = artfct_backend_core::handle_request(engine_req, &worker_env).await;
        if let Some(reference_id) = reference_id {
            worker::console_log!(
                "artifact write completed reference_id={} status={}",
                reference_id,
                response.status
            );
        }
        if worker_env.events.outbox_dirty.load(Ordering::Relaxed) {
            if let (Ok(url), Ok(secret), Ok(d1)) = (
                env.var(events::EVENT_URL_ENV).map(|v| v.to_string()),
                env.var(events::EVENT_SECRET_ENV).map(|v| v.to_string()),
                env.d1("ARTIFACTS_DB"),
            ) {
                if !url.is_empty() && !secret.is_empty() {
                    ctx.wait_until(flush_worker_outbox(D1SqlDb(d1), url, secret));
                }
            }
        }
        from_engine_response(response)
    }

    #[event(scheduled)]
    pub async fn scheduled(
        _event: worker::ScheduledEvent,
        env: Env,
        _ctx: worker::ScheduleContext,
    ) {
        if let (Ok(url), Ok(secret), Ok(d1)) = (
            env.var(events::EVENT_URL_ENV).map(|v| v.to_string()),
            env.var(events::EVENT_SECRET_ENV).map(|v| v.to_string()),
            env.d1("ARTIFACTS_DB"),
        ) {
            if !url.is_empty() && !secret.is_empty() {
                flush_worker_outbox(D1SqlDb(d1), url, secret).await;
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use artfct_backend_core::{denylist_kv_key, HttpMethod};

    #[test]
    fn convert_method_maps_every_verb() {
        assert_eq!(convert_method(worker::Method::Get), HttpMethod::Get);
        assert_eq!(convert_method(worker::Method::Post), HttpMethod::Post);
        assert_eq!(convert_method(worker::Method::Put), HttpMethod::Put);
        assert_eq!(convert_method(worker::Method::Patch), HttpMethod::Patch);
        assert_eq!(convert_method(worker::Method::Delete), HttpMethod::Delete);
        assert_eq!(convert_method(worker::Method::Head), HttpMethod::Head);
        assert_eq!(convert_method(worker::Method::Options), HttpMethod::Options);
    }

    #[test]
    fn reexports_core_modules() {
        assert!(store::is_permanent_id("abcdefghijklm"));
        assert_eq!(
            denylist_kv_key("jti-1"),
            format!("{}jti-1", artfct_backend_core::DENYLIST_KV_PREFIX)
        );
    }
}
