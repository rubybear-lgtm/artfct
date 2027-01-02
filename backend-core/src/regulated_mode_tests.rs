use std::collections::{HashMap, HashSet};
use std::sync::Mutex;

use chrono::{Duration, Utc};
use serde_json::{json, Value};

use crate::artifact_db::{mint_db_token, DbRole, DB_TOKEN_TTL_SECS};
use crate::artifact_origin::isolated_content_security_policy_framed_by;
use crate::artifact_routes::{external_origins_allowed, resolve_permanent_artifact};
use crate::auth::user_revoked;
use crate::events::{
    audit_jsonl_enabled, emit_hipaa_audit, regulated_mode_enabled, HipaaAuditRecord, SignedEvent,
};
use crate::runtime::{
    AuthStore, BlobObject, BlobStore, DbError, EngineEnv, EngineRequest, EngineResponse, EventSink,
    ExecuteResult, HttpMethod, RequestBody, SqlDb, SqlDialect, SqlStatement,
};
use crate::sharing::Viewer;
use crate::store::hmac_sha256;
use crate::version_routes::{live_artifact, version_target};
use crate::PermanentManifest;

const TEST_ARTIFACT_ID: &str = "demoartifact1";

fn mint_viewer_token(
    secret: &str,
    artifact_id: &str,
    expires_at: i64,
    viewer: &str,
    scope: &str,
) -> String {
    let payload = format!("{artifact_id}.{expires_at}.{viewer}.{scope}");
    let sig: String = hmac_sha256(secret.as_bytes(), payload.as_bytes())
        .iter()
        .map(|b| format!("{b:02x}"))
        .collect();
    format!("{payload}.{sig}")
}

fn response_header<'a>(res: &'a EngineResponse, name: &str) -> Option<&'a str> {
    res.headers
        .iter()
        .find(|(k, _)| k.eq_ignore_ascii_case(name))
        .map(|(_, v)| v.as_str())
}

struct StubDb {
    artifact_row: Option<Value>,
    external_origins_allowed: Option<i64>,
    hidden_from_org_lookup: Mutex<bool>,
}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
impl SqlDb for StubDb {
    fn dialect(&self) -> SqlDialect {
        SqlDialect::Sqlite
    }

    async fn query_json(&self, _stmt: SqlStatement) -> Result<Vec<Value>, DbError> {
        Ok(Vec::new())
    }

    async fn query_first_json(&self, stmt: SqlStatement) -> Result<Option<Value>, DbError> {
        if stmt.sql.contains("external_origins_allowed") {
            return Ok(self
                .external_origins_allowed
                .map(|val| json!({ "external_origins_allowed": val })));
        }
        if stmt.sql.contains("AND org_id = ?") && *self.hidden_from_org_lookup.lock().unwrap() {
            return Ok(None);
        }
        if stmt.sql.contains("FROM artifacts") || stmt.sql.contains("FROM artifact_versions") {
            return Ok(self.artifact_row.clone());
        }
        Ok(None)
    }

    async fn execute(&self, _stmt: SqlStatement) -> Result<ExecuteResult, DbError> {
        Ok(ExecuteResult { rows_affected: 0 })
    }

    async fn batch(&self, stmts: Vec<SqlStatement>) -> Result<Vec<ExecuteResult>, DbError> {
        Ok(stmts
            .into_iter()
            .map(|_| ExecuteResult { rows_affected: 0 })
            .collect())
    }

    async fn sleep_ms(&self, _ms: u64) {}
}

struct StubBlobs(HashMap<String, BlobObject>);

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
impl BlobStore for StubBlobs {
    async fn head(&self, key: &str) -> Result<bool, String> {
        Ok(self.0.contains_key(key))
    }

    async fn get(&self, key: &str) -> Result<Option<BlobObject>, String> {
        Ok(self.0.get(key).cloned())
    }

    async fn put(
        &self,
        _key: &str,
        _bytes: Vec<u8>,
        _content_type: Option<&str>,
    ) -> Result<(), String> {
        Ok(())
    }

