//! Phase 1B (RFC D2): Named, idempotent `handoff_*` routes for collections
//! declared with `protected_handoffs: true`, plus atomic `handoff_fence`
//! verification and `result_version` updates for `deploy_artifact` and
//! `edit_artifact`.

use super::*;
use serde_json::json;

use crate::artifact_db::{db_role, declared_db, valid_doc_id, DbManifest};
use crate::artifact_db_routes::{db_enabled_for_org, db_rollout};
use crate::artifact_origin::TokenViewer;
use crate::auth::{require_actor_id, require_org_scope, user_revoked};
use crate::sharing::{honoured_tier, EditAccess, Sharing};

const HANDOFF_COLLECTION: &str = "handoffs";
const MIN_LEASE_SECONDS: u64 = 10;
const MAX_LEASE_SECONDS: u64 = 86_400;

const BOARD_ARTIFACT_SQL_SQLITE: &str = "SELECT a.id AS id, a.tier AS tier, a.user_id AS user_id, a.edit_access AS edit_access, a.manifest AS manifest, o.slug AS org FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > ?) ORDER BY a.row_id LIMIT 1";
const BOARD_ARTIFACT_SQL_PG: &str = "SELECT a.id AS id, a.tier AS tier, a.user_id AS user_id, a.edit_access AS edit_access, a.manifest AS manifest, o.slug AS org FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > ?) ORDER BY a.row_id LIMIT 1";

#[derive(Debug, Deserialize)]
struct BoardRow {
    id: String,
    tier: String,
    user_id: Option<String>,
    edit_access: Option<String>,
    manifest: String,
    org: String,
}

#[derive(Debug, Deserialize)]
struct HandoffDocRow {
    body: String,
    version: f64,
}

#[derive(Debug, Deserialize)]
struct IdempotencyRow {
    response_json: String,
}

#[derive(Debug, Deserialize)]
struct TargetVersionRow {
    current_version: i64,
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub(crate) struct HandoffFence {
    pub(crate) board_id: String,
    pub(crate) doc_id: String,
    pub(crate) claim_id: String,
    pub(crate) idempotency_key: String,
    #[serde(default)]
    pub(crate) identity: RequestIdentity,
}

pub(crate) struct PreparedFencedCommit {
    pub(crate) handoff_version: u64,
    pub(crate) statements: Vec<SqlStatement>,
}

pub(crate) enum FencePreparation {
    Cached(EngineResponse),
    Ready(PreparedFencedCommit),
    Refused(EngineResponse),
}

fn handoff_json(value: Value, status: u16) -> EngineResult<EngineResponse> {
    let mut response = EngineResponse::from_json(&value, status)?;
    response.set_header("X-Content-Type-Options", "nosniff");
    response.set_header("Cache-Control", "private, no-store");
    Ok(response)
}

fn handoff_error(code: &str, message: &str, status: u16) -> EngineResult<EngineResponse> {
    handoff_json(json!({"error": {"code": code, "message": message}}), status)
}

/// Transactional batch guard that aborts the entire `db.batch()` via a
/// `NOT NULL` constraint violation on `handoff_idempotency.response_json` if
/// the handoff row's `version` changed concurrently before commit.
pub(crate) fn handoff_fence_guard_statement(
    org_id: &str,
    board_id: &str,
    doc_id: &str,
    expected_handoff_version: u64,
    now: &str,
) -> SqlStatement {
    SqlStatement::new(
        "INSERT INTO handoff_idempotency (org_id, artifact_id, doc_id, actor_id, idempotency_key, response_json, created_at) SELECT ?, ?, ?, '__guard__', 'handoff-fence-guard', NULL, ? WHERE NOT EXISTS (SELECT 1 FROM artifact_docs WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ? AND version = ?)",
    )
    .bind_str(org_id)
    .bind_str(board_id)
    .bind_str(doc_id)
    .bind_str(now)
    .bind_str(org_id)
    .bind_str(board_id)
    .bind_str(HANDOFF_COLLECTION)
    .bind_str(doc_id)
    .bind_i64(expected_handoff_version as i64)
}

pub(crate) fn is_handoff_fence_guard_violation(message: &str) -> bool {
    (message.contains("NOT NULL constraint failed")
        && message.contains("handoff_idempotency.response_json"))
        || (message.contains("null value in column \"response_json\"")
            && message.contains("handoff_idempotency"))
}

pub(crate) fn claim_fenced_error_response() -> EngineResult<EngineResponse> {
    handoff_error(
        "claim_fenced",
        "Handoff claim changed concurrently before commit.",
        409,
    )
}

fn doc_response(
    doc_id: &str,
    data: &Value,
    version: u64,
    updated_at: &str,
    updated_by: &str,
) -> Value {
    json!({
        "id": doc_id,
        "collection": HANDOFF_COLLECTION,
        "data": data,
        "version": version,
        "updated_at": updated_at,
        "updated_by": updated_by,
    })
}

pub(crate) fn parse_handoff_path(path: &str) -> Option<(String, String)> {
    let rest = path.strip_prefix("/v1/artifacts/")?;
    let (board_id, op) = rest.split_once("/handoffs/")?;
    let id_ok = !board_id.is_empty()
        && board_id.len() <= 64
        && board_id.bytes().all(|b| b.is_ascii_alphanumeric());
    let op_ok = matches!(
        op,
        "open" | "claim" | "renew" | "release" | "complete" | "takeover"
    );
    (id_ok && op_ok).then(|| (board_id.to_string(), op.to_string()))
}

pub(crate) fn parse_handoff_fence(
    raw: Option<&Value>,
) -> std::result::Result<Option<HandoffFence>, &'static str> {
    let Some(value) = raw else {
        return Ok(None);
    };
    if value.is_null() {
        return Ok(None);
    }
    let fence: HandoffFence =
        serde_json::from_value(value.clone()).map_err(|_| "Invalid handoff_fence object.")?;
    if fence.board_id.is_empty()
        || fence.doc_id.is_empty()
        || !valid_doc_id(&fence.doc_id)
        || fence.claim_id.is_empty()
        || fence.idempotency_key.is_empty()
        || fence.idempotency_key.len() > 128
    {
        return Err(
            "handoff_fence requires non-empty board_id, doc_id, claim_id, and idempotency_key.",
        );
    }
    Ok(Some(fence))
}

