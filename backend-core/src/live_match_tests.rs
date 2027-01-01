//! Publishing content that matches an artifact someone deletes at the same time.

use std::sync::Mutex;

use serde_json::{json, Value};

use crate::artifact_routes::live_match_response;
use crate::runtime::{
    AuthStore, BlobObject, BlobStore, DbError, EngineEnv, EventSink, ExecuteResult, SqlDb,
    SqlDialect, SqlStatement,
};
use crate::sharing::Viewer;
use crate::store::DbBlobArtifactStore;

const FILE_HASH: &str = "h1";

/// Holds the id of the one live artifact. When `deletes_mid_publish` is set, it
/// goes away between the lookup that finds it and the check for its file.
struct Engine {
    live: Mutex<Option<&'static str>>,
    deletes_mid_publish: Mutex<bool>,
}

impl Engine {
    fn new(deletes_mid_publish: bool) -> Self {
        Self {
            live: Mutex::new(Some("first")),
            deletes_mid_publish: Mutex::new(deletes_mid_publish),
        }
    }

    async fn publish(&self) -> Option<Value> {
        let viewer = Viewer {
            user_id: "42",
            role: "member",
            scope: None,
        };
        live_match_response(
            &DbBlobArtifactStore::new(self, self),
            self,
            "acme",
            "bundle",
            &viewer,
            None,
        )
        .await
        .unwrap()
        .map(|response| serde_json::from_slice(&response.body).unwrap())
    }
}

#[async_trait::async_trait]
impl SqlDb for Engine {
    fn dialect(&self) -> SqlDialect {
        SqlDialect::Sqlite
    }

    async fn query_json(&self, stmt: SqlStatement) -> Result<Vec<Value>, DbError> {
        Ok(self.query_first_json(stmt).await?.into_iter().collect())
    }

    async fn query_first_json(&self, stmt: SqlStatement) -> Result<Option<Value>, DbError> {
        let mut live = self.live.lock().unwrap();
        if stmt.sql.contains("FROM blobs") {
            if std::mem::take(&mut *self.deletes_mid_publish.lock().unwrap()) {
                *live = None;
            }
            return Ok(live
                .is_some()
                .then(|| json!({ "content_hash": FILE_HASH, "size_bytes": 11 })));
        }
        assert!(stmt.sql.contains("FROM artifacts"), "{}", stmt.sql);
        Ok(live.map(|id| {
            json!({
                "id": id,
                "manifest": json!({
                    "entrypoint": "index.html",
                    "external_origins": [],
                    "unsafe_eval": false,
                    "files": [{
                        "path": "index.html",
                        "content_type": "text/html; charset=utf-8",
                        "size_bytes": 11,
                        "sha256": FILE_HASH
                    }]
                })
                .to_string(),
                "tier": "secure",
                "edit_access": "owner",
                "current_version": 1
            })
        }))
    }

    async fn execute(&self, stmt: SqlStatement) -> Result<ExecuteResult, DbError> {
        panic!("matching must not write: {}", stmt.sql);
    }

    async fn batch(&self, _stmts: Vec<SqlStatement>) -> Result<Vec<ExecuteResult>, DbError> {
        panic!("matching must not write");
    }

    async fn sleep_ms(&self, _ms: u64) {}
}

#[async_trait::async_trait]
impl BlobStore for Engine {
    async fn head(&self, _key: &str) -> Result<bool, String> {
        Ok(self.live.lock().unwrap().is_some())
    }

    async fn get(&self, _key: &str) -> Result<Option<BlobObject>, String> {
        unimplemented!()
    }

    async fn put(&self, _: &str, _: Vec<u8>, _: Option<&str>) -> Result<(), String> {
        unimplemented!()
    }

    async fn delete(&self, _key: &str) -> Result<(), String> {
        unimplemented!()
    }
}

#[async_trait::async_trait]
impl AuthStore for Engine {
    async fn get_jwks(&self) -> Result<Option<String>, String> {
        unimplemented!()
    }

    async fn put_jwks(&self, _raw: &str) -> Result<(), String> {
        unimplemented!()
    }

    async fn revocation(&self, _jti: &str) -> Result<Option<String>, String> {
        unimplemented!()
    }

    async fn revoke_jti(&self, _: &str, _: &str, _: u64) -> Result<(), String> {
        unimplemented!()
    }

    async fn check_and_increment_rate_limit(
        &self,
        _: &str,
        _: u32,
        _: u64,
    ) -> Result<bool, String> {
        unimplemented!()
    }
}

impl EventSink for Engine {
    fn emit(&self, _url: String, _secret: String, _event: crate::events::SignedEvent) {}

    fn emit_audit_jsonl(&self, _line: &str) {}
}

impl EngineEnv for Engine {
    type Db = Self;
    type Blobs = Self;
    type Auth = Self;
    type Events = Self;

    fn var(&self, _key: &str) -> Option<String> {
        None
    }

    fn db(&self) -> &Self {
        self
    }

    fn blobs(&self) -> &Self {
        self
    }

    fn auth(&self) -> &Self {
        self
    }

    fn events(&self) -> &Self {
        self
    }
}

#[tokio::test]
async fn matching_a_live_artifact_returns_it_with_nothing_to_upload() {
    let body = Engine::new(false).publish().await.unwrap();
    assert_eq!(body["id"], "first");
    assert_eq!(body["missing_files"], json!([]));
}

#[tokio::test]
async fn matching_an_artifact_deleted_mid_publish_returns_no_match() {
    assert_eq!(Engine::new(true).publish().await, None);
}
