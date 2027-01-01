//! Artifact versioning endpoints (RUB-437): publish, list, read and restore
//! versions of a permanent artifact.

use super::*;
use crate::events::regulated_mode_enabled;
use crate::sharing::{self, can_view, honoured_tier, EditAccess, Sharing, Viewer};

#[derive(Debug, Serialize)]
pub(crate) struct ArtifactVersionResponse {
    pub(crate) id: String,
    pub(crate) version: u32,
    pub(crate) url: String,
    pub(crate) created: bool,
    pub(crate) missing_files: Vec<String>,
    pub(crate) tier: ArtifactTier,
    pub(crate) sharing: Sharing,
    pub(crate) title: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(crate) handoff_version: Option<u64>,
}

#[derive(Debug, Serialize)]
pub(crate) struct ArtifactVersion {
    pub(crate) version: u32,
    pub(crate) created_at: String,
    pub(crate) created_by: Option<String>,
    pub(crate) agent: Option<String>,
    pub(crate) title: Option<String>,
    pub(crate) description: Option<String>,
    pub(crate) content_hash: String,
    pub(crate) current: bool,
    pub(crate) restored_from: Option<u32>,
}

#[derive(Debug, Serialize)]
pub(crate) struct ArtifactVersionList {
    pub(crate) id: String,
    pub(crate) current_version: u32,
    pub(crate) versions: Vec<ArtifactVersion>,
}

#[derive(Debug, Deserialize)]
pub(crate) struct VersionRow {
    pub(crate) id: String,
    pub(crate) version: i64,
    pub(crate) created_at: String,
    pub(crate) created_by: Option<String>,
    pub(crate) agent: Option<String>,
    pub(crate) repo_url: Option<String>,
    pub(crate) commit_sha: Option<String>,
    pub(crate) title: Option<String>,
    pub(crate) description: Option<String>,
    pub(crate) content_hash: String,
    pub(crate) manifest: String,
    pub(crate) entrypoint: Option<String>,
    pub(crate) provenance: String,
    pub(crate) restored_from: Option<i64>,
}

#[derive(Debug, Clone, Deserialize)]
pub(crate) struct LiveArtifactRow {
    pub(crate) row_id: String,
    pub(crate) org_id: String,
    pub(crate) content_hash: String,
    pub(crate) current_version: i64,
    pub(crate) user_id: Option<String>,
    /// The tier this deployment honours ([`honoured_tier`]).
    pub(crate) tier: String,
    /// The tier in the row, for a write guard that compares against the row.
    pub(crate) stored_tier: String,
    pub(crate) edit_access: String,
    pub(crate) title: Option<String>,
    pub(crate) description: Option<String>,
}

#[derive(Debug, Deserialize)]
pub(crate) struct HighestVersionRow {
    pub(crate) highest: i64,
}

pub(crate) fn parse_version_path(path: &str) -> Option<(&str, Option<u32>, bool)> {
    let rest = path.strip_prefix("/v1/artifacts/")?;
    let (id, tail) = rest.split_once('/')?;
    if id.is_empty() || !store::is_permanent_id(id) {
        return None;
    }
    let tail = tail
        .strip_prefix("versions")
        .filter(|suffix| suffix.is_empty() || suffix.starts_with('/'))?;
    if tail.is_empty() {
        return Some((id, None, false));
    }
    let segments = tail.trim_start_matches('/').split('/').collect::<Vec<_>>();
    match segments.as_slice() {
        [number] => Some((id, Some(parse_version_number(number)?), false)),
        [number, "restore"] => Some((id, Some(parse_version_number(number)?), true)),
        _ => None,
    }
}

fn parse_version_number(value: &str) -> Option<u32> {
    let parsed = value.parse::<u32>().ok()?;
    (parsed >= 1).then_some(parsed)
}

pub(crate) fn decide_version_publish(
    sharing: Sharing,
    edit_access: EditAccess,
    owner_user_id: Option<&str>,
    viewer: &Viewer<'_>,
    same_org: bool,
) -> bool {
    sharing::can_publish_version(sharing, edit_access, owner_user_id, viewer, same_org)
}

pub(crate) fn should_promote(version: u32, current_version: u32) -> bool {
    version > current_version
}

pub(crate) fn next_version(highest: Option<u32>) -> u32 {
    highest.unwrap_or(0) + 1
}

pub(crate) fn is_version_conflict(message: &str) -> bool {
    (message.contains("UNIQUE constraint failed")
        || message.contains("duplicate key value violates unique constraint")
        || message.contains("23505"))
        && message.contains("artifact_versions")
}

pub(crate) fn tier_from_database(value: &str) -> ArtifactTier {
    match value {
        "public" => ArtifactTier::Public,
        "secure" => ArtifactTier::Secure,
        _ => ArtifactTier::Private,
    }
}

#[allow(clippy::too_many_arguments, reason = "one flat response body")]
pub(crate) fn build_version_response(
    id: &str,
    base_url: &str,
    version: u32,
    created: bool,
    missing_files: Vec<String>,
    tier: ArtifactTier,
    sharing: Sharing,
    title: Option<&str>,
) -> ArtifactVersionResponse {
    ArtifactVersionResponse {
        id: id.to_string(),
        version,
        url: format!("{}/p/{id}/", base_url.trim_end_matches('/')),
        created,
        missing_files,
        tier,
        sharing,
        title: title.map(str::to_string),
        handoff_version: None,
    }
}

pub(crate) fn build_artifact_version(row: &VersionRow, current_version: u32) -> ArtifactVersion {
    let version = row.version.max(1) as u32;
    ArtifactVersion {
        version,
        created_at: row.created_at.clone(),
        created_by: row.created_by.clone(),
        agent: row.agent.clone(),
        title: row.title.clone(),
        description: row.description.clone(),
        content_hash: row.content_hash.clone(),
        current: version == current_version,
        restored_from: row.restored_from.map(|value| value as u32),
    }
}

pub(crate) fn build_version_list(
    id: &str,
    current_version: u32,
    versions: Vec<ArtifactVersion>,
) -> ArtifactVersionList {
    ArtifactVersionList {
        id: id.to_string(),
        current_version,
        versions,
    }
}

/// Acquire the artifact row's database write lock in the same transaction
/// as promotion, before checking the approval. Sharing mutations do not use
/// the blob locks and do not increment current_version. A check outside this
/// transaction can therefore be stale even under the artifact content lock.
/// D1 batches are atomic; the no-op UPDATE also prevents a concurrent
/// PostgreSQL sharing update between the predicate and the promotion.
pub(crate) fn public_overwrite_transaction_guard(
    row_id: &str,
    now: &str,
    expected_sharing: Option<&str>,
    expected_title: Option<&str>,
    regulated: bool,
) -> Vec<SqlStatement> {
    let lock = SqlStatement::new(
        "UPDATE artifacts SET current_version = current_version WHERE row_id = ?",
    )
    .bind_str(row_id);
    let mut predicate = "revoked_at IS NULL".to_string();
    let title_check = !regulated && expected_sharing == Some("public") && expected_title.is_some();
    if !regulated && expected_sharing != Some("public") {
        predicate.push_str(" AND tier <> 'public'");
    } else if title_check {
        predicate.push_str(" AND (tier <> 'public' OR COALESCE(title, '') = ?)");
    }
    // A failed guard rolls the entire batch back, including files, version
    // rows, reference counts, handoff state and the outbox. Use a distinct
    // NOT NULL constraint, as the base and cross-org guards already do.
    let guard = SqlStatement::new(format!(
        "INSERT INTO artifact_versions (id, artifact_row_id, version, created_at, manifest) SELECT 'public-overwrite-guard', ?, -1, ?, NULL WHERE NOT EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND {predicate})"
    ))
    .bind_str(row_id)
    .bind_str(now)
    .bind_str(row_id);
    let guard = if title_check {
        guard.bind_str(expected_title.expect("title check requires a title"))
    } else {
        guard
    };
    vec![lock, guard]
}

pub(crate) fn is_public_overwrite_guard_violation(message: &str) -> bool {
    (message.contains("NOT NULL constraint failed")
        && message.contains("artifact_versions.manifest"))
        || (message.contains("null value in column \"manifest\"")
            && message.contains("artifact_versions"))
}

pub(crate) fn public_overwrite_refusal(
    message: &str,
    details: Value,
) -> EngineResult<EngineResponse> {
    let mut definition = build_error_response(ErrorCode::VersionConflict, message, 409);
    definition.body["error"]["details"] = details;
    definition.into_response()
}

