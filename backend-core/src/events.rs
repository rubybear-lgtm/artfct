//! Engine -> Laravel fire-and-forget event channel. Signed with
//! `HMAC-SHA256(secret, timestamp + "." + rawBody)`; the receiver is
//! `POST /internal/worker-events`. Best effort: a failed send is logged and
//! dropped, never surfaced to the caller.

use crate::runtime::{DbError, EngineEnv, EventSink, SqlDb, SqlDbExt, SqlStatement};
use crate::store::hmac_sha256;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use uuid::Uuid;

pub const EVENT_SECRET_ENV: &str = "ARTFCT_WORKER_EVENT_SECRET";
pub const EVENT_URL_ENV: &str = "ARTFCT_WORKER_EVENT_URL";
pub const AUDIT_JSONL_STDOUT_ENV: &str = "ARTFCT_AUDIT_JSONL_STDOUT";
pub const REGULATED_MODE_ENV: &str = "ARTFCT_REGULATED_MODE";

/// Canonical HIPAA-ready JSON Lines audit record emitted on stdout and SIEM
/// export for `artifact.viewed`, `artifact_db.read`, and `artifact_db.write`.
#[derive(Debug, Clone, Serialize)]
pub struct HipaaAuditRecord<'a> {
    pub event: &'a str,
    pub actor: &'a str,
    pub org_id: &'a str,
    pub artifact_id: &'a str,
    pub ip: &'a str,
    pub timestamp: &'a str,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub action: Option<&'a str>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub collection: Option<&'a str>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub doc_id: Option<&'a str>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub version: Option<u32>,
}