async fn load_protected_board<E: EngineEnv>(
    env: &E,
    board_id: &str,
    credential: &OrgCredential,
    now: chrono::DateTime<Utc>,
) -> EngineResult<std::result::Result<(BoardRow, DbManifest), EngineResponse>> {
    let db = env.db();
    let sql = pick_sql(
        db.dialect(),
        BOARD_ARTIFACT_SQL_SQLITE,
        BOARD_ARTIFACT_SQL_PG,
    );
    let Some(mut board) = db
        .query_first::<BoardRow>(
            SqlStatement::new(sql)
                .bind_str(board_id)
                .bind_str(now.to_rfc3339()),
        )
        .await?
    else {
        return Ok(Err(handoff_error(
            "not_found",
            "Board artifact not found.",
            404,
        )?));
    };
    board.tier = honoured_tier(env, board.tier);
    if board.org != credential.org_id || !db_enabled_for_org(db, env, &board.org).await? {
        return Ok(Err(handoff_error(
            "not_found",
            "Board artifact not found.",
            404,
        )?));
    }
    let Some(declared) = declared_db(&board.manifest) else {
        return Ok(Err(handoff_error(
            "not_protected_handoffs",
            "That artifact does not declare a database.",
            422,
        )?));
    };
    let Some(col) = declared.collection(HANDOFF_COLLECTION) else {
        return Ok(Err(handoff_error(
            "not_protected_handoffs",
            "That artifact does not declare a `handoffs` collection.",
            422,
        )?));
    };
    if !col.protected_handoffs {
        return Ok(Err(handoff_error(
            "not_protected_handoffs",
            "That board's `handoffs` collection does not have `protected_handoffs: true`.",
            422,
        )?));
    }
    let viewer = crate::sharing::Viewer::from_credential(credential);
    let token_viewer = TokenViewer {
        viewer: Some(credential.user_id.clone()),
        sees_private: viewer.is_admin() || viewer.reads_private(),
    };
    let Some(role) = db_role(
        Some(&token_viewer),
        board.user_id.as_deref(),
        Sharing::from_tier(&board.tier),
        EditAccess::from_stored(board.edit_access.as_deref().unwrap_or("view")),
    ) else {
        return Ok(Err(handoff_error(
            "not_found",
            "Board artifact not found.",
            404,
        )?));
    };
    if !role.can_write() {
        return Ok(Err(handoff_error(
            "forbidden",
            "This caller cannot write to the handoffs board.",
            403,
        )?));
    }
    Ok(Ok((board, declared)))
}

#[derive(Debug, Clone, Default, Serialize, Deserialize, PartialEq)]
pub(crate) struct RequestIdentity {
    operation: String,
    fingerprint: String,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    compatible_fingerprints: Vec<String>,
}

impl RequestIdentity {
    pub(crate) fn new(operation: &str, target: &str, raw: &Value) -> EngineResult<Self> {
        use sha2::{Digest, Sha256};
        // MCP regenerates provenance when the same actor reconnects. It is
        // recorded on the version but does not change the requested mutation.
        let fingerprint = |raw: &Value| -> EngineResult<String> {
            let mutation = raw
                .as_object()
                .ok_or_else(|| EngineError::new("Expected a mutation object"))?
                .iter()
                .filter(|(field, _)| field.as_str() != "provenance")
                .collect::<std::collections::BTreeMap<_, _>>();
            let bytes = serde_json::to_vec(&(target, mutation))?;
            Ok(format!("{:x}", Sha256::digest(bytes)))
        };
        let primary = fingerprint(raw)?;
        let mut compatible_fingerprints = Vec::new();
        if matches!(operation, "deploy_artifact" | "edit_artifact") {
            // Older Laravel versions always sent the strict-write-guards
            // boolean, and existing handoff records hashed it. The Worker no
            // longer treats this transport flag as part of the mutation.
            // Accept only that field's three historical forms; all actual
            // mutation and confirmation parameters must still match.
            for flag in [None, Some(false), Some(true)] {
                let mut legacy = raw.clone();
                let object = legacy
                    .as_object_mut()
                    .ok_or_else(|| EngineError::new("Expected a mutation object"))?;
                if let Some(value) = flag {
                    object.insert("require_public_confirmation".to_string(), json!(value));
                } else {
                    object.remove("require_public_confirmation");
                }
                let alternative = fingerprint(&legacy)?;
                if alternative != primary {
                    compatible_fingerprints.push(alternative);
                }
            }
        }
        Ok(Self {
            operation: operation.into(),
            fingerprint: primary,
            compatible_fingerprints,
        })
    }

    fn encode(&self, response: &Value) -> EngineResult<String> {
        Ok(serde_json::to_string(&json!({
            "identity": {"operation": self.operation, "fingerprint": self.fingerprint},
            "response": response
        }))?)
    }

    fn replay(&self, stored: &str) -> EngineResult<EngineResponse> {
        let mut record: Value = serde_json::from_str(stored)?;
        let identity = record.get("identity");
        let stored_operation = identity
            .and_then(|value| value.get("operation"))
            .and_then(Value::as_str);
        let stored_fingerprint = identity
            .and_then(|value| value.get("fingerprint"))
            .and_then(Value::as_str);
        let same_mutation = stored_operation == Some(self.operation.as_str())
            && stored_fingerprint.is_some_and(|stored| {
                stored == self.fingerprint.as_str()
                    || self
                        .compatible_fingerprints
                        .iter()
                        .any(|candidate| candidate == stored)
            });
        if self.fingerprint.is_empty() || !same_mutation || record.get("response").is_none() {
            return handoff_error(
                "idempotency_conflict",
                "This key is already in use. Use a new key for a different request.",
                409,
            );
        }
        handoff_json(record["response"].take(), 200)
    }
}

struct MutationKey<'a> {
    key: &'a str,
    identity: RequestIdentity,
}

async fn check_write<E: EngineEnv>(
    env: &E,
    board: &BoardRow,
    actor: &str,
    body: &str,
    previous: Option<&str>,
    now: chrono::DateTime<Utc>,
) -> EngineResult<Option<EngineResponse>> {
    use crate::artifact_db::{bytes_added, exceeds_db_quota, BodyRefusal, MAX_BODY_BYTES};
    use crate::artifact_db_routes as db;
    if body.len() > MAX_BODY_BYTES {
        return db::body_refusal_response(BodyRefusal::TooLarge).map(Some);
    }
    let database = env.db();
    if crate::org_admin::load_org_limits(database, env, &board.org)
        .await?
        .read_only
    {
        return handoff_error("read_only", "This team's workspace is read-only.", 403).map(Some);
    }
    let viewer: String = actor.chars().take(64).collect();
    if !db::charge_write_rate(database, &board.id, &viewer, 1, now).await? {
        return db::rate_limited_response().map(Some);
    }
    let added = bytes_added(body.len() as u64, previous.map(|old| old.len() as u64));
    if previous.is_none() || added > 0 {
        let limits = db::load_db_limits(database, &board.org).await?;
        let (docs, bytes) = db::usage(database, &board.org, &board.id).await?;
        if exceeds_db_quota(&limits, docs, bytes, u64::from(previous.is_none()), added) {
            return db::quota_response().map(Some);
        }
    }
    Ok(None)
}

async fn lookup_idempotency<D: SqlDb>(
    db: &D,
    org_id: &str,
    board_id: &str,
    doc_id: &str,
    actor_id: &str,
    idempotency_key: &str,
    identity: &RequestIdentity,
) -> EngineResult<Option<EngineResponse>> {
    let row = db
        .query_first::<IdempotencyRow>(
            SqlStatement::new(
                "SELECT response_json FROM handoff_idempotency WHERE org_id = ? AND artifact_id = ? AND doc_id = ? AND actor_id = ? AND idempotency_key = ?",
            )
            .bind_str(org_id)
            .bind_str(board_id)
            .bind_str(doc_id)
            .bind_str(actor_id)
            .bind_str(idempotency_key),
        )
        .await?;
    row.map(|r| identity.replay(&r.response_json)).transpose()
}

