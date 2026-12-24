use std::collections::{HashMap, HashSet};
use std::sync::Mutex;

use chrono::{Duration, Utc};
use serde_json::{json, Value};

use crate::artifact_origin::isolated_content_security_policy_framed_by;
use crate::artifact_routes::{external_origins_allowed, resolve_permanent_artifact};
use crate::events::{
    audit_jsonl_enabled, emit_hipaa_audit, regulated_mode_enabled, HipaaAuditRecord, SignedEvent,
};
use crate::runtime::{
    AuthStore, BlobObject, BlobStore, DbError, EngineEnv, EngineRequest, EngineResponse, EventSink,
    ExecuteResult, HttpMethod, RequestBody, SqlDb, SqlDialect, SqlStatement,
};
use crate::store::hmac_sha256;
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
        if stmt.sql.contains("FROM artifacts a") {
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

struct StubAuth {
    revoked: HashSet<String>,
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

    async fn is_jti_revoked(&self, jti: &str) -> Result<bool, String> {
        if self.fail {
            return Err("denylist unavailable".to_string());
        }
        Ok(self.revoked.contains(jti))
    }

    async fn revoke_jti(&self, _jti: &str, _ttl_seconds: u64) -> Result<(), String> {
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
        },
        blobs: StubBlobs(blobs),
        auth: StubAuth {
            revoked,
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

    // Shared-origin /p/{id} MUST also emit strict zero-egress CSP in Regulated Mode.
    let shared_req = EngineRequest {
        method: HttpMethod::Get,
        url: format!("https://artfct.test/p/{TEST_ARTIFACT_ID}/"),
        path: format!("/p/{TEST_ARTIFACT_ID}/"),
        query: None,
        headers: vec![("host".to_string(), "artfct.test".to_string())],
        body: RequestBody::new(Vec::new()),
        peer_ip: Some("203.0.113.9".to_string()),
    };
    let mut public_reg_env = fixture_env(true, HashSet::new(), false).0;
    public_reg_env.db.artifact_row = Some(json!({
        "content_hash": "h1",
        "entrypoint": "index.html",
        "tier": "public",
        "user_id": "42",
        "content_type": "text/html; charset=utf-8",
        "expires_at": null,
        "manifest": public_reg_env.db.artifact_row.as_ref().unwrap()["manifest"],
        "org": "acme"
    }));
    let shared_res =
        resolve_permanent_artifact(TEST_ARTIFACT_ID, None, None, &shared_req, &public_reg_env)
            .await
            .unwrap();
    assert_eq!(shared_res.status, 200);
    let shared_csp = response_header(&shared_res, "Content-Security-Policy").unwrap();
    assert!(
        !shared_csp.contains("https:") && !shared_csp.contains("'unsafe-eval'"),
        "shared-origin regulated CSP bypassed zero-egress: {shared_csp}"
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