pub fn env_flag_enabled<E: EngineEnv>(env: &E, name: &str) -> bool {
    env.var(name)
        .is_some_and(|v| matches!(v.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes"))
}

pub fn regulated_mode_enabled<E: EngineEnv>(env: &E) -> bool {
    env_flag_enabled(env, REGULATED_MODE_ENV)
}

pub fn audit_jsonl_enabled<E: EngineEnv>(env: &E) -> bool {
    env_flag_enabled(env, AUDIT_JSONL_STDOUT_ENV) || regulated_mode_enabled(env)
}

pub fn emit_hipaa_audit<E: EngineEnv>(env: &E, record: &HipaaAuditRecord<'_>) {
    if !audit_jsonl_enabled(env) {
        return;
    }
    if let Ok(line) = serde_json::to_string(record) {
        env.events().emit_audit_jsonl(&line);
    }
}

#[derive(Debug, Clone)]
pub struct SignedEvent {
    pub body: String,
    pub timestamp: i64,
    pub signature: String,
}

#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq)]
pub struct OutboxEvent {
    pub event_id: String,
    pub org_id: String,
    pub event_type: String,
    pub unsigned_body: String,
    pub created_at: String,
    pub attempts: i64,
    pub next_attempt_at: String,
}

#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq)]
pub struct DbMutationEvent {
    pub action: String,
    pub collection: String,
    pub doc_id: String,
    pub version: u64,
}

pub fn sign(secret: &str, timestamp: i64, body: &str) -> String {
    hmac_sha256(secret.as_bytes(), format!("{timestamp}.{body}").as_bytes())
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
}

/// Build an unsigned event JSON body with a stable `event_id`. Never store a
/// pre-signed header in `event_outbox`; call `sign_unsigned_body` with a fresh
/// timestamp on every delivery attempt.
pub fn build_unsigned_event(
    event_type: &str,
    org_id: &str,
    occurred_at: &str,
    data: Value,
) -> (String, String) {
    let event_id = Uuid::new_v4().to_string();
    let body = json!({
        "id": event_id,
        "type": event_type,
        "org_id": org_id,
        "occurred_at": occurred_at,
        "data": data,
    })
    .to_string();
    (event_id, body)
}

/// Sign an already-persisted unsigned event body with a fresh `timestamp`.
pub fn sign_unsigned_body(secret: &str, timestamp: i64, unsigned_body: &str) -> SignedEvent {
    let signature = sign(secret, timestamp, unsigned_body);
    SignedEvent {
        body: unsigned_body.to_string(),
        timestamp,
        signature,
    }
}

pub fn build_artifact_db_mutated_event(
    org_id: &str,
    artifact_id: &str,
    actor_id: Option<&str>,
    mutations: &[DbMutationEvent],
    occurred_at: &str,
) -> (String, String) {
    build_unsigned_event(
        "artifact_db.mutated",
        org_id,
        occurred_at,
        json!({
            "artifact_id": artifact_id,
            "actor_id": actor_id,
            "mutations": mutations,
        }),
    )
}

/// Normalizes an RFC 3339 timestamp to UTC millisecond precision (`...SSSZ`)
/// so lexical `next_attempt_at <= now_iso` and `ORDER BY created_at ASC`
/// comparisons against `now_utc_iso_millis()` never fail due to `'Z' > '.'`.
pub fn normalize_outbox_timestamp(ts: &str) -> String {
    chrono::DateTime::parse_from_rfc3339(ts)
        .map(|dt| {
            dt.with_timezone(&chrono::Utc)
                .to_rfc3339_opts(chrono::SecondsFormat::Millis, true)
        })
        .unwrap_or_else(|_| ts.to_string())
}

pub fn insert_outbox_statement(
    event_id: &str,
    org_id: &str,
    event_type: &str,
    unsigned_body: &str,
    created_at: &str,
) -> SqlStatement {
    let normalized = normalize_outbox_timestamp(created_at);
    SqlStatement::new(
        "INSERT INTO event_outbox (event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at) VALUES (?, ?, ?, ?, ?, 0, ?)",
    )
    .bind_str(event_id)
    .bind_str(org_id)
    .bind_str(event_type)
    .bind_str(unsigned_body)
    .bind_str(&normalized)
    .bind_str(&normalized)
}

/// SQLite-only conditional outbox insert used inside a D1 `batch` right after a
/// guarded DML statement: inserts into `event_outbox` only if `changes() > 0`.
pub fn insert_outbox_if_changed_sqlite_statement(
    event_id: &str,
    org_id: &str,
    event_type: &str,
    unsigned_body: &str,
    created_at: &str,
) -> SqlStatement {
    let normalized = normalize_outbox_timestamp(created_at);
    SqlStatement::new(
        "INSERT INTO event_outbox (event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at) SELECT ?, ?, ?, ?, ?, 0, ? WHERE changes() > 0",
    )
    .bind_str(event_id)
    .bind_str(org_id)
    .bind_str(event_type)
    .bind_str(unsigned_body)
    .bind_str(&normalized)
    .bind_str(&normalized)
}

pub fn outbox_backoff_secs(attempts: i64) -> i64 {
    let shift = attempts.clamp(0, 5) as u32;
    (1i64 << shift).min(30)
}

pub fn now_utc_iso_millis() -> String {
    chrono::Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Millis, true)
}

pub fn now_utc_timestamp() -> i64 {
    chrono::Utc::now().timestamp()
}

pub fn utc_iso_millis_after_secs(secs: i64) -> String {
    (chrono::Utc::now() + chrono::Duration::seconds(secs))
        .to_rfc3339_opts(chrono::SecondsFormat::Millis, true)
}

pub async fn fetch_due_outbox_events<D: SqlDb>(
    db: &D,
    now_iso: &str,
    limit: i64,
) -> Result<Vec<OutboxEvent>, DbError> {
    db.query_all::<OutboxEvent>(
        SqlStatement::new(
            "SELECT event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at FROM event_outbox WHERE next_attempt_at <= ? ORDER BY created_at ASC LIMIT ?",
        )
        .bind_str(now_iso)
        .bind_i64(limit.clamp(1, 100)),
    )
    .await
}

pub async fn delete_outbox_event<D: SqlDb>(db: &D, event_id: &str) -> Result<(), DbError> {
    db.execute(SqlStatement::new("DELETE FROM event_outbox WHERE event_id = ?").bind_str(event_id))
        .await?;
    Ok(())
}

pub async fn record_outbox_failure<D: SqlDb>(
    db: &D,
    event_id: &str,
    next_attempt_at: &str,
) -> Result<(), DbError> {
    db.execute(
        SqlStatement::new(
            "UPDATE event_outbox SET attempts = attempts + 1, next_attempt_at = ? WHERE event_id = ?",
        )
        .bind_str(next_attempt_at)
        .bind_str(event_id),
    )
    .await?;
    Ok(())
}

/// `org_id` must be the verified credential's org, never a request field.
pub fn build_event(
    secret: &str,
    event_type: &str,
    org_id: &str,
    occurred_at: &str,
    timestamp: i64,
    data: Value,
) -> SignedEvent {
    let body = json!({
        "id": Uuid::new_v4().to_string(),
        "type": event_type,
        "org_id": org_id,
        "occurred_at": occurred_at,
        "data": data,
    })
    .to_string();
    let signature = sign(secret, timestamp, &body);
    SignedEvent {
        body,
        timestamp,
        signature,
    }
}

pub fn build_artifact_deleted_event(
    secret: &str,
    org_id: &str,
    artifact_id: &str,
    occurred_at: &str,
    timestamp: i64,
) -> SignedEvent {
    build_event(
        secret,
        "artifact.deleted",
        org_id,
        occurred_at,
        timestamp,
        json!({"artifact_id": artifact_id}),
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn signature_matches_reference_vector() {
        assert_eq!(
            sign("test-secret", 1_700_000_000, "{\"a\":1}"),
            "8cb2c3355fca388e9ac2caec004f4d5d7045d74937ab5faad61dc11682247a9f"
        );
    }

    #[test]
    fn event_org_comes_from_credential_not_body() {
        let event = build_event("s", "artifact.created", "credential-org", "t", 1, json!({}));
        let parsed: Value = serde_json::from_str(&event.body).unwrap();
        assert_eq!(parsed["org_id"], "credential-org");
    }

    #[test]
    fn deleted_event_carries_the_deleted_artifact_and_authenticated_org() {
        let event = build_artifact_deleted_event(
            "secret",
            "tenant-a",
            "deleted-artifact",
            "2026-09-30T00:00:00Z",
            1_780_272_000,
        );
        let parsed: Value = serde_json::from_str(&event.body).unwrap();
        assert_eq!(parsed["type"], "artifact.deleted");
        assert_eq!(parsed["org_id"], "tenant-a");
        assert_eq!(parsed["data"], json!({"artifact_id": "deleted-artifact"}));
        assert_eq!(
            event.signature,
            sign("secret", event.timestamp, &event.body)
        );
    }

    #[test]
    fn hipaa_audit_record_serializes_required_fields() {
        let record = HipaaAuditRecord {
            event: "artifact_db.write",
            actor: "42",
            org_id: "acme",
            artifact_id: "abc123def4567",
            ip: "203.0.113.7",
            timestamp: "2026-12-24T01:00:00Z",
            action: Some("PUT"),
            collection: Some("cards"),
            doc_id: Some("card-1"),
            version: None,
        };
        let parsed: Value = serde_json::to_value(&record).unwrap();
        assert_eq!(parsed["event"], "artifact_db.write");
        assert_eq!(parsed["actor"], "42");
        assert_eq!(parsed["org_id"], "acme");
        assert_eq!(parsed["artifact_id"], "abc123def4567");
        assert_eq!(parsed["ip"], "203.0.113.7");
        assert_eq!(parsed["timestamp"], "2026-12-24T01:00:00Z");
        assert_eq!(parsed["action"], "PUT");
        assert_eq!(parsed["collection"], "cards");
        assert_eq!(parsed["doc_id"], "card-1");
        assert!(parsed.get("version").is_none());
    }

    #[test]
    fn unsigned_outbox_event_resigns_with_fresh_timestamp_after_outage() {
        let (event_id, unsigned_body) = build_artifact_db_mutated_event(
            "acme",
            "board12345678",
            Some("conn:7"),
            &[DbMutationEvent {
                action: "put".to_string(),
                collection: "handoffs".to_string(),
                doc_id: "h-1".to_string(),
                version: 1,
            }],
            "2026-12-31T00:00:00.000Z",
        );
        let parsed: Value = serde_json::from_str(&unsigned_body).unwrap();
        assert_eq!(parsed["id"], event_id);
        assert_eq!(parsed["type"], "artifact_db.mutated");
        assert_eq!(parsed["data"]["actor_id"], "conn:7");

        let attempt_1 = sign_unsigned_body("secret", 1_700_000_000, &unsigned_body);
        let attempt_2 = sign_unsigned_body("secret", 1_700_000_360, &unsigned_body);
        assert_eq!(attempt_1.body, attempt_2.body);
        assert_ne!(attempt_1.signature, attempt_2.signature);
        assert_eq!(
            attempt_2.signature,
            sign("secret", 1_700_000_360, &unsigned_body)
        );
    }

    #[test]
    fn outbox_insert_normalizes_second_precision_timestamps_to_millis() {
        // Without normalization, ASCII 'Z' > '.' causes "2026-12-31T23:10:17Z" <= "2026-12-31T23:10:17.001Z" to be false.
        let sec_ts = "2026-12-31T23:10:17Z";
        let same_sec_millis = "2026-12-31T23:10:17.001Z";
        assert!(sec_ts > same_sec_millis);

        let stmt = insert_outbox_statement("ev-1", "acme", "artifact.created", "{}", sec_ts);
        let crate::runtime::SqlParam::Text(created_at) = &stmt.params[4] else {
            panic!("expected created_at text param");
        };
        let crate::runtime::SqlParam::Text(next_attempt_at) = &stmt.params[5] else {
            panic!("expected next_attempt_at text param");
        };
        assert_eq!(created_at, "2026-12-31T23:10:17.000Z");
        assert_eq!(next_attempt_at, "2026-12-31T23:10:17.000Z");
        assert!(next_attempt_at.as_str() <= same_sec_millis);
    }
}
