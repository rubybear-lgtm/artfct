ALTER TABLE org_limits ADD COLUMN IF NOT EXISTS db_docs_per_artifact BIGINT;
ALTER TABLE org_limits ADD COLUMN IF NOT EXISTS db_bytes_per_org BIGINT;
