use super::*;
use crate::sharing::{can_view, Sharing, Viewer};

const LIMITS_WRITE_SECRET_ENV: &str = "ARTFCT_LIMITS_WRITE_SECRET";
const DEFAULT_STORAGE_BYTES: u64 = 5 * 1024 * 1024 * 1024;
const DEFAULT_ARTIFACTS_PER_MONTH: u64 = 1000;
const DEFAULT_BUNDLE_CEILING_BYTES: u64 = 10 * 1024 * 1024;

#[derive(Debug, Deserialize)]
pub(crate) struct OrgLimitsRow {
    storage_bytes: i64,
    artifacts_per_month: i64,
    bundle_ceiling_bytes: i64,
    read_only: i64,
}

#[derive(Debug, Deserialize)]
pub(crate) struct CountRow {
    value: i64,
}

pub(crate) async fn load_org_limits<D: SqlDb, E: EngineEnv>(
    database: &D,
    env: &E,
    org: &str,
) -> EngineResult<quota::OrgLimits> {
    let row = database
        .query_first::<OrgLimitsRow>(
            SqlStatement::new(
                "SELECT storage_bytes, artifacts_per_month, bundle_ceiling_bytes, read_only FROM org_limits WHERE org_id = ?",
            )
            .bind_str(org),
        )
        .await?;
    Ok(match row {
        Some(row) => quota::OrgLimits {
            storage_bytes: row.storage_bytes.max(0) as u64,
            artifacts_per_month: row.artifacts_per_month.max(0) as u64,
            bundle_ceiling_bytes: row.bundle_ceiling_bytes.max(0) as u64,
            read_only: row.read_only != 0,
        },
        None => quota::OrgLimits {
            storage_bytes: env_u64(env, "ARTFCT_DEFAULT_STORAGE_BYTES", DEFAULT_STORAGE_BYTES),
            artifacts_per_month: env_u64(
                env,
                "ARTFCT_DEFAULT_ARTIFACTS_PER_MONTH",
                DEFAULT_ARTIFACTS_PER_MONTH,
            ),
            bundle_ceiling_bytes: env_u64(
                env,
                "ARTFCT_DEFAULT_BUNDLE_CEILING_BYTES",
                DEFAULT_BUNDLE_CEILING_BYTES,
            ),
            read_only: false,
        },
    })
}

pub(crate) const ORG_STORAGE_USAGE_SQL: &str = "SELECT COALESCE(SUM(size), 0) AS value FROM (SELECT vf.content_hash, MAX(vf.size_bytes) AS size FROM version_files vf JOIN artifact_versions v ON v.id = vf.version_id JOIN artifacts a ON a.row_id = v.artifact_row_id WHERE a.org_id = ? AND a.revoked_at IS NULL GROUP BY vf.content_hash) t";
pub(crate) const ORG_STORAGE_USAGE_SQL_PG: &str = "SELECT COALESCE(SUM(size)::BIGINT, 0) AS value FROM (SELECT vf.content_hash, MAX(vf.size_bytes) AS size FROM version_files vf JOIN artifact_versions v ON v.id = vf.version_id JOIN artifacts a ON a.row_id = v.artifact_row_id WHERE a.org_id = ? AND a.revoked_at IS NULL GROUP BY vf.content_hash) t";

pub(crate) const ORG_ARTIFACTS_PERIOD_USAGE_SQL: &str =
    "SELECT COUNT(*) AS value FROM artifacts WHERE org_id = ? AND created_at >= ? AND revoked_at IS NULL";

pub(crate) async fn load_org_usage<D: SqlDb>(
    database: &D,
    org: &str,
) -> EngineResult<quota::OrgUsage> {
    let storage_sql = pick_sql(
        database.dialect(),
        ORG_STORAGE_USAGE_SQL,
        ORG_STORAGE_USAGE_SQL_PG,
    );
    let storage = database
        .query_first::<CountRow>(SqlStatement::new(storage_sql).bind_str(org))
        .await?;
    let artifacts = database
        .query_first::<CountRow>(
            SqlStatement::new(ORG_ARTIFACTS_PERIOD_USAGE_SQL)
                .bind_str(org)
                .bind_str(quota::month_start(Utc::now())),
        )
        .await?;
    Ok(quota::OrgUsage {
        storage_bytes: storage.map_or(0, |row| row.value.max(0) as u64),
        artifacts_this_period: artifacts.map_or(0, |row| row.value.max(0) as u64),
    })
}

