CREATE TABLE IF NOT EXISTS artifact_docs (
    org_id TEXT COLLATE "C" NOT NULL,
    artifact_id TEXT COLLATE "C" NOT NULL,
    collection TEXT COLLATE "C" NOT NULL,
    doc_id TEXT COLLATE "C" NOT NULL,
    body TEXT COLLATE "C" NOT NULL,
    index_value TEXT COLLATE "C",
    version BIGINT NOT NULL,
    updated_at TEXT COLLATE "C" NOT NULL,
    updated_by TEXT COLLATE "C" NOT NULL,
    PRIMARY KEY (org_id, artifact_id, collection, doc_id)
);

CREATE INDEX IF NOT EXISTS artifact_docs_index_idx
    ON artifact_docs(org_id, artifact_id, collection, index_value, doc_id);

CREATE TABLE IF NOT EXISTS artifact_db_rate (
    artifact_id TEXT COLLATE "C" NOT NULL,
    viewer TEXT COLLATE "C" NOT NULL,
    minute BIGINT NOT NULL,
    writes BIGINT NOT NULL,
    PRIMARY KEY (artifact_id, viewer, minute)
);