async fn fetch_handoff_doc<D: SqlDb>(
    db: &D,
    org_id: &str,
    board_id: &str,
    doc_id: &str,
) -> EngineResult<Option<HandoffDocRow>> {
    db.query_first::<HandoffDocRow>(
        SqlStatement::new(
            "SELECT body, version FROM artifact_docs WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ?",
        )
        .bind_str(org_id)
        .bind_str(board_id)
        .bind_str(HANDOFF_COLLECTION)
        .bind_str(doc_id),
    )
    .await
    .map_err(Into::into)
}

async fn fetch_target_current_version<D: SqlDb>(
    db: &D,
    org_id: &str,
    target_artifact_id: &str,
) -> EngineResult<Option<u32>> {
    let row = db
        .query_first::<TargetVersionRow>(
            SqlStatement::new(
                "SELECT a.current_version AS current_version FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE o.slug = ? AND a.id = ? AND a.revoked_at IS NULL ORDER BY a.row_id LIMIT 1",
            )
            .bind_str(org_id)
            .bind_str(target_artifact_id),
        )
        .await?;
    Ok(row.map(|r| r.current_version.max(1) as u32))
}

fn parse_lease_until(value: Option<&Value>) -> Option<chrono::DateTime<Utc>> {
    value
        .and_then(Value::as_str)
        .and_then(|raw| chrono::DateTime::parse_from_rfc3339(raw).ok())
        .map(|dt| dt.with_timezone(&Utc))
}

fn validate_lease_seconds(raw: Option<u64>) -> std::result::Result<u64, &'static str> {
    let secs = raw.unwrap_or(300);
    if !(MIN_LEASE_SECONDS..=MAX_LEASE_SECONDS).contains(&secs) {
        return Err("lease_seconds must be between 10 and 86400.");
    }
    Ok(secs)
}

#[allow(
    clippy::too_many_arguments,
    reason = "explicit idempotency key columns"
)]
fn insert_idempotency_stmt(
    org_id: &str,
    board_id: &str,
    doc_id: &str,
    actor_id: &str,
    idempotency_key: &str,
    response_json: &str,
    created_at: &str,
) -> SqlStatement {
    SqlStatement::new(
        "INSERT INTO handoff_idempotency (org_id, artifact_id, doc_id, actor_id, idempotency_key, response_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
    )
    .bind_str(org_id)
    .bind_str(board_id)
    .bind_str(doc_id)
    .bind_str(actor_id)
    .bind_str(idempotency_key)
    .bind_str(response_json)
    .bind_str(created_at)
}

/// Fast-path idempotency check for fenced `deploy_artifact` / `edit_artifact`
/// retries. Called before `stale_base` checks so a retried fenced write whose
/// first attempt already promoted `base_version -> base_version + 1` returns
/// its cached response instead of `409 stale_base`. Always enforces `actor_id`
/// and board authorization before reading `handoff_idempotency`.
pub(crate) async fn check_fence_idempotency<E: EngineEnv>(
    env: &E,
    credential: &OrgCredential,
    fence: &HandoffFence,
) -> EngineResult<Option<EngineResponse>> {
    let actor_id = match require_actor_id(credential)? {
        Ok(id) => id,
        Err(refusal) => return Ok(Some(refusal)),
    };
    let (board, _declared) =
        match load_protected_board(env, &fence.board_id, credential, Utc::now()).await? {
            Ok(pair) => pair,
            Err(refusal) => return Ok(Some(refusal)),
        };
    if let Some(cached) = lookup_idempotency(
        env.db(),
        &board.org,
        &board.id,
        &fence.doc_id,
        actor_id,
        &fence.idempotency_key,
        &fence.identity,
    )
    .await?
    {
        return Ok(Some(cached));
    }
    Ok(None)
}

/// Validates a `handoff_fence` inside the caller's artifact write lock and
/// returns the SQL statements that atomically update `result_version`, bump the
/// handoff row's `version`, record `handoff_idempotency`, and emit
/// `artifact_db.mutated` in `event_outbox`.
#[allow(clippy::too_many_arguments, reason = "explicit fencing inputs")]
pub(crate) async fn prepare_fenced_commit<E: EngineEnv>(
    env: &E,
    credential: &OrgCredential,
    fence: &HandoffFence,
    target_artifact_id: &str,
    live_target_version: u32,
    new_target_version: u32,
    committing: bool,
    cached_response_builder: impl FnOnce(u64) -> Value,
    now: chrono::DateTime<Utc>,
) -> EngineResult<FencePreparation> {
    let actor_id = match require_actor_id(credential)? {
        Ok(id) => id,
        Err(refusal) => return Ok(FencePreparation::Refused(refusal)),
    };

    let (board, _declared) =
        match load_protected_board(env, &fence.board_id, credential, now).await? {
            Ok(pair) => pair,
            Err(refusal) => return Ok(FencePreparation::Refused(refusal)),
        };

    if let Some(cached) = lookup_idempotency(
        env.db(),
        &board.org,
        &board.id,
        &fence.doc_id,
        actor_id,
        &fence.idempotency_key,
        &fence.identity,
    )
    .await?
    {
        return Ok(if cached.status == 200 {
            FencePreparation::Cached(cached)
        } else {
            FencePreparation::Refused(cached)
        });
    }

    let Some(doc) = fetch_handoff_doc(env.db(), &board.org, &board.id, &fence.doc_id).await? else {
        return Ok(FencePreparation::Refused(handoff_error(
            "claim_fenced",
            "Referenced handoff row was not found.",
            409,
        )?));
    };

    let mut body: serde_json::Map<String, Value> = match serde_json::from_str::<Value>(&doc.body) {
        Ok(Value::Object(map)) => map,
        _ => {
            return Ok(FencePreparation::Refused(handoff_error(
                "claim_fenced",
                "Referenced handoff row is malformed.",
                409,
            )?));
        }
    };

    let state = body.get("state").and_then(Value::as_str).unwrap_or("");
    let claim_id = body.get("claim_id").and_then(Value::as_str).unwrap_or("");
    let claimed_by = body.get("claimed_by").and_then(Value::as_str).unwrap_or("");
    let row_target = body
        .get("target_artifact_id")
        .and_then(Value::as_str)
        .unwrap_or("");
    let lease_until = parse_lease_until(body.get("lease_until"));

    if state != "claimed"
        || claim_id != fence.claim_id
        || claimed_by != actor_id
        || row_target != target_artifact_id
        || lease_until.is_none_or(|until| until <= now)
    {
        return Ok(FencePreparation::Refused(handoff_error(
            "claim_fenced",
            "Handoff claim is expired, taken over, or does not match this actor and target artifact.",
            409,
        )?));
    }

    let expected_target_version = body
        .get("result_version")
        .and_then(Value::as_u64)
        .or_else(|| body.get("target_version").and_then(Value::as_u64))
        .unwrap_or(0) as u32;

    if live_target_version != expected_target_version {
        return Ok(FencePreparation::Refused(handoff_error(
            "claim_fenced",
            "Target artifact version moved outside this handoff claim.",
            409,
        )?));
    }

    body.insert("result_version".to_string(), json!(new_target_version));
    let new_body = serde_json::to_string(&body)?;
    // Pending uploads validate the claim twice. Charge only when the
    // promotion batch will actually include the handoff mutation.
    if committing {
        if let Some(error) =
            check_write(env, &board, actor_id, &new_body, Some(&doc.body), now).await?
        {
            return Ok(FencePreparation::Refused(error));
        }
    }
    let routing_key = body
        .get("routing_key")
        .and_then(Value::as_str)
        .map(str::to_string);
    let updated_at = now.to_rfc3339_opts(SecondsFormat::Millis, true);
    let current_handoff_version = doc.version as u64;
    let next_handoff_version = current_handoff_version + 1;

    let response_value = cached_response_builder(next_handoff_version);
    let response_json = fence.identity.encode(&response_value)?;

    let mutation = events::DbMutationEvent {
        action: "patch".to_string(),
        collection: HANDOFF_COLLECTION.to_string(),
        doc_id: fence.doc_id.clone(),
        version: next_handoff_version,
    };
    let (event_id, unsigned_body) = events::build_artifact_db_mutated_event(
        &board.org,
        &board.id,
        Some(actor_id),
        &[mutation],
        &updated_at,
    );

    let statements = vec![
        handoff_fence_guard_statement(
            &board.org,
            &board.id,
            &fence.doc_id,
            current_handoff_version,
            &updated_at,
        ),
        SqlStatement::new(
            "UPDATE artifact_docs SET body = ?, index_value = ?, version = version + 1, updated_at = ?, updated_by = ? WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ? AND version = ?",
        )
        .bind_str(&new_body)
        .bind_opt_str(routing_key.as_deref())
        .bind_str(&updated_at)
        .bind_str(actor_id)
        .bind_str(&board.org)
        .bind_str(&board.id)
        .bind_str(HANDOFF_COLLECTION)
        .bind_str(&fence.doc_id)
        .bind_i64(current_handoff_version as i64),
        insert_idempotency_stmt(
            &board.org,
            &board.id,
            &fence.doc_id,
            actor_id,
            &fence.idempotency_key,
            &response_json,
            &updated_at,
        ),
        events::insert_outbox_statement(
            &event_id,
            &board.org,
            "artifact_db.mutated",
            &unsigned_body,
            &updated_at,
        ),
    ];

    Ok(FencePreparation::Ready(PreparedFencedCommit {
        handoff_version: next_handoff_version,
        statements,
    }))
}