/// Limits and usage in one statement, for the quota check on the
/// lock-serialized upload path where every round trip counts. The
/// subqueries are the same statements `load_org_limits` and
/// `load_org_usage` run separately; a missing limits row reads back as
/// NULLs and takes the same env defaults.
pub(crate) async fn load_org_limits_and_usage<D: SqlDb, E: EngineEnv>(
    database: &D,
    env: &E,
    org: &str,
) -> EngineResult<(quota::OrgLimits, quota::OrgUsage)> {
    #[derive(Deserialize)]
    struct LimitsUsageRow {
        storage_bytes: Option<i64>,
        artifacts_per_month: Option<i64>,
        bundle_ceiling_bytes: Option<i64>,
        read_only: Option<i64>,
        usage_storage_bytes: Option<i64>,
        artifacts_this_period: Option<i64>,
    }
    let storage_sql = pick_sql(
        database.dialect(),
        ORG_STORAGE_USAGE_SQL,
        ORG_STORAGE_USAGE_SQL_PG,
    );
    let stmt = SqlStatement::new(format!(
        "SELECT \
           (SELECT storage_bytes FROM org_limits WHERE org_id = ?) AS storage_bytes, \
           (SELECT artifacts_per_month FROM org_limits WHERE org_id = ?) AS artifacts_per_month, \
           (SELECT bundle_ceiling_bytes FROM org_limits WHERE org_id = ?) AS bundle_ceiling_bytes, \
           (SELECT read_only FROM org_limits WHERE org_id = ?) AS read_only, \
           ({storage_sql}) AS usage_storage_bytes, \
           ({ORG_ARTIFACTS_PERIOD_USAGE_SQL}) AS artifacts_this_period",
    ))
    .bind_str(org)
    .bind_str(org)
    .bind_str(org)
    .bind_str(org)
    .bind_str(org)
    .bind_str(org)
    .bind_str(quota::month_start(Utc::now()));
    let row = database.query_first::<LimitsUsageRow>(stmt).await?;
    let Some(row) = row else {
        return Err(EngineError::new(
            "org limits and usage query returned no row",
        ));
    };
    let limits = match row.storage_bytes {
        Some(storage_bytes) => quota::OrgLimits {
            storage_bytes: storage_bytes.max(0) as u64,
            artifacts_per_month: row.artifacts_per_month.unwrap_or(0).max(0) as u64,
            bundle_ceiling_bytes: row.bundle_ceiling_bytes.unwrap_or(0).max(0) as u64,
            read_only: row.read_only.unwrap_or(0) != 0,
        },
        None => quota::OrgLimits {
            storage_bytes: env_u64(env, "ARTFCT_DEFAULT_STORAGE_BYTES", DEFAULT_STORAGE_BYTES),
            artifacts_per_month: env_u64(
                env,
                "ARTFCT_DEFAULT_ARTIFACTS_PER_MONTH",
                DEFAULT_ARTIFACTS_PER_MONTH,
            ),
            bundle_ceiling_bytes: env_u64(
                env,
                "ARTFCT_DEFAULT_BUNDLE_CEILING_BYTES",
                DEFAULT_BUNDLE_CEILING_BYTES,
            ),
            read_only: false,
        },
    };
    Ok((
        limits,
        quota::OrgUsage {
            storage_bytes: row.usage_storage_bytes.unwrap_or(0).max(0) as u64,
            artifacts_this_period: row.artifacts_this_period.unwrap_or(0).max(0) as u64,
        },
    ))
}

pub(crate) async fn quota_refusal<D: SqlDb, E: EngineEnv>(
    database: &D,
    env: &E,
    org: &str,
    incoming_bytes: u64,
    kind: quota::AddKind,
) -> EngineResult<Option<EngineResponse>> {
    let (limits, usage) = load_org_limits_and_usage(database, env, org).await?;
    match quota::assert_can_add(&limits, &usage, incoming_bytes, kind) {
        quota::QuotaDecision::Allowed => Ok(None),
        quota::QuotaDecision::QuotaExceeded(reason) => quota_error_response(
            ErrorCode::QuotaExceeded,
            403,
            serde_json::json!({"reason": reason.as_str()}),
        )
        .map(Some),
        quota::QuotaDecision::BundleTooLarge { limit_bytes } => quota_error_response(
            ErrorCode::BundleTooLarge,
            413,
            serde_json::json!({"limit_bytes": limit_bytes}),
        )
        .map(Some),
    }
}

#[derive(Debug, Deserialize)]
struct OrgIdRow {
    #[allow(dead_code)]
    id: String,
}

pub(crate) async fn org_exists<D: SqlDb>(database: &D, org: &str) -> EngineResult<bool> {
    Ok(database
        .query_first::<OrgIdRow>(
            SqlStatement::new("SELECT id FROM orgs WHERE slug = ?").bind_str(org),
        )
        .await?
        .is_some())
}

pub(crate) async fn ensure_org_row<D: SqlDb>(
    database: &D,
    org: &str,
    now: &str,
) -> EngineResult<()> {
    let sql = pick_sql(
        database.dialect(),
        "INSERT OR IGNORE INTO orgs (id, slug, created_at) VALUES (?, ?, ?)",
        "INSERT INTO orgs (id, slug, created_at) VALUES (?, ?, ?) ON CONFLICT DO NOTHING",
    );
    database
        .execute(
            SqlStatement::new(sql)
                .bind_str(org)
                .bind_str(org)
                .bind_str(now),
        )
        .await?;
    Ok(())
}

pub(crate) fn quota_error_response(
    code: ErrorCode,
    status: u16,
    details: Value,
) -> EngineResult<EngineResponse> {
    let message = match code {
        ErrorCode::BundleTooLarge => "The bundle exceeds this organization's per-artifact limit.",
        _ => "This organization has reached a usage limit for new artifacts.",
    };
    let mut definition = build_error_response(code, message, status);
    definition.body["error"]["details"] = details;
    definition.into_response()
}

#[derive(Debug, Deserialize)]
pub(crate) struct OrgLimitsWriteRequest {
    org: String,
    storage_bytes: u64,
    artifacts_per_month: u64,
    bundle_ceiling_bytes: u64,
    read_only: bool,
    #[serde(default)]
    db_docs_per_artifact: Option<u64>,
    #[serde(default)]
    db_bytes_per_org: Option<u64>,
}

pub(crate) fn limits_write_authorized(secret: Option<&str>, authorization: Option<&str>) -> bool {
    authorization_matches(secret, authorization)
}

