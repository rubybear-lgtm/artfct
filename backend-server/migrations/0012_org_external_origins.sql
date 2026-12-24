ALTER TABLE org_settings ADD COLUMN IF NOT EXISTS external_origins_allowed BIGINT NOT NULL DEFAULT 1;