pub(crate) async fn handoff_route<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> Option<EngineResult<EngineResponse>> {
    let (board_id, op) = parse_handoff_path(&req.path)?;
    if db_rollout(env) == crate::artifact_db::DbRollout::Off {
        return Some(handoff_error("not_found", "Not found.", 404));
    }
    if req.method != HttpMethod::Post {
        return Some(handoff_error(
            "method_not_allowed",
            "Use POST for handoff operations.",
            405,
        ));
    }
    Some(handle_handoff(req, env, &board_id, &op).await)
}

async fn handle_handoff<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    board_id: &str,
    op: &str,
) -> EngineResult<EngineResponse> {
    let credential = match require_org_scope(req.header("Authorization"), env, "data:write").await?
    {
        Ok(cred) => cred,
        Err(refusal) => return Ok(refusal),
    };
    if user_revoked(env, &credential.user_id, credential.issued_at).await {
        return handoff_error("forbidden", "This user session has been revoked.", 403);
    }
    let actor_id = match require_actor_id(&credential)? {
        Ok(id) => id.to_string(),
        Err(refusal) => return Ok(refusal),
    };
    let now = Utc::now();
    let (board, _declared) = match load_protected_board(env, board_id, &credential, now).await? {
        Ok(pair) => pair,
        Err(refusal) => return Ok(refusal),
    };
    let bytes = match crate::artifact_db_routes::read_db_body(req).await? {
        Ok(bytes) => bytes,
        Err(error) => return crate::artifact_db_routes::body_refusal_response(error),
    };
    let raw: Value = match serde_json::from_slice(&bytes) {
        Ok(val) => val,
        Err(_) => return handoff_error("invalid_json", "Invalid JSON body.", 400),
    };

    let Some(doc_id) = raw.get("doc_id").and_then(Value::as_str) else {
        return handoff_error("invalid_request", "`doc_id` is required.", 422);
    };
    if !valid_doc_id(doc_id) {
        return handoff_error("invalid_request", "Invalid `doc_id`.", 422);
    }
    let Some(idempotency_key) = raw
        .get("idempotency_key")
        .and_then(Value::as_str)
        .filter(|k| !k.is_empty() && k.len() <= 128)
    else {
        return handoff_error(
            "invalid_request",
            "`idempotency_key` (1-128 chars) is required.",
            422,
        );
    };

    let identity = RequestIdentity::new(op, board_id, &raw)?;
    if let Some(cached) = lookup_idempotency(
        env.db(),
        &board.org,
        &board.id,
        doc_id,
        &actor_id,
        idempotency_key,
        &identity,
    )
    .await?
    {
        return Ok(cached);
    }

    let idempotency_key = &MutationKey {
        key: idempotency_key,
        identity,
    };
    let result = match op {
        "open" => op_open(env, &board, &actor_id, doc_id, idempotency_key, &raw, now).await,
        "claim" => op_claim(env, &board, &actor_id, doc_id, idempotency_key, &raw, now).await,
        "renew" => op_renew(env, &board, &actor_id, doc_id, idempotency_key, &raw, now).await,
        "release" => op_release(env, &board, &actor_id, doc_id, idempotency_key, &raw, now).await,
        "complete" => op_complete(env, &board, &actor_id, doc_id, idempotency_key, &raw, now).await,
        "takeover" => op_takeover(env, &board, &actor_id, doc_id, idempotency_key, &raw, now).await,
        _ => handoff_error("not_found", "Unknown handoff operation.", 404),
    }?;
    // An identical concurrent request may have won the document CAS.
    if result.status == 409 {
        if let Some(replay) = lookup_idempotency(
            env.db(),
            &board.org,
            &board.id,
            doc_id,
            &actor_id,
            idempotency_key.key,
            &idempotency_key.identity,
        )
        .await?
        {
            return Ok(replay);
        }
    }
    Ok(result)
}