pub(crate) async fn write_org_limits<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let secret = env.var(LIMITS_WRITE_SECRET_ENV);
    if !limits_write_authorized(secret.as_deref(), authorization) {
        return json_error(ErrorCode::Unauthorized, "Invalid limits credential.", 401);
    }
    let payload = match req.json::<OrgLimitsWriteRequest>().await {
        Ok(payload) => payload,
        Err(_) => return json_error(ErrorCode::InvalidJson, "Invalid JSON request body.", 400),
    };
    if let Err(message) = store::validate_slug(&payload.org) {
        return json_error(ErrorCode::ValidationFailed, &message, 422);
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let org_key = org_quota_lock_key(&payload.org);
    let org_owner = match storage.acquire_content_lock(&org_key).await {
        Ok(owner) => owner,
        Err(store::StoreError::Contention) => return retryable_contention_response(),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let now = Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true);
    let operation: EngineResult<EngineResponse> = async {
        ensure_org_row(storage.database, &payload.org, &now).await?;
        storage
            .database
            .execute(
                SqlStatement::new(
                    "INSERT INTO org_limits (org_id, storage_bytes, artifacts_per_month, bundle_ceiling_bytes, read_only, updated_at, db_docs_per_artifact, db_bytes_per_org) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(org_id) DO UPDATE SET storage_bytes = excluded.storage_bytes, artifacts_per_month = excluded.artifacts_per_month, bundle_ceiling_bytes = excluded.bundle_ceiling_bytes, read_only = excluded.read_only, updated_at = excluded.updated_at, db_docs_per_artifact = COALESCE(excluded.db_docs_per_artifact, org_limits.db_docs_per_artifact), db_bytes_per_org = COALESCE(excluded.db_bytes_per_org, org_limits.db_bytes_per_org)",
                )
                .bind_str(&payload.org)
                .bind_i64(payload.storage_bytes as i64)
                .bind_i64(payload.artifacts_per_month as i64)
                .bind_i64(payload.bundle_ceiling_bytes as i64)
                .bind_i64(i64::from(payload.read_only))
                .bind_str(&now)
                .bind_opt_i64(payload.db_docs_per_artifact.map(|v| v as i64))
                .bind_opt_i64(payload.db_bytes_per_org.map(|v| v as i64)),
            )
            .await?;
        JsonResponseDefinition::json(serde_json::json!({"org": payload.org}), 200).into_response()
    }
    .await;
    let release = storage.release_content_lock(&org_key, &org_owner).await;
    let response = operation?;
    release.map_err(|error| EngineError::new(error.to_string()))?;
    Ok(response)
}

#[derive(Debug, Deserialize)]
pub(crate) struct OrgSettingsWriteRequest {
    org: String,
    public_sharing_allowed: bool,
    #[serde(default)]
    artifact_db_enabled: Option<bool>,
    #[serde(default)]
    external_origins_allowed: Option<bool>,
}

#[derive(Debug, Serialize)]
pub(crate) struct OrgSettingsWriteResponse {
    pub(crate) org: String,
    pub(crate) public_sharing_allowed: bool,
    pub(crate) downgraded: Vec<String>,
}

#[derive(Debug, Deserialize)]
struct DowngradedRow {
    id: String,
}

pub(crate) async fn write_org_settings<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let secret = env.var(LIMITS_WRITE_SECRET_ENV);
    if !limits_write_authorized(secret.as_deref(), authorization) {
        return json_error(ErrorCode::Unauthorized, "Invalid limits credential.", 401);
    }
    let payload = match req.json::<OrgSettingsWriteRequest>().await {
        Ok(payload) => payload,
        Err(_) => return json_error(ErrorCode::InvalidJson, "Invalid JSON request body.", 400),
    };
    if let Err(message) = store::validate_slug(&payload.org) {
        return json_error(ErrorCode::ValidationFailed, &message, 422);
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let org_key = org_quota_lock_key(&payload.org);
    let org_owner = match storage.acquire_content_lock(&org_key).await {
        Ok(owner) => owner,
        Err(store::StoreError::Contention) => return retryable_contention_response(),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let database = storage.database;
    let now = Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true);
    let operation: EngineResult<EngineResponse> = async {
        ensure_org_row(database, &payload.org, &now).await?;
        let downgraded = if payload.public_sharing_allowed {
            Vec::new()
        } else {
            database
                .query_all::<DowngradedRow>(
                    SqlStatement::new(
                        "SELECT a.id AS id FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE o.slug = ? AND a.tier = 'public' AND a.revoked_at IS NULL",
                    )
                    .bind_str(&payload.org),
                )
                .await?
                .into_iter()
                .map(|row| row.id)
                .collect::<Vec<_>>()
        };
        let mut statements = vec![SqlStatement::new(
            "INSERT INTO org_settings (org_id, public_sharing_allowed, updated_at, artifact_db_enabled, external_origins_allowed) VALUES (?, ?, ?, ?, COALESCE(?, 1)) ON CONFLICT(org_id) DO UPDATE SET public_sharing_allowed = excluded.public_sharing_allowed, updated_at = excluded.updated_at, artifact_db_enabled = COALESCE(excluded.artifact_db_enabled, org_settings.artifact_db_enabled), external_origins_allowed = COALESCE(excluded.external_origins_allowed, org_settings.external_origins_allowed)",
        )
        .bind_str(&payload.org)
        .bind_i64(i64::from(payload.public_sharing_allowed))
        .bind_str(&now)
        .bind_opt_i64(payload.artifact_db_enabled.map(i64::from))
        .bind_opt_i64(payload.external_origins_allowed.map(i64::from))];
        if !payload.public_sharing_allowed {
            statements.push(
                SqlStatement::new(
                    "UPDATE artifacts SET tier = 'secure' WHERE org_id = (SELECT id FROM orgs WHERE slug = ?) AND tier = 'public' AND revoked_at IS NULL",
                )
                .bind_str(&payload.org),
            );
        }
        database.batch(statements).await?;
        JsonResponseDefinition::json(
            OrgSettingsWriteResponse {
                org: payload.org.clone(),
                public_sharing_allowed: payload.public_sharing_allowed,
                downgraded,
            },
            200,
        )
        .into_response()
    }
    .await;
    let release = storage.release_content_lock(&org_key, &org_owner).await;
    let response = operation?;
    release.map_err(|error| EngineError::new(error.to_string()))?;
    Ok(response)
}

