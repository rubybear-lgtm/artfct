CREATE TABLE IF NOT EXISTS jwks_cache (
    id TEXT COLLATE "C" PRIMARY KEY,
    jwks_json TEXT COLLATE "C" NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS revoked_jtis (
    jti TEXT COLLATE "C" PRIMARY KEY,
    expires_at TIMESTAMPTZ NOT NULL
);

CREATE INDEX IF NOT EXISTS revoked_jtis_expires_idx ON revoked_jtis(expires_at);

CREATE TABLE IF NOT EXISTS rate_limits (
    key TEXT COLLATE "C" PRIMARY KEY,
    count INTEGER NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL
);

CREATE INDEX IF NOT EXISTS rate_limits_expires_idx ON rate_limits(expires_at);