async fn op_open<E: EngineEnv>(
    env: &E,
    board: &BoardRow,
    actor_id: &str,
    doc_id: &str,
    idempotency_key: &MutationKey<'_>,
    raw: &Value,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(kind) = raw
        .get("kind")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
    else {
        return handoff_error("invalid_request", "`kind` is required.", 422);
    };
    let Some(target_artifact_id) = raw
        .get("target_artifact_id")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
    else {
        return handoff_error("invalid_request", "`target_artifact_id` is required.", 422);
    };
    let Some(target_version) = raw
        .get("target_version")
        .and_then(Value::as_u64)
        .filter(|v| *v >= 1)
    else {
        return handoff_error("invalid_request", "`target_version` must be >= 1.", 422);
    };
    let Some(assignee) = raw
        .get("assignee")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
    else {
        return handoff_error("invalid_request", "`assignee` is required.", 422);
    };
    let Some(summary) = raw
        .get("summary")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
    else {
        return handoff_error("invalid_request", "`summary` is required.", 422);
    };

    if fetch_handoff_doc(env.db(), &board.org, &board.id, doc_id)
        .await?
        .is_some()
    {
        return handoff_error(
            "already_exists",
            "A handoff with that doc_id already exists.",
            409,
        );
    }

    let routing_key = format!("{assignee}:open");
    let data = json!({
        "routing_key": routing_key,
        "kind": kind,
        "state": "open",
        "target_artifact_id": target_artifact_id,
        "target_version": target_version,
        "result_version": Value::Null,
        "assignee": assignee,
        "requested_by": actor_id,
        "claimed_by": Value::Null,
        "claim_id": Value::Null,
        "lease_until": Value::Null,
        "summary": summary,
    });
    let encoded = serde_json::to_string(&data)?;
    if let Some(error) = check_write(env, board, actor_id, &encoded, None, now).await? {
        return Ok(error);
    }
    let updated_at = now.to_rfc3339_opts(SecondsFormat::Millis, true);
    let response_value = doc_response(doc_id, &data, 1, &updated_at, actor_id);
    let response_json = idempotency_key.identity.encode(&response_value)?;

    let mutation = events::DbMutationEvent {
        action: "put".to_string(),
        collection: HANDOFF_COLLECTION.to_string(),
        doc_id: doc_id.to_string(),
        version: 1,
    };
    let (event_id, unsigned_body) = events::build_artifact_db_mutated_event(
        &board.org,
        &board.id,
        Some(actor_id),
        &[mutation],
        &updated_at,
    );

    if env.db().dialect() == SqlDialect::Postgres {
        #[derive(Deserialize)]
        struct VRow {
            #[allow(dead_code)]
            version: f64,
        }
        let inserted = env
            .db()
            .query_first::<VRow>(
                SqlStatement::new(
                    "WITH inserted AS (INSERT INTO artifact_docs (org_id, artifact_id, collection, doc_id, body, index_value, version, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?) ON CONFLICT(org_id, artifact_id, collection, doc_id) DO NOTHING RETURNING version), idem AS (INSERT INTO handoff_idempotency (org_id, artifact_id, doc_id, actor_id, idempotency_key, response_json, created_at) SELECT ?, ?, ?, ?, ?, ?, ? FROM inserted), outbox AS (INSERT INTO event_outbox (event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at) SELECT ?, ?, 'artifact_db.mutated', ?, ?, 0, ? FROM inserted) SELECT version FROM inserted",
                )
                .bind_str(&board.org)
                .bind_str(&board.id)
                .bind_str(HANDOFF_COLLECTION)
                .bind_str(doc_id)
                .bind_str(&encoded)
                .bind_str(&routing_key)
                .bind_str(&updated_at)
                .bind_str(actor_id)
                .bind_str(&board.org)
                .bind_str(&board.id)
                .bind_str(doc_id)
                .bind_str(actor_id)
                .bind_str(idempotency_key.key)
                .bind_str(&response_json)
                .bind_str(&updated_at)
                .bind_str(&event_id)
                .bind_str(&board.org)
                .bind_str(&unsigned_body)
                .bind_str(&updated_at)
                .bind_str(&updated_at),
            )
            .await?;
        if inserted.is_none() {
            return handoff_error(
                "already_exists",
                "A handoff with that doc_id already exists.",
                409,
            );
        }
    } else {
        let results = env
            .db()
            .batch(vec![
                SqlStatement::new(
                    "INSERT INTO artifact_docs (org_id, artifact_id, collection, doc_id, body, index_value, version, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?) ON CONFLICT(org_id, artifact_id, collection, doc_id) DO NOTHING",
                )
                .bind_str(&board.org)
                .bind_str(&board.id)
                .bind_str(HANDOFF_COLLECTION)
                .bind_str(doc_id)
                .bind_str(&encoded)
                .bind_str(&routing_key)
                .bind_str(&updated_at)
                .bind_str(actor_id),
                SqlStatement::new(
                    "INSERT INTO handoff_idempotency (org_id, artifact_id, doc_id, actor_id, idempotency_key, response_json, created_at) SELECT ?, ?, ?, ?, ?, ?, ? WHERE changes() > 0",
                )
                .bind_str(&board.org)
                .bind_str(&board.id)
                .bind_str(doc_id)
                .bind_str(actor_id)
                .bind_str(idempotency_key.key)
                .bind_str(&response_json)
                .bind_str(&updated_at),
                events::insert_outbox_if_changed_sqlite_statement(
                    &event_id,
                    &board.org,
                    "artifact_db.mutated",
                    &unsigned_body,
                    &updated_at,
                ),
            ])
            .await?;

        if results.first().is_none_or(|r| r.rows_affected == 0) {
            return handoff_error(
                "already_exists",
                "A handoff with that doc_id already exists.",
                409,
            );
        }
    }
    env.events().wake_outbox();
    handoff_json(response_value, 200)
}