/// Even if sharing changed again after a transaction refused, return a
/// non-retryable approval conflict, not an automatic retry of the same write.
pub(crate) async fn public_overwrite_commit_refusal<E: EngineEnv>(
    env: &E,
    caller_org: &str,
    artifact_id: &str,
    expected_row_id: &str,
    viewer: &Viewer<'_>,
    expected_sharing: Option<&str>,
    expected_title: Option<&str>,
) -> EngineResult<EngineResponse> {
    // Metadata may have changed again after the failed batch. Never read
    // through the owner's org directly: a former public editor may now
    // have lost visibility or write access altogether.
    let Some((live, same_org)) = version_target(env, caller_org, artifact_id, viewer).await? else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    if live.row_id != expected_row_id {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    let sharing = Sharing::from_tier(&live.tier);
    if !decide_version_publish(
        sharing,
        EditAccess::from_stored(&live.edit_access),
        live.user_id.as_deref(),
        viewer,
        same_org,
    ) {
        return json_error(
            ErrorCode::Forbidden,
            "You may not publish a new version of this artifact.",
            403,
        );
    }
    if let Err((message, details)) = check_public_overwrite_guard(
        sharing,
        live.title.as_deref(),
        expected_sharing,
        expected_title,
    ) {
        return public_overwrite_refusal(&message, details);
    }
    public_overwrite_refusal(
        "The artifact's sharing changed during this write. Read get_artifact again and confirm the current audience with the person before retrying.",
        serde_json::json!({
            "reason": "public_overwrite_requires_confirmation",
        }),
    )
}

pub(crate) fn promotion_statements(
    row_id: &str,
    version_id: &str,
    version: u32,
    current_version: u32,
    updated_at: &str,
    require_public_edit: bool,
    expected_base_version: Option<u32>,
) -> Vec<SqlStatement> {
    let clear_expiry =
        SqlStatement::new("UPDATE artifact_versions SET expires_at = NULL WHERE id = ?")
            .bind_str(version_id);
    if expected_base_version.is_none() && !should_promote(version, current_version) {
        return vec![clear_expiry];
    }
    let mut guard = String::new();
    if require_public_edit {
        guard.push_str(" AND tier = 'public' AND edit_access = 'edit'");
    }
    if expected_base_version.is_some() {
        guard.push_str(" AND current_version = ?");
    }
    let version_i64 = version as i64;
    let bind_expected = |stmt: SqlStatement| -> SqlStatement {
        if let Some(expected) = expected_base_version {
            stmt.bind_i64(expected as i64)
        } else {
            stmt
        }
    };
    let mut statements = Vec::with_capacity(7);
    if let Some(expected) = expected_base_version {
        statements.push(stale_base_guard_statement(row_id, expected));
    }
    statements.push(
        bind_expected(SqlStatement::new(format!(
            "DELETE FROM files WHERE artifact_row_id = ? AND EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND current_version < ?{guard})"
        ))
        .bind_str(row_id)
        .bind_str(row_id)
        .bind_i64(version_i64)),
    );
    statements.push(
        bind_expected(SqlStatement::new(format!(
            "INSERT INTO files (artifact_row_id, path, content_hash, content_type, size_bytes) SELECT ?, vf.path, vf.content_hash, vf.content_type, vf.size_bytes FROM version_files vf WHERE vf.version_id = ? AND EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND current_version < ?{guard})"
        ))
        .bind_str(row_id)
        .bind_str(version_id)
        .bind_str(row_id)
        .bind_i64(version_i64)),
    );
    statements.push(
        bind_expected(SqlStatement::new(format!(
            "DELETE FROM provenance WHERE artifact_row_id = ? AND EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND current_version < ?{guard})"
        ))
        .bind_str(row_id)
        .bind_str(row_id)
        .bind_i64(version_i64)),
    );
    statements.push(
        bind_expected(SqlStatement::new(format!(
            "INSERT INTO provenance (artifact_row_id, agent, repo_url, commit_sha, payload) SELECT ?, v.agent, v.repo_url, v.commit_sha, v.provenance FROM artifact_versions v WHERE v.id = ? AND EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND current_version < ?{guard})"
        ))
        .bind_str(row_id)
        .bind_str(version_id)
        .bind_str(row_id)
        .bind_i64(version_i64)),
    );
    statements.push(
        bind_expected(SqlStatement::new(format!(
            "UPDATE artifacts SET content_hash = (SELECT content_hash FROM artifact_versions WHERE id = ?), entrypoint = (SELECT entrypoint FROM artifact_versions WHERE id = ?), manifest = (SELECT manifest FROM artifact_versions WHERE id = ?), title = (SELECT title FROM artifact_versions WHERE id = ?), description = (SELECT description FROM artifact_versions WHERE id = ?), current_version = (SELECT version FROM artifact_versions WHERE id = ?), updated_at = ? WHERE row_id = ? AND current_version < ?{guard}"
        ))
        .bind_str(version_id)
        .bind_str(version_id)
        .bind_str(version_id)
        .bind_str(version_id)
        .bind_str(version_id)
        .bind_str(version_id)
        .bind_str(updated_at)
        .bind_str(row_id)
        .bind_i64(version_i64)),
    );
    statements.push(clear_expiry);
    statements
}

pub(crate) async fn live_artifact<E: EngineEnv>(
    env: &E,
    org: &str,
    artifact_id: &str,
) -> EngineResult<Option<LiveArtifactRow>> {
    let row = env
        .db()
        .query_first::<LiveArtifactRow>(
            SqlStatement::new(
                "SELECT row_id, org_id, content_hash, current_version, user_id, tier, tier AS stored_tier, edit_access, title, description FROM artifacts WHERE id = ? AND org_id = ? AND revoked_at IS NULL ORDER BY row_id LIMIT 1",
            )
            .bind_str(artifact_id)
            .bind_str(org),
        )
        .await?;
    Ok(row.map(|row| LiveArtifactRow {
        tier: honoured_tier(env, row.tier),
        ..row
    }))
}

pub(crate) fn cross_org_edit_allowed(sharing: Sharing, edit_access: EditAccess) -> bool {
    sharing == Sharing::Public && edit_access == EditAccess::Edit
}

pub(crate) fn cross_org_write_guard(same_org: bool) -> Option<&'static str> {
    (!same_org).then_some(
        "EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND tier = 'public' AND edit_access = 'edit' AND revoked_at IS NULL)",
    )
}

pub(crate) fn is_cross_org_guard_violation(message: &str) -> bool {
    (message.contains("NOT NULL constraint failed")
        && message.contains("artifact_versions.version"))
        || (message.contains("null value in column \"version\"")
            && message.contains("artifact_versions"))
}

pub(crate) fn is_stale_base_guard_violation(message: &str) -> bool {
    (message.contains("NOT NULL constraint failed")
        && message.contains("artifact_versions.created_at"))
        || (message.contains("null value in column \"created_at\"")
            && message.contains("artifact_versions"))
}

pub(crate) fn stale_base_guard_statement(row_id: &str, expected_base: u32) -> SqlStatement {
    SqlStatement::new(
        "INSERT INTO artifact_versions (id, artifact_row_id, version, created_at) SELECT 'stale-base-guard', ?, -1, NULL WHERE NOT EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND current_version = ?)",
    )
    .bind_str(row_id)
    .bind_str(row_id)
    .bind_i64(expected_base as i64)
}

pub(crate) fn cross_org_guard_statement(row_id: &str, now: &str, condition: &str) -> SqlStatement {
    SqlStatement::new(format!(
        "INSERT INTO artifact_versions (id, artifact_row_id, version, created_at) SELECT 'cross-org-guard', ?, NULL, ? WHERE NOT ({condition})"
    ))
    .bind_str(row_id)
    .bind_str(now)
    .bind_str(row_id)
}

pub(crate) fn select_version_target(
    same_org_row: Option<LiveArtifactRow>,
    other_org_row: Option<LiveArtifactRow>,
    viewer: &Viewer<'_>,
) -> Option<(LiveArtifactRow, bool)> {
    if let Some(row) = same_org_row {
        if can_view(
            Sharing::from_tier(&row.tier),
            row.user_id.as_deref(),
            viewer,
        ) {
            return Some((row, true));
        }
    }
    let other = other_org_row?;
    cross_org_edit_allowed(
        Sharing::from_tier(&other.tier),
        EditAccess::from_stored(&other.edit_access),
    )
    .then_some((other, false))
}

pub(crate) async fn version_target<E: EngineEnv>(
    env: &E,
    org: &str,
    artifact_id: &str,
    viewer: &Viewer<'_>,
) -> EngineResult<Option<(LiveArtifactRow, bool)>> {
    let same_org = live_artifact(env, org, artifact_id).await?;
    let same_org_visible = same_org.as_ref().is_some_and(|row| {
        can_view(
            Sharing::from_tier(&row.tier),
            row.user_id.as_deref(),
            viewer,
        )
    });
    if same_org_visible {
        return Ok(select_version_target(same_org, None, viewer));
    }
    if regulated_mode_enabled(env) {
        return Ok(None);
    }
    let other_org = env
        .db()
        .query_first::<LiveArtifactRow>(
            SqlStatement::new(
                "SELECT row_id, org_id, content_hash, current_version, user_id, tier, tier AS stored_tier, edit_access, title, description FROM artifacts WHERE id = ? AND tier = 'public' AND edit_access = 'edit' AND revoked_at IS NULL ORDER BY row_id LIMIT 1",
            )
            .bind_str(artifact_id),
        )
        .await?;
    Ok(select_version_target(None, other_org, viewer))
}

