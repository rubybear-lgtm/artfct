-- Pending version promotion must recheck the public audience at commit (RUB-706).
-- NULL confirmations fail closed if an old pending version is now public.
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS expected_sharing TEXT COLLATE "C";
ALTER TABLE artifact_versions ADD COLUMN IF NOT EXISTS expected_title TEXT COLLATE "C";