pub(crate) fn parse_owner_backfill_path(path: &str) -> Option<&str> {
    let org = path
        .strip_prefix("/v1/internal/orgs/")?
        .strip_suffix("/owner-backfill")?;
    (!org.is_empty() && !org.contains('/')).then_some(org)
}

#[derive(Debug, Deserialize)]
pub(crate) struct OwnerBackfillRequest {
    owner_user_id: String,
}

#[derive(Debug, Serialize)]
pub(crate) struct OwnerBackfillResponse {
    pub(crate) org: String,
    pub(crate) updated: usize,
}

pub(crate) async fn owner_backfill<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let secret = env.var(LIMITS_WRITE_SECRET_ENV);
    if !limits_write_authorized(secret.as_deref(), authorization) {
        return json_error(ErrorCode::Unauthorized, "Invalid limits credential.", 401);
    }
    let Some(org) = parse_owner_backfill_path(path) else {
        return json_error(ErrorCode::ArtifactNotFound, "Organization not found.", 404);
    };
    if let Err(message) = store::validate_slug(org) {
        return json_error(ErrorCode::ValidationFailed, &message, 422);
    }
    let payload = match req.json::<OwnerBackfillRequest>().await {
        Ok(payload) if !payload.owner_user_id.trim().is_empty() => payload,
        _ => {
            return json_error(
                ErrorCode::ValidationFailed,
                "A non-empty owner_user_id is required.",
                422,
            )
        }
    };
    let database = env.db();
    let now = Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true);
    let insert_user = pick_sql(
        database.dialect(),
        "INSERT OR IGNORE INTO users (id, created_at) VALUES (?, ?)",
        "INSERT INTO users (id, created_at) VALUES (?, ?) ON CONFLICT DO NOTHING",
    );
    database
        .execute(
            SqlStatement::new(insert_user)
                .bind_str(&payload.owner_user_id)
                .bind_str(&now),
        )
        .await?;
    let update = database
        .execute(
            SqlStatement::new(
                "UPDATE artifacts SET user_id = ? WHERE org_id = ? AND (user_id IS NULL OR user_id = '')",
            )
            .bind_str(&payload.owner_user_id)
            .bind_str(org),
        )
        .await?;
    JsonResponseDefinition::json(
        OwnerBackfillResponse {
            org: org.to_string(),
            updated: update.rows_affected as usize,
        },
        200,
    )
    .into_response()
}

#[derive(Debug, Deserialize)]
struct ArtifactSharingRow {
    tier: String,
    user_id: Option<String>,
}

async fn artifact_visible_to<D: SqlDb>(
    database: &D,
    org: &str,
    artifact_id: &str,
    viewer: &Viewer<'_>,
) -> EngineResult<bool> {
    let row = database
        .query_first::<ArtifactSharingRow>(
            SqlStatement::new(
                "SELECT a.tier AS tier, a.user_id AS user_id FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND o.slug = ? ORDER BY a.row_id LIMIT 1",
            )
            .bind_str(artifact_id)
            .bind_str(org),
        )
        .await?;
    Ok(row.is_some_and(|row| {
        can_view(
            Sharing::from_tier(&row.tier),
            row.user_id.as_deref(),
            viewer,
        )
    }))
}

pub(crate) fn parse_usage_path(path: &str) -> Option<&str> {
    let org = path.strip_prefix("/v1/orgs/")?.strip_suffix("/usage")?;
    (!org.is_empty() && !org.contains('/')).then_some(org)
}

pub(crate) async fn get_org_usage<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let org = parse_usage_path(path).unwrap_or_default();
    let credential = match require_org_scope(authorization, env, "usage:read").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let credential_org = Some(credential.org_id);
    match decide_org_read(credential_org.as_deref(), org) {
        OrgReadDecision::Unauthorized => {
            return json_error(
                ErrorCode::Unauthorized,
                "An organization token is required.",
                401,
            );
        }
        OrgReadDecision::NotFound => {
            return json_error(ErrorCode::ArtifactNotFound, "Organization not found.", 404);
        }
        OrgReadDecision::Allowed => {}
    }
    let database = env.db();
    let usage = load_org_usage(database, org).await?;
    let limits = load_org_limits(database, env, org).await?;
    let now = Utc::now();
    JsonResponseDefinition::json(
        serde_json::json!({
            "storage_bytes": usage.storage_bytes,
            "artifacts_this_period": usage.artifacts_this_period,
            "period_start": quota::month_start(now),
            "period_end": quota::next_month_start(now),
            "limits": {
                "storage_bytes": limits.storage_bytes,
                "artifacts_per_month": limits.artifacts_per_month,
                "bundle_ceiling_bytes": limits.bundle_ceiling_bytes,
                "read_only": limits.read_only,
            },
        }),
        200,
    )
    .into_response()
}

const JWKS_WRITE_SECRET_ENV: &str = "ARTFCT_JWKS_WRITE_SECRET";

pub(crate) fn jwks_write_authorized(secret: Option<&str>, authorization: Option<&str>) -> bool {
    authorization_matches(secret, authorization)
}

pub(crate) fn validate_jwks(jwks: &Jwks) -> bool {
    !jwks.keys.is_empty()
        && jwks
            .keys
            .iter()
            .all(|key| !key.kid.is_empty() && !key.n.is_empty() && !key.e.is_empty())
}