    async fn delete(&self, _key: &str) -> Result<(), String> {
        Ok(())
    }
}

#[derive(Default)]
struct StubAuth {
    entries: Mutex<HashMap<String, String>>,
    fail: bool,
}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
impl AuthStore for StubAuth {
    async fn get_jwks(&self) -> Result<Option<String>, String> {
        Ok(None)
    }

    async fn put_jwks(&self, _raw: &str) -> Result<(), String> {
        Ok(())
    }

    async fn revocation(&self, jti: &str) -> Result<Option<String>, String> {
        if self.fail {
            return Err("denylist unavailable".to_string());
        }
        Ok(self.entries.lock().unwrap().get(jti).cloned())
    }

    async fn revoke_jti(&self, jti: &str, value: &str, _ttl_seconds: u64) -> Result<(), String> {
        self.entries
            .lock()
            .unwrap()
            .insert(jti.to_string(), value.to_string());
        Ok(())
    }

    async fn check_and_increment_rate_limit(
        &self,
        _key: &str,
        _limit: u32,
        _window_seconds: u64,
    ) -> Result<bool, String> {
        Ok(true)
    }
}

#[derive(Default)]
struct RecordingEvents {
    audit_lines: Mutex<Vec<String>>,
    signed_events: Mutex<Vec<SignedEvent>>,
}

impl EventSink for RecordingEvents {
    fn emit(&self, _url: String, _secret: String, event: SignedEvent) {
        self.signed_events.lock().unwrap().push(event);
    }

    fn emit_audit_jsonl(&self, line: &str) {
        self.audit_lines.lock().unwrap().push(line.to_string());
    }
}

struct TestEnv {
    vars: HashMap<String, String>,
    db: StubDb,
    blobs: StubBlobs,
    auth: StubAuth,
    events: RecordingEvents,
}

