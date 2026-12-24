CREATE TABLE IF NOT EXISTS org_limits (
    org_id TEXT COLLATE "C" PRIMARY KEY,
    storage_bytes BIGINT NOT NULL,
    artifacts_per_month BIGINT NOT NULL,
    bundle_ceiling_bytes BIGINT NOT NULL,
    read_only BIGINT NOT NULL DEFAULT 0,
    updated_at TEXT COLLATE "C" NOT NULL
);