const VERSION_COLUMNS: &str = "id, version, created_at, created_by, agent, repo_url, commit_sha, title, description, content_hash, manifest, entrypoint, provenance, restored_from";

pub(crate) async fn get_version<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let Some((artifact_id, version, restore)) = parse_version_path(path) else {
        return not_found_response();
    };
    if restore {
        return not_found_response();
    }
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:read").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let Some(artifact) = live_artifact(env, &credential.org_id, artifact_id).await? else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    let viewer = Viewer::from_credential(&credential);
    if !can_view(
        Sharing::from_tier(&artifact.tier),
        artifact.user_id.as_deref(),
        &viewer,
    ) {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    match version {
        None => list_versions(&storage, artifact_id, &artifact).await,
        Some(number) => get_one_version(&storage, number, &artifact).await,
    }
}

async fn list_versions<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    artifact_id: &str,
    artifact: &LiveArtifactRow,
) -> EngineResult<EngineResponse> {
    let rows = storage
        .database
        .query_all::<VersionRow>(
            SqlStatement::new(format!(
                "SELECT {VERSION_COLUMNS} FROM artifact_versions WHERE artifact_row_id = ? AND expires_at IS NULL ORDER BY version DESC"
            ))
            .bind_str(&artifact.row_id),
        )
        .await?;
    let current_version = artifact.current_version.max(1) as u32;
    let versions = rows
        .iter()
        .map(|row| build_artifact_version(row, current_version))
        .collect();
    JsonResponseDefinition::json(
        build_version_list(artifact_id, current_version, versions),
        200,
    )
    .into_response()
}

pub(crate) async fn load_version<D: SqlDb>(
    database: &D,
    row_id: &str,
    version: u32,
) -> EngineResult<Option<VersionRow>> {
    database
        .query_first::<VersionRow>(
            SqlStatement::new(format!(
                "SELECT {VERSION_COLUMNS} FROM artifact_versions WHERE artifact_row_id = ? AND version = ? AND expires_at IS NULL LIMIT 1"
            ))
            .bind_str(row_id)
            .bind_i64(version as i64),
        )
        .await
        .map_err(Into::into)
}

async fn get_one_version<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    version: u32,
    artifact: &LiveArtifactRow,
) -> EngineResult<EngineResponse> {
    let Some(row) = load_version(storage.database, &artifact.row_id, version).await? else {
        return json_error(ErrorCode::VersionNotFound, "Version not found.", 404);
    };
    let current_version = artifact.current_version.max(1) as u32;
    JsonResponseDefinition::json(build_artifact_version(&row, current_version), 200).into_response()
}

/// Enforces explicit confirmation before overwriting a live `public` artifact.
/// `team` and `private` artifacts require no extra confirmation.
pub(crate) fn check_public_overwrite_guard(
    live_sharing: Sharing,
    live_title: Option<&str>,
    expected_sharing: Option<&str>,
    expected_title: Option<&str>,
) -> std::result::Result<(), (String, Value)> {
    if live_sharing != Sharing::Public {
        return Ok(());
    }
    if expected_sharing != Some("public") {
        return Err((
            "This artifact is shared publicly. Read get_artifact again and obtain the person's approval for the public audience if not already approved. Then pass expected_sharing: \"public\" to confirm the overwrite.".to_string(),
            serde_json::json!({
                "reason": "public_overwrite_requires_confirmation",
                "live_sharing": "public",
                "live_title": live_title,
            }),
        ));
    }
    if let Some(expected) = expected_title {
        if live_title.unwrap_or("") != expected {
            return Err((
                "expected_title does not match the live public artifact title. Read get_artifact and confirm the intended public page with the person before retrying.".to_string(),
                serde_json::json!({
                    "reason": "public_overwrite_requires_confirmation",
                    "live_sharing": "public",
                    "live_title": live_title,
                    "expected_title": expected,
                }),
            ));
        }
    }
    Ok(())
}

/// Merges a partial patch (`patch_files` + `remove` paths) onto an existing
/// version's `PermanentManifest`, returning a validated `(PermanentManifest, bundle_hash)`
/// by reusing `validate_permanent_manifest`. Untouched files retain their exact
/// SHA-256 hashes and metadata.
pub(crate) fn merge_patch_manifest(
    base: &PermanentManifest,
    patch_files: &[Value],
    remove: &[String],
    entrypoint_override: Option<&str>,
    db_override: Option<Value>,
) -> std::result::Result<(PermanentManifest, String), ErrorCode> {
    let mut by_path: std::collections::BTreeMap<String, Value> = base
        .files
        .iter()
        .map(|file| {
            (
                file.path.clone(),
                serde_json::json!({
                    "path": file.path,
                    "sha256": file.sha256,
                    "content_type": file.content_type,
                    "size_bytes": file.size_bytes,
                }),
            )
        })
        .collect();

    for path in remove {
        if path.is_empty()
            || path.starts_with('/')
            || path.contains('\\')
            || path
                .split('/')
                .any(|seg| seg.is_empty() || seg == "." || seg == "..")
            || crate::artifact_db::is_reserved_bundle_path(path)
        {
            return Err(ErrorCode::ValidationFailed);
        }
        by_path.remove(path);
    }

    for entry in patch_files {
        let Some(path) = entry.get("path").and_then(Value::as_str) else {
            return Err(ErrorCode::ValidationFailed);
        };
        by_path.insert(path.to_string(), entry.clone());
    }

    let entrypoint = entrypoint_override
        .filter(|value| !value.is_empty())
        .unwrap_or(&base.entrypoint);
    if !by_path.contains_key(entrypoint) {
        return Err(ErrorCode::ValidationFailed);
    }

    let mut manifest_obj = serde_json::json!({
        "entrypoint": entrypoint,
        "files": by_path.into_values().collect::<Vec<_>>(),
        "external_origins": base.external_origins,
        "unsafe_eval": base.unsafe_eval,
    });
    if let Some(db) = db_override {
        if !db.is_null() {
            manifest_obj["db"] = db;
        }
    } else if let Some(existing_db) = &base.db {
        manifest_obj["db"] = serde_json::to_value(existing_db).unwrap_or(Value::Null);
    }

    validate_permanent_manifest(&serde_json::json!({ "manifest": manifest_obj }))
}

pub(crate) async fn post_version<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let Some((artifact_id, version, restore)) = parse_version_path(path) else {
        return not_found_response();
    };
    match (version, restore) {
        (None, false) => create_version(artifact_id, req, env).await,
        (Some(number), true) => restore_version(artifact_id, number, req, env).await,
        _ => not_found_response(),
    }
}

const VERSION_METADATA_FIELDS: [&str; 3] = ["thumbnail", "preview_blurred", "provenance"];

fn manifest_error_response(code: ErrorCode) -> EngineResult<EngineResponse> {
    let message = match code {
        ErrorCode::EntrypointMissing => "The manifest entrypoint is missing.",
        ErrorCode::InvalidPath => "The manifest contains an invalid path.",
        ErrorCode::DuplicatePath => "The manifest contains a duplicate path.",
        ErrorCode::BundleTooLarge => "The permanent bundle is too large.",
        ErrorCode::FileCountExceeded => "The permanent bundle has too many files.",
        _ => "The permanent manifest is invalid.",
    };
    let status = if code == ErrorCode::BundleTooLarge {
        413
    } else {
        422
    };
    json_error(code, message, status)
}