pub(crate) async fn write_jwks<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let secret = env.var(JWKS_WRITE_SECRET_ENV);
    if !jwks_write_authorized(secret.as_deref(), authorization) {
        return json_error(ErrorCode::Unauthorized, "Invalid JWKS credential.", 401);
    }
    let jwks = match req.json::<Jwks>().await {
        Ok(jwks) if validate_jwks(&jwks) => jwks,
        _ => {
            return json_error(
                ErrorCode::ValidationFailed,
                "A JWKS with at least one complete key is required.",
                422,
            );
        }
    };
    env.auth()
        .put_jwks(&serde_json::to_string(&jwks)?)
        .await
        .map_err(EngineError::new)?;
    JsonResponseDefinition::json(serde_json::json!({"keys": jwks.keys.len()}), 200).into_response()
}

pub(crate) async fn revoke_org_artifact<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:delete").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let rest = path.trim_start_matches("/v1/orgs/");
    let Some((org, tail)) = rest.split_once("/artifacts/") else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    let artifact_id = tail.trim_end_matches('/');
    if !is_valid_artifact_id(artifact_id) {
        return json_error(ErrorCode::InvalidArtifactId, "Invalid artifact id.", 400);
    }
    if let Err(message) = store::validate_slug(org) {
        return json_error(ErrorCode::ValidationFailed, &message, 422);
    }
    if org != credential.org_id {
        return json_error(ErrorCode::ArtifactNotFound, "Organization not found.", 404);
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let viewer = Viewer::from_credential(&credential);
    if !artifact_visible_to(storage.database, org, artifact_id, &viewer).await? {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    let updated = storage
        .revoke_artifact(org, &store::ArtifactId(artifact_id.to_string()))
        .await
        .map_err(|error| EngineError::new(error.to_string()))?;
    let Some(item) = updated else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    JsonResponseDefinition::json(
        serde_json::json!({
            "id": item.id.0,
            "org_id": item.org,
            "revoked_at": item.revoked_at,
        }),
        200,
    )
    .into_response()
}

#[derive(Debug, Serialize)]
pub(crate) struct ExportPayload {
    artifacts: Vec<Value>,
    blobs: std::collections::HashMap<String, String>,
}

#[derive(Debug, Deserialize)]
pub(crate) struct ExportRow {
    pub(crate) id: String,
    pub(crate) content_hash: String,
    pub(crate) entrypoint: String,
    pub(crate) created_at: String,
    pub(crate) provenance: Option<String>,
    pub(crate) manifest: String,
}

pub(crate) async fn export_organization<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:read").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let org = path
        .trim_start_matches("/v1/orgs/")
        .trim_end_matches("/export")
        .trim_end_matches('/');
    if let Err(message) = store::validate_slug(org) {
        return json_error(ErrorCode::ValidationFailed, &message, 422);
    }
    if org != credential.org_id {
        return json_error(ErrorCode::ArtifactNotFound, "Organization not found.", 404);
    }
    let database = env.db();
    let viewer = Viewer::from_credential(&credential);
    let reads_private = i64::from(viewer.is_admin() || viewer.reads_private());
    let sql = pick_sql(
        database.dialect(),
        "SELECT a.id, a.content_hash, a.entrypoint, a.created_at, p.payload AS provenance, a.manifest FROM artifacts a LEFT JOIN provenance p ON p.artifact_row_id = a.row_id JOIN orgs o ON o.id = a.org_id WHERE o.slug = ? AND (a.tier IN ('public', 'secure') OR a.user_id = ? OR ? = 1) AND NOT EXISTS (SELECT 1 FROM json_each(a.manifest, '$.files') mf LEFT JOIN files f ON f.artifact_row_id = a.row_id AND f.path = json_extract(mf.value, '$.path') LEFT JOIN blobs b ON b.content_hash = json_extract(mf.value, '$.sha256') WHERE f.artifact_row_id IS NULL OR b.content_hash IS NULL) ORDER BY a.created_at",
        "SELECT a.id, a.content_hash, a.entrypoint, a.created_at, p.payload AS provenance, a.manifest FROM artifacts a LEFT JOIN provenance p ON p.artifact_row_id = a.row_id JOIN orgs o ON o.id = a.org_id WHERE o.slug = ? AND (a.tier IN ('public', 'secure') OR a.user_id = ? OR ? = 1) AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements(a.manifest::jsonb -> 'files') AS mf(value) LEFT JOIN files f ON f.artifact_row_id = a.row_id AND f.path = mf.value ->> 'path' LEFT JOIN blobs b ON b.content_hash = mf.value ->> 'sha256' WHERE f.artifact_row_id IS NULL OR b.content_hash IS NULL) ORDER BY a.created_at",
    );
    let rows = database
        .query_all::<ExportRow>(
            SqlStatement::new(sql)
                .bind_str(org)
                .bind_str(&credential.user_id)
                .bind_i64(reads_private),
        )
        .await?;
    let mut blobs = std::collections::HashMap::new();
    let mut artifacts = Vec::with_capacity(rows.len());
    for row in rows {
        if let Ok(manifest) = serde_json::from_str::<PermanentManifest>(&row.manifest) {
            for file in manifest.files {
                blobs.entry(file.sha256.clone()).or_insert_with(|| {
                    format!(
                        "{}/v1/blobs/{}",
                        env_string(env, "ARTFCT_PUBLIC_BASE_URL", DEFAULT_BASE_URL)
                            .trim_end_matches('/'),
                        file.sha256
                    )
                });
            }
        }
        artifacts.push(export_artifact_entry(&row));
    }
    JsonResponseDefinition::json(ExportPayload { artifacts, blobs }, 200).into_response()
}

