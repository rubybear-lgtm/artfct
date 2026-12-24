ALTER TABLE artifacts ADD COLUMN IF NOT EXISTS revoked_at TEXT COLLATE "C";

CREATE INDEX IF NOT EXISTS artifacts_org_created_id_idx ON artifacts(org_id, created_at, id);