#[allow(
    clippy::too_many_arguments,
    reason = "explicit handoff mutation inputs"
)]
async fn commit_handoff_update<E: EngineEnv>(
    env: &E,
    board: &BoardRow,
    actor_id: &str,
    doc_id: &str,
    idempotency_key: &MutationKey<'_>,
    previous: &str,
    expected_version: u64,
    data: &Value,
    routing_key: &str,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let next_version = expected_version + 1;
    let encoded = serde_json::to_string(data)?;
    if let Some(error) = check_write(env, board, actor_id, &encoded, Some(previous), now).await? {
        return Ok(error);
    }
    let updated_at = now.to_rfc3339_opts(SecondsFormat::Millis, true);
    let response_value = doc_response(doc_id, data, next_version, &updated_at, actor_id);
    let response_json = idempotency_key.identity.encode(&response_value)?;

    let mutation = events::DbMutationEvent {
        action: "patch".to_string(),
        collection: HANDOFF_COLLECTION.to_string(),
        doc_id: doc_id.to_string(),
        version: next_version,
    };
    let (event_id, unsigned_body) = events::build_artifact_db_mutated_event(
        &board.org,
        &board.id,
        Some(actor_id),
        &[mutation],
        &updated_at,
    );

    if env.db().dialect() == SqlDialect::Postgres {
        #[derive(Deserialize)]
        struct VRow {
            #[allow(dead_code)]
            version: f64,
        }
        let updated = env
            .db()
            .query_first::<VRow>(
                SqlStatement::new(
                    "WITH mutated AS (UPDATE artifact_docs SET body = ?, index_value = ?, version = version + 1, updated_at = ?, updated_by = ? WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ? AND version = ? RETURNING version), idem AS (INSERT INTO handoff_idempotency (org_id, artifact_id, doc_id, actor_id, idempotency_key, response_json, created_at) SELECT ?, ?, ?, ?, ?, ?, ? FROM mutated), outbox AS (INSERT INTO event_outbox (event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at) SELECT ?, ?, 'artifact_db.mutated', ?, ?, 0, ? FROM mutated) SELECT version FROM mutated",
                )
                .bind_str(&encoded)
                .bind_str(routing_key)
                .bind_str(&updated_at)
                .bind_str(actor_id)
                .bind_str(&board.org)
                .bind_str(&board.id)
                .bind_str(HANDOFF_COLLECTION)
                .bind_str(doc_id)
                .bind_i64(expected_version as i64)
                .bind_str(&board.org)
                .bind_str(&board.id)
                .bind_str(doc_id)
                .bind_str(actor_id)
                .bind_str(idempotency_key.key)
                .bind_str(&response_json)
                .bind_str(&updated_at)
                .bind_str(&event_id)
                .bind_str(&board.org)
                .bind_str(&unsigned_body)
                .bind_str(&updated_at)
                .bind_str(&updated_at),
            )
            .await?;
        if updated.is_none() {
            return handoff_error("version_conflict", "The handoff document changed.", 409);
        }
    } else {
        let results = env
            .db()
            .batch(vec![
                SqlStatement::new(
                    "UPDATE artifact_docs SET body = ?, index_value = ?, version = version + 1, updated_at = ?, updated_by = ? WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ? AND version = ?",
                )
                .bind_str(&encoded)
                .bind_str(routing_key)
                .bind_str(&updated_at)
                .bind_str(actor_id)
                .bind_str(&board.org)
                .bind_str(&board.id)
                .bind_str(HANDOFF_COLLECTION)
                .bind_str(doc_id)
                .bind_i64(expected_version as i64),
                SqlStatement::new(
                    "INSERT INTO handoff_idempotency (org_id, artifact_id, doc_id, actor_id, idempotency_key, response_json, created_at) SELECT ?, ?, ?, ?, ?, ?, ? WHERE changes() > 0",
                )
                .bind_str(&board.org)
                .bind_str(&board.id)
                .bind_str(doc_id)
                .bind_str(actor_id)
                .bind_str(idempotency_key.key)
                .bind_str(&response_json)
                .bind_str(&updated_at),
                events::insert_outbox_if_changed_sqlite_statement(
                    &event_id,
                    &board.org,
                    "artifact_db.mutated",
                    &unsigned_body,
                    &updated_at,
                ),
            ])
            .await?;
        if results.first().is_none_or(|r| r.rows_affected == 0) {
            return handoff_error("version_conflict", "The handoff document changed.", 409);
        }
    }

    env.events().wake_outbox();
    handoff_json(response_value, 200)
}

async fn op_claim<E: EngineEnv>(
    env: &E,
    board: &BoardRow,
    actor_id: &str,
    doc_id: &str,
    idempotency_key: &MutationKey<'_>,
    raw: &Value,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(if_version) = raw.get("if_version").and_then(Value::as_u64) else {
        return handoff_error("invalid_request", "`if_version` is required.", 422);
    };
    let lease_seconds =
        match validate_lease_seconds(raw.get("lease_seconds").and_then(Value::as_u64)) {
            Ok(s) => s,
            Err(msg) => return handoff_error("invalid_request", msg, 422),
        };
    let Some(doc) = fetch_handoff_doc(env.db(), &board.org, &board.id, doc_id).await? else {
        return handoff_error("not_found", "Handoff not found.", 404);
    };
    if doc.version as u64 != if_version {
        return handoff_error("version_conflict", "The handoff document changed.", 409);
    }
    let mut body: serde_json::Map<String, Value> = match serde_json::from_str::<Value>(&doc.body) {
        Ok(Value::Object(map)) => map,
        _ => return handoff_error("invalid_handoff_state", "Handoff body is malformed.", 409),
    };
    if body.get("state").and_then(Value::as_str) != Some("open") {
        return handoff_error(
            "invalid_handoff_state",
            "Only a handoff in `open` state can be claimed.",
            409,
        );
    }

    let claim_id = uuid::Uuid::new_v4().to_string();
    let lease_until = (now + chrono::Duration::seconds(lease_seconds as i64))
        .to_rfc3339_opts(SecondsFormat::Secs, true);
    let assignee = body
        .get("assignee")
        .and_then(Value::as_str)
        .unwrap_or("any")
        .to_string();
    let routing_key = format!("{assignee}:claimed");

    body.insert("state".to_string(), json!("claimed"));
    body.insert("routing_key".to_string(), json!(routing_key));
    body.insert("claim_id".to_string(), json!(claim_id));
    body.insert("claimed_by".to_string(), json!(actor_id));
    body.insert("lease_until".to_string(), json!(lease_until));

    commit_handoff_update(
        env,
        board,
        actor_id,
        doc_id,
        idempotency_key,
        &doc.body,
        if_version,
        &Value::Object(body),
        &routing_key,
        now,
    )
    .await
}

async fn op_renew<E: EngineEnv>(
    env: &E,
    board: &BoardRow,
    actor_id: &str,
    doc_id: &str,
    idempotency_key: &MutationKey<'_>,
    raw: &Value,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(if_version) = raw.get("if_version").and_then(Value::as_u64) else {
        return handoff_error("invalid_request", "`if_version` is required.", 422);
    };
    let Some(claim_id) = raw
        .get("claim_id")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
    else {
        return handoff_error("invalid_request", "`claim_id` is required.", 422);
    };
    let lease_seconds =
        match validate_lease_seconds(raw.get("lease_seconds").and_then(Value::as_u64)) {
            Ok(s) => s,
            Err(msg) => return handoff_error("invalid_request", msg, 422),
        };
    let Some(doc) = fetch_handoff_doc(env.db(), &board.org, &board.id, doc_id).await? else {
        return handoff_error("not_found", "Handoff not found.", 404);
    };
    if doc.version as u64 != if_version {
        return handoff_error("version_conflict", "The handoff document changed.", 409);
    }
    let mut body: serde_json::Map<String, Value> = match serde_json::from_str::<Value>(&doc.body) {
        Ok(Value::Object(map)) => map,
        _ => return handoff_error("invalid_handoff_state", "Handoff body is malformed.", 409),
    };
    let lease_until = parse_lease_until(body.get("lease_until"));
    if body.get("state").and_then(Value::as_str) != Some("claimed")
        || body.get("claim_id").and_then(Value::as_str) != Some(claim_id)
        || body.get("claimed_by").and_then(Value::as_str) != Some(actor_id)
        || lease_until.is_none_or(|until| until <= now)
    {
        return handoff_error(
            "claim_fenced",
            "Cannot renew: claim is expired, taken over, or does not belong to this actor.",
            409,
        );
    }

    let new_lease_until = (now + chrono::Duration::seconds(lease_seconds as i64))
        .to_rfc3339_opts(SecondsFormat::Secs, true);
    let routing_key = body
        .get("routing_key")
        .and_then(Value::as_str)
        .unwrap_or("any:claimed")
        .to_string();
    body.insert("lease_until".to_string(), json!(new_lease_until));

    commit_handoff_update(
        env,
        board,
        actor_id,
        doc_id,
        idempotency_key,
        &doc.body,
        if_version,
        &Value::Object(body),
        &routing_key,
        now,
    )
    .await
}