async fn create_version<E: EngineEnv>(
    artifact_id: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:deploy").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    if !check_and_increment_rate_limit(env, &credential.token_id).await? {
        return json_error(
            ErrorCode::RateLimited,
            "Rate limit exceeded for this token.",
            429,
        );
    }
    let raw = match req.json::<Value>().await {
        Ok(payload) => payload,
        Err(_) => {
            return json_error(ErrorCode::InvalidJson, "Invalid JSON request body.", 400);
        }
    };
    for field in VERSION_METADATA_FIELDS {
        if raw.get(field).is_none() {
            return json_error(
                ErrorCode::ValidationFailed,
                "Version metadata is incomplete.",
                422,
            );
        }
    }
    let mode = match raw.get("mode").and_then(Value::as_str) {
        None | Some("replace") => "replace",
        Some("patch") => "patch",
        Some(_) => {
            return json_error(
                ErrorCode::ValidationFailed,
                "mode must be `replace` or `patch`.",
                422,
            );
        }
    };
    let remove: Vec<String> = match raw.get("remove") {
        None | Some(Value::Null) => Vec::new(),
        Some(Value::Array(items)) => {
            let mut out = Vec::with_capacity(items.len());
            for item in items {
                let Some(path) = item.as_str() else {
                    return json_error(
                        ErrorCode::ValidationFailed,
                        "`remove` entries must be path strings.",
                        422,
                    );
                };
                out.push(path.to_string());
            }
            out
        }
        Some(_) => {
            return json_error(
                ErrorCode::ValidationFailed,
                "`remove` must be an array of paths.",
                422,
            );
        }
    };
    if !remove.is_empty() && mode != "patch" {
        return json_error(
            ErrorCode::ValidationFailed,
            "`remove` is only valid when mode is `patch`.",
            422,
        );
    }

    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let org = credential.org_id.clone();
    let viewer = Viewer::from_credential(&credential);
    let Some((artifact, same_org)) = version_target(env, &org, artifact_id, &viewer).await? else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    let artifact_org = artifact.org_id.clone();
    let sharing = Sharing::from_tier(&artifact.tier);
    let edit_access = EditAccess::from_stored(&artifact.edit_access);
    if !decide_version_publish(
        sharing,
        edit_access,
        artifact.user_id.as_deref(),
        &viewer,
        same_org,
    ) {
        return json_error(
            ErrorCode::Forbidden,
            "You may not publish a new version of this artifact.",
            403,
        );
    }

    let (manifest, bundle_hash, patch_base_version) = if mode == "patch" {
        let live_version = artifact.current_version.max(1) as u32;
        let Some(current_row) =
            load_version(storage.database, &artifact.row_id, live_version).await?
        else {
            return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
        };
        let base_manifest: PermanentManifest = serde_json::from_str(&current_row.manifest)
            .map_err(|error| EngineError::new(error.to_string()))?;
        let patch_files = raw
            .pointer("/manifest/files")
            .and_then(Value::as_array)
            .cloned()
            .unwrap_or_default();
        let entrypoint_override = raw.pointer("/manifest/entrypoint").and_then(Value::as_str);
        let db_override = raw.pointer("/manifest/db").cloned();
        match merge_patch_manifest(
            &base_manifest,
            &patch_files,
            &remove,
            entrypoint_override,
            db_override,
        ) {
            Ok((m, h)) => (m, h, Some(live_version)),
            Err(code) => return manifest_error_response(code),
        }
    } else {
        match validate_permanent_manifest(&raw) {
            Ok((m, h)) => (m, h, None),
            Err(code) => return manifest_error_response(code),
        }
    };

    if manifest.db.is_some()
        && !crate::artifact_db_routes::db_enabled_for_org(storage.database, env, &org).await?
    {
        return json_error(
            ErrorCode::Forbidden,
            "Artifact databases are not enabled for this team.",
            403,
        );
    }
    if !manifest.external_origins.is_empty()
        && !crate::artifact_routes::external_origins_allowed(storage.database, env, &artifact_org)
            .await?
    {
        return json_error(
            ErrorCode::ExternalOriginsDisabled,
            "External origins are disabled for this workspace.",
            403,
        );
    }
    let db_key_in_request = raw.pointer("/manifest/db").is_some();
    let previous_db =
        crate::artifact_db_routes::current_db_manifest(storage.database, &artifact.row_id).await?;
    let (manifest, bundle_hash) = if db_key_in_request {
        if let Err(collection) = crate::artifact_db::check_protected_handoffs_immutable(
            previous_db.as_ref(),
            manifest.db.as_ref(),
        ) {
            return EngineResponse::from_json(
                &serde_json::json!({
                    "error": {
                        "code": "immutable_collection_protection",
                        "message": format!("Collection `{collection}` has protected_handoffs enabled and cannot be removed or downgraded."),
                    }
                }),
                422,
            );
        }
        (manifest, bundle_hash)
    } else {
        match crate::artifact_db::db_for_version(false, manifest.db.clone(), previous_db) {
            Some(db) => {
                let mut carried = manifest;
                carried.db = Some(db);
                let canonical = serde_json::to_vec(&carried)?;
                (carried, store::content_hash(&canonical))
            }
            None => (manifest, bundle_hash),
        }
    };
    let mut handoff_fence =
        match crate::handoff_routes::parse_handoff_fence(raw.get("handoff_fence")) {
            Ok(fence) => fence,
            Err(message) => {
                return json_error(ErrorCode::ValidationFailed, message, 422);
            }
        };
    if let Some(fence) = &mut handoff_fence {
        fence.identity =
            crate::handoff_routes::RequestIdentity::new("deploy_artifact", artifact_id, &raw)?;
        if let Err(refusal) = crate::auth::require_actor_id(&credential)? {
            return Ok(refusal);
        }
    }
    let handoff_fence_json = handoff_fence
        .as_ref()
        .map(serde_json::to_string)
        .transpose()?;
    // Omitted `base_version` remains allowed on direct Worker REST for
    // backwards compatibility; when supplied, it is enforced atomically inside
    // the artifact lock below, and the MCP layer requires it whenever
    // `strict-write-guards` is enabled.
    let requested_base_version: Option<u32> = match raw.get("base_version") {
        None | Some(Value::Null) => None,
        Some(value) => match value
            .as_u64()
            .and_then(|v| u32::try_from(v).ok())
            .filter(|v| *v >= 1)
        {
            Some(v) => Some(v),
            None => {
                return json_error(
                    ErrorCode::ValidationFailed,
                    "`base_version` must be a positive integer.",
                    422,
                );
            }
        },
    };
    let expected_sharing = raw
        .get("expected_sharing")
        .and_then(Value::as_str)
        .map(str::to_string);
    let expected_title = raw
        .get("expected_title")
        .and_then(Value::as_str)
        .map(str::to_string);
    let content_hash = bundle_hash.as_str();
    let declared = quota::declared_bytes(manifest.files.iter().map(|file| file.size_bytes));
    let mut lock_keys: Vec<String> = manifest
        .files
        .iter()
        .map(|file| file.sha256.clone())
        .collect();
    lock_keys.push(artifact_lock_key(&artifact.row_id));
    lock_keys.push(bundle_lock_key(&artifact_org, content_hash));
    lock_keys.push(org_quota_lock_key(&artifact_org));
    let locks = match storage.acquire_content_locks(&lock_keys).await {
        Ok(locks) => locks,
        Err(store::StoreError::Contention) => return retryable_contention_response(),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let refusal = match quota_refusal(
        storage.database,
        env,
        &artifact_org,
        declared,
        quota::AddKind::Create,
    )
    .await
    {
        Ok(refusal) => refusal,
        Err(error) => {
            let _ = storage.release_content_locks(&locks).await;
            return Err(error);
        }
    };
    if let Some(refusal) = refusal {
        let _ = storage.release_content_locks(&locks).await;
        return Ok(refusal);
    }
    let now = Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true);
    let upload_expires_at =
        (Utc::now() + chrono::Duration::hours(1)).to_rfc3339_opts(SecondsFormat::Secs, true);
    let dialect = storage.dialect();
    let insert_user = pick_sql(
        dialect,
        "INSERT OR IGNORE INTO users (id, created_at) VALUES (?, ?)",
        "INSERT INTO users (id, created_at) VALUES (?, ?) ON CONFLICT DO NOTHING",
    );
    let insert_blob = pick_sql(
        dialect,
        "INSERT OR IGNORE INTO blobs (content_hash, size_bytes, content_type, ref_count, created_at) VALUES (?, ?, ?, 0, ?)",
        "INSERT INTO blobs (content_hash, size_bytes, content_type, ref_count, created_at) VALUES (?, ?, ?, 0, ?) ON CONFLICT DO NOTHING",
    );
    let upsert_version_file = pick_sql(
        dialect,
        "INSERT OR REPLACE INTO version_files (version_id, path, content_hash, content_type, size_bytes) VALUES (?, ?, ?, ?, ?)",
        "INSERT INTO version_files (version_id, path, content_hash, content_type, size_bytes) VALUES (?, ?, ?, ?, ?) ON CONFLICT (version_id, path) DO UPDATE SET content_hash = EXCLUDED.content_hash, content_type = EXCLUDED.content_type, size_bytes = EXCLUDED.size_bytes",
    );

    let operation: EngineResult<EngineResponse> = async {
        let Some(locked_artifact) = live_artifact(env, &artifact_org, artifact_id).await? else {
            return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
        };
        let locked_tier = sharing::honoured_tier(env, locked_artifact.tier.clone());
        let locked_sharing = Sharing::from_tier(&locked_tier);
        let live_version = locked_artifact.current_version.max(1) as u32;
        if let Some(fence) = handoff_fence.as_ref() {
            if let Some(cached) =
                crate::handoff_routes::check_fence_idempotency(env, &credential, fence).await?
            {
                return Ok(cached);
            }
        }
        let expected_base_version = requested_base_version.or(patch_base_version);
        if let Some(base_version) = requested_base_version {
            if base_version != live_version {
                let mut definition = build_error_response(
                    ErrorCode::StaleBase,
                    "The artifact is not at the version this publish was built on.",
                    409,
                );
                definition.body["error"]["details"] = serde_json::json!({
                    "base_version": base_version,
                    "live_version": live_version,
                });
                return definition.into_response();
            }
        }
        if let Some(merged_base) = patch_base_version {
            if live_version != merged_base {
                return json_error(
                    ErrorCode::VersionConflict,
                    "Another version was published while preparing this patch. Retry from the latest version.",
                    409,
                );
            }
        }
        let base_url = env_string(env, "ARTFCT_PUBLIC_BASE_URL", DEFAULT_BASE_URL);
        if content_hash == locked_artifact.content_hash {
            return JsonResponseDefinition::json(
                build_version_response(
                    artifact_id,
                    &base_url,
                    live_version,
                    false,
                    Vec::new(),
                    tier_from_database(&locked_tier),
                    locked_sharing,
                    locked_artifact.title.as_deref(),
                ),
                200,
            )
            .into_response();
        }
        if let Err((message, details)) = check_public_overwrite_guard(
            locked_sharing,
            locked_artifact.title.as_deref(),
            expected_sharing.as_deref(),
            expected_title.as_deref(),
        ) {
            let mut definition = build_error_response(ErrorCode::VersionConflict, &message, 409);
            definition.body["error"]["details"] = details;
            return definition.into_response();
        }
        let highest = storage
            .database
            .query_first::<HighestVersionRow>(
                SqlStatement::new(
                    "SELECT COALESCE(MAX(version), 0) AS highest FROM artifact_versions WHERE artifact_row_id = ?",
                )
                .bind_str(&artifact.row_id),
            )
            .await?
            .map(|row| row.highest)
            .unwrap_or(0);
        let version = next_version(u32::try_from(highest).ok());
        let present = storage
            .blobs_reusable_in_org(
                &artifact_org,
                &manifest
                    .files
                    .iter()
                    .map(|file| (file.sha256.clone(), file.size_bytes))
                    .collect::<Vec<_>>(),
            )
            .await
            .map_err(|error| EngineError::new(error.to_string()))?;
        let missing_files = missing_manifest_files(&manifest, &present);
        let expires_opt = if missing_files.is_empty() {
            None
        } else {
            Some(upload_expires_at.as_str())
        };
        let version_id = Uuid::new_v4().simple().to_string();
        let manifest_json = serde_json::to_string(&manifest)?;
        let provenance = raw
            .get("provenance")
            .cloned()
            .unwrap_or_else(|| serde_json::json!({}));
        let provenance_json = provenance.to_string();
        let agent = provenance.get("agent").and_then(Value::as_str);
        let repo_url = provenance.get("repo_url").and_then(Value::as_str);
        let commit_sha = provenance.get("commit_sha").and_then(Value::as_str);
        let title = coalesce_clipped_text(
            raw.get("title"),
            crate::validation::MAX_TITLE_CHARS,
            locked_artifact.title.as_deref(),
        );
        let description = coalesce_clipped_text(
            raw.get("description"),
            crate::validation::MAX_DESCRIPTION_CHARS,
            locked_artifact.description.as_deref(),
        );
        let mut statements = vec![
            SqlStatement::new(insert_user)
                .bind_str(&credential.user_id)
                .bind_str(&now),
            SqlStatement::new(
                "INSERT INTO artifact_versions (id, artifact_row_id, version, created_at, content_hash, entrypoint, manifest, title, description, created_by, agent, repo_url, commit_sha, provenance, expires_at, restored_from, expected_base_version, handoff_fence_json, expected_sharing, expected_title) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)",
            )
            .bind_str(&version_id)
            .bind_str(&artifact.row_id)
            .bind_i64(version as i64)
            .bind_str(&now)
            .bind_str(content_hash)
            .bind_str(&manifest.entrypoint)
            .bind_str(&manifest_json)
            .bind_opt_str(title.as_deref())
            .bind_opt_str(description.as_deref())
            .bind_str(&credential.user_id)
            .bind_opt_str(agent)
            .bind_opt_str(repo_url)
            .bind_opt_str(commit_sha)
            .bind_str(&provenance_json)
            .bind_opt_str(expires_opt)
            .bind_opt_i64(expected_base_version.map(|value| value as i64))
            .bind_opt_str(handoff_fence_json.as_deref())
            .bind_opt_str(expected_sharing.as_deref())
            .bind_opt_str(expected_title.as_deref()),
        ];
        if let Some(condition) = cross_org_write_guard(same_org) {
            statements.insert(0, cross_org_guard_statement(&artifact.row_id, &now, condition));
        }
        for (file, is_present) in manifest.files.iter().zip(present.iter().copied()) {
            statements.push(
                SqlStatement::new(insert_blob)
                    .bind_str(&file.sha256)
                    .bind_i64(file.size_bytes as i64)
                    .bind_str(&file.content_type)
                    .bind_str(&now),
            );
            statements.push(
                SqlStatement::new(
                    "UPDATE blobs SET ref_count = ref_count + 1 WHERE content_hash = ?",
                )
                .bind_str(&file.sha256),
            );
            if is_present {
                statements.push(
                    SqlStatement::new(upsert_version_file)
                        .bind_str(&version_id)
                        .bind_str(&file.path)
                        .bind_str(&file.sha256)
                        .bind_str(&file.content_type)
                        .bind_i64(file.size_bytes as i64),
                );
            }
        }
        let locked_response_tier = tier_from_database(&locked_tier);
        let mut response_handoff_version: Option<u64> = None;
        if let Some(ref fence) = handoff_fence {
            let prep = crate::handoff_routes::prepare_fenced_commit(
                env,
                &credential,
                fence,
                artifact_id,
                live_version,
                version,
                missing_files.is_empty(),
                |handoff_version| {
                    let mut body = build_version_response(
                        artifact_id,
                        &base_url,
                        version,
                        false,
                        Vec::new(),
                        locked_response_tier,
                        locked_sharing,
                        title.as_deref(),
                    );
                    body.handoff_version = Some(handoff_version);
                    serde_json::to_value(body).unwrap_or(Value::Null)
                },
                Utc::now(),
            )
            .await?;
            match prep {
                crate::handoff_routes::FencePreparation::Cached(resp)
                | crate::handoff_routes::FencePreparation::Refused(resp) => return Ok(resp),
                crate::handoff_routes::FencePreparation::Ready(prepared) => {
                    if missing_files.is_empty() {
                        response_handoff_version = Some(prepared.handoff_version);
                        statements.extend(prepared.statements);
                    }
                }
            }
        }
        if missing_files.is_empty() {
            drop(statements.splice(
                0..0,
                public_overwrite_transaction_guard(
                    &artifact.row_id,
                    &now,
                    expected_sharing.as_deref(),
                    expected_title.as_deref(),
                    regulated_mode_enabled(env),
                ),
            ));
            statements.extend(promotion_statements(
                &artifact.row_id,
                &version_id,
                version,
                live_version,
                &now,
                !same_org,
                expected_base_version,
            ));
            let outbox_now = events::now_utc_iso_millis();
            statements.push(outbox_artifact_version_created_statement(
                &artifact_org,
                artifact_id,
                version,
                locked_response_tier,
                &credential.org_id,
                &credential.user_id,
                credential.actor_id.as_deref(),
                &outbox_now,
            ));
        }
        if let Err(error) = storage.execute_batch(statements).await {
            let message = error.to_string();
            if is_public_overwrite_guard_violation(&message) {
                return public_overwrite_commit_refusal(
                    env,
                    &org,
                    artifact_id,
                    &artifact.row_id,
                    &viewer,
                    expected_sharing.as_deref(),
                    expected_title.as_deref(),
                )
                .await;
            }
            if is_cross_org_guard_violation(&message) {
                return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
            }
            if crate::handoff_routes::is_handoff_fence_guard_violation(&message) {
                return crate::handoff_routes::claim_fenced_error_response();
            }
            if let Some(expected) = expected_base_version {
                if is_stale_base_guard_violation(&message) {
                    let latest = live_artifact(env, &artifact_org, artifact_id)
                        .await?
                        .map(|row| row.current_version.max(1) as u32)
                        .unwrap_or(live_version);
                    let mut definition = build_error_response(
                        ErrorCode::StaleBase,
                        "The artifact is not at the version this publish was built on.",
                        409,
                    );
                    definition.body["error"]["details"] = serde_json::json!({
                        "base_version": expected,
                        "live_version": latest,
                    });
                    return definition.into_response();
                }
            }
            if is_version_conflict(&message) {
                return json_error(
                    ErrorCode::VersionConflict,
                    "Another version of this artifact is being published.",
                    409,
                );
            }
            return Err(EngineError::new(message));
        }
        if missing_files.is_empty() {
            env.events().wake_outbox();
        }
        let mut response_body = build_version_response(
            artifact_id,
            &base_url,
            version,
            false,
            missing_files,
            locked_response_tier,
            locked_sharing,
            title.as_deref(),
        );
        response_body.handoff_version = response_handoff_version;
        JsonResponseDefinition::json(response_body, 201).into_response()
    }
    .await;
    let release_result = storage.release_content_locks(&locks).await;
    let response = operation?;
    release_result.map_err(|error| EngineError::new(error.to_string()))?;
    Ok(response)
}

