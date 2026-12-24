ALTER TABLE artifacts ADD COLUMN IF NOT EXISTS current_version BIGINT NOT NULL DEFAULT 1;
ALTER TABLE artifacts ADD COLUMN IF NOT EXISTS updated_at TEXT COLLATE "C";

ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS content_hash TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS entrypoint TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS manifest TEXT COLLATE "C" NOT NULL DEFAULT '{}';
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS title TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS description TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS created_by TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS agent TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS repo_url TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS commit_sha TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS provenance TEXT COLLATE "C" NOT NULL DEFAULT '{}';
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS expires_at TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS restored_from BIGINT;

CREATE TABLE IF NOT EXISTS version_files (
    version_id TEXT COLLATE "C" NOT NULL REFERENCES artifact_versions(id) ON DELETE CASCADE,
    path TEXT COLLATE "C" NOT NULL,
    content_hash TEXT COLLATE "C" NOT NULL,
    content_type TEXT COLLATE "C" NOT NULL,
    size_bytes BIGINT NOT NULL,
    PRIMARY KEY (version_id, path)
);

CREATE INDEX IF NOT EXISTS version_files_content_idx ON version_files(content_hash);
CREATE INDEX IF NOT EXISTS artifact_versions_row_idx ON artifact_versions(artifact_row_id, version);
CREATE INDEX IF NOT EXISTS artifacts_org_content_idx ON artifacts(org_id, content_hash);

CREATE UNIQUE INDEX IF NOT EXISTS artifacts_stable_id_idx
    ON artifacts(id)
    WHERE length(id) = 13;

INSERT INTO artifact_versions (
    id, artifact_row_id, version, created_at, content_hash, entrypoint, manifest,
    title, description, created_by, agent, repo_url, commit_sha, provenance, expires_at
)
SELECT
    a.row_id || '-v1', a.row_id, 1, a.created_at, a.content_hash, a.entrypoint, a.manifest,
    a.title, a.description, a.user_id, p.agent, p.repo_url, p.commit_sha,
    COALESCE(p.payload, '{}'), a.expires_at
FROM artifacts a
LEFT JOIN provenance p ON p.artifact_row_id = a.row_id
WHERE NOT EXISTS (
    SELECT 1 FROM artifact_versions v WHERE v.artifact_row_id = a.row_id AND v.version = 1
);

INSERT INTO version_files (version_id, path, content_hash, content_type, size_bytes)
SELECT f.artifact_row_id || '-v1', f.path, f.content_hash, f.content_type, f.size_bytes
FROM files f
JOIN artifact_versions v ON v.id = f.artifact_row_id || '-v1'
ON CONFLICT DO NOTHING;

UPDATE artifacts SET current_version = 1, updated_at = COALESCE(updated_at, created_at);

UPDATE blobs
SET ref_count = (
    SELECT COUNT(*)
    FROM artifact_versions v
    CROSS JOIN LATERAL jsonb_array_elements(COALESCE(NULLIF(v.manifest, ''), '{}')::jsonb -> 'files') AS mf(value)
    WHERE mf.value ->> 'sha256' = blobs.content_hash
);