async fn op_release<E: EngineEnv>(
    env: &E,
    board: &BoardRow,
    actor_id: &str,
    doc_id: &str,
    idempotency_key: &MutationKey<'_>,
    raw: &Value,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(if_version) = raw.get("if_version").and_then(Value::as_u64) else {
        return handoff_error("invalid_request", "`if_version` is required.", 422);
    };
    let Some(claim_id) = raw
        .get("claim_id")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
    else {
        return handoff_error("invalid_request", "`claim_id` is required.", 422);
    };
    let Some(doc) = fetch_handoff_doc(env.db(), &board.org, &board.id, doc_id).await? else {
        return handoff_error("not_found", "Handoff not found.", 404);
    };
    if doc.version as u64 != if_version {
        return handoff_error("version_conflict", "The handoff document changed.", 409);
    }
    let mut body: serde_json::Map<String, Value> = match serde_json::from_str::<Value>(&doc.body) {
        Ok(Value::Object(map)) => map,
        _ => return handoff_error("invalid_handoff_state", "Handoff body is malformed.", 409),
    };
    if body.get("state").and_then(Value::as_str) != Some("claimed")
        || body.get("claim_id").and_then(Value::as_str) != Some(claim_id)
        || body.get("claimed_by").and_then(Value::as_str) != Some(actor_id)
    {
        return handoff_error(
            "claim_fenced",
            "Cannot release: claim does not match this actor and claim_id.",
            409,
        );
    }

    let assignee = body
        .get("assignee")
        .and_then(Value::as_str)
        .unwrap_or("any")
        .to_string();
    let routing_key = format!("{assignee}:open");
    body.insert("state".to_string(), json!("open"));
    body.insert("routing_key".to_string(), json!(routing_key));
    body.insert("claim_id".to_string(), Value::Null);
    body.insert("claimed_by".to_string(), Value::Null);
    body.insert("lease_until".to_string(), Value::Null);

    commit_handoff_update(
        env,
        board,
        actor_id,
        doc_id,
        idempotency_key,
        &doc.body,
        if_version,
        &Value::Object(body),
        &routing_key,
        now,
    )
    .await
}

async fn op_complete<E: EngineEnv>(
    env: &E,
    board: &BoardRow,
    actor_id: &str,
    doc_id: &str,
    idempotency_key: &MutationKey<'_>,
    raw: &Value,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(if_version) = raw.get("if_version").and_then(Value::as_u64) else {
        return handoff_error("invalid_request", "`if_version` is required.", 422);
    };
    let Some(claim_id) = raw
        .get("claim_id")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
    else {
        return handoff_error("invalid_request", "`claim_id` is required.", 422);
    };
    let Some(verdict) = raw.get("verdict").and_then(Value::as_str).filter(|v| {
        matches!(
            *v,
            "approved" | "changes_requested" | "completed" | "closed"
        )
    }) else {
        return handoff_error(
            "invalid_request",
            "`verdict` must be one of approved, changes_requested, completed, closed.",
            422,
        );
    };
    let Some(summary) = raw
        .get("summary")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
    else {
        return handoff_error("invalid_request", "`summary` is required.", 422);
    };
    let evidence_artifact_id = raw
        .get("evidence_artifact_id")
        .and_then(Value::as_str)
        .filter(|s| !s.is_empty())
        .map(str::to_string);

    let Some(doc) = fetch_handoff_doc(env.db(), &board.org, &board.id, doc_id).await? else {
        return handoff_error("not_found", "Handoff not found.", 404);
    };
    if doc.version as u64 != if_version {
        return handoff_error("version_conflict", "The handoff document changed.", 409);
    }
    let mut body: serde_json::Map<String, Value> = match serde_json::from_str::<Value>(&doc.body) {
        Ok(Value::Object(map)) => map,
        _ => return handoff_error("invalid_handoff_state", "Handoff body is malformed.", 409),
    };
    let lease_until = parse_lease_until(body.get("lease_until"));
    if body.get("state").and_then(Value::as_str) != Some("claimed")
        || body.get("claim_id").and_then(Value::as_str) != Some(claim_id)
        || body.get("claimed_by").and_then(Value::as_str) != Some(actor_id)
        || lease_until.is_none_or(|until| until <= now)
    {
        return handoff_error(
            "claim_fenced",
            "Cannot complete: claim is expired, taken over, or does not belong to this actor.",
            409,
        );
    }

    let target_artifact_id = body
        .get("target_artifact_id")
        .and_then(Value::as_str)
        .unwrap_or("");
    let expected_version = body
        .get("result_version")
        .and_then(Value::as_u64)
        .or_else(|| body.get("target_version").and_then(Value::as_u64))
        .unwrap_or(0) as u32;

    let current_target_version =
        fetch_target_current_version(env.db(), &board.org, target_artifact_id).await?;
    if current_target_version != Some(expected_version) {
        return handoff_error(
            "claim_fenced",
            "Target artifact moved past the expected version; completion is voided.",
            409,
        );
    }

    let assignee = body
        .get("assignee")
        .and_then(Value::as_str)
        .unwrap_or("any")
        .to_string();
    let routing_key = format!("{assignee}:{verdict}");
    body.insert("state".to_string(), json!(verdict));
    body.insert("routing_key".to_string(), json!(routing_key));
    body.insert("verdict".to_string(), json!(verdict));
    body.insert("verdict_summary".to_string(), json!(summary));
    body.insert("lease_until".to_string(), Value::Null);
    if let Some(evidence) = evidence_artifact_id {
        body.insert("evidence_artifact_id".to_string(), json!(evidence));
    }

    commit_handoff_update(
        env,
        board,
        actor_id,
        doc_id,
        idempotency_key,
        &doc.body,
        if_version,
        &Value::Object(body),
        &routing_key,
        now,
    )
    .await
}