async fn restore_version<E: EngineEnv>(
    artifact_id: &str,
    source_version: u32,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:deploy").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    if !check_and_increment_rate_limit(env, &credential.token_id).await? {
        return json_error(
            ErrorCode::RateLimited,
            "Rate limit exceeded for this token.",
            429,
        );
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let org = credential.org_id.clone();
    let viewer = Viewer::from_credential(&credential);
    let Some((artifact, same_org)) = version_target(env, &org, artifact_id, &viewer).await? else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    let artifact_org = artifact.org_id.clone();
    let sharing = Sharing::from_tier(&artifact.tier);
    let edit_access = EditAccess::from_stored(&artifact.edit_access);
    if !decide_version_publish(
        sharing,
        edit_access,
        artifact.user_id.as_deref(),
        &viewer,
        same_org,
    ) {
        return json_error(
            ErrorCode::Forbidden,
            "You may not restore a version of this artifact.",
            403,
        );
    }
    let body = req.json::<Value>().await.unwrap_or(Value::Null);
    let expected_sharing = body
        .get("expected_sharing")
        .and_then(Value::as_str)
        .map(str::to_string);
    let expected_title = body
        .get("expected_title")
        .and_then(Value::as_str)
        .map(str::to_string);
    let artifact_only = match storage
        .acquire_content_locks(&[artifact_lock_key(&artifact.row_id)])
        .await
    {
        Ok(locks) => locks,
        Err(store::StoreError::Contention) => return retryable_contention_response(),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let source = match load_version(storage.database, &artifact.row_id, source_version).await {
        Ok(value) => value,
        Err(error) => {
            let _ = storage.release_content_locks(&artifact_only).await;
            return Err(error);
        }
    };
    let Some(source) = source else {
        let _ = storage.release_content_locks(&artifact_only).await;
        return json_error(ErrorCode::VersionNotFound, "Version not found.", 404);
    };
    let source_manifest: PermanentManifest = match serde_json::from_str(&source.manifest) {
        Ok(manifest) => manifest,
        Err(error) => {
            let _ = storage.release_content_locks(&artifact_only).await;
            return Err(EngineError::new(error.to_string()));
        }
    };
    let _ = storage.release_content_locks(&artifact_only).await;
    let mut lock_keys: Vec<String> = source_manifest
        .files
        .iter()
        .map(|file| file.sha256.clone())
        .collect();
    lock_keys.push(artifact_lock_key(&artifact.row_id));
    let locks = match storage.acquire_content_locks(&lock_keys).await {
        Ok(locks) => locks,
        Err(store::StoreError::Contention) => return retryable_contention_response(),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let now = Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true);
    let insert_user = pick_sql(
        storage.dialect(),
        "INSERT OR IGNORE INTO users (id, created_at) VALUES (?, ?)",
        "INSERT INTO users (id, created_at) VALUES (?, ?) ON CONFLICT DO NOTHING",
    );
    let operation: EngineResult<EngineResponse> = async {
        let Some((artifact, same_org)) = version_target(env, &org, artifact_id, &viewer).await?
        else {
            return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
        };
        let sharing = Sharing::from_tier(&artifact.tier);
        let tier = tier_from_database(&artifact.tier);
        if !decide_version_publish(
            sharing,
            EditAccess::from_stored(&artifact.edit_access),
            artifact.user_id.as_deref(),
            &viewer,
            same_org,
        ) {
            return json_error(
                ErrorCode::Forbidden,
                "You may not restore a version of this artifact.",
                403,
            );
        }
        let base_url = env_string(env, "ARTFCT_PUBLIC_BASE_URL", DEFAULT_BASE_URL);
        let Some(source) =
            load_version(storage.database, &artifact.row_id, source_version).await?
        else {
            return json_error(ErrorCode::VersionNotFound, "Version not found.", 404);
        };
        #[derive(Deserialize)]
        struct CurrentManifestRow {
            manifest: String,
        }
        if let Some(current_row) = storage
            .database
            .query_first::<CurrentManifestRow>(
                SqlStatement::new("SELECT manifest FROM artifacts WHERE row_id = ?")
                    .bind_str(&artifact.row_id),
            )
            .await?
        {
            let current_db = crate::artifact_db::declared_db(&current_row.manifest);
            let restored_db = crate::artifact_db::declared_db(&source.manifest);
            if let Err(collection) = crate::artifact_db::check_protected_handoffs_immutable(
                current_db.as_ref(),
                restored_db.as_ref(),
            ) {
                return EngineResponse::from_json(
                    &serde_json::json!({
                        "error": {
                            "code": "immutable_collection_protection",
                            "message": format!("Collection `{collection}` has `protected_handoffs: true` and cannot be removed or downgraded by restoring an older version."),
                        }
                    }),
                    422,
                );
            }
        }
        if source.content_hash == artifact.content_hash {
            return JsonResponseDefinition::json(
                build_version_response(
                    artifact_id,
                    &base_url,
                    artifact.current_version.max(1) as u32,
                    false,
                    Vec::new(),
                    tier,
                    sharing,
                    artifact.title.as_deref(),
                ),
                200,
            )
            .into_response();
        }
        if let Err((message, details)) = check_public_overwrite_guard(
            sharing,
            artifact.title.as_deref(),
            expected_sharing.as_deref(),
            expected_title.as_deref(),
        ) {
            let mut definition = build_error_response(ErrorCode::VersionConflict, &message, 409);
            definition.body["error"]["details"] = details;
            return definition.into_response();
        }
        let highest = storage
            .database
            .query_first::<HighestVersionRow>(
                SqlStatement::new(
                    "SELECT COALESCE(MAX(version), 0) AS highest FROM artifact_versions WHERE artifact_row_id = ?",
                )
                .bind_str(&artifact.row_id),
            )
            .await?
            .map(|row| row.highest)
            .unwrap_or(0);
        let version = next_version(u32::try_from(highest).ok());
        let version_id = Uuid::new_v4().simple().to_string();
        let mut statements = vec![
            SqlStatement::new(insert_user)
                .bind_str(&credential.user_id)
                .bind_str(&now),
            SqlStatement::new(
                "INSERT INTO artifact_versions (id, artifact_row_id, version, created_at, content_hash, entrypoint, manifest, title, description, created_by, agent, repo_url, commit_sha, provenance, expires_at, restored_from) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?)",
            )
            .bind_str(&version_id)
            .bind_str(&artifact.row_id)
            .bind_i64(version as i64)
            .bind_str(&now)
            .bind_str(&source.content_hash)
            .bind_opt_str(source.entrypoint.as_deref())
            .bind_str(&source.manifest)
            .bind_opt_str(source.title.as_deref())
            .bind_opt_str(source.description.as_deref())
            .bind_str(&credential.user_id)
            .bind_opt_str(source.agent.as_deref())
            .bind_opt_str(source.repo_url.as_deref())
            .bind_opt_str(source.commit_sha.as_deref())
            .bind_str(&source.provenance)
            .bind_i64(source.version),
            SqlStatement::new(
                "INSERT INTO version_files (version_id, path, content_hash, content_type, size_bytes) SELECT ?, path, content_hash, content_type, size_bytes FROM version_files WHERE version_id = ?",
            )
            .bind_str(&version_id)
            .bind_str(&source.id),
        ];
        if let Some(condition) = cross_org_write_guard(same_org) {
            statements.insert(0, cross_org_guard_statement(&artifact.row_id, &now, condition));
        }
        for file in &source_manifest.files {
            statements.push(
                SqlStatement::new(
                    "UPDATE blobs SET ref_count = ref_count + 1 WHERE content_hash = ?",
                )
                .bind_str(&file.sha256),
            );
        }
        drop(statements.splice(
            0..0,
            public_overwrite_transaction_guard(
                &artifact.row_id,
                &now,
                expected_sharing.as_deref(),
                expected_title.as_deref(),
                regulated_mode_enabled(env),
            ),
        ));
        statements.extend(promotion_statements(
            &artifact.row_id,
            &version_id,
            version,
            artifact.current_version.max(1) as u32,
            &now,
            !same_org,
            None,
        ));
        let outbox_now = events::now_utc_iso_millis();
        statements.push(outbox_artifact_version_created_statement(
            &artifact_org,
            artifact_id,
            version,
            tier,
            &credential.org_id,
            &credential.user_id,
            credential.actor_id.as_deref(),
            &outbox_now,
        ));
        if let Err(error) = storage.execute_batch(statements).await {
            let message = error.to_string();
            if is_public_overwrite_guard_violation(&message) {
                return public_overwrite_commit_refusal(
                    env,
                    &org,
                    artifact_id,
                    &artifact.row_id,
                    &viewer,
                    expected_sharing.as_deref(),
                    expected_title.as_deref(),
                )
                .await;
            }
            if is_cross_org_guard_violation(&message) {
                return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
            }
            if is_version_conflict(&message) {
                return json_error(
                    ErrorCode::VersionConflict,
                    "Another version of this artifact is being published.",
                    409,
                );
            }
            return Err(EngineError::new(message));
        }
        env.events().wake_outbox();
        JsonResponseDefinition::json(
            build_version_response(
                artifact_id,
                &base_url,
                version,
                false,
                Vec::new(),
                tier,
                sharing,
                source.title.as_deref(),
            ),
            201,
        )
        .into_response()
    }
    .await;
    let release_result = storage.release_content_locks(&locks).await;
    let response = operation?;
    release_result.map_err(|error| EngineError::new(error.to_string()))?;
    Ok(response)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parse_version_path_recognises_the_three_shapes() {
        let id = "abcdefghijklm";
        assert_eq!(
            parse_version_path(&format!("/v1/artifacts/{id}/versions")),
            Some((id, None, false))
        );
        assert_eq!(
            parse_version_path(&format!("/v1/artifacts/{id}/versions/3")),
            Some((id, Some(3), false))
        );
        assert_eq!(
            parse_version_path(&format!("/v1/artifacts/{id}/versions/3/restore")),
            Some((id, Some(3), true))
        );
    }

    #[test]
    fn parse_version_path_rejects_other_paths() {
        for path in [
            "/v1/artifacts/abcdefghijklm",
            "/v1/artifacts/abcdefghijklm/files/abc",
            "/v1/artifacts//versions",
            "/v1/artifacts/abcdefghijklm/versions/0",
            "/v1/artifacts/abcdefghijklm/versions/x",
            "/v1/artifacts/abcdefghijklm/versions/3/restore/extra",
            "/v1/artifacts/abcdefghijklm/versionsfoo",
            "/v1/orgs/acme/artifacts/abcdefghijklm/versions",
            "/v1/artifacts/abc1234567/versions",
        ] {
            assert_eq!(parse_version_path(path), None, "path {path}");
        }
    }

    #[test]
    fn decide_version_publish_uses_the_sharing_rules() {
        let owner = Some("user-a");
        let member_a = Viewer {
            user_id: "user-a",
            role: "member",
            scope: None,
        };
        let member_b = Viewer {
            user_id: "user-b",
            role: "member",
            scope: None,
        };
        assert!(decide_version_publish(
            Sharing::Private,
            EditAccess::View,
            None,
            &member_b,
            true
        ));
        assert!(decide_version_publish(
            Sharing::Private,
            EditAccess::Edit,
            owner,
            &member_a,
            true
        ));
        assert!(!decide_version_publish(
            Sharing::Private,
            EditAccess::Edit,
            owner,
            &member_b,
            true
        ));
        assert!(decide_version_publish(
            Sharing::Team,
            EditAccess::Edit,
            owner,
            &member_b,
            true
        ));
        assert!(!decide_version_publish(
            Sharing::Team,
            EditAccess::View,
            owner,
            &member_b,
            true
        ));
    }

    #[test]
    fn stored_tiers_fail_closed_to_private() {
        assert_eq!(tier_from_database("public"), ArtifactTier::Public);
        assert_eq!(tier_from_database("secure"), ArtifactTier::Secure);
        assert_eq!(tier_from_database("private"), ArtifactTier::Private);
        for unknown in ["", "bogus", "Public", "ephemeral", "open"] {
            assert_eq!(
                tier_from_database(unknown),
                ArtifactTier::Private,
                "{unknown}"
            );
        }
    }

    #[test]
    fn version_target_prefers_same_org_and_gates_cross_org() {
        fn row(org: &str, tier: &str, edit_access: &str) -> LiveArtifactRow {
            LiveArtifactRow {
                row_id: "row-1".to_string(),
                org_id: org.to_string(),
                content_hash: "a".repeat(64),
                current_version: 1,
                user_id: Some("owner".to_string()),
                tier: tier.to_string(),
                stored_tier: tier.to_string(),
                edit_access: edit_access.to_string(),
                title: Some("Kept title".to_string()),
                description: Some("Kept description".to_string()),
            }
        }
        fn viewer<'a>(user_id: &'a str, role: &'a str) -> Viewer<'a> {
            Viewer {
                user_id,
                role,
                scope: None,
            }
        }
        let owner = viewer("owner", "member");
        let stranger = viewer("stranger", "member");
        let admin = viewer("stranger", "admin");

        let (chosen, same_org) = select_version_target(
            Some(row("acme", "secure", "edit")),
            Some(row("other", "public", "edit")),
            &stranger,
        )
        .expect("a viewable same-org row is a target");
        assert!(same_org);
        assert_eq!(chosen.org_id, "acme");

        assert!(
            select_version_target(Some(row("acme", "private", "edit")), None, &stranger).is_none()
        );
        assert!(
            select_version_target(Some(row("acme", "private", "edit")), None, &owner).is_some()
        );
        assert!(
            select_version_target(Some(row("acme", "private", "edit")), None, &admin).is_some()
        );
        let (chosen, same_org) = select_version_target(
            Some(row("acme", "private", "edit")),
            Some(row("other", "public", "edit")),
            &stranger,
        )
        .expect("cross-org public + edit stays reachable");
        assert!(!same_org);
        assert_eq!(chosen.org_id, "other");

        let (chosen, same_org) =
            select_version_target(None, Some(row("other", "public", "edit")), &stranger)
                .expect("public + edit is cross-org writable");
        assert!(!same_org);
        assert_eq!(chosen.org_id, "other");

        for (tier, edit_access) in [
            ("secure", "edit"),
            ("public", "view"),
            ("private", "edit"),
            ("bogus", "edit"),
        ] {
            assert!(
                select_version_target(None, Some(row("other", tier, edit_access)), &stranger)
                    .is_none(),
                "{tier}/{edit_access}"
            );
        }
        assert!(select_version_target(None, None, &stranger).is_none());
    }

    #[test]
    fn cross_org_write_guard_requires_public_edit_at_write_time() {
        assert!(cross_org_write_guard(true).is_none());
        let guard = cross_org_write_guard(false).expect("cross-org writes carry a guard");
        assert!(guard.contains("tier = 'public'"), "{guard}");
        assert!(guard.contains("edit_access = 'edit'"), "{guard}");
        assert!(guard.contains("revoked_at IS NULL"), "{guard}");
        assert!(cross_org_edit_allowed(Sharing::Public, EditAccess::Edit));
        for (sharing, edit_access) in [
            (Sharing::Private, EditAccess::Edit),
            (Sharing::Team, EditAccess::Edit),
            (Sharing::Public, EditAccess::View),
            (Sharing::Private, EditAccess::View),
        ] {
            assert!(!cross_org_edit_allowed(sharing, edit_access));
        }
    }

    #[test]
    fn cross_org_guard_violations_are_recognised() {
        assert!(is_cross_org_guard_violation(
            "NOT NULL constraint failed: artifact_versions.version"
        ));
        assert!(is_cross_org_guard_violation(
            "null value in column \"version\" of relation \"artifact_versions\" violates not-null constraint"
        ));
        assert!(!is_cross_org_guard_violation(
            "UNIQUE constraint failed: artifact_versions.artifact_row_id, artifact_versions.version"
        ));
        assert!(!is_cross_org_guard_violation(
            "FOREIGN KEY constraint failed"
        ));
    }

    #[test]
    fn promotion_guard_only_promotes_newer_versions() {
        assert!(should_promote(4, 3));
        assert!(!should_promote(3, 3));
        assert!(!should_promote(2, 3));
    }

    #[test]
    fn next_version_follows_the_highest() {
        assert_eq!(next_version(None), 1);
        assert_eq!(next_version(Some(1)), 2);
        assert_eq!(next_version(Some(7)), 8);
    }

    #[test]
    fn version_conflicts_are_recognised() {
        assert!(is_version_conflict(
            "UNIQUE constraint failed: artifact_versions.artifact_row_id, artifact_versions.version"
        ));
        assert!(is_version_conflict(
            "duplicate key value violates unique constraint \"artifact_versions_artifact_row_id_version_key\""
        ));
        assert!(is_version_conflict("23505 on artifact_versions"));
        assert!(!is_version_conflict(
            "UNIQUE constraint failed: artifacts.id"
        ));
        assert!(!is_version_conflict("FOREIGN KEY constraint failed"));
    }

    #[test]
    fn omitted_title_and_description_coalesce_from_live_artifact() {
        let live = LiveArtifactRow {
            row_id: "row-1".to_string(),
            org_id: "acme".to_string(),
            content_hash: "a".repeat(64),
            current_version: 1,
            user_id: Some("owner".to_string()),
            tier: "secure".to_string(),
            stored_tier: "secure".to_string(),
            edit_access: "edit".to_string(),
            title: Some("Kept title".to_string()),
            description: Some("Kept description".to_string()),
        };
        let body = serde_json::json!({
            "thumbnail": "https://artfct.dev/og-image.svg",
            "preview_blurred": false,
            "provenance": {},
            "manifest": {"entrypoint": "index.html", "files": []}
        });
        assert_eq!(
            coalesce_clipped_text(body.get("title"), 200, live.title.as_deref()),
            Some("Kept title".to_string())
        );
        assert_eq!(
            coalesce_clipped_text(body.get("description"), 1000, live.description.as_deref()),
            Some("Kept description".to_string())
        );
        let with_override = serde_json::json!({
            "title": "New title",
            "description": "New description"
        });
        assert_eq!(
            coalesce_clipped_text(with_override.get("title"), 200, live.title.as_deref()),
            Some("New title".to_string())
        );
        assert_eq!(
            coalesce_clipped_text(
                with_override.get("description"),
                1000,
                live.description.as_deref()
            ),
            Some("New description".to_string())
        );
    }

    #[test]
    fn merge_patch_manifest_updates_adds_removes_and_fails_closed_on_invalid_inputs() {
        let base = PermanentManifest {
            entrypoint: "index.html".to_string(),
            files: vec![
                PermanentManifestFile {
                    path: "index.html".to_string(),
                    sha256: "a".repeat(64),
                    content_type: "text/html".to_string(),
                    size_bytes: 120,
                },
                PermanentManifestFile {
                    path: "app.js".to_string(),
                    sha256: "b".repeat(64),
                    content_type: "text/javascript".to_string(),
                    size_bytes: 80,
                },
                PermanentManifestFile {
                    path: "data.json".to_string(),
                    sha256: "c".repeat(64),
                    content_type: "application/json".to_string(),
                    size_bytes: 40,
                },
            ],
            external_origins: Vec::new(),
            unsafe_eval: false,
            db: None,
        };

        // Patching data.json + adding notes.csv preserves index.html and app.js hashes.
        let (patched, _) = merge_patch_manifest(
            &base,
            &[
                serde_json::json!({"path": "data.json", "sha256": "d".repeat(64), "content_type": "application/json", "size_bytes": 55}),
                serde_json::json!({"path": "notes.csv", "sha256": "e".repeat(64), "content_type": "text/csv", "size_bytes": 25}),
            ],
            &[],
            None,
            None,
        )
        .expect("valid patch");
        assert_eq!(patched.files.len(), 4);
        assert_eq!(
            patched
                .files
                .iter()
                .find(|f| f.path == "index.html")
                .unwrap()
                .sha256,
            "a".repeat(64)
        );
        assert_eq!(
            patched
                .files
                .iter()
                .find(|f| f.path == "app.js")
                .unwrap()
                .sha256,
            "b".repeat(64)
        );
        assert_eq!(
            patched
                .files
                .iter()
                .find(|f| f.path == "data.json")
                .unwrap()
                .sha256,
            "d".repeat(64)
        );

        // Removing notes.csv leaves 3 files.
        let (removed, _) =
            merge_patch_manifest(&patched, &[], &["notes.csv".to_string()], None, None)
                .expect("valid removal");
        assert_eq!(removed.files.len(), 3);

        // Removing the entrypoint without replacing it fails closed.
        assert!(merge_patch_manifest(&base, &[], &["index.html".to_string()], None, None).is_err());

        // Traversal, leading slash, and reserved __artfct/* in remove fail closed.
        for bad in ["../secret", "/index.html", "__artfct/db/cards"] {
            assert!(
                merge_patch_manifest(&base, &[], &[bad.to_string()], None, None).is_err(),
                "{bad}"
            );
        }
    }

    #[test]
    fn stale_base_guard_uses_created_at_not_null_distinct_from_cross_org_guard() {
        assert!(is_stale_base_guard_violation(
            "NOT NULL constraint failed: artifact_versions.created_at"
        ));
        assert!(is_stale_base_guard_violation(
            "null value in column \"created_at\" of relation \"artifact_versions\" violates not-null constraint"
        ));
        assert!(!is_stale_base_guard_violation(
            "NOT NULL constraint failed: artifact_versions.version"
        ));
        assert!(!is_cross_org_guard_violation(
            "NOT NULL constraint failed: artifact_versions.created_at"
        ));

        let stmts =
            promotion_statements("row-1", "v2", 2, 1, "2026-12-31T00:00:00Z", false, Some(1));
        assert_eq!(stmts.len(), 7);
        assert!(stmts[0].sql.contains("stale-base-guard"));
        assert!(stmts[0].sql.contains("current_version = ?"));
        assert!(stmts[5].sql.contains("AND current_version = ?"));
    }

    #[test]
    fn public_overwrite_transaction_guard_locks_before_checking_confirmation() {
        for (expected_sharing, expected_title, predicate, parameters) in [
            (None, None, "AND tier <> 'public'", 3),
            (Some("team"), None, "AND tier <> 'public'", 3),
            (Some("public"), Some("Launch"), "COALESCE(title, '') = ?", 4),
            (Some("public"), None, "revoked_at IS NULL", 3),
        ] {
            let statements = public_overwrite_transaction_guard(
                "row",
                "2027-01-01T00:00:00Z",
                expected_sharing,
                expected_title,
                false,
            );
            assert_eq!(statements.len(), 2);
            assert!(statements[0]
                .sql
                .starts_with("UPDATE artifacts SET current_version"));
            assert!(statements[1].sql.contains(predicate));
            assert!(statements[1].sql.contains("public-overwrite-guard"));
            assert_eq!(statements[1].params.len(), parameters);
        }
        let regulated =
            public_overwrite_transaction_guard("row", "2027-01-01T00:00:00Z", None, None, true);
        assert!(!regulated[1].sql.contains("tier <> 'public'"));
        assert!(is_public_overwrite_guard_violation(
            "NOT NULL constraint failed: artifact_versions.manifest"
        ));
        assert!(is_public_overwrite_guard_violation(
            "null value in column \"manifest\" of relation \"artifact_versions\" violates not-null constraint"
        ));
        assert!(!is_public_overwrite_guard_violation(
            "NOT NULL constraint failed: artifact_versions.created_at"
        ));
    }

    #[test]
    fn public_overwrite_guard_requires_confirmation_only_for_public_artifacts() {
        assert!(check_public_overwrite_guard(Sharing::Team, Some("Memo"), None, None).is_ok());
        assert!(check_public_overwrite_guard(Sharing::Private, Some("Draft"), None, None).is_ok());

        // Omitted expected_sharing fails closed on a live public artifact, with
        // no flag a caller could omit or turn off to bypass the guard.
        let err = check_public_overwrite_guard(Sharing::Public, Some("Launch"), None, None)
            .expect_err("public overwrite without expected_sharing must fail closed");
        assert_eq!(err.1["reason"], "public_overwrite_requires_confirmation");
        assert_eq!(err.1["live_sharing"], "public");
        assert_eq!(err.1["live_title"], "Launch");

        assert!(
            check_public_overwrite_guard(Sharing::Public, Some("Launch"), Some("team"), None)
                .is_err()
        );
        assert!(check_public_overwrite_guard(
            Sharing::Public,
            Some("Launch"),
            Some("public"),
            None
        )
        .is_ok());
        assert!(check_public_overwrite_guard(
            Sharing::Public,
            Some("Launch"),
            Some("public"),
            Some("Other")
        )
        .is_err());
        assert!(check_public_overwrite_guard(
            Sharing::Public,
            Some("Launch"),
            Some("public"),
            Some("Launch")
        )
        .is_ok());
        // A mismatched expected_title fails closed even when expected_sharing is omitted.
        assert!(
            check_public_overwrite_guard(Sharing::Public, Some("Launch"), None, Some("Wrong"))
                .is_err()
        );
    }
}
