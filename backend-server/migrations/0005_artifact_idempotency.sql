DELETE FROM files WHERE artifact_row_id IN (
    SELECT row_id FROM (
        SELECT row_id,
               ROW_NUMBER() OVER (PARTITION BY org_id, id ORDER BY created_at, row_id) AS rank
        FROM artifacts
        WHERE revoked_at IS NULL
    ) ranked WHERE rank > 1
);

DELETE FROM provenance WHERE artifact_row_id IN (
    SELECT row_id FROM (
        SELECT row_id,
               ROW_NUMBER() OVER (PARTITION BY org_id, id ORDER BY created_at, row_id) AS rank
        FROM artifacts
        WHERE revoked_at IS NULL
    ) ranked WHERE rank > 1
);

DELETE FROM artifact_versions WHERE artifact_row_id IN (
    SELECT row_id FROM (
        SELECT row_id,
               ROW_NUMBER() OVER (PARTITION BY org_id, id ORDER BY created_at, row_id) AS rank
        FROM artifacts
        WHERE revoked_at IS NULL
    ) ranked WHERE rank > 1
);

DELETE FROM shares WHERE artifact_row_id IN (
    SELECT row_id FROM (
        SELECT row_id,
               ROW_NUMBER() OVER (PARTITION BY org_id, id ORDER BY created_at, row_id) AS rank
        FROM artifacts
        WHERE revoked_at IS NULL
    ) ranked WHERE rank > 1
);

DELETE FROM artifacts WHERE row_id IN (
    SELECT row_id FROM (
        SELECT row_id,
               ROW_NUMBER() OVER (PARTITION BY org_id, id ORDER BY created_at, row_id) AS rank
        FROM artifacts
        WHERE revoked_at IS NULL
    ) ranked WHERE rank > 1
);

UPDATE blobs
SET ref_count = (
    SELECT COUNT(*) FROM files WHERE files.content_hash = blobs.content_hash
);

CREATE UNIQUE INDEX IF NOT EXISTS artifacts_live_org_public_id_idx
    ON artifacts(org_id, id)
    WHERE revoked_at IS NULL;
