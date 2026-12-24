//! Engine -> Laravel fire-and-forget event channel. Signed with
//! `HMAC-SHA256(secret, timestamp + "." + rawBody)`; the receiver is
//! `POST /internal/worker-events`. Best effort: a failed send is logged and
//! dropped, never surfaced to the caller.

use crate::runtime::{EngineEnv, EventSink};
use crate::store::hmac_sha256;
use serde::Serialize;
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

pub fn sign(secret: &str, timestamp: i64, body: &str) -> String {
    hmac_sha256(secret.as_bytes(), format!("{timestamp}.{body}").as_bytes())
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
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
}