pub(crate) fn export_artifact_entry(row: &ExportRow) -> Value {
    serde_json::json!({
        "id": row.id,
        "content_hash": row.content_hash,
        "entrypoint": row.entrypoint,
        "created_at": row.created_at,
        "provenance": row.provenance.as_deref().and_then(|value| serde_json::from_str::<Value>(value).ok()),
    })
}

pub(crate) async fn delete_permanent_artifact<E: EngineEnv>(
    artifact_id: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:delete").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let org = credential.org_id.clone();
    let viewer = Viewer::from_credential(&credential);
    if !artifact_visible_to(storage.database, &org, artifact_id, &viewer).await? {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    match hard_delete_permanent(
        env,
        &storage,
        &org,
        artifact_id,
        credential.actor_id.as_deref(),
    )
    .await?
    {
        HardDeleteOutcome::Deleted => {
            env.events().wake_outbox();
            build_delete_response().into_response()
        }
        HardDeleteOutcome::NotFound => {
            json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404)
        }
        HardDeleteOutcome::LegalHold => legal_hold_response(),
        HardDeleteOutcome::Contention => retryable_contention_response(),
    }
}

pub(crate) fn legal_hold_response() -> EngineResult<EngineResponse> {
    let mut definition = build_error_response(
        ErrorCode::Forbidden,
        "The artifact is under legal hold and cannot be deleted.",
        409,
    );
    definition.body["error"]["details"] = serde_json::json!({"reason": "legal_hold"});
    definition.into_response()
}

pub(crate) enum HardDeleteOutcome {
    Deleted,
    NotFound,
    LegalHold,
    Contention,
}

#[derive(Debug, Deserialize)]
struct ManifestRow {
    manifest: String,
}

pub(crate) async fn artifact_version_hashes<D: SqlDb>(
    database: &D,
    artifact_id: &str,
    org: &str,
) -> EngineResult<Vec<String>> {
    let rows = database
        .query_all::<ManifestRow>(
            SqlStatement::new(
                "SELECT v.manifest AS manifest FROM artifact_versions v JOIN artifacts a ON a.row_id = v.artifact_row_id JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND o.slug = ?",
            )
            .bind_str(artifact_id)
            .bind_str(org),
        )
        .await?;
    let mut hashes = std::collections::BTreeSet::new();
    for row in rows {
        if let Ok(manifest) = serde_json::from_str::<PermanentManifest>(&row.manifest) {
            for file in manifest.files {
                hashes.insert(file.sha256);
            }
        }
    }
    Ok(hashes.into_iter().collect())
}

#[derive(Debug, Deserialize)]
struct ArtifactRowId {
    row_id: String,
}

