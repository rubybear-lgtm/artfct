-- Postgres 17 translation of backend/migrations/0001_storage.sql.
-- All tables live in the dedicated `artfct_engine` schema (via search_path).
-- TEXT columns use COLLATE "C" so bytewise ordering, cursor pagination, and
-- NULL_TITLE_SORT_KEY match SQLite BINARY collation identically.

CREATE TABLE IF NOT EXISTS orgs (
    id TEXT COLLATE "C" PRIMARY KEY,
    slug TEXT COLLATE "C" NOT NULL UNIQUE CHECK (
        length(slug) BETWEEN 1 AND 24
        AND slug NOT LIKE '%--%'
        AND slug ~ '^[a-z0-9-]+$'
        AND left(slug, 1) <> '-'
        AND right(slug, 1) <> '-'
    ),
    created_at TEXT COLLATE "C" NOT NULL
);

CREATE TABLE IF NOT EXISTS users (
    id TEXT COLLATE "C" PRIMARY KEY,
    created_at TEXT COLLATE "C" NOT NULL
);

CREATE TABLE IF NOT EXISTS memberships (
    org_id TEXT COLLATE "C" NOT NULL REFERENCES orgs(id) ON DELETE CASCADE,
    user_id TEXT COLLATE "C" NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role TEXT COLLATE "C" NOT NULL,
    PRIMARY KEY (org_id, user_id)
);

CREATE TABLE IF NOT EXISTS api_tokens (
    id TEXT COLLATE "C" PRIMARY KEY,
    org_id TEXT COLLATE "C" NOT NULL REFERENCES orgs(id) ON DELETE CASCADE,
    token_hash TEXT COLLATE "C" NOT NULL UNIQUE,
    created_at TEXT COLLATE "C" NOT NULL
);

CREATE TABLE IF NOT EXISTS blobs (
    content_hash TEXT COLLATE "C" PRIMARY KEY,
    size_bytes BIGINT NOT NULL,
    content_type TEXT COLLATE "C" NOT NULL,
    ref_count BIGINT NOT NULL DEFAULT 0,
    created_at TEXT COLLATE "C" NOT NULL
);

CREATE TABLE IF NOT EXISTS blob_locks (
    content_hash TEXT COLLATE "C" PRIMARY KEY,
    owner TEXT COLLATE "C" NOT NULL,
    expires_at TEXT COLLATE "C" NOT NULL
);

CREATE TABLE IF NOT EXISTS artifacts (
    row_id TEXT COLLATE "C" PRIMARY KEY,
    id TEXT COLLATE "C" NOT NULL,
    org_id TEXT COLLATE "C" NOT NULL REFERENCES orgs(id) ON DELETE CASCADE,
    user_id TEXT COLLATE "C" REFERENCES users(id) ON DELETE SET NULL,
    content_hash TEXT COLLATE "C" NOT NULL,
    entrypoint TEXT COLLATE "C" NOT NULL,
    created_at TEXT COLLATE "C" NOT NULL,
    expires_at TEXT COLLATE "C",
    superseded_by TEXT COLLATE "C",
    retention_class TEXT COLLATE "C" NOT NULL DEFAULT 'permanent',
    legal_hold BIGINT NOT NULL DEFAULT 0,
    tier TEXT COLLATE "C" NOT NULL DEFAULT 'public',
    manifest TEXT COLLATE "C" NOT NULL DEFAULT '{}'
);

CREATE INDEX IF NOT EXISTS artifacts_org_idx ON artifacts(org_id);
CREATE INDEX IF NOT EXISTS artifacts_content_idx ON artifacts(content_hash);
CREATE INDEX IF NOT EXISTS artifacts_created_idx ON artifacts(created_at);

CREATE TABLE IF NOT EXISTS artifact_versions (
    id TEXT COLLATE "C" PRIMARY KEY,
    artifact_row_id TEXT COLLATE "C" NOT NULL REFERENCES artifacts(row_id) ON DELETE CASCADE,
    version BIGINT NOT NULL,
    created_at TEXT COLLATE "C" NOT NULL,
    UNIQUE (artifact_row_id, version)
);

CREATE TABLE IF NOT EXISTS files (
    artifact_row_id TEXT COLLATE "C" NOT NULL REFERENCES artifacts(row_id) ON DELETE CASCADE,
    path TEXT COLLATE "C" NOT NULL,
    content_hash TEXT COLLATE "C" NOT NULL,
    content_type TEXT COLLATE "C" NOT NULL,
    size_bytes BIGINT NOT NULL,
    PRIMARY KEY (artifact_row_id, path)
);

CREATE TABLE IF NOT EXISTS shares (
    id TEXT COLLATE "C" PRIMARY KEY,
    artifact_row_id TEXT COLLATE "C" NOT NULL REFERENCES artifacts(row_id) ON DELETE CASCADE,
    created_at TEXT COLLATE "C" NOT NULL,
    revoked_at TEXT COLLATE "C"
);

CREATE TABLE IF NOT EXISTS audit_events (
    id TEXT COLLATE "C" PRIMARY KEY,
    org_id TEXT COLLATE "C" REFERENCES orgs(id) ON DELETE CASCADE,
    event_type TEXT COLLATE "C" NOT NULL,
    payload TEXT COLLATE "C" NOT NULL,
    created_at TEXT COLLATE "C" NOT NULL
);

CREATE TABLE IF NOT EXISTS provenance (
    artifact_row_id TEXT COLLATE "C" PRIMARY KEY REFERENCES artifacts(row_id) ON DELETE CASCADE,
    agent TEXT COLLATE "C",
    repo_url TEXT COLLATE "C",
    commit_sha TEXT COLLATE "C",
    payload TEXT COLLATE "C" NOT NULL CHECK ((payload::jsonb) IS NOT NULL)
);

CREATE INDEX IF NOT EXISTS provenance_agent_idx ON provenance(agent);
CREATE INDEX IF NOT EXISTS provenance_repo_idx ON provenance(repo_url);
CREATE INDEX IF NOT EXISTS provenance_commit_idx ON provenance(commit_sha);