impl EngineEnv for TestEnv {
    type Db = StubDb;
    type Blobs = StubBlobs;
    type Auth = StubAuth;
    type Events = RecordingEvents;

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

fn fixture_env(regulated: bool, revoked: HashSet<String>, auth_fail: bool) -> (TestEnv, String) {
    let secret = "test-artifact-token-secret".to_string();
    let manifest = json!({
        "entrypoint": "index.html",
        "external_origins": ["https://cdn.example.com"],
        "unsafe_eval": false,
        "files": [{
            "path": "index.html",
            "content_type": "text/html; charset=utf-8",
            "size_bytes": 11,
            "sha256": "h1"
        }]
    })
    .to_string();
    let mut vars = HashMap::new();
    vars.insert("ARTFCT_ARTIFACT_TOKEN_SECRET".to_string(), secret.clone());
    vars.insert(
        "ARTFCT_ARTIFACT_ORIGIN_SUFFIX".to_string(),
        ".artfct.test".to_string(),
    );
    vars.insert(
        "ARTFCT_WORKER_EVENT_SECRET".to_string(),
        "evt-secret".to_string(),
    );
    vars.insert(
        "ARTFCT_WORKER_EVENT_URL".to_string(),
        "https://app.example/internal/worker-events".to_string(),
    );
    if regulated {
        vars.insert("ARTFCT_REGULATED_MODE".to_string(), "true".to_string());
    }
    let mut blobs = HashMap::new();
    blobs.insert(
        "blobs/h1".to_string(),
        BlobObject {
            bytes: b"<h1>ok</h1>".to_vec(),
            content_type: Some("text/html; charset=utf-8".to_string()),
        },
    );
    let env = TestEnv {
        vars,
        db: StubDb {
            artifact_row: Some(json!({
                "content_hash": "h1",
                "entrypoint": "index.html",
                "tier": "secure",
                "user_id": "42",
                "content_type": "text/html; charset=utf-8",
                "expires_at": null,
                "manifest": manifest,
                "org": "acme"
            })),
            external_origins_allowed: Some(1),
            hidden_from_org_lookup: Mutex::new(false),
        },
        blobs: StubBlobs(blobs),
        auth: StubAuth {
            entries: Mutex::new(
                revoked
                    .into_iter()
                    .map(|jti| (jti, "1".to_string()))
                    .collect(),
            ),
            fail: auth_fail,
        },
        events: RecordingEvents::default(),
    };
    (env, secret)
}

#[tokio::test]
async fn regulated_mode_disables_external_origins_and_strips_csp() {
    let (regulated_env, secret) = fixture_env(true, HashSet::new(), false);
    assert!(regulated_mode_enabled(&regulated_env));
    assert!(audit_jsonl_enabled(&regulated_env));
    assert!(
        !external_origins_allowed(&regulated_env.db, &regulated_env, "acme")
            .await
            .unwrap()
    );

    let (normal_env, _) = fixture_env(false, HashSet::new(), false);
    assert!(!regulated_mode_enabled(&normal_env));
    assert!(
        external_origins_allowed(&normal_env.db, &normal_env, "acme")
            .await
            .unwrap()
    );

    let expires = (Utc::now() + Duration::minutes(10)).timestamp();
    let token = mint_viewer_token(&secret, TEST_ARTIFACT_ID, expires, "42", "m");
    let req = EngineRequest {
        method: HttpMethod::Get,
        url: format!(
            "https://acme--{TEST_ARTIFACT_ID}.artfct.test/p/{TEST_ARTIFACT_ID}/?token={token}"
        ),
        path: format!("/p/{TEST_ARTIFACT_ID}/"),
        query: Some(format!("token={token}")),
        headers: vec![(
            "host".to_string(),
            format!("acme--{TEST_ARTIFACT_ID}.artfct.test"),
        )],
        body: RequestBody::new(Vec::new()),
        peer_ip: Some("203.0.113.9".to_string()),
    };

    let reg_res = resolve_permanent_artifact(TEST_ARTIFACT_ID, None, None, &req, &regulated_env)
        .await
        .unwrap();
    assert_eq!(reg_res.status, 200);
    let reg_csp = response_header(&reg_res, "Content-Security-Policy").unwrap();
    assert!(
        !reg_csp.contains("cdn.example.com"),
        "regulated CSP leaked external origin: {reg_csp}"
    );
    assert!(
        !reg_csp.contains("https:") && !reg_csp.contains("'unsafe-eval'"),
        "regulated CSP allowed outbound https or unsafe-eval: {reg_csp}"
    );

    let norm_res = resolve_permanent_artifact(TEST_ARTIFACT_ID, None, None, &req, &normal_env)
        .await
        .unwrap();
    assert_eq!(norm_res.status, 200);
    let norm_csp = response_header(&norm_res, "Content-Security-Policy").unwrap();
    assert!(
        norm_csp.contains("cdn.example.com"),
        "normal CSP dropped external origin: {norm_csp}"
    );

    let lines = regulated_env.events.audit_lines.lock().unwrap();
    assert_eq!(lines.len(), 1);
    let parsed: Value = serde_json::from_str(&lines[0]).unwrap();
    assert_eq!(parsed["event"], "artifact.viewed");
    assert_eq!(parsed["actor"], "42");
    assert_eq!(parsed["org_id"], "acme");
    assert_eq!(parsed["artifact_id"], TEST_ARTIFACT_ID);
    assert_eq!(parsed["ip"], "203.0.113.9");
    assert!(parsed["timestamp"]
        .as_str()
        .is_some_and(|s| s.ends_with('Z')));
    assert!(normal_env.events.audit_lines.lock().unwrap().is_empty());

    let stripped = PermanentManifest {
        entrypoint: "index.html".to_string(),
        files: Vec::new(),
        external_origins: Vec::new(),
        unsafe_eval: false,
        db: None,
    };
    assert_eq!(
        isolated_content_security_policy_framed_by(&stripped, None),
        "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none';"
    );
}

#[tokio::test]
async fn user_revocation_and_denylist_errors_fail_closed_on_artifact_view() {
    let mut revoked = HashSet::new();
    revoked.insert("user:42".to_string());
    let (revoked_env, secret) = fixture_env(false, revoked, false);
    let (error_env, _) = fixture_env(false, HashSet::new(), true);

    let expires = (Utc::now() + Duration::minutes(10)).timestamp();
    let token = mint_viewer_token(&secret, TEST_ARTIFACT_ID, expires, "42", "m");
    let req = EngineRequest {
        method: HttpMethod::Get,
        url: format!(
            "https://acme--{TEST_ARTIFACT_ID}.artfct.test/p/{TEST_ARTIFACT_ID}/v:2/?token={token}"
        ),
        path: format!("/p/{TEST_ARTIFACT_ID}/v:2/"),
        query: Some(format!("token={token}")),
        headers: vec![(
            "host".to_string(),
            format!("acme--{TEST_ARTIFACT_ID}.artfct.test"),
        )],
        body: RequestBody::new(Vec::new()),
        peer_ip: Some("198.51.100.4".to_string()),
    };

    let res_revoked =
        resolve_permanent_artifact(TEST_ARTIFACT_ID, None, Some(2), &req, &revoked_env)
            .await
            .unwrap();
    assert_eq!(res_revoked.status, 403);

    let res_error = resolve_permanent_artifact(TEST_ARTIFACT_ID, None, Some(2), &req, &error_env)
        .await
        .unwrap();
    assert_eq!(res_error.status, 403);

    let (reg_env, _) = fixture_env(true, HashSet::new(), false);
    let res_ok = resolve_permanent_artifact(TEST_ARTIFACT_ID, None, Some(2), &req, &reg_env)
        .await
        .unwrap();
    assert_eq!(res_ok.status, 200);
    {
        let lines = reg_env.events.audit_lines.lock().unwrap();
        assert_eq!(lines.len(), 1);
        let parsed: Value = serde_json::from_str(&lines[0]).unwrap();
        assert_eq!(parsed["event"], "artifact.viewed");
        assert_eq!(parsed["version"], 2);
        assert_eq!(parsed["ip"], "198.51.100.4");
        let signed = reg_env.events.signed_events.lock().unwrap();
        assert_eq!(signed.len(), 1);
        let signed_body: Value = serde_json::from_str(&signed[0].body).unwrap();
        assert_eq!(signed_body["type"], "artifact.viewed");
        assert_eq!(signed_body["data"]["version"], 2);
        assert_eq!(signed_body["data"]["ip"], "198.51.100.4");
        assert_eq!(signed_body["data"]["audit_only"], true);
    }

    let current = resolve_permanent_artifact(TEST_ARTIFACT_ID, None, None, &req, &reg_env)
        .await
        .unwrap();
    assert_eq!(current.status, 200);
    let signed = reg_env.events.signed_events.lock().unwrap();
    let opened: Value = serde_json::from_str(&signed[1].body).unwrap();
    assert!(opened["data"]["audit_only"].is_null());
}

#[test]
fn emit_hipaa_audit_respects_audit_flag() {
    let (env, _) = fixture_env(true, HashSet::new(), false);
    emit_hipaa_audit(
        &env,
        &HipaaAuditRecord {
            event: "artifact_db.read",
            actor: "42",
            org_id: "acme",
            artifact_id: TEST_ARTIFACT_ID,
            ip: "127.0.0.1",
            timestamp: "2026-12-24T01:00:00Z",
            action: Some("GET"),
            collection: Some("cards"),
            doc_id: Some("c1"),
            version: None,
        },
    );
    let lines = env.events.audit_lines.lock().unwrap();
    assert_eq!(lines.len(), 1);
    let parsed: Value = serde_json::from_str(&lines[0]).unwrap();
    assert_eq!(parsed["event"], "artifact_db.read");
    assert_eq!(parsed["doc_id"], "c1");
}

const ORG_HOST: &str = "acme--demoartifact1.artfct.test";

/// An artifact made public before Regulated Mode was turned on.
fn public_artifact_env(regulated: bool) -> (TestEnv, String) {
    let (mut env, secret) = fixture_env(regulated, HashSet::new(), false);
    env.vars
        .insert("ARTFCT_ARTIFACT_DB_ENABLED".into(), "true".into());
    env.vars
        .insert("ARTFCT_REVOCATION_WRITE_SECRET".into(), "rev-secret".into());
    env.db.artifact_row = Some(json!({
        "id": TEST_ARTIFACT_ID,
        "row_id": "row-1",
        "org_id": "acme",
        "org": "acme",
        "content_hash": "h1",
        "entrypoint": "index.html",
        "tier": "public",
        "stored_tier": "public",
        "edit_access": "edit",
        "user_id": "42",
        "title": "Forecast",
        "description": null,
        "current_version": 1,
        "version_count": 1,
        "updated_at": "2026-12-01T00:00:00Z",
        "content_type": "text/html; charset=utf-8",
        "expires_at": null,
        "manifest": json!({
            "entrypoint": "index.html",
            "files": [{
                "path": "index.html",
                "content_type": "text/html; charset=utf-8",
                "size_bytes": 11,
                "sha256": "h1"
            }],
            "external_origins": [],
            "db": {"collections": {"cards": {}}}
        })
        .to_string()
    }));
    (env, secret)
}

fn request(
    method: HttpMethod,
    host: &str,
    target: &str,
    headers: &[(&str, &str)],
) -> EngineRequest {
    let (path, query) = match target.split_once('?') {
        Some((path, query)) => (path, Some(query.to_string())),
        None => (target, None),
    };
    let mut all = vec![
        ("host".to_string(), host.to_string()),
        ("X-Artfct-Db".to_string(), "1".to_string()),
    ];
    all.extend(headers.iter().map(|(k, v)| (k.to_string(), v.to_string())));
    EngineRequest {
        method,
        url: format!("https://{host}{target}"),
        path: path.to_string(),
        query,
        headers: all,
        body: RequestBody::new(Vec::new()),
        peer_ip: Some("203.0.113.9".to_string()),
    }
}

async fn status(env: &TestEnv, host: &str, target: &str, headers: &[(&str, &str)]) -> u16 {
    crate::handle_request(request(HttpMethod::Get, host, target, headers), env)
        .await
        .status
}

#[tokio::test]
async fn an_artifact_made_public_before_regulated_mode_needs_a_team_credential() {
    let view = format!("/p/{TEST_ARTIFACT_ID}/");
    let metadata = format!("/v1/public/artifacts/{TEST_ARTIFACT_ID}");
    let rows = "/__artfct/db/cards";

    let (open, secret) = public_artifact_env(false);
    let (regulated, _) = public_artifact_env(true);
    let expires = (Utc::now() + Duration::minutes(4)).timestamp();
    let anonymous_rows = format!(
        "Bearer {}",
        mint_db_token(
            &secret,
            TEST_ARTIFACT_ID,
            Utc::now() + Duration::minutes(4),
            "anon",
            DbRole::Reader
        )
        .unwrap()
    );
    let db_headers = [("Authorization", anonymous_rows.as_str())];

    assert_eq!(status(&open, ORG_HOST, &view, &[]).await, 200);
    assert_eq!(status(&open, "artfct.test", &view, &[]).await, 200);
    assert_eq!(status(&open, "artfct.test", &metadata, &[]).await, 200);
    assert_eq!(status(&open, ORG_HOST, rows, &db_headers).await, 200);
    assert_eq!(
        status(&open, ORG_HOST, "/__artfct/db/session", &[]).await,
        200
    );

    assert_eq!(status(&regulated, ORG_HOST, &view, &[]).await, 403);
    assert_eq!(status(&regulated, "artfct.test", &view, &[]).await, 404);
    assert_eq!(status(&regulated, "artfct.test", &metadata, &[]).await, 404);
    assert_eq!(status(&regulated, ORG_HOST, rows, &db_headers).await, 403);
    assert_eq!(
        status(&regulated, ORG_HOST, "/__artfct/db/session", &[]).await,
        403
    );

    let member = mint_viewer_token(&secret, TEST_ARTIFACT_ID, expires, "7", "m");
    let signed = format!("{view}?token={member}");
    assert_eq!(status(&regulated, ORG_HOST, &signed, &[]).await, 200);
}

#[tokio::test]
async fn regulated_mode_refuses_another_teams_edits_to_a_public_artifact() {
    let outsider = Viewer {
        user_id: "99",
        role: "member",
        scope: None,
    };
    let (open, _) = public_artifact_env(false);
    let (regulated, _) = public_artifact_env(true);
    // The stub answers the own-org lookup too, so hide the row from it.
    let target = |env| version_target(env, "other-org", TEST_ARTIFACT_ID, &outsider);
    for env in [&open, &regulated] {
        *env.db.hidden_from_org_lookup.lock().unwrap() = true;
    }
    let (row, same_org) = target(&open).await.unwrap().unwrap();
    assert_eq!((row.tier.as_str(), same_org), ("public", false));
    assert!(target(&regulated).await.unwrap().is_none());
}

#[tokio::test]
async fn refused_public_write_cannot_disclose_metadata_after_a_visibility_change() {
    use crate::version_routes::public_overwrite_commit_refusal;

    let (mut env, _) = public_artifact_env(false);
    let former_editor = Viewer {
        user_id: "99",
        role: "member",
        scope: None,
    };
    let owner = Viewer {
        user_id: "42",
        role: "member",
        scope: None,
    };
    let row = env.db.artifact_row.as_mut().unwrap();
    // The formerly public editable page has already been made private when
    // the transaction-conflict response reads it again.
    row["tier"] = json!("private");
    row["stored_tier"] = json!("private");
    row["title"] = json!("Private after refusal");
    *env.db.hidden_from_org_lookup.lock().unwrap() = true;
    let outsider = public_overwrite_commit_refusal(
        &env,
        "other-org",
        TEST_ARTIFACT_ID,
        "row-1",
        &former_editor,
        None,
        None,
    )
    .await
    .unwrap();
    assert_eq!(outsider.status, 404);
    assert!(!String::from_utf8_lossy(&outsider.body).contains("Private after refusal"));

    *env.db.hidden_from_org_lookup.lock().unwrap() = false;
    let teammate = public_overwrite_commit_refusal(
        &env,
        "acme",
        TEST_ARTIFACT_ID,
        "row-1",
        &former_editor,
        None,
        None,
    )
    .await
    .unwrap();
    assert_eq!(teammate.status, 404);
    assert!(!String::from_utf8_lossy(&teammate.body).contains("Private after refusal"));

    // Even the owner gets the generic non-retryable confirmation conflict
    // when the failed guard's public state no longer matches the live row.
    let visible = public_overwrite_commit_refusal(
        &env,
        "acme",
        TEST_ARTIFACT_ID,
        "row-1",
        &owner,
        None,
        None,
    )
    .await
    .unwrap();
    assert_eq!(visible.status, 409);
    let body: Value = serde_json::from_slice(&visible.body).unwrap();
    assert_eq!(
        body["error"]["details"]["reason"],
        "public_overwrite_requires_confirmation"
    );
    assert!(body["error"]["details"].get("live_title").is_none());
    assert!(body["error"]["details"].get("live_sharing").is_none());
}

#[tokio::test]
async fn a_regulated_artifact_keeps_its_stored_tier_for_write_guards() {
    let (regulated, _) = public_artifact_env(true);
    let row = live_artifact(&regulated, "acme", TEST_ARTIFACT_ID)
        .await
        .unwrap()
        .unwrap();
    assert_eq!(row.tier, "secure");
    assert_eq!(row.stored_tier, "public");
}

#[tokio::test]
async fn hosted_artfct_records_no_database_reads_versioned_views_or_addresses() {
    for audited in [false, true] {
        let (mut env, secret) = public_artifact_env(false);
        if audited {
            env.vars
                .insert("ARTFCT_AUDIT_JSONL_STDOUT".into(), "true".into());
        }
        let token = format!(
            "Bearer {}",
            mint_db_token(
                &secret,
                TEST_ARTIFACT_ID,
                Utc::now() + Duration::minutes(4),
                "42",
                DbRole::Writer
            )
            .unwrap()
        );
        let db_headers = [("Authorization", token.as_str())];
        let view = format!("/p/{TEST_ARTIFACT_ID}/");
        assert_eq!(
            status(&env, ORG_HOST, "/__artfct/db/cards", &db_headers).await,
            200
        );
        assert_eq!(
            status(&env, ORG_HOST, &format!("{view}v:1/"), &[]).await,
            200
        );
        assert_eq!(status(&env, ORG_HOST, &view, &[]).await, 200);

        let sent: Vec<Value> = env
            .events
            .signed_events
            .lock()
            .unwrap()
            .iter()
            .map(|event| serde_json::from_str(&event.body).unwrap())
            .collect();
        let types: Vec<&str> = sent.iter().filter_map(|e| e["type"].as_str()).collect();
        let addressed = sent.iter().any(|e| e["data"].get("ip").is_some());
        if audited {
            assert_eq!(
                types,
                ["artifact_db.read", "artifact.viewed", "artifact.viewed"]
            );
            assert!(addressed);
        } else {
            assert_eq!(types, ["artifact.viewed"]);
            assert!(!addressed);
        }
    }
}

#[tokio::test]
async fn a_credential_that_reads_an_artifacts_content_is_audited() {
    for (target, action) in [
        (
            format!("/v1/artifacts/{TEST_ARTIFACT_ID}/source"),
            "GET_SOURCE",
        ),
        (
            format!("/v1/orgs/acme/artifacts/{TEST_ARTIFACT_ID}/content"),
            "GET_CONTENT",
        ),
    ] {
        for regulated in [false, true] {
            let (mut env, _) = public_artifact_env(regulated);
            env.vars
                .insert("ARTFCT_ORG_TOKEN".into(), "agent-token".into());
            env.vars.insert("ARTFCT_ORG_SLUG".into(), "acme".into());
            let row = env.db.artifact_row.as_mut().unwrap();
            row["version"] = json!(1);
            row["created_at"] = json!("2026-12-01T00:00:00Z");
            row["provenance"] = json!("{}");

            let refused = [("Authorization", "Bearer wrong-token")];
            assert_eq!(status(&env, "artfct.test", &target, &refused).await, 401);
            assert!(env.events.audit_lines.lock().unwrap().is_empty());

            let agent = [("Authorization", "Bearer agent-token")];
            assert_eq!(status(&env, "artfct.test", &target, &agent).await, 200);

            let lines = env.events.audit_lines.lock().unwrap();
            let sent = env.events.signed_events.lock().unwrap();
            if !regulated {
                assert!(lines.is_empty() && sent.is_empty());
                continue;
            }
            assert_eq!((lines.len(), sent.len()), (1, 1));
            let line: Value = serde_json::from_str(&lines[0]).unwrap();
            assert_eq!(line["event"], "artifact.viewed");
            assert_eq!(line["action"], action);
            assert_eq!(line["ip"], "203.0.113.9");
            let exported: Value = serde_json::from_str(&sent[0].body).unwrap();
            assert_eq!(exported["type"], "artifact.viewed");
            assert_eq!(exported["data"]["audit_only"], true);
            assert_eq!(exported["data"]["viewer_user_id"], line["actor"]);
            assert_eq!(exported["data"]["ip"], "203.0.113.9");
        }
    }
}

#[tokio::test]
async fn removing_a_user_ends_what_they_held_and_not_what_they_get_when_added_back() {
    const LINK_TTL: i64 = 900;
    let (env, secret) = fixture_env(true, HashSet::new(), false);
    let mut env = env;
    env.vars
        .insert("ARTFCT_REVOCATION_WRITE_SECRET".into(), "rev-secret".into());
    env.vars
        .insert("ARTFCT_ARTIFACT_DB_ENABLED".into(), "true".into());
    env.db.artifact_row = public_artifact_env(true).0.db.artifact_row;
    let removed_at = Utc::now().timestamp();
    let link_issued = |at: i64| {
        let token = mint_viewer_token(&secret, TEST_ARTIFACT_ID, at + LINK_TTL, "42", "m");
        format!("/p/{TEST_ARTIFACT_ID}/?token={token}")
    };
    let rows_issued = |at: i64| {
        let expires = chrono::DateTime::from_timestamp(at + DB_TOKEN_TTL_SECS, 0).unwrap();
        let token = mint_db_token(&secret, TEST_ARTIFACT_ID, expires, "42", DbRole::Reader);
        format!("Bearer {}", token.unwrap())
    };
    let old_link = link_issued(removed_at - 60);
    let old_rows = rows_issued(removed_at - 60);
    assert_eq!(status(&env, ORG_HOST, &old_link, &[]).await, 200);

    let mut revoke = request(
        HttpMethod::Post,
        "artfct.test",
        "/v1/internal/revocations",
        &[("Authorization", "Bearer rev-secret")],
    );
    revoke.body = RequestBody::new(
        json!({
            "jti": "user:42",
            "expires_at_unix": removed_at + 3600,
            "revoked_at_unix": removed_at,
            "access_token_ttl_seconds": LINK_TTL
        })
        .to_string()
        .into_bytes(),
    );
    assert_eq!(crate::handle_request(revoke, &env).await.status, 200);

    // Added back a few seconds later. The tokens below are dated then.
    let (new_link, new_rows) = (link_issued(removed_at + 5), rows_issued(removed_at + 5));
    let rows = "/__artfct/db/cards";
    assert_eq!(status(&env, ORG_HOST, &old_link, &[]).await, 403);
    assert_eq!(status(&env, ORG_HOST, &new_link, &[]).await, 200);
    assert_eq!(
        status(&env, ORG_HOST, rows, &[("Authorization", &old_rows)]).await,
        403
    );
    assert_eq!(
        status(&env, ORG_HOST, rows, &[("Authorization", &new_rows)]).await,
        200
    );
    assert!(user_revoked(&env, "42", Some(removed_at - 60)).await);
    assert!(user_revoked(&env, "42", None).await);
    assert!(!user_revoked(&env, "42", Some(removed_at + 5)).await);
    assert!(!user_revoked(&env, "43", None).await);
}

/// RUB-718: only `?artfct_review=1` on an isolated entrypoint adds the review
/// script; the same request without it serves the published bytes.
#[tokio::test]
async fn the_review_script_is_served_into_the_page_only_when_asked() {
    let (mut env, secret) = fixture_env(false, HashSet::new(), false);
    env.vars.insert(
        "ARTFCT_APP_ORIGIN".to_string(),
        "https://app.artfct.test".to_string(),
    );
    let expires = (Utc::now() + Duration::minutes(10)).timestamp();
    let token = mint_viewer_token(&secret, TEST_ARTIFACT_ID, expires, "42", "m");
    let host = format!("acme--{TEST_ARTIFACT_ID}.artfct.test");
    let request = |query: String| EngineRequest {
        method: HttpMethod::Get,
        url: format!("https://{host}/p/{TEST_ARTIFACT_ID}/?{query}"),
        path: format!("/p/{TEST_ARTIFACT_ID}/"),
        query: Some(query),
        headers: vec![("host".to_string(), host.clone())],
        body: RequestBody::new(Vec::new()),
        peer_ip: Some("203.0.113.9".to_string()),
    };

    let normal = request(format!("token={token}"));
    let normal = resolve_permanent_artifact(TEST_ARTIFACT_ID, None, None, &normal, &env)
        .await
        .unwrap();
    assert_eq!(normal.body, b"<h1>ok</h1>");

    let review = request(format!("token={token}&artfct_review=1"));
    let review = resolve_permanent_artifact(TEST_ARTIFACT_ID, None, None, &review, &env)
        .await
        .unwrap();
    assert_eq!(
        review.body,
        b"<h1>ok</h1><script src=\"/__artfct/review.js\"></script>"
    );
    assert_eq!(
        response_header(&review, "Content-Security-Policy"),
        response_header(&normal, "Content-Security-Policy"),
    );
}
