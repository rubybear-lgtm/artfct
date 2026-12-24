ALTER TABLE artifacts ADD COLUMN IF NOT EXISTS edit_access TEXT COLLATE "C" NOT NULL DEFAULT 'view';

CREATE TABLE IF NOT EXISTS org_settings (
    org_id TEXT COLLATE "C" PRIMARY KEY,
    public_sharing_allowed BIGINT NOT NULL DEFAULT 1,
    updated_at TEXT COLLATE "C" NOT NULL
);

CREATE INDEX IF NOT EXISTS artifacts_org_owner_idx ON artifacts(org_id, user_id);