pub(crate) async fn hard_delete_permanent<E: EngineEnv, D: SqlDb, B: BlobStore>(
    env: &E,
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    org: &str,
    artifact_id: &str,
    actor_id: Option<&str>,
) -> EngineResult<HardDeleteOutcome> {
    let database = storage.database;
    let select = "SELECT (SELECT MAX(legal_hold) FROM artifacts held WHERE held.id = a.id AND held.org_id = a.org_id) AS legal_hold, a.tier AS tier, a.user_id AS user_id FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND o.slug = ? ORDER BY a.row_id LIMIT 1";
    let lock_row = database
        .query_first::<PermanentHashRow>(
            SqlStatement::new(select)
                .bind_str(artifact_id)
                .bind_str(org),
        )
        .await?;
    let Some(lock_row) = lock_row else {
        return Ok(HardDeleteOutcome::NotFound);
    };
    if governance::decide_hard_delete(lock_row.legal_hold != 0)
        == governance::HardDeleteDecision::RefuseLegalHold
    {
        return Ok(HardDeleteOutcome::LegalHold);
    }
    let lock_hashes = artifact_version_hashes(database, artifact_id, org).await?;
    let mut lock_keys = lock_hashes.clone();
    lock_keys.extend(
        database
            .query_all::<ArtifactRowId>(
                SqlStatement::new(
                    "SELECT row_id FROM artifacts WHERE id = ? AND org_id = (SELECT id FROM orgs WHERE slug = ?)",
                )
                .bind_str(artifact_id)
                .bind_str(org),
            )
            .await?
            .iter()
            .map(|row| artifact_lock_key(&row.row_id)),
    );
    let locks = match storage.acquire_content_locks(&lock_keys).await {
        Ok(locks) => locks,
        Err(store::StoreError::Contention) => return Ok(HardDeleteOutcome::Contention),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let recompute_sql = pick_sql(
        database.dialect(),
        "UPDATE blobs SET ref_count = (SELECT COUNT(*) FROM artifact_versions v, json_each(v.manifest, '$.files') mf WHERE json_extract(mf.value, '$.sha256') = blobs.content_hash) WHERE content_hash = ?",
        "UPDATE blobs SET ref_count = (SELECT COUNT(*) FROM artifact_versions v CROSS JOIN LATERAL jsonb_array_elements(v.manifest::jsonb -> 'files') AS mf(value) WHERE mf.value ->> 'sha256' = blobs.content_hash) WHERE content_hash = ?",
    );
    let operation: EngineResult<HardDeleteOutcome> = async {
        let row = database
            .query_first::<PermanentHashRow>(
                SqlStatement::new(select)
                    .bind_str(artifact_id)
                    .bind_str(org),
            )
            .await?;
        let Some(row) = row else {
            return Ok(HardDeleteOutcome::NotFound);
        };
        if governance::decide_hard_delete(row.legal_hold != 0)
            == governance::HardDeleteDecision::RefuseLegalHold
        {
            return Ok(HardDeleteOutcome::LegalHold);
        }
        if artifact_version_hashes(database, artifact_id, org).await? != lock_hashes {
            return Ok(HardDeleteOutcome::Contention);
        }
        let mut statements = vec![
            SqlStatement::new("DELETE FROM version_files WHERE version_id IN (SELECT id FROM artifact_versions WHERE artifact_row_id IN (SELECT row_id FROM artifacts WHERE id = ? AND org_id = (SELECT id FROM orgs WHERE slug = ?)))")
                .bind_str(artifact_id)
                .bind_str(org),
            SqlStatement::new("DELETE FROM artifact_versions WHERE artifact_row_id IN (SELECT row_id FROM artifacts WHERE id = ? AND org_id = (SELECT id FROM orgs WHERE slug = ?))")
                .bind_str(artifact_id)
                .bind_str(org),
            SqlStatement::new("DELETE FROM files WHERE artifact_row_id IN (SELECT row_id FROM artifacts WHERE id = ? AND org_id = (SELECT id FROM orgs WHERE slug = ?))")
                .bind_str(artifact_id)
                .bind_str(org),
            SqlStatement::new("DELETE FROM provenance WHERE artifact_row_id IN (SELECT row_id FROM artifacts WHERE id = ? AND org_id = (SELECT id FROM orgs WHERE slug = ?))")
                .bind_str(artifact_id)
                .bind_str(org),
            SqlStatement::new("DELETE FROM artifacts WHERE id = ? AND org_id = (SELECT id FROM orgs WHERE slug = ?)")
                .bind_str(artifact_id)
                .bind_str(org),
        ];
        statements.extend(crate::artifact_db_routes::delete_all_statements(
            org,
            artifact_id,
        ));
        for hash in &lock_hashes {
            statements.push(SqlStatement::new(recompute_sql).bind_str(hash));
        }
        statements.push(governance_audit_statement(
            org,
            governance::AuditEventType::ArtifactHardDeleted,
            artifact_id,
        ));
        let visibility_snapshot =
            Sharing::from_tier(&sharing::honoured_tier(env, row.tier.clone())).as_str();
        let occurred_at = events::now_utc_iso_millis();
        statements.push(outbox_artifact_deleted_statement(
            org,
            artifact_id,
            visibility_snapshot,
            row.user_id.as_deref(),
            actor_id,
            &occurred_at,
        ));
        storage
            .execute_batch(statements)
            .await
            .map_err(|error| EngineError::new(error.to_string()))?;
        for hash in &lock_hashes {
            release_blob_if_unreferenced(storage, hash).await?;
        }
        Ok(HardDeleteOutcome::Deleted)
    }
    .await;
    let release_result = storage.release_content_locks(&locks).await;
    let outcome = operation?;
    release_result.map_err(|error| EngineError::new(error.to_string()))?;
    Ok(outcome)
}

pub(crate) async fn release_blob_if_unreferenced<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    content_hash: &str,
) -> EngineResult<()> {
    let count = storage
        .database
        .query_first::<BlobReferenceRow>(
            SqlStatement::new("SELECT ref_count AS count FROM blobs WHERE content_hash = ?")
                .bind_str(content_hash),
        )
        .await?
        .map(|value| value.count)
        .unwrap_or(0);
    if count == 0 {
        delete_object_then_metadata(
            || async {
                storage
                    .bucket
                    .delete(&format!("blobs/{content_hash}"))
                    .await
                    .map_err(EngineError::new)
            },
            || async {
                storage
                    .database
                    .execute(
                        SqlStatement::new("DELETE FROM blobs WHERE content_hash = ?")
                            .bind_str(content_hash),
                    )
                    .await?;
                Ok(())
            },
        )
        .await?;
    }
    Ok(())
}

/// Batched form of [`release_blob_if_unreferenced`] for a manifest-sized
/// hash set: one chunked ref-count lookup, then object deletes followed
/// by chunked metadata deletes for the hashes at zero. Per-blob ordering
/// is preserved (every object goes before any metadata row, as the
/// singular form deletes each object before its own row).
pub(crate) async fn release_blobs_if_unreferenced<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    hashes: &[String],
) -> EngineResult<()> {
    #[derive(Deserialize)]
    struct BlobCountRow {
        content_hash: String,
        ref_count: i64,
    }
    let mut counts: std::collections::HashMap<String, i64> = std::collections::HashMap::new();
    for chunk in hashes.chunks(30) {
        let placeholders = vec!["?"; chunk.len()].join(",");
        let mut stmt = SqlStatement::new(format!(
            "SELECT content_hash, ref_count FROM blobs WHERE content_hash IN ({placeholders})"
        ));
        for hash in chunk {
            stmt = stmt.bind_str(hash);
        }
        for row in storage.database.query_all::<BlobCountRow>(stmt).await? {
            counts.insert(row.content_hash, row.ref_count);
        }
    }
    let mut zero: Vec<String> = Vec::new();
    for hash in hashes {
        if counts.get(hash).copied().unwrap_or(0) == 0 && !zero.contains(hash) {
            zero.push(hash.clone());
        }
    }
    for hash in &zero {
        storage
            .bucket
            .delete(&format!("blobs/{hash}"))
            .await
            .map_err(EngineError::new)?;
    }
    for chunk in zero.chunks(30) {
        let placeholders = vec!["?"; chunk.len()].join(",");
        let mut stmt = SqlStatement::new(format!(
            "DELETE FROM blobs WHERE content_hash IN ({placeholders})"
        ));
        for hash in chunk {
            stmt = stmt.bind_str(hash);
        }
        storage.database.execute(stmt).await?;
    }
    Ok(())
}

pub(crate) async fn delete_object_then_metadata<
    DeleteObject,
    DeleteObjectFuture,
    DeleteMetadata,
    DeleteMetadataFuture,
