CREATE TABLE IF NOT EXISTS handoff_idempotency (
    org_id TEXT NOT NULL,
    artifact_id TEXT NOT NULL,
    doc_id TEXT NOT NULL,
    actor_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    response_json TEXT NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY (org_id, artifact_id, doc_id, actor_id, idempotency_key)
);

ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS handoff_fence_json TEXT;