async fn op_takeover<E: EngineEnv>(
    env: &E,
    board: &BoardRow,
    actor_id: &str,
    doc_id: &str,
    idempotency_key: &MutationKey<'_>,
    raw: &Value,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(if_version) = raw.get("if_version").and_then(Value::as_u64) else {
        return handoff_error("invalid_request", "`if_version` is required.", 422);
    };
    let lease_seconds =
        match validate_lease_seconds(raw.get("lease_seconds").and_then(Value::as_u64)) {
            Ok(s) => s,
            Err(msg) => return handoff_error("invalid_request", msg, 422),
        };
    let Some(doc) = fetch_handoff_doc(env.db(), &board.org, &board.id, doc_id).await? else {
        return handoff_error("not_found", "Handoff not found.", 404);
    };
    if doc.version as u64 != if_version {
        return handoff_error("version_conflict", "The handoff document changed.", 409);
    }
    let mut body: serde_json::Map<String, Value> = match serde_json::from_str::<Value>(&doc.body) {
        Ok(Value::Object(map)) => map,
        _ => return handoff_error("invalid_handoff_state", "Handoff body is malformed.", 409),
    };
    if body.get("state").and_then(Value::as_str) != Some("claimed") {
        return handoff_error(
            "invalid_handoff_state",
            "Only a claimed handoff with an expired lease can be taken over.",
            409,
        );
    }
    let lease_until = parse_lease_until(body.get("lease_until"));
    if lease_until.is_none_or(|until| until > now) {
        return handoff_error(
            "lease_active",
            "Cannot take over: the current lease has not expired yet.",
            409,
        );
    }

    let claim_id = uuid::Uuid::new_v4().to_string();
    let new_lease_until = (now + chrono::Duration::seconds(lease_seconds as i64))
        .to_rfc3339_opts(SecondsFormat::Secs, true);
    let assignee = body
        .get("assignee")
        .and_then(Value::as_str)
        .unwrap_or("any")
        .to_string();
    let routing_key = format!("{assignee}:claimed");

    body.insert("state".to_string(), json!("claimed"));
    body.insert("routing_key".to_string(), json!(routing_key));
    body.insert("claim_id".to_string(), json!(claim_id));
    body.insert("claimed_by".to_string(), json!(actor_id));
    body.insert("lease_until".to_string(), json!(new_lease_until));

    commit_handoff_update(
        env,
        board,
        actor_id,
        doc_id,
        idempotency_key,
        &doc.body,
        if_version,
        &Value::Object(body),
        &routing_key,
        now,
    )
    .await
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn fenced_retries_ignore_provenance_but_preserve_write_inputs() {
        for op in ["deploy_artifact", "edit_artifact"] {
            let mut request = json!({"base_version":1,"handoff_fence":{"claim_id":"abc"}});
            let original = RequestIdentity::new(op, "target", &request).unwrap();
            request["provenance"] = json!({"session_id":"reconnected","agent":"other client"});
            assert_eq!(
                original,
                RequestIdentity::new(op, "target", &request).unwrap()
            );
            request["base_version"] = json!(2);
            assert_ne!(
                original,
                RequestIdentity::new(op, "target", &request).unwrap()
            );
        }
    }

    #[test]
    fn legacy_confirmation_flag_does_not_break_fenced_replay() {
        for operation in ["deploy_artifact", "edit_artifact"] {
            let original = json!({
                "base_version": 1,
                "expected_sharing": "team",
                "handoff_fence": {"claim_id": "abc"},
            });
            let variants = [
                original.clone(),
                json!({"base_version": 1, "expected_sharing": "team", "handoff_fence": {"claim_id":"abc"}, "require_public_confirmation":false}),
                json!({"base_version": 1, "expected_sharing": "team", "handoff_fence": {"claim_id":"abc"}, "require_public_confirmation":true}),
            ];
            for old in &variants {
                let identity = RequestIdentity::new(operation, "target", old).unwrap();
                // Persistent record in the exact v1.22 shape.
                let stored = json!({
                    "identity": {"operation": operation, "fingerprint": identity.fingerprint},
                    "response": {"version": 2},
                })
                .to_string();
                for new in &variants {
                    let retry = RequestIdentity::new(operation, "target", new).unwrap();
                    assert_eq!(retry.replay(&stored).unwrap().status, 200);
                }
                let mut different = original.clone();
                different["expected_sharing"] = json!("public");
                let retry = RequestIdentity::new(operation, "target", &different).unwrap();
                assert_eq!(retry.replay(&stored).unwrap().status, 409);
            }
        }
    }

    #[test]
    fn replay_requires_same_operation_target_and_payload() {
        let raw = json!({"summary":"original"});
        let key = RequestIdentity::new("open", "board", &raw).unwrap();
        let stored = key.encode(&json!({"version":1})).unwrap();
        let replay = key.replay(&stored).unwrap();
        assert_eq!(replay.status, 200);
        assert_eq!(replay.body, br#"{"version":1}"#);
        assert_eq!(key.replay(r#"{"version":1}"#).unwrap().status, 409);
        for changed in [
            RequestIdentity::new("claim", "board", &raw).unwrap(),
            RequestIdentity::new("open", "other", &raw).unwrap(),
            RequestIdentity::new("open", "board", &json!({"summary":"changed"})).unwrap(),
        ] {
            assert_eq!(changed.replay(&stored).unwrap().status, 409);
        }
    }

    #[test]
    fn handoff_fence_guard_uses_response_json_not_null_distinct_from_other_guards() {
        let stmt = handoff_fence_guard_statement(
            "acme",
            "board12345678",
            "h-1",
            3,
            "2026-12-31T00:00:00.000Z",
        );
        assert!(stmt.sql.contains("handoff_idempotency"));
        assert!(stmt.sql.contains("response_json"));
        assert!(stmt.sql.contains("WHERE NOT EXISTS"));

        let sqlite_err = "NOT NULL constraint failed: handoff_idempotency.response_json";
        let pg_err = "null value in column \"response_json\" of relation \"handoff_idempotency\" violates not-null constraint";
        assert!(is_handoff_fence_guard_violation(sqlite_err));
        assert!(is_handoff_fence_guard_violation(pg_err));
        assert!(!crate::version_routes::is_stale_base_guard_violation(
            sqlite_err
        ));
        assert!(!crate::version_routes::is_cross_org_guard_violation(
            sqlite_err
        ));
        assert!(!is_handoff_fence_guard_violation(
            "NOT NULL constraint failed: artifact_versions.created_at"
        ));
    }

    #[test]
    fn parse_handoff_path_matches_six_named_ops_only() {
        for op in ["open", "claim", "renew", "release", "complete", "takeover"] {
            assert_eq!(
                parse_handoff_path(&format!("/v1/artifacts/board12345678/handoffs/{op}")),
                Some(("board12345678".to_string(), op.to_string()))
            );
        }
        assert_eq!(
            parse_handoff_path("/v1/artifacts/board12345678/handoffs/delete"),
            None
        );
        assert_eq!(
            parse_handoff_path("/v1/artifacts/bad-id!/handoffs/open"),
            None
        );
    }

    #[test]
    fn parse_handoff_fence_validates_required_fields() {
        assert!(parse_handoff_fence(None).unwrap().is_none());
        assert!(parse_handoff_fence(Some(&Value::Null)).unwrap().is_none());
        let valid = json!({
            "board_id": "board12345678",
            "doc_id": "h-1",
            "claim_id": "claim-uuid",
            "idempotency_key": "k-1",
        });
        assert!(parse_handoff_fence(Some(&valid)).unwrap().is_some());
        let bad_doc = json!({
            "board_id": "board12345678",
            "doc_id": "../evil",
            "claim_id": "claim-uuid",
            "idempotency_key": "k-1",
        });
        assert!(parse_handoff_fence(Some(&bad_doc)).is_err());
    }
}
