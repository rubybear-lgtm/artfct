-- Base version required to still be live when a pending version promotes (RUB-685/RUB-686).
-- Additive and nullable: NULL preserves legacy unconditional promotion.
ALTER TABLE artifact_versions ADD COLUMN expected_base_version INTEGER;
