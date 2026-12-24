-- What a denylist entry says, not only that it exists. A `user:{id}` entry
-- records when the user was removed, so credentials issued later are accepted.
-- '1' refuses outright, which is what every entry meant before this column.
ALTER TABLE revoked_jtis ADD COLUMN IF NOT EXISTS value TEXT NOT NULL DEFAULT '1';