>(
    delete_object: DeleteObject,
    delete_metadata: DeleteMetadata,
) -> EngineResult<()>
where
    DeleteObject: FnOnce() -> DeleteObjectFuture,
    DeleteObjectFuture: std::future::Future<Output = EngineResult<()>>,
    DeleteMetadata: FnOnce() -> DeleteMetadataFuture,
    DeleteMetadataFuture: std::future::Future<Output = EngineResult<()>>,
{
    delete_object().await?;
    delete_metadata().await?;
    Ok(())
}

pub(crate) fn governance_audit_statement(
    org: &str,
    event_type: governance::AuditEventType,
    artifact_id: &str,
) -> SqlStatement {
    SqlStatement::new(
        "INSERT INTO audit_events (id, org_id, event_type, payload, created_at) VALUES (?, ?, ?, ?, ?)",
    )
    .bind_str(Uuid::new_v4().simple().to_string())
    .bind_str(org)
    .bind_str(event_type.wire_name())
    .bind_str(serde_json::json!({"org": org, "artifact_id": artifact_id}).to_string())
    .bind_str(Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true))
}

#[derive(Debug, Deserialize)]
struct BlobContentTypeRow {
    content_type: String,
}

pub(crate) async fn download_export_blob<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:read").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let hash = path.trim_start_matches("/v1/blobs/");
    if hash.len() != 64
        || !hash
            .bytes()
            .all(|byte| byte.is_ascii_hexdigit() && !byte.is_ascii_uppercase())
    {
        return json_error(ErrorCode::InvalidArtifactId, "Invalid blob hash.", 400);
    }
    let database = env.db();
    let org = credential.org_id.clone();
    let viewer = Viewer::from_credential(&credential);
    let reads_private = i64::from(viewer.is_admin() || viewer.reads_private());
    let sql = pick_sql(
        database.dialect(),
        "SELECT 1 AS present FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN files requested ON requested.artifact_row_id = a.row_id AND requested.content_hash = ? WHERE o.slug = ? AND (a.tier IN ('public', 'secure') OR a.user_id = ? OR ? = 1) AND a.expires_at IS NULL AND NOT EXISTS (SELECT 1 FROM json_each(a.manifest, '$.files') mf LEFT JOIN files complete ON complete.artifact_row_id = a.row_id AND complete.path = json_extract(mf.value, '$.path') LEFT JOIN blobs b ON b.content_hash = json_extract(mf.value, '$.sha256') WHERE complete.artifact_row_id IS NULL OR b.content_hash IS NULL) LIMIT 1",
        "SELECT 1 AS present FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN files requested ON requested.artifact_row_id = a.row_id AND requested.content_hash = ? WHERE o.slug = ? AND (a.tier IN ('public', 'secure') OR a.user_id = ? OR ? = 1) AND a.expires_at IS NULL AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements(a.manifest::jsonb -> 'files') AS mf(value) LEFT JOIN files complete ON complete.artifact_row_id = a.row_id AND complete.path = mf.value ->> 'path' LEFT JOIN blobs b ON b.content_hash = mf.value ->> 'sha256' WHERE complete.artifact_row_id IS NULL OR b.content_hash IS NULL) LIMIT 1",
    );
    if database
        .query_first::<PresenceRow>(
            SqlStatement::new(sql)
                .bind_str(hash)
                .bind_str(&org)
                .bind_str(&credential.user_id)
                .bind_i64(reads_private),
        )
        .await?
        .is_none()
    {
        return json_error(ErrorCode::ArtifactNotFound, "Blob not found.", 404);
    }
    let Some(object) = env
        .blobs()
        .get(&format!("blobs/{hash}"))
        .await
        .map_err(EngineError::new)?
    else {
        return json_error(ErrorCode::ArtifactNotFound, "Blob not found.", 404);
    };
    let content_type = match object.content_type {
        Some(ct) if !ct.is_empty() => ct,
        _ => database
            .query_first::<BlobContentTypeRow>(
                SqlStatement::new("SELECT content_type FROM blobs WHERE content_hash = ?")
                    .bind_str(hash),
            )
            .await?
            .map(|row| row.content_type)
            .unwrap_or_else(|| "application/octet-stream".to_string()),
    };
    let mut response = EngineResponse::from_bytes(object.bytes, 200);
    response.set_header("Content-Type", content_type);
    Ok(response)
}

#[derive(Debug, Deserialize)]
pub(crate) struct BlobReferenceRow {
    pub(crate) count: i64,
}

#[cfg(test)]
mod usage_sql_tests {
    use super::{ORG_ARTIFACTS_PERIOD_USAGE_SQL, ORG_STORAGE_USAGE_SQL, ORG_STORAGE_USAGE_SQL_PG};

    #[test]
    fn usage_sql_excludes_revoked_artifacts() {
        assert!(ORG_STORAGE_USAGE_SQL.contains("a.revoked_at IS NULL"));
        assert!(ORG_STORAGE_USAGE_SQL_PG.contains("a.revoked_at IS NULL"));
        assert!(ORG_ARTIFACTS_PERIOD_USAGE_SQL.contains("revoked_at IS NULL"));
        assert_eq!(
            ORG_STORAGE_USAGE_SQL.matches("revoked_at IS NULL").count(),
            1
        );
        assert_eq!(
            ORG_STORAGE_USAGE_SQL_PG
                .matches("revoked_at IS NULL")
                .count(),
            1
        );
        assert_eq!(
            ORG_ARTIFACTS_PERIOD_USAGE_SQL
                .matches("revoked_at IS NULL")
                .count(),
            1
        );
    }
}
