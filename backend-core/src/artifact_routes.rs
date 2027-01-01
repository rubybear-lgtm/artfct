use super::*;
use crate::artifact_origin::{
    access_token_cookie, access_token_from_cookie, app_frame_ancestor, artifacts_are_cross_site,
    legacy_bare_host_decision, parse_isolated_hostname, token_opens_private, verified_token_viewer,
    verify_access_token, LegacyBareHostDecision,
};
use crate::auth::{access_token_user_revoked, user_revoked, UserRevocation, REVOKED_OUTRIGHT};
use crate::markdown::maybe_render_markdown_response;
use crate::sharing::{
    self, can_change_sharing, can_publish_version, can_view, sharing_allowed, EditAccess, Sharing,
    Viewer,
};

#[derive(Debug, Deserialize)]
pub(crate) struct ContentRow {
    pub(crate) row_id: String,
    pub(crate) entrypoint: String,
    pub(crate) content_hash: String,
    pub(crate) content_type: String,
    pub(crate) tier: String,
    pub(crate) user_id: Option<String>,
    pub(crate) agent: Option<String>,
    pub(crate) repo_url: Option<String>,
    pub(crate) commit_sha: Option<String>,
    pub(crate) current_version: i64,
}

#[derive(Debug, Deserialize)]
pub(crate) struct ContentFileRow {
    pub(crate) path: String,
    pub(crate) content_hash: String,
    pub(crate) content_type: String,
    pub(crate) size_bytes: i64,
}

pub(crate) fn build_org_content_response(
    artifact_id: &str,
    row: &ContentRow,
    content: &str,
    files: &[ContentFileRow],
) -> Value {
    let files: Vec<Value> = files
        .iter()
        .map(|file| {
            serde_json::json!({
                "path": file.path,
                "sha256": file.content_hash,
                "content_type": file.content_type,
                "size_bytes": file.size_bytes,
            })
        })
        .collect();
    serde_json::json!({
        "id": artifact_id,
        "version": row.current_version,
        "content_type": row.content_type,
        "entrypoint": row.entrypoint,
        "files": files,
        "tier": row.tier,
        "sharing": Sharing::from_tier(&row.tier),
        "owner_user_id": row.user_id,
        "provenance": {
            "agent": row.agent,
            "repo_url": row.repo_url,
            "commit_sha": row.commit_sha,
        },
        "content": content,
    })
}

pub(crate) fn parse_content_path(path: &str) -> Option<(&str, &str)> {
    let rest = path.strip_prefix("/v1/orgs/")?.strip_suffix("/content")?;
    let (org, artifact_id) = rest.split_once("/artifacts/")?;
    if org.is_empty() || artifact_id.is_empty() || artifact_id.contains('/') {
        return None;
    }
    Some((org, artifact_id))
}

#[derive(Debug, PartialEq, Eq)]
pub(crate) enum OrgReadDecision {
    Unauthorized,
    NotFound,
    Allowed,
}

pub(crate) fn decide_org_read(credential_org: Option<&str>, path_org: &str) -> OrgReadDecision {
    match credential_org {
        None => OrgReadDecision::Unauthorized,
        Some(org) if org != path_org => OrgReadDecision::NotFound,
        Some(_) => OrgReadDecision::Allowed,
    }
}

pub(crate) async fn get_org_artifact_content<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let Some((org, artifact_id)) = parse_content_path(path) else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    let credential = match require_org_scope(authorization, env, "artifacts:read").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let credential_org = Some(credential.org_id.clone());
    match decide_org_read(credential_org.as_deref(), org) {
        OrgReadDecision::Unauthorized => {
            return json_error(
                ErrorCode::Unauthorized,
                "An organization token is required.",
                401,
            );
        }
        OrgReadDecision::NotFound => {
            return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
        }
        OrgReadDecision::Allowed => {}
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let row = storage
        .database
        .query_first::<ContentRow>(
            SqlStatement::new(
                "SELECT a.row_id AS row_id, a.entrypoint AS entrypoint, f.content_hash, f.content_type, a.tier AS tier, a.user_id AS user_id, a.current_version AS current_version, p.agent, p.repo_url, p.commit_sha FROM artifacts a JOIN files f ON f.artifact_row_id = a.row_id AND f.path = a.entrypoint JOIN orgs o ON o.id = a.org_id LEFT JOIN provenance p ON p.artifact_row_id = a.row_id WHERE a.id = ? AND o.slug = ? AND a.revoked_at IS NULL ORDER BY a.row_id LIMIT 1",
            )
            .bind_str(artifact_id)
            .bind_str(org),
        )
        .await?;
    let Some(mut row) = row else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    row.tier = sharing::honoured_tier(env, row.tier);
    let viewer = Viewer::from_credential(&credential);
    if user_revoked(env, &credential.user_id, credential.issued_at).await {
        return json_error(
            ErrorCode::Forbidden,
            "This user session has been revoked.",
            403,
        );
    }
    if !can_view(
        Sharing::from_tier(&row.tier),
        row.user_id.as_deref(),
        &viewer,
    ) {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    let Some(object) = storage
        .bucket
        .get(&format!("blobs/{}", row.content_hash))
        .await
        .map_err(EngineError::new)?
    else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    let files = storage
        .database
        .query_all::<ContentFileRow>(
            SqlStatement::new(
                "SELECT path, content_hash, content_type, size_bytes FROM files WHERE artifact_row_id = ? ORDER BY path",
            )
            .bind_str(&row.row_id),
        )
        .await?;
    record_content_read(env, req, &credential, artifact_id, "GET_CONTENT", None);
    JsonResponseDefinition::json(
        build_org_content_response(
            artifact_id,
            &row,
            &String::from_utf8_lossy(&object.bytes),
            &files,
        ),
        200,
    )
    .into_response()
}

#[derive(Debug, Deserialize)]
pub(crate) struct ArtifactMetadataRow {
    pub(crate) id: String,
    pub(crate) org_id: String,
    pub(crate) tier: String,
    pub(crate) user_id: Option<String>,
    pub(crate) edit_access: String,
    pub(crate) entrypoint: String,
    pub(crate) created_at: String,
    pub(crate) expires_at: Option<String>,
    pub(crate) title: Option<String>,
    pub(crate) description: Option<String>,
    pub(crate) current_version: i64,
    pub(crate) version_count: i64,
    pub(crate) updated_at: String,
    pub(crate) agent: Option<String>,
    pub(crate) repo_url: Option<String>,
    pub(crate) commit_sha: Option<String>,
    pub(crate) model: Option<String>,
    #[serde(default)]
    pub(crate) manifest: Option<String>,
}

pub(crate) fn build_artifact_metadata_response(
    row: &ArtifactMetadataRow,
    viewer: &Viewer<'_>,
) -> Value {
    let access = sharing::artifact_access(
        Sharing::from_tier(&row.tier),
        EditAccess::from_stored(&row.edit_access),
        row.user_id.as_deref(),
        viewer,
        true,
    );
    let provenance = if row.agent.is_some()
        || row.repo_url.is_some()
        || row.commit_sha.is_some()
        || row.model.is_some()
    {
        serde_json::json!({
            "agent": row.agent,
            "repo_url": row.repo_url,
            "commit_sha": row.commit_sha,
            "model": row.model,
        })
    } else {
        Value::Null
    };
    serde_json::json!({
        "id": row.id,
        "tier": row.tier,
        "sharing": access.sharing,
        "edit_access": access.edit_access,
        "owner_user_id": access.owner_user_id,
        "can_edit": access.can_edit,
        "can_change_sharing": access.can_change_sharing,
        "version": row.current_version,
        "version_count": row.version_count,
        "updated_at": row.updated_at,
        "entrypoint": row.entrypoint,
        "created_at": row.created_at,
        "expires_at": row.expires_at,
        "title": row.title,
        "description": row.description,
        "database": crate::artifact_db::database_metadata_from_manifest(row.manifest.as_deref()),
        "files": crate::artifact_db::manifest_file_paths(row.manifest.as_deref()),
        "provenance": provenance,
    })
}

#[derive(Debug, Deserialize)]
struct UploadArtifactRow {
    row_id: String,
    content_type: String,
    expected_size: i64,
    expires_at: Option<String>,
    manifest: String,
    version_id: Option<String>,
    version: Option<i64>,
    expected_base_version: Option<i64>,
}

#[derive(Debug, Deserialize)]
struct VersionCompletionRow {
    expected: i64,
    present: i64,
    current_version: i64,
    tier: String,
    artifact_id: String,
    expected_base_version: Option<i64>,
    expires_at: Option<String>,
    handoff_fence_json: Option<String>,
    title: Option<String>,
    expected_sharing: Option<String>,
    expected_title: Option<String>,
}

async fn cleanup_pending_version<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    version_id: &str,
    manifest_json: &str,
) -> EngineResult<()> {
    let manifest = serde_json::from_str::<PermanentManifest>(manifest_json)?;
    storage
        .database
        .execute(
            SqlStatement::new("DELETE FROM version_files WHERE version_id = ?")
                .bind_str(version_id),
        )
        .await?;
    storage
        .database
        .execute(
            SqlStatement::new("DELETE FROM artifact_versions WHERE id = ?").bind_str(version_id),
        )
        .await?;
    decrement_and_release(storage, &manifest).await
}

#[derive(Clone)]
enum PendingCleanupGuard {
    FenceRefused,
    Expired,
    StaleBase { expected_base: u32 },
}

#[derive(Clone)]
struct PendingCleanup {
    version_id: String,
    manifest: String,
    guard: PendingCleanupGuard,
}

enum PendingCleanupOutcome {
    Cleaned,
    Contention,
}

/// Runs deferred pending-version cleanups under the full lock set for every
/// manifest they decrement. The caller must have released its (narrow)
/// upload locks first: acquiring extra hashes while holding them would
/// break the sorted lock order every acquirer uses. Each cleanup rechecks
/// its guard against fresh state once the full set is held, so a version
/// that was promoted or already removed in the meantime is left alone.
/// Contention on any manifest hash returns `Contention` and cleans up
/// nothing, matching the pre-narrowing behaviour of refusing the request.
async fn run_pending_cleanups<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    cleanups: &[PendingCleanup],
    artifact_row_id: &str,
) -> EngineResult<PendingCleanupOutcome> {
    if cleanups.is_empty() {
        return Ok(PendingCleanupOutcome::Cleaned);
    }
    let mut lock_keys = vec![artifact_lock_key(artifact_row_id)];
    for cleanup in cleanups {
        let manifest = serde_json::from_str::<PermanentManifest>(&cleanup.manifest)
            .map_err(|error| EngineError::new(error.to_string()))?;
        lock_keys.extend(manifest.files.into_iter().map(|file| file.sha256));
    }
    lock_keys.sort();
    lock_keys.dedup();
    let locks = match storage.acquire_content_locks(&lock_keys).await {
        Ok(locks) => locks,
        Err(store::StoreError::Contention) => return Ok(PendingCleanupOutcome::Contention),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    #[derive(Deserialize)]
    struct CleanupStateRow {
        expires_at: Option<String>,
        manifest: String,
        expected_base_version: Option<i64>,
        current_version: i64,
    }
    let result: EngineResult<()> = async {
        for cleanup in cleanups {
            let Some(state) = storage
                .database
                .query_first::<CleanupStateRow>(
                    SqlStatement::new(
                        "SELECT v.expires_at AS expires_at, v.manifest AS manifest, v.expected_base_version AS expected_base_version, a.current_version AS current_version FROM artifact_versions v JOIN artifacts a ON a.row_id = v.artifact_row_id WHERE v.id = ?",
                    )
                    .bind_str(&cleanup.version_id),
                )
                .await?
            else {
                continue;
            };
            if state.expires_at.is_none() {
                continue;
            }
            let should_clean = match cleanup.guard {
                // The rejected upload is still pending under the full manifest locks.
                PendingCleanupGuard::FenceRefused => true,
                PendingCleanupGuard::Expired => {
                    upload_expired(state.expires_at.as_deref(), Utc::now())
                }
                PendingCleanupGuard::StaleBase { expected_base } => {
                    let expected = state
                        .expected_base_version
                        .and_then(|value| u32::try_from(value).ok())
                        .unwrap_or(expected_base);
                    state.current_version.max(1) as u32 != expected
                }
            };
            if should_clean {
                cleanup_pending_version(storage, &cleanup.version_id, &state.manifest).await?;
            }
        }
        Ok(())
    }
    .await;
    let release_result = storage.release_content_locks(&locks).await;
    result?;
    release_result.map_err(|error| EngineError::new(error.to_string()))?;
    Ok(PendingCleanupOutcome::Cleaned)
}

fn stale_base_error_response(base_version: u32, live_version: u32) -> EngineResult<EngineResponse> {
    let mut definition = build_error_response(
        ErrorCode::StaleBase,
        "The artifact is not at the version this publish was built on.",
        409,
    );
    definition.body["error"]["details"] = serde_json::json!({
        "base_version": base_version,
        "live_version": live_version,
    });
    definition.into_response()
}

async fn decrement_and_release<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    manifest: &PermanentManifest,
) -> EngineResult<()> {
    let mut counts: std::collections::BTreeMap<&str, i64> = std::collections::BTreeMap::new();
    for file in &manifest.files {
        *counts.entry(file.sha256.as_str()).or_default() += 1;
    }
    let entries: Vec<(&str, i64)> = counts.into_iter().collect();
    for chunk in entries.chunks(25) {
        let case = chunk
            .iter()
            .map(|_| "WHEN ? THEN ?")
            .collect::<Vec<_>>()
            .join(" ");
        let placeholders = vec!["?"; chunk.len()].join(",");
        let dec_sql = match storage.dialect() {
            SqlDialect::Sqlite => format!(
                "UPDATE blobs SET ref_count = MAX(ref_count - CASE content_hash {case} ELSE 0 END, 0) WHERE content_hash IN ({placeholders})"
            ),
            SqlDialect::Postgres => format!(
                "UPDATE blobs SET ref_count = GREATEST(ref_count - CASE content_hash {case} ELSE 0 END, 0) WHERE content_hash IN ({placeholders})"
            ),
        };
        let mut stmt = SqlStatement::new(dec_sql);
        for (hash, count) in chunk {
            stmt = stmt.bind_str(*hash).bind_i64(*count);
        }
        for (hash, _) in chunk {
            stmt = stmt.bind_str(*hash);
        }
        storage.database.execute(stmt).await?;
    }
    let distinct = entries
        .iter()
        .map(|(hash, _)| (*hash).to_string())
        .collect::<Vec<_>>();
    release_blobs_if_unreferenced(storage, &distinct).await?;
    Ok(())
}

async fn find_upload_targets<D: SqlDb>(
    database: &D,
    org: &str,
    artifact_id: &str,
    content_hash: &str,
    requested_version: Option<u32>,
) -> EngineResult<Vec<UploadArtifactRow>> {
    let dialect = database.dialect();
    if let Some(version) = requested_version.filter(|version| *version > 1) {
        let exact_sql = pick_sql(
            dialect,
            "SELECT a.row_id, json_extract(mf.value, '$.content_type') AS content_type, json_extract(mf.value, '$.size_bytes') AS expected_size, v.expires_at AS expires_at, v.manifest AS manifest, v.id AS version_id, v.version AS version, v.expected_base_version AS expected_base_version FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN artifact_versions v ON v.artifact_row_id = a.row_id, json_each(v.manifest, '$.files') mf WHERE a.id = ? AND o.slug = ? AND json_extract(mf.value, '$.sha256') = ? AND v.version = ? LIMIT 1",
            "SELECT a.row_id, mf.value ->> 'content_type' AS content_type, (mf.value ->> 'size_bytes')::BIGINT AS expected_size, v.expires_at AS expires_at, v.manifest AS manifest, v.id AS version_id, v.version AS version, v.expected_base_version AS expected_base_version FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN artifact_versions v ON v.artifact_row_id = a.row_id CROSS JOIN LATERAL jsonb_array_elements(v.manifest::jsonb -> 'files') AS mf(value) WHERE a.id = ? AND o.slug = ? AND mf.value ->> 'sha256' = ? AND v.version = ? LIMIT 1",
        );
        return Ok(database
            .query_first::<UploadArtifactRow>(
                SqlStatement::new(exact_sql)
                    .bind_str(artifact_id)
                    .bind_str(org)
                    .bind_str(content_hash)
                    .bind_i64(version as i64),
            )
            .await?
            .into_iter()
            .collect());
    }
    let pending_sql = pick_sql(
        dialect,
        "SELECT a.row_id, json_extract(mf.value, '$.content_type') AS content_type, json_extract(mf.value, '$.size_bytes') AS expected_size, v.expires_at AS expires_at, v.manifest AS manifest, v.id AS version_id, v.version AS version, v.expected_base_version AS expected_base_version FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN artifact_versions v ON v.artifact_row_id = a.row_id, json_each(v.manifest, '$.files') mf WHERE a.id = ? AND o.slug = ? AND json_extract(mf.value, '$.sha256') = ? AND v.expires_at IS NOT NULL AND (v.version > a.current_version OR v.expected_base_version IS NOT NULL) ORDER BY v.version ASC",
        "SELECT a.row_id, mf.value ->> 'content_type' AS content_type, (mf.value ->> 'size_bytes')::BIGINT AS expected_size, v.expires_at AS expires_at, v.manifest AS manifest, v.id AS version_id, v.version AS version, v.expected_base_version AS expected_base_version FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN artifact_versions v ON v.artifact_row_id = a.row_id CROSS JOIN LATERAL jsonb_array_elements(v.manifest::jsonb -> 'files') AS mf(value) WHERE a.id = ? AND o.slug = ? AND mf.value ->> 'sha256' = ? AND v.expires_at IS NOT NULL AND (v.version > a.current_version OR v.expected_base_version IS NOT NULL) ORDER BY v.version ASC",
    );
    let pending = database
        .query_all::<UploadArtifactRow>(
            SqlStatement::new(pending_sql)
                .bind_str(artifact_id)
                .bind_str(org)
                .bind_str(content_hash),
        )
        .await?;
    let mut seen_versions = std::collections::HashSet::new();
    let deduped_pending = pending
        .into_iter()
        .filter(|row| match row.version_id.as_deref() {
            Some(version_id) => seen_versions.insert(version_id.to_string()),
            None => true,
        })
        .collect::<Vec<_>>();
    if !deduped_pending.is_empty() {
        return Ok(deduped_pending);
    }
    let current_sql = pick_sql(
        dialect,
        "SELECT a.row_id, json_extract(mf.value, '$.content_type') AS content_type, json_extract(mf.value, '$.size_bytes') AS expected_size, a.expires_at AS expires_at, a.manifest AS manifest, NULL AS version_id, NULL AS version, NULL AS expected_base_version FROM artifacts a, json_each(a.manifest, '$.files') mf JOIN blobs b ON b.content_hash = ? JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND o.slug = ? AND json_extract(mf.value, '$.sha256') = ? LIMIT 1",
        "SELECT a.row_id, mf.value ->> 'content_type' AS content_type, (mf.value ->> 'size_bytes')::BIGINT AS expected_size, a.expires_at AS expires_at, a.manifest AS manifest, NULL AS version_id, NULL AS version, NULL AS expected_base_version FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN blobs b ON b.content_hash = ? CROSS JOIN LATERAL jsonb_array_elements(a.manifest::jsonb -> 'files') AS mf(value) WHERE a.id = ? AND o.slug = ? AND mf.value ->> 'sha256' = ? LIMIT 1",
    );
    Ok(database
        .query_first::<UploadArtifactRow>(
            SqlStatement::new(current_sql)
                .bind_str(content_hash)
                .bind_str(artifact_id)
                .bind_str(org)
                .bind_str(content_hash),
        )
        .await?
        .into_iter()
        .collect())
}

/// Locks for one file upload: the content hash being stored, plus the
/// artifact lock when the upload belongs to a pending version. The artifact
/// lock serializes same-artifact pending uploads and promotion, the quota
/// lock (pushed by the caller) serializes the quota check, and the hash lock
/// serializes this blob's put against release/cleanup for the same hash.
/// Operations that lock whole manifest sets contend on these shared keys, so
/// other manifest hashes need not be locked here. Cleanup paths are the
/// exception: anything that deletes a version and decrements its whole
/// manifest first releases these locks and reacquires the full manifest
/// set (see `run_pending_cleanups` and the expiring-v1 upgrade below).
fn upload_lock_keys(content_hash: &str, artifact_row_id: Option<&str>) -> Vec<String> {
    let mut keys = vec![content_hash.to_string()];
    if let Some(row_id) = artifact_row_id {
        keys.push(artifact_lock_key(row_id));
    }
    keys
}

pub(crate) async fn upload_permanent_file<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:deploy").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let suffix = path.trim_start_matches("/v1/artifacts/");
    let Some((artifact_id, content_hash)) = suffix.split_once("/files/") else {
        return json_error(
            ErrorCode::InvalidArtifactId,
            "Invalid artifact file path.",
            400,
        );
    };
    if artifact_id.is_empty()
        || content_hash.len() != 64
        || !content_hash
            .bytes()
            .all(|byte| byte.is_ascii_hexdigit() && !byte.is_ascii_uppercase())
    {
        return json_error(
            ErrorCode::InvalidArtifactId,
            "Invalid artifact file path.",
            400,
        );
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let database = storage.database;
    let viewer = Viewer::from_credential(&credential);
    let Some((artifact, same_org)) =
        crate::version_routes::version_target(env, &credential.org_id, artifact_id, &viewer)
            .await?
    else {
        return json_error(
            ErrorCode::ArtifactNotFound,
            "Artifact not found or already uploaded.",
            404,
        );
    };
    let artifact_org = artifact.org_id.clone();
    if !can_publish_version(
        Sharing::from_tier(&artifact.tier),
        EditAccess::from_stored(&artifact.edit_access),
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
    let requested_version = match req.query_param("version") {
        None => None,
        Some(raw) => match raw.parse::<u32>() {
            Ok(version) if version >= 1 => Some(version),
            _ => {
                return json_error(
                    ErrorCode::ValidationFailed,
                    "Invalid version query parameter.",
                    400,
                );
            }
        },
    };
    let targets = find_upload_targets(
        database,
        &artifact_org,
        artifact_id,
        content_hash,
        requested_version,
    )
    .await?;
    let Some(first_row) = targets.first() else {
        return json_error(
            ErrorCode::ArtifactNotFound,
            "Artifact not found or already uploaded.",
            404,
        );
    };
    if requested_version.is_none()
        && targets.len() > 1
        && targets
            .iter()
            .any(|target| target.expected_base_version.is_some())
    {
        return json_error(
            ErrorCode::VersionConflict,
            "Multiple pending versions expect this file; pass the ?version query parameter returned when creating the version.",
            409,
        );
    }
    if targets.len() == 1 && first_row.version_id.is_some() && first_row.expires_at.is_none() {
        return EmptyResponseDefinition {
            status: 204,
            headers: Vec::new(),
        }
        .into_response();
    }
    let is_pending_version = first_row.version_id.is_some();
    let row = first_row;
    let expiring_v1 = !is_pending_version && upload_expired(row.expires_at.as_deref(), Utc::now());
    let mut lock_keys = if expiring_v1 {
        org_admin::artifact_version_hashes(database, artifact_id, &artifact_org).await?
    } else {
        upload_lock_keys(
            content_hash,
            is_pending_version.then_some(row.row_id.as_str()),
        )
    };
    lock_keys.push(org_quota_lock_key(&artifact_org));
    lock_keys.sort();
    lock_keys.dedup();
    let mut locks = match storage.acquire_content_locks(&lock_keys).await {
        Ok(locks) => locks,
        Err(store::StoreError::Contention) => return retryable_contention_response(),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let refusal = match quota_refusal(
        database,
        env,
        &artifact_org,
        row.expected_size.max(0) as u64,
        quota::AddKind::Upload,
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
    let dialect = storage.dialect();
    let mut expired_v1_cleanup = false;
    if !is_pending_version && upload_expired(row.expires_at.as_deref(), Utc::now()) {
        if !expiring_v1 {
            // The artifact expired while this upload waited for the narrow
            // locks, which do not cover the other version hashes the
            // cleanup below recomputes. Release them, take the full
            // version hash set in sorted order, and recheck the quota
            // under the reacquired quota lock.
            let release_result = storage.release_content_locks(&locks).await;
            release_result.map_err(|error| EngineError::new(error.to_string()))?;
            let mut full_lock_keys =
                org_admin::artifact_version_hashes(database, artifact_id, &artifact_org).await?;
            full_lock_keys.push(org_quota_lock_key(&artifact_org));
            full_lock_keys.sort();
            full_lock_keys.dedup();
            locks = match storage.acquire_content_locks(&full_lock_keys).await {
                Ok(locks) => locks,
                Err(store::StoreError::Contention) => return retryable_contention_response(),
                Err(error) => return Err(EngineError::new(error.to_string())),
            };
            lock_keys = full_lock_keys;
            let refusal = match quota_refusal(
                database,
                env,
                &artifact_org,
                row.expected_size.max(0) as u64,
                quota::AddKind::Upload,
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
        }
        // Recheck expiry from fresh state under the full lock set: a
        // sibling upload may have completed (and cleared) the expiry, or
        // the artifact may have been deleted, while waiting for locks.
        #[derive(Deserialize)]
        struct V1ExpiresRow {
            expires_at: Option<String>,
        }
        let current = match database
            .query_first::<V1ExpiresRow>(
                SqlStatement::new("SELECT expires_at FROM artifacts WHERE row_id = ?")
                    .bind_str(&row.row_id),
            )
            .await
        {
            Ok(current) => current,
            Err(error) => {
                let _ = storage.release_content_locks(&locks).await;
                return Err(error.into());
            }
        };
        let Some(current) = current else {
            let release_result = storage.release_content_locks(&locks).await;
            release_result.map_err(|error| EngineError::new(error.to_string()))?;
            return json_error(ErrorCode::ArtifactNotFound, "Artifact upload expired.", 404);
        };
        expired_v1_cleanup = upload_expired(current.expires_at.as_deref(), Utc::now());
    }
    if expired_v1_cleanup {
        let recompute_sql = pick_sql(
            dialect,
            "UPDATE blobs SET ref_count = (SELECT COUNT(*) FROM artifact_versions v, json_each(v.manifest, '$.files') mf WHERE json_extract(mf.value, '$.sha256') = blobs.content_hash) WHERE content_hash = ?",
            "UPDATE blobs SET ref_count = (SELECT COUNT(*) FROM artifact_versions v CROSS JOIN LATERAL jsonb_array_elements(v.manifest::jsonb -> 'files') AS mf(value) WHERE mf.value ->> 'sha256' = blobs.content_hash) WHERE content_hash = ?",
        );
        let cleanup: EngineResult<EngineResponse> = async {
            database
                .execute(
                    SqlStatement::new(
                        "DELETE FROM version_files WHERE version_id IN (SELECT id FROM artifact_versions WHERE artifact_row_id = ?)",
                    )
                    .bind_str(&row.row_id),
                )
                .await?;
            database
                .execute(
                    SqlStatement::new("DELETE FROM artifact_versions WHERE artifact_row_id = ?")
                        .bind_str(&row.row_id),
                )
                .await?;
            database
                .execute(
                    SqlStatement::new("DELETE FROM files WHERE artifact_row_id = ?")
                        .bind_str(&row.row_id),
                )
                .await?;
            database
                .execute(
                    SqlStatement::new("DELETE FROM provenance WHERE artifact_row_id = ?")
                        .bind_str(&row.row_id),
                )
                .await?;
            database
                .execute(
                    SqlStatement::new(
                        "DELETE FROM artifact_docs WHERE org_id = ? AND artifact_id = ?",
                    )
                    .bind_str(&artifact_org)
                    .bind_str(artifact_id),
                )
                .await?;
            database
                .execute(
                    SqlStatement::new("DELETE FROM artifacts WHERE row_id = ?")
                        .bind_str(&row.row_id),
                )
                .await?;
            for hash in &lock_keys {
                database
                    .execute(SqlStatement::new(recompute_sql).bind_str(hash))
                    .await?;
            }
            for hash in &lock_keys {
                release_blob_if_unreferenced(&storage, hash).await?;
            }
            json_error(ErrorCode::ArtifactNotFound, "Artifact upload expired.", 404)
        }
        .await;
        let release_result = storage.release_content_locks(&locks).await;
        let response = cleanup?;
        release_result.map_err(|error| EngineError::new(error.to_string()))?;
        return Ok(response);
    }
    let mut unexpired_targets = Vec::new();
    if is_pending_version {
        let mut deferred_cleanups: Vec<PendingCleanup> = Vec::new();
        let now_check = Utc::now();
        for target in &targets {
            let Some(version_id) = target.version_id.as_deref() else {
                continue;
            };
            if upload_expired(target.expires_at.as_deref(), now_check) {
                #[derive(Deserialize)]
                struct ExpiresRow {
                    expires_at: Option<String>,
                }
                let current_expires = match database
                    .query_first::<ExpiresRow>(
                        SqlStatement::new("SELECT expires_at FROM artifact_versions WHERE id = ?")
                            .bind_str(version_id),
                    )
                    .await
                {
                    Ok(current) => current,
                    Err(error) => {
                        let _ = storage.release_content_locks(&locks).await;
                        return Err(error.into());
                    }
                };
                if let Some(current) = current_expires {
                    if current.expires_at.is_some()
                        && upload_expired(current.expires_at.as_deref(), now_check)
                    {
                        deferred_cleanups.push(PendingCleanup {
                            version_id: version_id.to_string(),
                            manifest: target.manifest.clone(),
                            guard: PendingCleanupGuard::Expired,
                        });
                    } else if current.expires_at.is_none() {
                        unexpired_targets.push(target);
                    }
                }
                continue;
            }
            unexpired_targets.push(target);
        }
        if !deferred_cleanups.is_empty() {
            // Cleanup decrements every hash in each expired manifest, so
            // it must run under the full manifest lock set, not the
            // narrow upload locks held here. Release first, clean up
            // under the reacquired set, then retake the narrow locks for
            // the upload itself (and recheck the quota under them).
            let release_result = storage.release_content_locks(&locks).await;
            release_result.map_err(|error| EngineError::new(error.to_string()))?;
            match run_pending_cleanups(&storage, &deferred_cleanups, &row.row_id).await? {
                PendingCleanupOutcome::Contention => {
                    return retryable_contention_response();
                }
                PendingCleanupOutcome::Cleaned => {}
            }
            if unexpired_targets.is_empty() {
                return json_error(ErrorCode::ArtifactNotFound, "Artifact upload expired.", 404);
            }
            lock_keys = upload_lock_keys(content_hash, Some(&row.row_id));
            lock_keys.push(org_quota_lock_key(&artifact_org));
            lock_keys.sort();
            lock_keys.dedup();
            locks = match storage.acquire_content_locks(&lock_keys).await {
                Ok(locks) => locks,
                Err(store::StoreError::Contention) => return retryable_contention_response(),
                Err(error) => return Err(EngineError::new(error.to_string())),
            };
            let refusal = match quota_refusal(
                database,
                env,
                &artifact_org,
                row.expected_size.max(0) as u64,
                quota::AddKind::Upload,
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
        } else if unexpired_targets.is_empty() {
            let release_result = storage.release_content_locks(&locks).await;
            release_result.map_err(|error| EngineError::new(error.to_string()))?;
            return json_error(ErrorCode::ArtifactNotFound, "Artifact upload expired.", 404);
        }
    }
    let bytes = match req.read_body(MAX_FILE_BYTES).await {
        Ok(bytes) => bytes,
        Err(error) => {
            let _ = storage.release_content_locks(&locks).await;
            return match error {
                BodyError::TooLarge => json_error(
                    ErrorCode::BundleTooLarge,
                    "The permanent file is too large.",
                    413,
                ),
                BodyError::Failed(_) => Err(error.into()),
            };
        }
    };
    if uploaded_file_error(content_hash, row.expected_size as usize, &bytes)
        == Some(ErrorCode::HashMismatch)
    {
        let _ = storage.release_content_locks(&locks).await;
        return json_error(
            ErrorCode::HashMismatch,
            "The uploaded file hash does not match.",
            422,
        );
    }
    if uploaded_file_error(content_hash, row.expected_size as usize, &bytes)
        == Some(ErrorCode::ValidationFailed)
    {
        let _ = storage.release_content_locks(&locks).await;
        return json_error(
            ErrorCode::ValidationFailed,
            "The uploaded file size does not match the manifest.",
            422,
        );
    }
    let content_type = row.content_type.clone();
    if let Err(error) = storage
        .bucket
        .put(
            &format!("blobs/{content_hash}"),
            bytes.clone(),
            Some(&content_type),
        )
        .await
    {
        let _ = storage.release_content_locks(&locks).await;
        return Err(EngineError::new(error));
    }
    let now = Utc::now().to_rfc3339();
    if is_pending_version {
        let upsert_vf_pending = pick_sql(
            dialect,
            "INSERT OR REPLACE INTO version_files (version_id, path, content_hash, content_type, size_bytes) SELECT v.id, json_extract(mf.value, '$.path'), ?, json_extract(mf.value, '$.content_type'), json_extract(mf.value, '$.size_bytes') FROM artifact_versions v, json_each(v.manifest, '$.files') mf WHERE v.id = ? AND json_extract(mf.value, '$.sha256') = ? AND (v.expires_at IS NULL OR v.expires_at > ?)",
            "INSERT INTO version_files (version_id, path, content_hash, content_type, size_bytes) SELECT v.id, mf.value ->> 'path', ?, mf.value ->> 'content_type', (mf.value ->> 'size_bytes')::BIGINT FROM artifact_versions v CROSS JOIN LATERAL jsonb_array_elements(v.manifest::jsonb -> 'files') AS mf(value) WHERE v.id = ? AND mf.value ->> 'sha256' = ? AND (v.expires_at IS NULL OR v.expires_at > ?) ON CONFLICT (version_id, path) DO UPDATE SET content_hash = EXCLUDED.content_hash, content_type = EXCLUDED.content_type, size_bytes = EXCLUDED.size_bytes",
        );
        let completion_sql = pick_sql(
            dialect,
            "SELECT (SELECT COUNT(*) FROM json_each(v.manifest, '$.files')) AS expected, (SELECT COUNT(*) FROM version_files vf WHERE vf.version_id = v.id) AS present, a.current_version AS current_version, a.tier AS tier, a.id AS artifact_id, v.expected_base_version AS expected_base_version, v.expires_at AS expires_at, v.handoff_fence_json AS handoff_fence_json, v.title AS title, v.expected_sharing AS expected_sharing, v.expected_title AS expected_title FROM artifact_versions v JOIN artifacts a ON a.row_id = v.artifact_row_id WHERE v.id = ?",
            "SELECT (SELECT COUNT(*) FROM jsonb_array_elements(v.manifest::jsonb -> 'files') AS mf(value)) AS expected, (SELECT COUNT(*) FROM version_files vf WHERE vf.version_id = v.id) AS present, a.current_version AS current_version, a.tier AS tier, a.id AS artifact_id, v.expected_base_version AS expected_base_version, v.expires_at AS expires_at, v.handoff_fence_json AS handoff_fence_json, v.title AS title, v.expected_sharing AS expected_sharing, v.expected_title AS expected_title FROM artifact_versions v JOIN artifacts a ON a.row_id = v.artifact_row_id WHERE v.id = ?",
        );
        let target_count = targets.len();
        let mut promoted_handoff_version: Option<u64> = None;
        let pending: EngineResult<(Option<EngineResponse>, Vec<PendingCleanup>)> = async {
            let mut stale_conflict: Option<EngineResponse> = None;
            let mut stale_cleanups: Vec<PendingCleanup> = Vec::new();
            let mut any_progressed = false;
            for target in &unexpired_targets {
                let Some(version_id) = target.version_id.as_deref() else {
                    continue;
                };
                database
                    .execute(
                        SqlStatement::new(upsert_vf_pending)
                            .bind_str(content_hash)
                            .bind_str(version_id)
                            .bind_str(content_hash)
                            .bind_str(&now),
                    )
                    .await?;
                let Some(completion) = database
                    .query_first::<VersionCompletionRow>(
                        SqlStatement::new(completion_sql).bind_str(version_id),
                    )
                    .await?
                else {
                    if target_count == 1 {
                        return Ok((
                            Some(json_error(
                                ErrorCode::VersionConflict,
                                "Another version was published while preparing this upload.",
                                409,
                            )?),
                            stale_cleanups,
                        ));
                    }
                    continue;
                };
                if completion.expires_at.is_none() {
                    any_progressed = true;
                    continue;
                }
                // The target snapshot was loaded before taking the artifact
                // lock. A sibling may have expired it (including a public
                // confirmation refusal) while this upload waited. Even if
                // all files now exist, never promote an expired reservation.
                if upload_expired(completion.expires_at.as_deref(), Utc::now()) {
                    stale_cleanups.push(PendingCleanup {
                        version_id: version_id.to_string(),
                        manifest: target.manifest.clone(),
                        guard: PendingCleanupGuard::Expired,
                    });
                    stale_conflict = Some(json_error(
                        ErrorCode::ArtifactNotFound,
                        "Artifact upload expired.",
                        404,
                    )?);
                    continue;
                }
                let expected_base = completion
                    .expected_base_version
                    .and_then(|value| u32::try_from(value).ok());
                let live_version = completion.current_version.max(1) as u32;
                if let Some(expected) = expected_base {
                    if live_version != expected {
                        stale_cleanups.push(PendingCleanup {
                            version_id: version_id.to_string(),
                            manifest: target.manifest.clone(),
                            guard: PendingCleanupGuard::StaleBase { expected_base: expected },
                        });
                        stale_conflict = Some(stale_base_error_response(expected, live_version)?);
                        continue;
                    }
                }
                if completion.expected > 0 && completion.present >= completion.expected {
                    let version = target.version.unwrap_or(1).max(1) as u32;
                    let mut statements = version_routes::public_overwrite_transaction_guard(
                        &target.row_id,
                        &now,
                        completion.expected_sharing.as_deref(),
                        completion.expected_title.as_deref(),
                        events::regulated_mode_enabled(env),
                    );
                    if let Some(condition) = version_routes::cross_org_write_guard(same_org) {
                        statements.push(version_routes::cross_org_guard_statement(
                            &target.row_id,
                            &now,
                            condition,
                        ));
                    }
                    statements.extend(version_routes::promotion_statements(
                        &target.row_id,
                        version_id,
                        version,
                        live_version,
                        &now,
                        !same_org,
                        expected_base,
                    ));
                    if let Some(raw_fence) = completion.handoff_fence_json.as_deref() {
                        if let Ok(fence) =
                            serde_json::from_str::<crate::handoff_routes::HandoffFence>(raw_fence)
                        {
                            let prep = crate::handoff_routes::prepare_fenced_commit(
                                env,
                                &credential,
                                &fence,
                                &completion.artifact_id,
                                live_version,
                                version,
                                true,
                                |hv| {
                                    let tier = sharing::honoured_tier(env, completion.tier.clone());
                                    let mut response = version_routes::build_version_response(
                                        &completion.artifact_id,
                                        &env_string(env, "ARTFCT_PUBLIC_BASE_URL", DEFAULT_BASE_URL),
                                        version,
                                        false,
                                        Vec::new(),
                                        version_routes::tier_from_database(&tier),
                                        sharing::Sharing::from_tier(&tier),
                                        completion.title.as_deref(),
                                    );
                                    response.handoff_version = Some(hv);
                                    serde_json::to_value(response).unwrap_or(Value::Null)
                                },
                                Utc::now(),
                            )
                            .await?;
                            match prep {
                                crate::handoff_routes::FencePreparation::Cached(mut resp) => {
                                    if let Ok(parsed) =
                                        serde_json::from_slice::<Value>(&resp.body)
                                    {
                                        if let Some(hv) =
                                            parsed.get("handoff_version").and_then(Value::as_u64)
                                        {
                                            resp.set_header(
                                                "X-Artfct-Handoff-Version",
                                                hv.to_string(),
                                            );
                                        }
                                    }
                                    return Ok((Some(resp), stale_cleanups));
                                }
                                crate::handoff_routes::FencePreparation::Refused(resp) => {
                                    stale_cleanups.push(PendingCleanup {
                                        version_id: version_id.to_string(),
                                        manifest: target.manifest.clone(),
                                        guard: PendingCleanupGuard::FenceRefused,
                                    });
                                    stale_conflict = Some(resp);
                                    continue;
                                }
                                crate::handoff_routes::FencePreparation::Ready(prepared) => {
                                    promoted_handoff_version = Some(prepared.handoff_version);
                                    statements.extend(prepared.statements);
                                }
                            }
                        }
                    }
                    let outbox_now = events::now_utc_iso_millis();
                    statements.push(outbox_artifact_version_created_statement(
                        &artifact_org,
                        &completion.artifact_id,
                        version,
                        permanent_tier_from_database(&sharing::honoured_tier(
                            env,
                            completion.tier.clone(),
                        )),
                        &credential.org_id,
                        &credential.user_id,
                        credential.actor_id.as_deref(),
                        &outbox_now,
                    ));
                    if let Err(error) = storage.execute_batch(statements).await {
                        let message = error.to_string();
                        if version_routes::is_public_overwrite_guard_violation(&message)
                            || version_routes::is_cross_org_guard_violation(&message)
                        {
                            // Permanently expire the refused pending version before
                            // releasing the artifact lock. A sibling PUT must not
                            // promote it later if the public audience changes again.
                            database
                                .execute(
                                    SqlStatement::new(
                                        "UPDATE artifact_versions SET expires_at = ? WHERE id = ? AND expires_at IS NOT NULL",
                                    )
                                    .bind_str(&now)
                                    .bind_str(version_id),
                                )
                                .await?;
                            stale_cleanups.push(PendingCleanup {
                                version_id: version_id.to_string(),
                                manifest: target.manifest.clone(),
                                guard: PendingCleanupGuard::Expired,
                            });
                            stale_conflict = Some(
                                if version_routes::is_public_overwrite_guard_violation(&message) {
                                    version_routes::public_overwrite_commit_refusal(
                                        env,
                                        &credential.org_id,
                                        artifact_id,
                                        &target.row_id,
                                        &viewer,
                                        completion.expected_sharing.as_deref(),
                                        completion.expected_title.as_deref(),
                                    )
                                    .await?
                                } else {
                                    json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404)?
                                },
                            );
                            continue;
                        }
                        if crate::handoff_routes::is_handoff_fence_guard_violation(&message) {
                            stale_cleanups.push(PendingCleanup {
                                version_id: version_id.to_string(),
                                manifest: target.manifest.clone(),
                                guard: PendingCleanupGuard::FenceRefused,
                            });
                            stale_conflict =
                                Some(crate::handoff_routes::claim_fenced_error_response()?);
                            continue;
                        }
                        if let Some(expected) = expected_base {
                            if version_routes::is_stale_base_guard_violation(&message) {
                                #[derive(Deserialize)]
                                struct LiveVersionRow {
                                    current_version: i64,
                                }
                                let latest = database
                                    .query_first::<LiveVersionRow>(
                                        SqlStatement::new(
                                            "SELECT current_version FROM artifacts WHERE row_id = ?",
                                        )
                                        .bind_str(&target.row_id),
                                    )
                                    .await?
                                    .map(|item| item.current_version.max(1) as u32)
                                    .unwrap_or(live_version);
                                stale_cleanups.push(PendingCleanup {
                                    version_id: version_id.to_string(),
                                    manifest: target.manifest.clone(),
                                    guard: PendingCleanupGuard::StaleBase {
                                        expected_base: expected,
                                    },
                                });
                                stale_conflict =
                                    Some(stale_base_error_response(expected, latest)?);
                                continue;
                            }
                        }
                        return Err(EngineError::new(message));
                    }
                    env.events().wake_outbox();
                    any_progressed = true;
                } else {
                    any_progressed = true;
                }
            }
            if target_count == 1 || !any_progressed {
                return Ok((stale_conflict, stale_cleanups));
            }
            Ok((None, stale_cleanups))
        }
        .await;
        let release_result = storage.release_content_locks(&locks).await;
        let (conflict, stale_cleanups) = pending?;
        if !stale_cleanups.is_empty() {
            // As with expired cleanups above, the stale cleanup must run
            // under the full manifest lock set after the narrow upload
            // locks are released, with its guard rechecked under lock.
            match run_pending_cleanups(&storage, &stale_cleanups, &row.row_id).await? {
                PendingCleanupOutcome::Contention => {
                    release_result.map_err(|error| EngineError::new(error.to_string()))?;
                    // The refused upload is already permanently expired.
                    // Do not hide its approval conflict behind cleanup
                    // contention and instruct callers to retry the write.
                    if let Some(response) = conflict {
                        let public_refusal = serde_json::from_slice::<Value>(&response.body)
                            .ok()
                            .is_some_and(|body| {
                                body["error"]["details"]["reason"]
                                    == "public_overwrite_requires_confirmation"
                            });
                        if public_refusal {
                            return Ok(response);
                        }
                    }
                    return retryable_contention_response();
                }
                PendingCleanupOutcome::Cleaned => {}
            }
        }
        release_result.map_err(|error| EngineError::new(error.to_string()))?;
        if let Some(response) = conflict {
            return Ok(response);
        }
        let mut response = EngineResponse::empty(204);
        if let Some(hv) = promoted_handoff_version {
            response.set_header("X-Artfct-Handoff-Version", hv.to_string());
        }
        return Ok(response);
    }
    let upsert_files_sql = pick_sql(
        dialect,
        "INSERT OR REPLACE INTO files (artifact_row_id, path, content_hash, content_type, size_bytes) SELECT a.row_id, json_extract(mf.value, '$.path'), ?, json_extract(mf.value, '$.content_type'), json_extract(mf.value, '$.size_bytes') FROM artifacts a, json_each(a.manifest, '$.files') mf JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND o.slug = ? AND json_extract(mf.value, '$.sha256') = ? AND (a.expires_at IS NULL OR a.expires_at > ?)",
        "INSERT INTO files (artifact_row_id, path, content_hash, content_type, size_bytes) SELECT a.row_id, mf.value ->> 'path', ?, mf.value ->> 'content_type', (mf.value ->> 'size_bytes')::BIGINT FROM artifacts a JOIN orgs o ON o.id = a.org_id CROSS JOIN LATERAL jsonb_array_elements(a.manifest::jsonb -> 'files') AS mf(value) WHERE a.id = ? AND o.slug = ? AND mf.value ->> 'sha256' = ? AND (a.expires_at IS NULL OR a.expires_at > ?) ON CONFLICT (artifact_row_id, path) DO UPDATE SET content_hash = EXCLUDED.content_hash, content_type = EXCLUDED.content_type, size_bytes = EXCLUDED.size_bytes",
    );
    let upsert_vf_sql = pick_sql(
        dialect,
        "INSERT OR REPLACE INTO version_files (version_id, path, content_hash, content_type, size_bytes) SELECT v.id, json_extract(mf.value, '$.path'), ?, json_extract(mf.value, '$.content_type'), json_extract(mf.value, '$.size_bytes') FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN artifact_versions v ON v.artifact_row_id = a.row_id AND v.version = a.current_version, json_each(a.manifest, '$.files') mf WHERE a.id = ? AND o.slug = ? AND json_extract(mf.value, '$.sha256') = ? AND (a.expires_at IS NULL OR a.expires_at > ?)",
        "INSERT INTO version_files (version_id, path, content_hash, content_type, size_bytes) SELECT v.id, mf.value ->> 'path', ?, mf.value ->> 'content_type', (mf.value ->> 'size_bytes')::BIGINT FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN artifact_versions v ON v.artifact_row_id = a.row_id AND v.version = a.current_version CROSS JOIN LATERAL jsonb_array_elements(a.manifest::jsonb -> 'files') AS mf(value) WHERE a.id = ? AND o.slug = ? AND mf.value ->> 'sha256' = ? AND (a.expires_at IS NULL OR a.expires_at > ?) ON CONFLICT (version_id, path) DO UPDATE SET content_hash = EXCLUDED.content_hash, content_type = EXCLUDED.content_type, size_bytes = EXCLUDED.size_bytes",
    );
    let artifact_complete_sql = pick_sql(
        dialect,
        "UPDATE artifacts SET expires_at = NULL WHERE id = ? AND org_id = ? AND (expires_at IS NULL OR expires_at > ?) AND NOT EXISTS (SELECT 1 FROM json_each(manifest, '$.files') mf WHERE NOT EXISTS (SELECT 1 FROM files f WHERE f.artifact_row_id = artifacts.row_id AND f.path = json_extract(mf.value, '$.path')))",
        "UPDATE artifacts SET expires_at = NULL WHERE id = ? AND org_id = ? AND (expires_at IS NULL OR expires_at > ?) AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements(manifest::jsonb -> 'files') AS mf(value) WHERE NOT EXISTS (SELECT 1 FROM files f WHERE f.artifact_row_id = artifacts.row_id AND f.path = mf.value ->> 'path'))",
    );
    let version_complete_sql = pick_sql(
        dialect,
        "UPDATE artifact_versions SET expires_at = NULL WHERE artifact_row_id IN (SELECT row_id FROM artifacts WHERE id = ? AND org_id = ? AND (expires_at IS NULL OR expires_at > ?) AND NOT EXISTS (SELECT 1 FROM json_each(artifacts.manifest, '$.files') mf WHERE NOT EXISTS (SELECT 1 FROM files f WHERE f.artifact_row_id = artifacts.row_id AND f.path = json_extract(mf.value, '$.path')))) AND version = (SELECT current_version FROM artifacts WHERE id = ? AND org_id = ?)",
        "UPDATE artifact_versions SET expires_at = NULL WHERE artifact_row_id IN (SELECT row_id FROM artifacts WHERE id = ? AND org_id = ? AND (expires_at IS NULL OR expires_at > ?) AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements(artifacts.manifest::jsonb -> 'files') AS mf(value) WHERE NOT EXISTS (SELECT 1 FROM files f WHERE f.artifact_row_id = artifacts.row_id AND f.path = mf.value ->> 'path'))) AND version = (SELECT current_version FROM artifacts WHERE id = ? AND org_id = ?)",
    );
    // Upserts, completion checks and the lock release run in one batch:
    // the completion updates must see this upload's rows, the locks free
    // up exactly when the rows commit, and one transaction is one
    // database call instead of three on the quota-lock-serialized path.
    // A failed statement rolls the batch back (locks included), so the
    // error path releases the locks explicitly below.
    let mut statements = vec![
        SqlStatement::new(upsert_files_sql)
            .bind_str(content_hash)
            .bind_str(artifact_id)
            .bind_str(&artifact_org)
            .bind_str(content_hash)
            .bind_str(&now),
        SqlStatement::new(upsert_vf_sql)
            .bind_str(content_hash)
            .bind_str(artifact_id)
            .bind_str(&artifact_org)
            .bind_str(content_hash)
            .bind_str(&now),
        SqlStatement::new(artifact_complete_sql)
            .bind_str(artifact_id)
            .bind_str(&artifact_org)
            .bind_str(&now),
        SqlStatement::new(version_complete_sql)
            .bind_str(artifact_id)
            .bind_str(&artifact_org)
            .bind_str(&now)
            .bind_str(artifact_id)
            .bind_str(&artifact_org),
    ];
    statements.extend(store::release_lock_statements(&locks));
    let file_result = database.batch(statements).await;
    let release_result = match &file_result {
        Ok(_) => Ok(()),
        Err(_) => storage.release_content_locks(&locks).await,
    };
    file_result?;
    release_result.map_err(|error| EngineError::new(error.to_string()))?;
    EmptyResponseDefinition {
        status: 204,
        headers: Vec::new(),
    }
    .into_response()
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "snake_case")]
struct RevocationWriteRequest {
    jti: String,
    expires_at_unix: i64,
    /// Set for a `user:{id}` entry only: when the user was removed, and how long
    /// the control plane's artifact links live.
    revoked_at_unix: Option<i64>,
    access_token_ttl_seconds: Option<i64>,
}

#[derive(Debug, Deserialize)]
struct PermanentArtifactRow {
    org: String,
    content_hash: String,
    entrypoint: String,
    tier: String,
    user_id: Option<String>,
    content_type: String,
    expires_at: Option<String>,
    manifest: String,
}

pub(crate) const METADATA_BY_ID_SQL: &str = "SELECT a.id AS id, o.slug AS org_id, a.tier AS tier, a.user_id AS user_id, a.edit_access AS edit_access, a.entrypoint AS entrypoint, a.created_at AS created_at, a.expires_at AS expires_at, a.title AS title, a.description AS description, a.current_version AS current_version, (SELECT COUNT(*) FROM artifact_versions v WHERE v.artifact_row_id = a.row_id AND v.expires_at IS NULL) AS version_count, COALESCE(a.updated_at, a.created_at) AS updated_at, p.agent AS agent, p.repo_url AS repo_url, p.commit_sha AS commit_sha, json_extract(p.payload, '$.model') AS model, a.manifest AS manifest FROM artifacts a JOIN orgs o ON o.id = a.org_id LEFT JOIN provenance p ON p.artifact_row_id = a.row_id WHERE a.id = ? AND a.revoked_at IS NULL ORDER BY a.row_id LIMIT 1";
pub(crate) const METADATA_BY_ID_SQL_PG: &str = "SELECT a.id AS id, o.slug AS org_id, a.tier AS tier, a.user_id AS user_id, a.edit_access AS edit_access, a.entrypoint AS entrypoint, a.created_at AS created_at, a.expires_at AS expires_at, a.title AS title, a.description AS description, a.current_version AS current_version, (SELECT COUNT(*) FROM artifact_versions v WHERE v.artifact_row_id = a.row_id AND v.expires_at IS NULL) AS version_count, COALESCE(a.updated_at, a.created_at) AS updated_at, p.agent AS agent, p.repo_url AS repo_url, p.commit_sha AS commit_sha, p.payload::jsonb ->> 'model' AS model, a.manifest AS manifest FROM artifacts a JOIN orgs o ON o.id = a.org_id LEFT JOIN provenance p ON p.artifact_row_id = a.row_id WHERE a.id = ? AND a.revoked_at IS NULL ORDER BY a.row_id LIMIT 1";

pub(crate) async fn get_artifact_metadata<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:read").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let artifact_id = path
        .trim_start_matches("/v1/artifacts/")
        .trim_end_matches('/');
    if artifact_id.is_empty() {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    let database = env.db();
    let sql = pick_sql(
        database.dialect(),
        METADATA_BY_ID_SQL,
        METADATA_BY_ID_SQL_PG,
    );
    let row = database
        .query_first::<ArtifactMetadataRow>(SqlStatement::new(sql).bind_str(artifact_id))
        .await?;
    let org_row = row.as_ref().map(|row| ArtifactOrgRow {
        id: row.id.clone(),
        org_id: row.org_id.clone(),
    });
    match decide_artifact_visibility(org_row.as_ref(), &credential.org_id) {
        ArtifactLookupDecision::NotFound => {
            json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404)
        }
        ArtifactLookupDecision::Visible => {
            let mut row = row.expect("Visible is only returned when a row was fetched");
            row.tier = sharing::honoured_tier(env, row.tier);
            let viewer = Viewer::from_credential(&credential);
            if !can_view(
                Sharing::from_tier(&row.tier),
                row.user_id.as_deref(),
                &viewer,
            ) {
                return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
            }
            JsonResponseDefinition::json(build_artifact_metadata_response(&row, &viewer), 200)
                .into_response()
        }
    }
}

pub(crate) async fn write_revocation<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let authorization = req.header("Authorization");
    if !authorized_for_revocation_write(authorization, env) {
        return json_error(
            ErrorCode::Unauthorized,
            "Invalid revocation credential.",
            401,
        );
    }
    let payload = match req.json::<RevocationWriteRequest>().await {
        Ok(payload) => payload,
        Err(_) => return json_error(ErrorCode::InvalidJson, "Invalid JSON request body.", 400),
    };
    let now = Utc::now().timestamp();
    let ttl_seconds = (payload.expires_at_unix - now).max(MIN_EXPIRATION_TTL_SECONDS as i64) as u64;
    let value = match (payload.revoked_at_unix, payload.access_token_ttl_seconds) {
        (Some(revoked_at), Some(access_token_ttl)) => serde_json::to_string(&UserRevocation {
            revoked_at: revoked_at.max(now),
            access_token_ttl,
        })?,
        _ => REVOKED_OUTRIGHT.to_string(),
    };
    env.auth()
        .revoke_jti(&payload.jti, &value, ttl_seconds)
        .await
        .map_err(EngineError::new)?;
    JsonResponseDefinition::json(serde_json::json!({"revoked": true}), 200).into_response()
}

pub(crate) fn derive_visitor_key(
    secret: Option<&str>,
    org: &str,
    ip: &str,
    user_agent: &str,
    now: chrono::DateTime<Utc>,
) -> Option<String> {
    let secret = secret?;
    let message = format!("{}|{ip}|{user_agent}|{org}", now.format("%Y-%m-%d"));
    Some(
        store::hmac_sha256(secret.as_bytes(), message.as_bytes())
            .iter()
            .map(|byte| format!("{byte:02x}"))
            .collect(),
    )
}

fn visitor_key_secret<E: EngineEnv>(env: &E) -> Option<String> {
    env.var(VISITOR_KEY_SECRET_ENV)
}

async fn permanent_artifact_row<D: SqlDb>(
    database: &D,
    artifact_id: &str,
    requested_path: Option<&str>,
    version: Option<u32>,
) -> EngineResult<Option<PermanentArtifactRow>> {
    let dialect = database.dialect();
    match version {
        None => {
            let sql = pick_sql(
                dialect,
                "SELECT f.content_hash, a.entrypoint, a.tier, a.user_id, f.content_type, a.expires_at, a.manifest, o.slug AS org FROM artifacts a JOIN files f ON f.artifact_row_id = a.row_id JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND f.path = COALESCE(?, a.entrypoint) AND (a.expires_at IS NULL OR a.expires_at > ?) AND a.revoked_at IS NULL AND NOT EXISTS (SELECT 1 FROM json_each(a.manifest, '$.files') mf WHERE NOT EXISTS (SELECT 1 FROM files complete WHERE complete.artifact_row_id = a.row_id AND complete.path = json_extract(mf.value, '$.path'))) ORDER BY a.row_id LIMIT 1",
                "SELECT f.content_hash, a.entrypoint, a.tier, a.user_id, f.content_type, a.expires_at, a.manifest, o.slug AS org FROM artifacts a JOIN files f ON f.artifact_row_id = a.row_id JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND f.path = COALESCE(?, a.entrypoint) AND (a.expires_at IS NULL OR a.expires_at > ?) AND a.revoked_at IS NULL AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements(a.manifest::jsonb -> 'files') AS mf(value) WHERE NOT EXISTS (SELECT 1 FROM files complete WHERE complete.artifact_row_id = a.row_id AND complete.path = mf.value ->> 'path')) ORDER BY a.row_id LIMIT 1",
            );
            database
                .query_first::<PermanentArtifactRow>(
                    SqlStatement::new(sql)
                        .bind_str(artifact_id)
                        .bind_opt_str(requested_path)
                        .bind_str(Utc::now().to_rfc3339()),
                )
                .await
                .map_err(Into::into)
        }
        Some(version) => {
            let sql = pick_sql(
                dialect,
                "SELECT vf.content_hash, v.entrypoint, a.tier, a.user_id, vf.content_type, v.expires_at, v.manifest, o.slug AS org FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN artifact_versions v ON v.artifact_row_id = a.row_id AND v.version = ? JOIN version_files vf ON vf.version_id = v.id AND vf.path = COALESCE(?, v.entrypoint) WHERE a.id = ? AND a.revoked_at IS NULL AND v.expires_at IS NULL AND NOT EXISTS (SELECT 1 FROM json_each(v.manifest, '$.files') mf WHERE NOT EXISTS (SELECT 1 FROM version_files complete WHERE complete.version_id = v.id AND complete.path = json_extract(mf.value, '$.path'))) ORDER BY a.row_id LIMIT 1",
                "SELECT vf.content_hash, v.entrypoint, a.tier, a.user_id, vf.content_type, v.expires_at, v.manifest, o.slug AS org FROM artifacts a JOIN orgs o ON o.id = a.org_id JOIN artifact_versions v ON v.artifact_row_id = a.row_id AND v.version = ? JOIN version_files vf ON vf.version_id = v.id AND vf.path = COALESCE(?, v.entrypoint) WHERE a.id = ? AND a.revoked_at IS NULL AND v.expires_at IS NULL AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements(v.manifest::jsonb -> 'files') AS mf(value) WHERE NOT EXISTS (SELECT 1 FROM version_files complete WHERE complete.version_id = v.id AND complete.path = mf.value ->> 'path')) ORDER BY a.row_id LIMIT 1",
            );
            database
                .query_first::<PermanentArtifactRow>(
                    SqlStatement::new(sql)
                        .bind_i64(version as i64)
                        .bind_opt_str(requested_path)
                        .bind_str(artifact_id),
                )
                .await
                .map_err(Into::into)
        }
    }
}

#[allow(
    clippy::too_many_arguments,
    reason = "mirrors isolated_access_check plus the artifact's sharing level"
)]
pub(crate) fn isolated_access_for_artifact(
    host: Option<&str>,
    token: Option<&str>,
    artifact_id: &str,
    artifact_org: &str,
    sharing: Sharing,
    owner_user_id: Option<&str>,
    secret: Option<&str>,
    now: chrono::DateTime<Utc>,
    origin_suffix: &str,
) -> IsolatedAccess {
    let access = isolated_access_check(
        host,
        token,
        artifact_id,
        artifact_org,
        secret,
        now,
        origin_suffix,
    );
    if access == IsolatedAccess::Authorized {
        if sharing == Sharing::Private {
            let permitted = token
                .and_then(|token| verified_token_viewer(secret, token, artifact_id, now))
                .is_some_and(|viewer| token_opens_private(&viewer, owner_user_id));
            if !permitted {
                return IsolatedAccess::Forbidden;
            }
        }
        return access;
    }
    if !sharing.is_anonymous() {
        return access;
    }
    if let Some(host) = host {
        if let Some((host_org, host_artifact_id)) = parse_isolated_hostname(host, origin_suffix) {
            if host_artifact_id == artifact_id && host_org == artifact_org {
                return IsolatedAccess::Authorized;
            }
        }
    }
    access
}

pub(crate) async fn resolve_permanent_artifact<E: EngineEnv>(
    artifact_id: &str,
    requested_path: Option<&str>,
    version: Option<u32>,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    if requested_path.is_some_and(|path| !is_valid_relative_path(path)) {
        return expired_response();
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let Some(mut row) =
        permanent_artifact_row(storage.database, artifact_id, requested_path, version).await?
    else {
        return expired_response();
    };
    row.tier = sharing::honoured_tier(env, row.tier);
    let host = req.host();
    let authorization = req.header("Authorization");
    let query_token = req.query_param("token");
    let cookie_token = access_token_from_cookie(req.header("Cookie"));
    let token = authorization
        .and_then(|value| value.strip_prefix("Bearer "))
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .map(str::to_string)
        .or(query_token.clone())
        .or(cookie_token);
    let now = Utc::now();
    let sharing = Sharing::from_tier(&row.tier);
    let isolated_access = isolated_access_for_artifact(
        host,
        token.as_deref(),
        artifact_id,
        &row.org,
        sharing,
        row.user_id.as_deref(),
        artifact_token_secret(env).as_deref(),
        now,
        &artifact_origin_suffix(env),
    );
    let origin_suffix = artifact_origin_suffix(env);
    if isolated_access == IsolatedAccess::NotIsolated {
        let path = match (requested_path, version) {
            (Some(path), Some(version)) => format!("/p/{artifact_id}/v:{version}/{path}"),
            (Some(path), None) => format!("/p/{artifact_id}/{path}"),
            (None, Some(version)) => format!("/p/{artifact_id}/v:{version}/"),
            (None, None) => format!("/p/{artifact_id}/"),
        };
        match legacy_bare_host_decision(
            host,
            origin_suffix.as_str(),
            &row.org,
            artifact_id,
            sharing.is_anonymous(),
            &path,
        ) {
            LegacyBareHostDecision::NotLegacy => {}
            LegacyBareHostDecision::Redirect { location } => {
                return Ok(EngineResponse::empty(301)
                    .with_header("Location", location)
                    .with_header("Cache-Control", "no-store"));
            }
            LegacyBareHostDecision::NotFound => return expired_response(),
        }
    }
    let is_navigation = req
        .header("Sec-Fetch-Dest")
        .is_some_and(|dest| dest.eq_ignore_ascii_case("document"));
    if let Some(location) = public_entrypoint_redirect(
        app_frame_ancestor(env).as_deref(),
        isolated_access == IsolatedAccess::NotIsolated,
        is_navigation,
        requested_path,
        sharing,
        artifact_id,
        version,
    ) {
        return Ok(EngineResponse::empty(302)
            .with_header("Location", location)
            .with_header("Cache-Control", "no-store"));
    }
    let mut viewer_user_id = None;
    match isolated_access {
        IsolatedAccess::Forbidden => return isolated_forbidden_response(),
        IsolatedAccess::Authorized => {
            if let Some(tok) = token.as_deref() {
                if let Some(tv) = verified_token_viewer(
                    artifact_token_secret(env).as_deref(),
                    tok,
                    artifact_id,
                    now,
                ) {
                    if let Some(viewer_id) = tv.viewer {
                        if access_token_user_revoked(env, &viewer_id, tok).await {
                            return isolated_forbidden_response();
                        }
                        viewer_user_id = Some(viewer_id);
                    }
                }
            }
        }
        IsolatedAccess::NotIsolated => {
            if !sharing.is_anonymous() {
                match require_org_scope(authorization, env, "artifacts:read").await? {
                    Ok(credential) if credential.org_id == row.org => {
                        if user_revoked(env, &credential.user_id, credential.issued_at).await {
                            return isolated_forbidden_response();
                        }
                        let viewer = Viewer::from_credential(&credential);
                        if !can_view(sharing, row.user_id.as_deref(), &viewer) {
                            return expired_response();
                        }
                        viewer_user_id = Some(credential.user_id.clone());
                    }
                    Ok(_) | Err(_) => return expired_response(),
                }
            }
        }
    }
    let client_ip = req.peer_ip.as_deref().unwrap_or("unknown");
    let mut viewer_key = None;
    if viewer_user_id.is_none() {
        let user_agent = req.header("User-Agent").unwrap_or("unknown");
        viewer_key = derive_visitor_key(
            visitor_key_secret(env).as_deref(),
            &row.org,
            client_ip,
            user_agent,
            now,
        );
    }

    let Some(object) = env
        .blobs()
        .get(&format!("blobs/{}", row.content_hash))
        .await
        .map_err(EngineError::new)?
    else {
        return expired_response();
    };
    let (serve_content_type, serve_bytes) = maybe_render_markdown_response(
        &row.content_type,
        &row.entrypoint,
        requested_path,
        object.bytes,
    );
    let mut manifest =
        serde_json::from_str::<PermanentManifest>(&row.manifest).unwrap_or_else(|_| {
            PermanentManifest {
                entrypoint: row.entrypoint.clone(),
                files: Vec::new(),
                external_origins: Vec::new(),
                unsafe_eval: false,
                db: None,
            }
        });
    let regulated = events::regulated_mode_enabled(env);
    if regulated {
        manifest.external_origins.clear();
        manifest.unsafe_eval = false;
    }
    let mut response = EngineResponse::from_bytes(serve_bytes, 200);
    let is_isolated = isolated_access == IsolatedAccess::Authorized;
    let frame_ancestor = app_frame_ancestor(env);
    for (name, value) in permanent_file_response_headers(
        &serve_content_type,
        &manifest,
        is_isolated || regulated,
        if is_isolated {
            frame_ancestor.as_deref()
        } else {
            None
        },
    ) {
        response.set_header(name, value);
    }
    if isolated_access == IsolatedAccess::Authorized && requested_path.is_none() {
        if let Some(token) = query_token.as_deref() {
            let secret = artifact_token_secret(env);
            if verify_access_token(secret.as_deref(), token, artifact_id, now) {
                let cross_site = artifacts_are_cross_site(
                    env.var(APP_ORIGIN_ENV).as_deref(),
                    &artifact_origin_suffix(env),
                );
                if let Some(cookie) = access_token_cookie(token, now, cross_site) {
                    response.append_header("Set-Cookie", cookie);
                }
            }
        }
    }
    if requested_path.is_none() {
        let actor = viewer_user_id.as_deref().unwrap_or("anonymous");
        let timestamp = now.to_rfc3339_opts(SecondsFormat::Secs, true);
        events::emit_hipaa_audit(
            env,
            &events::HipaaAuditRecord {
                event: "artifact.viewed",
                actor,
                org_id: &row.org,
                artifact_id,
                ip: client_ip,
                timestamp: &timestamp,
                action: Some("GET"),
                collection: None,
                doc_id: None,
                version,
            },
        );
        if version.is_none() || events::audit_jsonl_enabled(env) {
            emit_artifact_viewed(
                env,
                &ArtifactView {
                    org: &row.org,
                    artifact_id,
                    viewer_user_id: viewer_user_id.as_deref(),
                    viewer_key: viewer_key.as_deref(),
                    ip: client_ip,
                    version,
                    audit_only: version.is_some(),
                },
            );
        }
    }
    let _ = row.expires_at;
    Ok(response)
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub(crate) struct ArtifactOrgRow {
    #[allow(dead_code, reason = "carried through to the metadata response")]
    pub(crate) id: String,
    pub(crate) org_id: String,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum ArtifactLookupDecision {
    NotFound,
    Visible,
}

pub(crate) fn decide_artifact_visibility(
    row: Option<&ArtifactOrgRow>,
    credential_org_id: &str,
) -> ArtifactLookupDecision {
    match row {
        Some(row) if row.org_id == credential_org_id => ArtifactLookupDecision::Visible,
        _ => ArtifactLookupDecision::NotFound,
    }
}

pub(crate) fn revocation_write_authorized(
    expected_secret: Option<&str>,
    authorization: Option<&str>,
) -> bool {
    authorization_matches(expected_secret, authorization)
}

pub(crate) fn authorized_for_revocation_write<E: EngineEnv>(
    authorization: Option<&str>,
    env: &E,
) -> bool {
    revocation_write_authorized(
        env.var(REVOCATION_WRITE_SECRET_ENV).as_deref(),
        authorization,
    )
}

pub(crate) fn constant_time_equal(left: &[u8], right: &[u8]) -> bool {
    let mut difference = left.len() ^ right.len();
    for index in 0..left.len().max(right.len()) {
        difference |= usize::from(
            left.get(index).copied().unwrap_or(0) ^ right.get(index).copied().unwrap_or(0),
        );
    }
    difference == 0
}

pub(crate) async fn delete_artifact<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let artifact_id = path.trim_start_matches("/v1/artifacts/");
    if store::is_permanent_id(artifact_id) {
        return delete_permanent_artifact(artifact_id, req, env).await;
    }
    json_error(ErrorCode::InvalidArtifactId, "Invalid artifact id.", 400)
}

#[derive(Debug, PartialEq, Eq)]
pub(crate) struct ListQueryParams {
    pub(crate) sort: store::ListSort,
    pub(crate) sharing: Option<String>,
    pub(crate) kind: Option<String>,
    pub(crate) live: bool,
    pub(crate) ids: Option<Vec<String>>,
    pub(crate) updated_after: Option<String>,
    pub(crate) updated_before: Option<String>,
    pub(crate) owner_user_id: Option<String>,
    pub(crate) title_contains: Option<String>,
}

pub(crate) fn parse_list_query_params(
    params: &std::collections::HashMap<String, String>,
) -> Result<ListQueryParams, &'static str> {
    let sort = match params.get("sort") {
        None => store::ListSort::CreatedAsc,
        Some(raw) => store::ListSort::parse(raw).ok_or(
            "The sort field must be created_asc, created_desc, updated_desc or title_asc.",
        )?,
    };
    let sharing = match params.get("sharing") {
        None => None,
        Some(raw) => Some(
            Sharing::parse(raw)
                .ok_or("The sharing field must be private, team or public.")?
                .tier()
                .to_string(),
        ),
    };
    let kind = match params.get("kind") {
        None => None,
        Some(raw) => match raw.as_str() {
            "html" | "markdown" | "table" => Some(raw.clone()),
            _ => return Err("The kind field must be html, markdown or table."),
        },
    };
    let live = match params.get("live") {
        None => false,
        Some(raw) => match raw.as_str() {
            "true" => true,
            "false" => false,
            _ => return Err("The live field must be true or false."),
        },
    };
    let ids = match params.get("ids") {
        None => None,
        Some(raw) => {
            let values: Vec<String> = raw.split(',').map(str::to_string).collect();
            if values.len() > 200 {
                return Err("The ids field accepts at most 200 artifact ids.");
            }
            if values.iter().any(|id| !store::is_permanent_id(id)) {
                return Err("Every id in the ids field must be a permanent artifact id.");
            }
            Some(values)
        }
    };
    Ok(ListQueryParams {
        sort,
        sharing,
        kind,
        live,
        ids,
        updated_after: params.get("updated_after").cloned(),
        updated_before: params.get("updated_before").cloned(),
        owner_user_id: params.get("owner_user_id").cloned(),
        title_contains: params.get("title_contains").cloned(),
    })
}

pub(crate) async fn list_org_artifacts<E: EngineEnv>(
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
        .trim_end_matches("/artifacts")
        .trim_end_matches('/');
    if let Err(message) = store::validate_slug(org) {
        return json_error(ErrorCode::ValidationFailed, &message, 422);
    }
    if org != credential.org_id {
        return json_error(ErrorCode::ArtifactNotFound, "Organization not found.", 404);
    }
    let params: std::collections::HashMap<String, String> = req.query_pairs().into_iter().collect();
    let viewer = Viewer::from_credential(&credential);
    let parsed = match parse_list_query_params(&params) {
        Ok(parsed) => parsed,
        Err(message) => return json_error(ErrorCode::ValidationFailed, message, 422),
    };
    let filter = store::ArtifactListFilter {
        org: org.to_string(),
        repo_url: params.get("repo_url").cloned(),
        agent: params.get("agent").cloned(),
        created_after: params.get("created_after").cloned(),
        created_before: params.get("created_before").cloned(),
        query: params.get("q").filter(|value| !value.is_empty()).cloned(),
        viewer_user_id: Some(credential.user_id.clone()),
        viewer_reads_private: viewer.is_admin() || viewer.reads_private(),
        updated_after: parsed.updated_after,
        updated_before: parsed.updated_before,
        owner_user_id: parsed.owner_user_id,
        sharing: parsed.sharing,
        title_contains: parsed.title_contains,
        kind: parsed.kind,
        ids: parsed.ids,
        live: parsed.live,
        sort: parsed.sort,
        public_counts_as_team: events::regulated_mode_enabled(env),
    };
    let cursor = params
        .get("cursor")
        .and_then(|raw| store::decode_list_cursor(raw));
    let limit = params
        .get("limit")
        .and_then(|raw| raw.parse::<usize>().ok())
        .filter(|value| *value > 0 && *value <= 200)
        .unwrap_or(50);
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let (items, next_cursor) = storage
        .list_org_artifacts(&filter, cursor.as_ref(), limit)
        .await
        .map_err(|error| EngineError::new(error.to_string()))?;
    let artifacts: Vec<Value> = items
        .into_iter()
        .map(|mut item| {
            item.tier = sharing::honoured_tier(env, item.tier);
            let access = sharing::artifact_access(
                Sharing::from_tier(&item.tier),
                EditAccess::from_stored(&item.edit_access),
                item.owner_user_id.as_deref(),
                &viewer,
                true,
            );
            serde_json::json!({
                "id": item.id.0,
                "org_id": item.org,
                "content_hash": item.content_hash,
                "size_bytes": item.size_bytes,
                "created_at": item.created_at,
                "revoked_at": item.revoked_at,
                "title": item.title,
                "description": item.description,
                "sharing": access.sharing,
                "edit_access": access.edit_access,
                "owner_user_id": access.owner_user_id,
                "can_edit": access.can_edit,
                "can_change_sharing": access.can_change_sharing,
                "provenance": {
                    "agent": item.agent,
                    "repo_url": item.repo_url,
                    "commit_sha": item.commit_sha,
                    "model": item.model,
                },
                "updated_at": item.updated_at,
                "version": item.version,
                "kind": item.kind,
                "database": crate::artifact_db::database_metadata_from_collections_json(item.db_collections.as_deref()),
            })
        })
        .collect();
    JsonResponseDefinition::json(
        serde_json::json!({
            "artifacts": artifacts,
            "next_cursor": next_cursor.as_ref().map(store::encode_list_cursor),
        }),
        200,
    )
    .into_response()
}

#[derive(Debug, Deserialize)]
struct ExistingArtifactRow {
    id: String,
    manifest: String,
    tier: String,
    edit_access: String,
    current_version: i64,
}

pub(crate) fn requested_sharing(raw: &Value) -> std::result::Result<Sharing, &'static str> {
    if let Some(value) = raw.get("sharing") {
        return value
            .as_str()
            .and_then(Sharing::parse)
            .ok_or("The sharing field must be private, team or public.");
    }
    match raw.get("tier").and_then(Value::as_str) {
        None => Ok(Sharing::Team),
        Some("public") => Ok(Sharing::Public),
        Some("secure") => Ok(Sharing::Team),
        Some("private") => Ok(Sharing::Private),
        Some(_) => Err("The tier field must be public, secure or private."),
    }
}

pub(crate) fn requested_edit_access(raw: &Value) -> std::result::Result<EditAccess, &'static str> {
    match raw.get("edit_access") {
        None => Ok(EditAccess::View),
        Some(value) => value
            .as_str()
            .and_then(EditAccess::parse)
            .ok_or("The edit_access field must be view or edit."),
    }
}

#[derive(Debug, Deserialize)]
struct OrgSettingsRow {
    public_sharing_allowed: i64,
}

#[derive(Debug, Deserialize)]
struct OrgExternalOriginsRow {
    external_origins_allowed: i64,
}

pub(crate) async fn public_sharing_allowed<D: SqlDb>(
    database: &D,
    org: &str,
) -> EngineResult<bool> {
    let row = database
        .query_first::<OrgSettingsRow>(
            SqlStatement::new("SELECT public_sharing_allowed FROM org_settings WHERE org_id = ?")
                .bind_str(org),
        )
        .await?;
    Ok(row
        .map(|row| row.public_sharing_allowed != 0)
        .unwrap_or(true))
}

pub(crate) async fn external_origins_allowed<D: SqlDb, E: EngineEnv>(
    database: &D,
    env: &E,
    org: &str,
) -> EngineResult<bool> {
    if events::regulated_mode_enabled(env) {
        return Ok(false);
    }
    let row = database
        .query_first::<OrgExternalOriginsRow>(
            SqlStatement::new("SELECT external_origins_allowed FROM org_settings WHERE org_id = ?")
                .bind_str(org),
        )
        .await?;
    Ok(row
        .map(|row| row.external_origins_allowed != 0)
        .unwrap_or(true))
}

fn permanent_tier_from_database(value: &str) -> ArtifactTier {
    match value {
        "public" => ArtifactTier::Public,
        "secure" => ArtifactTier::Secure,
        _ => ArtifactTier::Private,
    }
}

async fn existing_artifact_response<D: SqlDb, B: BlobStore, E: EngineEnv>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    env: &E,
    org: &str,
    row: &ExistingArtifactRow,
) -> EngineResult<EngineResponse> {
    let existing_manifest: PermanentManifest = serde_json::from_str(&row.manifest)?;
    let present = storage
        .blobs_reusable_in_org(
            org,
            &existing_manifest
                .files
                .iter()
                .map(|file| (file.sha256.clone(), file.size_bytes))
                .collect::<Vec<_>>(),
        )
        .await
        .map_err(|error| EngineError::new(error.to_string()))?;
    let base_url = env_string(env, "ARTFCT_PUBLIC_BASE_URL", DEFAULT_BASE_URL);
    let tier = sharing::honoured_tier(env, row.tier.clone());

    JsonResponseDefinition::json(
        PermanentCreateArtifactResponse {
            id: row.id.clone(),
            url: format!("{}/p/{}/", base_url.trim_end_matches('/'), row.id),
            tier: permanent_tier_from_database(&tier),
            sharing: Sharing::from_tier(&tier),
            edit_access: EditAccess::from_stored(&row.edit_access),
            version: row.current_version.max(1) as u32,
            missing_files: missing_manifest_files(&existing_manifest, &present),
        },
        201,
    )
    .into_response()
}

/// Every fresh copy of a template has the same bytes, so content alone would
/// hand one person another person's page. A pull may only reuse the caller's
/// own copy with the title and sharing they asked for, which is what a retry
/// after a lost response looks like.
#[derive(Clone, Copy)]
pub(crate) struct PullMatch<'a> {
    pub(crate) title: Option<&'a str>,
    pub(crate) tier: &'a str,
}

async fn existing_permanent_by_content<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    org: &str,
    bundle_hash: &str,
    viewer: &Viewer<'_>,
    pull: Option<PullMatch<'_>>,
) -> EngineResult<Option<ExistingArtifactRow>> {
    let statement = if let Some(pull) = pull {
        SqlStatement::new(
            "SELECT id, manifest, tier, edit_access, current_version FROM artifacts WHERE org_id = ? AND content_hash = ? AND revoked_at IS NULL AND user_id = ? AND tier = ? AND COALESCE(title, '') = ? ORDER BY created_at, row_id LIMIT 1",
        )
        .bind_str(org)
        .bind_str(bundle_hash)
        .bind_str(viewer.user_id)
        .bind_str(pull.tier)
        .bind_str(pull.title.unwrap_or_default())
    } else {
        let reads_private = i64::from(viewer.is_admin() || viewer.reads_private());
        SqlStatement::new(
            "SELECT id, manifest, tier, edit_access, current_version FROM artifacts WHERE org_id = ? AND content_hash = ? AND revoked_at IS NULL AND (tier IN ('public', 'secure') OR user_id = ? OR ? = 1) ORDER BY created_at, row_id LIMIT 1",
        )
        .bind_str(org)
        .bind_str(bundle_hash)
        .bind_str(viewer.user_id)
        .bind_i64(reads_private)
    };
    storage
        .database
        .query_first::<ExistingArtifactRow>(statement)
        .await
        .map_err(Into::into)
}

/// The response for a live artifact with this content, or `None` to create one.
///
/// Hard delete and revoke do not wait for the locks create holds here, so the
/// match can go away before its files are checked, and they then look like
/// files the caller must upload. Hard delete removes all of an artifact's rows
/// in one batch before it touches stored files, so if the match is still there
/// after the check, the check saw a live artifact.
pub(crate) async fn live_match_response<D: SqlDb, B: BlobStore, E: EngineEnv>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    env: &E,
    org: &str,
    bundle_hash: &str,
    viewer: &Viewer<'_>,
    pull: Option<PullMatch<'_>>,
) -> EngineResult<Option<EngineResponse>> {
    let Some(existing) =
        existing_permanent_by_content(storage, org, bundle_hash, viewer, pull).await?
    else {
        return Ok(None);
    };
    let response = existing_artifact_response(storage, env, org, &existing).await?;
    let still_live = existing_permanent_by_content(storage, org, bundle_hash, viewer, pull)
        .await?
        .is_some_and(|row| row.id == existing.id);
    Ok(still_live.then_some(response))
}

pub(crate) async fn existing_permanent_response<D: SqlDb, B: BlobStore, E: EngineEnv>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    env: &E,
    org: &str,
    artifact_id: &str,
    viewer: &Viewer<'_>,
) -> EngineResult<Option<EngineResponse>> {
    let reads_private = i64::from(viewer.is_admin() || viewer.reads_private());
    let Some(existing) = storage
        .database
        .query_first::<ExistingArtifactRow>(
            SqlStatement::new(
                "SELECT id, manifest, tier, edit_access, current_version FROM artifacts WHERE org_id = ? AND id = ? AND revoked_at IS NULL AND (tier IN ('public', 'secure') OR user_id = ? OR ? = 1) ORDER BY row_id LIMIT 1",
            )
            .bind_str(org)
            .bind_str(artifact_id)
            .bind_str(viewer.user_id)
            .bind_i64(reads_private),
        )
        .await?
    else {
        return Ok(None);
    };

    Ok(Some(
        existing_artifact_response(storage, env, org, &existing).await?,
    ))
}

pub(crate) fn parse_sharing_path(path: &str) -> Option<&str> {
    let id = path
        .strip_prefix("/v1/artifacts/")?
        .strip_suffix("/sharing")?;
    (!id.is_empty() && !id.contains('/')).then_some(id)
}

#[derive(Debug, Deserialize)]
struct SharingUpdateRow {
    tier: String,
    user_id: Option<String>,
    edit_access: String,
}

#[derive(Debug, Deserialize, Default)]
#[serde(deny_unknown_fields)]
struct ArtifactSharingRequest {
    sharing: Option<String>,
    edit_access: Option<String>,
}

#[derive(Debug, Serialize)]
pub(crate) struct ArtifactSharingResponse {
    pub(crate) id: String,
    pub(crate) sharing: Sharing,
    pub(crate) edit_access: EditAccess,
    pub(crate) tier: &'static str,
    pub(crate) previous_sharing: Sharing,
    pub(crate) previous_edit_access: EditAccess,
}

pub(crate) fn build_sharing_response(
    id: &str,
    sharing: Sharing,
    edit_access: EditAccess,
    previous_sharing: Sharing,
    previous_edit_access: EditAccess,
) -> ArtifactSharingResponse {
    ArtifactSharingResponse {
        id: id.to_string(),
        sharing,
        edit_access,
        tier: sharing.tier(),
        previous_sharing,
        previous_edit_access,
    }
}

pub(crate) async fn update_artifact_sharing<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let Some(artifact_id) = parse_sharing_path(path) else {
        return not_found_response();
    };
    if !store::is_permanent_id(artifact_id) {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:deploy").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let request = match req.json::<ArtifactSharingRequest>().await {
        Ok(request) => request,
        Err(_) => return json_error(ErrorCode::InvalidJson, "Invalid JSON request body.", 400),
    };
    if request.sharing.is_none() && request.edit_access.is_none() {
        return json_error(
            ErrorCode::ValidationFailed,
            "At least one of sharing or edit_access is required.",
            422,
        );
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let row = storage
        .database
        .query_first::<SharingUpdateRow>(
            SqlStatement::new(
                "SELECT a.tier AS tier, a.user_id AS user_id, a.edit_access AS edit_access FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND o.slug = ? AND a.revoked_at IS NULL ORDER BY a.row_id LIMIT 1",
            )
            .bind_str(artifact_id)
            .bind_str(&credential.org_id),
        )
        .await?;
    let Some(mut row) = row else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    row.tier = sharing::honoured_tier(env, row.tier);
    let viewer = Viewer::from_credential(&credential);
    let previous_sharing = Sharing::from_tier(&row.tier);
    let previous_edit_access = EditAccess::from_stored(&row.edit_access);
    if !can_view(previous_sharing, row.user_id.as_deref(), &viewer) {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    if !can_change_sharing(row.user_id.as_deref(), &viewer, true) {
        return json_error(
            ErrorCode::Forbidden,
            "You may not change sharing for this artifact.",
            403,
        );
    }
    let sharing = match &request.sharing {
        Some(value) => match Sharing::parse(value) {
            Some(sharing) => sharing,
            None => {
                return json_error(
                    ErrorCode::ValidationFailed,
                    "The sharing field must be private, team or public.",
                    422,
                )
            }
        },
        None => previous_sharing,
    };
    let edit_access = match &request.edit_access {
        Some(value) => match EditAccess::parse(value) {
            Some(edit_access) => edit_access,
            None => {
                return json_error(
                    ErrorCode::ValidationFailed,
                    "The edit_access field must be view or edit.",
                    422,
                )
            }
        },
        None => previous_edit_access,
    };
    if !sharing_allowed(
        sharing,
        !events::regulated_mode_enabled(env)
            && public_sharing_allowed(storage.database, &credential.org_id).await?,
    ) {
        return json_error(
            ErrorCode::PublicSharingDisabled,
            "This team has turned off public sharing.",
            403,
        );
    }
    let changed = sharing != previous_sharing || edit_access != previous_edit_access;
    let updated = if changed {
        let now = events::now_utc_iso_millis();
        let (event_id, unsigned_body) = build_artifact_sharing_changed_outbox(
            &credential.org_id,
            artifact_id,
            previous_sharing.as_str(),
            sharing.as_str(),
            previous_edit_access.as_str(),
            edit_access.as_str(),
            &credential.user_id,
            credential.actor_id.as_deref(),
            &now,
        );
        match storage.database.dialect() {
            SqlDialect::Postgres => {
                #[derive(Deserialize)]
                struct UpdatedArtifactId {
                    #[allow(dead_code)]
                    id: String,
                }
                storage
                    .database
                    .query_first::<UpdatedArtifactId>(
                        SqlStatement::new(
                            "WITH updated AS (UPDATE artifacts SET tier = ?, edit_access = ? WHERE id = ? AND org_id = ? AND (? <> 'public' OR NOT EXISTS (SELECT 1 FROM org_settings WHERE org_id = ? AND public_sharing_allowed = 0)) RETURNING id), outbox AS (INSERT INTO event_outbox (event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at) SELECT ?, ?, 'artifact.sharing_changed', ?, ?, 0, ? FROM updated) SELECT id FROM updated",
                        )
                        .bind_str(sharing.tier())
                        .bind_str(edit_access.as_str())
                        .bind_str(artifact_id)
                        .bind_str(&credential.org_id)
                        .bind_str(sharing.tier())
                        .bind_str(&credential.org_id)
                        .bind_str(&event_id)
                        .bind_str(&credential.org_id)
                        .bind_str(&unsigned_body)
                        .bind_str(&now)
                        .bind_str(&now),
                    )
                    .await?
                    .is_some()
            }
            SqlDialect::Sqlite => {
                let update_stmt = SqlStatement::new(
                    "UPDATE artifacts SET tier = ?, edit_access = ? WHERE id = ? AND org_id = ? AND (? <> 'public' OR NOT EXISTS (SELECT 1 FROM org_settings WHERE org_id = ? AND public_sharing_allowed = 0))",
                )
                .bind_str(sharing.tier())
                .bind_str(edit_access.as_str())
                .bind_str(artifact_id)
                .bind_str(&credential.org_id)
                .bind_str(sharing.tier())
                .bind_str(&credential.org_id);
                let outbox_stmt = events::insert_outbox_if_changed_sqlite_statement(
                    &event_id,
                    &credential.org_id,
                    "artifact.sharing_changed",
                    &unsigned_body,
                    &now,
                );
                let results = storage
                    .database
                    .batch(vec![update_stmt, outbox_stmt])
                    .await?;
                results.first().is_some_and(|r| r.rows_affected > 0)
            }
        }
    } else {
        storage
            .database
            .execute(
                SqlStatement::new(
                    "UPDATE artifacts SET tier = ?, edit_access = ? WHERE id = ? AND org_id = ? AND (? <> 'public' OR NOT EXISTS (SELECT 1 FROM org_settings WHERE org_id = ? AND public_sharing_allowed = 0))",
                )
                .bind_str(sharing.tier())
                .bind_str(edit_access.as_str())
                .bind_str(artifact_id)
                .bind_str(&credential.org_id)
                .bind_str(sharing.tier())
                .bind_str(&credential.org_id),
            )
            .await?
            .rows_affected
            > 0
    };
    if !updated {
        if sharing == Sharing::Public {
            return json_error(
                ErrorCode::PublicSharingDisabled,
                "This team has turned off public sharing.",
                403,
            );
        }
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    if changed {
        env.events().wake_outbox();
    }
    JsonResponseDefinition::json(
        build_sharing_response(
            artifact_id,
            sharing,
            edit_access,
            previous_sharing,
            previous_edit_access,
        ),
        200,
    )
    .into_response()
}

pub(crate) async fn create_permanent_artifact<E: EngineEnv>(
    raw: &Value,
    authorization: Option<&str>,
    env: &E,
) -> EngineResult<EngineResponse> {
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

    for field in [
        "title",
        "description",
        "thumbnail",
        "preview_blurred",
        "provenance",
    ] {
        if raw.get(field).is_none() {
            return json_error(
                ErrorCode::ValidationFailed,
                "Permanent artifact metadata is incomplete.",
                422,
            );
        }
    }

    let sharing = match requested_sharing(raw) {
        Ok(sharing) => sharing,
        Err(message) => return json_error(ErrorCode::ValidationFailed, message, 422),
    };
    let edit_access = match requested_edit_access(raw) {
        Ok(edit_access) => edit_access,
        Err(message) => return json_error(ErrorCode::ValidationFailed, message, 422),
    };
    let (manifest, bundle_hash) = match validate_permanent_manifest(raw) {
        Ok(value) => value,
        Err(code) => {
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
            return json_error(code, message, status);
        }
    };
    let entrypoint = manifest.entrypoint.as_str();
    let content_hash = bundle_hash.as_str();

    let org = resolve_tenant_org(raw, &credential);
    if let Err(message) = store::validate_slug(&org) {
        return json_error(ErrorCode::ValidationFailed, &message, 422);
    }
    if manifest.db.is_some()
        && !crate::artifact_db_routes::db_enabled_for_org(env.db(), env, &org).await?
    {
        return json_error(
            ErrorCode::Forbidden,
            "Artifact databases are not enabled for this team.",
            403,
        );
    }
    let now = Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true);
    let upload_expires_at =
        (Utc::now() + chrono::Duration::hours(1)).to_rfc3339_opts(SecondsFormat::Secs, true);
    let provenance = raw
        .get("provenance")
        .cloned()
        .unwrap_or_else(|| serde_json::json!({}));
    let artifact_title = clipped_text(raw.get("title"), crate::validation::MAX_TITLE_CHARS);
    let artifact_description = clipped_text(
        raw.get("description"),
        crate::validation::MAX_DESCRIPTION_CHARS,
    );
    let agent = provenance.get("agent").and_then(Value::as_str);
    let repo_url = provenance.get("repo_url").and_then(Value::as_str);
    let commit_sha = provenance.get("commit_sha").and_then(Value::as_str);
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    if !crate::org_admin::org_exists(storage.database, &org).await? {
        return json_error(ErrorCode::ArtifactNotFound, "Organization not found.", 404);
    }
    let org_key = org_quota_lock_key(&org);
    let org_lock_owner = match storage.acquire_content_lock(&org_key).await {
        Ok(owner) => owner,
        Err(store::StoreError::Contention) => return retryable_contention_response(),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let public_allowed = if events::regulated_mode_enabled(env) {
        false
    } else {
        match public_sharing_allowed(storage.database, &org).await {
            Ok(allowed) => allowed,
            Err(error) => {
                let _ = storage
                    .release_content_lock(&org_key, &org_lock_owner)
                    .await;
                return Err(error);
            }
        }
    };
    if !sharing_allowed(
        sharing,
        !events::regulated_mode_enabled(env) && public_allowed,
    ) {
        let _ = storage
            .release_content_lock(&org_key, &org_lock_owner)
            .await;
        return json_error(
            ErrorCode::PublicSharingDisabled,
            "This team has turned off public sharing.",
            403,
        );
    }
    if !manifest.external_origins.is_empty() {
        let allowed = match external_origins_allowed(storage.database, env, &org).await {
            Ok(allowed) => allowed,
            Err(error) => {
                let _ = storage
                    .release_content_lock(&org_key, &org_lock_owner)
                    .await;
                return Err(error);
            }
        };
        if !allowed {
            let _ = storage
                .release_content_lock(&org_key, &org_lock_owner)
                .await;
            return json_error(
                ErrorCode::ExternalOriginsDisabled,
                "External origins are disabled for this workspace.",
                403,
            );
        }
    }
    let declared = quota::declared_bytes(manifest.files.iter().map(|file| file.size_bytes));
    let refusal = match quota_refusal(
        storage.database,
        env,
        &org,
        declared,
        quota::AddKind::Create,
    )
    .await
    {
        Ok(refusal) => refusal,
        Err(error) => {
            let _ = storage
                .release_content_lock(&org_key, &org_lock_owner)
                .await;
            return Err(error);
        }
    };
    if let Some(refusal) = refusal {
        let _ = storage
            .release_content_lock(&org_key, &org_lock_owner)
            .await;
        return Ok(refusal);
    }
    let file_hashes = manifest
        .files
        .iter()
        .map(|file| file.sha256.clone())
        .collect::<Vec<_>>();
    let bundle_key = bundle_lock_key(&org, content_hash);
    let bundle_lock = match storage.acquire_content_lock(&bundle_key).await {
        Ok(owner) => (bundle_key, owner),
        Err(store::StoreError::Contention) => {
            let _ = storage
                .release_content_lock(&org_key, &org_lock_owner)
                .await;
            return retryable_contention_response();
        }
        Err(error) => {
            let _ = storage
                .release_content_lock(&org_key, &org_lock_owner)
                .await;
            return Err(EngineError::new(error.to_string()));
        }
    };
    let is_template_pull = provenance.get("tool").and_then(Value::as_str) == Some("pull_template");
    let existing_lookup = if manifest.db.is_some() {
        Ok(None)
    } else {
        live_match_response(
            &storage,
            env,
            &org,
            content_hash,
            &Viewer::from_credential(&credential),
            is_template_pull.then_some(PullMatch {
                title: artifact_title.as_deref(),
                tier: sharing.tier(),
            }),
        )
        .await
    };
    match existing_lookup {
        Ok(Some(response)) => {
            let release = storage
                .release_content_lock(&bundle_lock.0, &bundle_lock.1)
                .await;
            let org_release = storage
                .release_content_lock(&org_key, &org_lock_owner)
                .await;
            release.map_err(|error| EngineError::new(error.to_string()))?;
            org_release.map_err(|error| EngineError::new(error.to_string()))?;
            return Ok(response);
        }
        Ok(None) => {}
        Err(error) => {
            let _ = storage
                .release_content_lock(&bundle_lock.0, &bundle_lock.1)
                .await;
            let _ = storage
                .release_content_lock(&org_key, &org_lock_owner)
                .await;
            return Err(error);
        }
    }

    let locks = match storage.acquire_content_locks(&file_hashes).await {
        Ok(locks) => locks,
        Err(store::StoreError::Contention) => {
            let _ = storage
                .release_content_lock(&bundle_lock.0, &bundle_lock.1)
                .await;
            let _ = storage
                .release_content_lock(&org_key, &org_lock_owner)
                .await;
            return retryable_contention_response();
        }
        Err(error) => {
            let _ = storage
                .release_content_lock(&bundle_lock.0, &bundle_lock.1)
                .await;
            let _ = storage
                .release_content_lock(&org_key, &org_lock_owner)
                .await;
            return Err(EngineError::new(error.to_string()));
        }
    };
    let database = storage.database;
    let dialect = storage.dialect();
    let row_id = Uuid::new_v4().simple().to_string();
    let version_id = format!("{row_id}-v1");
    let mut artifact_id = store::mint_stable_id();
    let mut created = true;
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
        let existing = storage
            .blobs_reusable_in_org(
                &org,
                &manifest
                    .files
                    .iter()
                    .map(|file| (file.sha256.clone(), file.size_bytes))
                    .collect::<Vec<_>>(),
            )
            .await
            .map_err(|error| EngineError::new(error.to_string()))?;
        let expires_opt = if existing.iter().all(|present| *present) {
            None
        } else {
            Some(upload_expires_at.as_str())
        };
        let manifest_json = serde_json::to_string(&manifest)?;
        let provenance_json = provenance.to_string();
        let mut attempt = 0;
        loop {
            attempt += 1;
            let mut statements = vec![
                SqlStatement::new(insert_user)
                    .bind_str(&credential.user_id)
                    .bind_str(&now),
                SqlStatement::new(
                    "INSERT INTO artifacts (row_id, id, org_id, user_id, content_hash, entrypoint, created_at, updated_at, expires_at, tier, edit_access, manifest, title, description, current_version) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)",
                )
                .bind_str(&row_id)
                .bind_str(&artifact_id)
                .bind_str(&org)
                .bind_str(&credential.user_id)
                .bind_str(content_hash)
                .bind_str(entrypoint)
                .bind_str(&now)
                .bind_str(&now)
                .bind_opt_str(expires_opt)
                .bind_str(sharing.tier())
                .bind_str(edit_access.as_str())
                .bind_str(&manifest_json)
                .bind_opt_str(artifact_title.as_deref())
                .bind_opt_str(artifact_description.as_deref()),
                SqlStatement::new(
                    "INSERT INTO artifact_versions (id, artifact_row_id, version, created_at, content_hash, entrypoint, manifest, title, description, created_by, agent, repo_url, commit_sha, provenance, expires_at) VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                )
                .bind_str(&version_id)
                .bind_str(&row_id)
                .bind_str(&now)
                .bind_str(content_hash)
                .bind_str(entrypoint)
                .bind_str(&manifest_json)
                .bind_opt_str(artifact_title.as_deref())
                .bind_opt_str(artifact_description.as_deref())
                .bind_str(&credential.user_id)
                .bind_opt_str(agent)
                .bind_opt_str(repo_url)
                .bind_opt_str(commit_sha)
                .bind_str(&provenance_json)
                .bind_opt_str(expires_opt),
                SqlStatement::new(
                    "INSERT INTO provenance (artifact_row_id, agent, repo_url, commit_sha, payload) VALUES (?, ?, ?, ?, ?)",
                )
                .bind_str(&row_id)
                .bind_opt_str(agent)
                .bind_opt_str(repo_url)
                .bind_opt_str(commit_sha)
                .bind_str(&provenance_json),
            ];
            if let Some(declared_db) = manifest.db.as_ref() {
                statements.extend(crate::artifact_db_routes::seed_statements(
                    dialect,
                    &org,
                    &artifact_id,
                    declared_db,
                    &now,
                ));
            }
            for (file, is_present) in manifest.files.iter().zip(existing.iter().copied()) {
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
                        SqlStatement::new(
                            "INSERT INTO files (artifact_row_id, path, content_hash, content_type, size_bytes) VALUES (?, ?, ?, ?, ?)",
                        )
                        .bind_str(&row_id)
                        .bind_str(&file.path)
                        .bind_str(&file.sha256)
                        .bind_str(&file.content_type)
                        .bind_i64(file.size_bytes as i64),
                    );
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
            if sharing == Sharing::Public
                && !sharing_allowed(
                    sharing,
                    !events::regulated_mode_enabled(env)
                        && public_sharing_allowed(database, &org).await?,
                )
            {
                return json_error(
                    ErrorCode::PublicSharingDisabled,
                    "This team has turned off public sharing.",
                    403,
                );
            }
            let outbox_now = events::now_utc_iso_millis();
            statements.push(outbox_artifact_created_statement(
                &org,
                &artifact_id,
                permanent_tier_from_database(sharing.tier()),
                credential.actor_id.as_deref(),
                &outbox_now,
            ));
            match storage.execute_batch(statements).await {
                Ok(()) => {
                    let missing_files = missing_manifest_files(&manifest, &existing);
                    let base_url = env_string(env, "ARTFCT_PUBLIC_BASE_URL", DEFAULT_BASE_URL);
                    return JsonResponseDefinition::json(
                        PermanentCreateArtifactResponse {
                            id: artifact_id.clone(),
                            url: format!("{}/p/{artifact_id}/", base_url.trim_end_matches('/')),
                            tier: permanent_tier_from_database(sharing.tier()),
                            sharing,
                            edit_access,
                            version: 1,
                            missing_files,
                        },
                        201,
                    )
                    .into_response();
                }
                Err(error) => {
                    let message = error.to_string();
                    match artifact_insert_conflict(&message) {
                        ArtifactInsertConflict::StableId if attempt < 3 => {
                            artifact_id = store::mint_stable_id();
                        }
                        ArtifactInsertConflict::StableId => {
                            return Err(EngineError::new(message));
                        }
                        ArtifactInsertConflict::OrgPublicId => {
                            if let Some(response) = existing_permanent_response(
                                &storage,
                                env,
                                &org,
                                &artifact_id,
                                &Viewer::from_credential(&credential),
                            )
                            .await?
                            {
                                created = false;
                                return Ok(response);
                            }
                            return Err(EngineError::new(message));
                        }
                        ArtifactInsertConflict::Other => {
                            return Err(EngineError::new(message));
                        }
                    }
                }
            }
        }
    }
    .await;
    let release_result = storage.release_content_locks(&locks).await;
    let bundle_release = storage
        .release_content_lock(&bundle_lock.0, &bundle_lock.1)
        .await;
    let org_release = storage
        .release_content_lock(&org_key, &org_lock_owner)
        .await;
    let response = operation?;
    release_result.map_err(|error| EngineError::new(error.to_string()))?;
    bundle_release.map_err(|error| EngineError::new(error.to_string()))?;
    org_release.map_err(|error| EngineError::new(error.to_string()))?;
    if created && response.status == 201 {
        env.events().wake_outbox();
    }
    Ok(response)
}

pub(crate) fn public_entrypoint_redirect(
    app_origin: Option<&str>,
    shared_origin: bool,
    is_navigation: bool,
    requested_path: Option<&str>,
    sharing: Sharing,
    artifact_id: &str,
    version: Option<u32>,
) -> Option<String> {
    if !shared_origin || !is_navigation || requested_path.is_some() || !sharing.is_anonymous() {
        return None;
    }
    let app = app_origin?;
    Some(match version {
        Some(version) => format!("{app}/a/{artifact_id}/v/{version}"),
        None => format!("{app}/a/{artifact_id}"),
    })
}

#[derive(Debug, Deserialize)]
struct PublicArtifactRow {
    id: String,
    org: String,
    title: Option<String>,
    description: Option<String>,
    current_version: i64,
    version_count: i64,
    updated_at: String,
    edit_access: String,
}

#[allow(
    clippy::too_many_arguments,
    reason = "one argument per documented field keeps the builder a pure mirror of the schema"
)]
pub(crate) fn build_public_artifact_metadata(
    id: &str,
    org: &str,
    title: Option<&str>,
    description: Option<&str>,
    version: i64,
    version_count: i64,
    updated_at: &str,
    edit_access: EditAccess,
) -> Value {
    serde_json::json!({
        "id": id,
        "org": org,
        "title": title,
        "description": description,
        "version": version.max(1),
        "version_count": version_count.max(0),
        "updated_at": updated_at,
        "sharing": Sharing::Public.as_str(),
        "edit_access": edit_access.as_str(),
    })
}

pub(crate) async fn get_public_artifact_metadata<E: EngineEnv>(
    path: &str,
    env: &E,
) -> EngineResult<EngineResponse> {
    let artifact_id = path
        .trim_start_matches("/v1/public/artifacts/")
        .trim_end_matches('/');
    if !store::is_permanent_id(artifact_id) || events::regulated_mode_enabled(env) {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    }
    let row = env
        .db()
        .query_first::<PublicArtifactRow>(
            SqlStatement::new(
                "SELECT a.id, o.slug AS org, a.title, a.description, a.current_version, (SELECT COUNT(*) FROM artifact_versions v WHERE v.artifact_row_id = a.row_id AND v.expires_at IS NULL) AS version_count, COALESCE(a.updated_at, a.created_at) AS updated_at, a.edit_access FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND a.tier = 'public' AND a.revoked_at IS NULL AND a.expires_at IS NULL ORDER BY a.row_id LIMIT 1",
            )
            .bind_str(artifact_id),
        )
        .await?;
    let Some(row) = row else {
        return json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404);
    };
    JsonResponseDefinition::json(
        build_public_artifact_metadata(
            &row.id,
            &row.org,
            row.title.as_deref(),
            row.description.as_deref(),
            row.current_version,
            row.version_count,
            &row.updated_at,
            EditAccess::from_stored(&row.edit_access),
        ),
        200,
    )
    .into_response()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn metadata_read_excludes_revoked_artifacts() {
        assert!(super::METADATA_BY_ID_SQL.contains("a.revoked_at IS NULL"));
        assert!(super::METADATA_BY_ID_SQL_PG.contains("a.revoked_at IS NULL"));
    }

    #[test]
    fn upload_lock_keys_are_the_hash_plus_the_artifact_lock_for_pending_versions() {
        let hash = "a".repeat(64);
        assert_eq!(
            upload_lock_keys(&hash, Some("row-1")),
            vec![hash.clone(), artifact_lock_key("row-1")]
        );
        assert_eq!(upload_lock_keys(&hash, None), vec![hash]);
    }

    use crate::store::DbBlobArtifactStore;
    use std::collections::HashMap;
    use std::sync::Mutex;

    const CLEANUP_HASH_H: &str = "hash-h";
    const CLEANUP_HASH_G: &str = "hash-g";

    fn cleanup_text_param(stmt: &SqlStatement, index: usize) -> String {
        match &stmt.params[index] {
            SqlParam::Text(value) => value.clone(),
            other => panic!("expected text param {index}, got {other:?}"),
        }
    }

    struct CleanupVersion {
        version_id: String,
        expires_at: Option<String>,
        manifest: String,
        expected_base_version: Option<i64>,
        current_version: i64,
    }

    /// Records the statements `run_pending_cleanups` issues against a tiny
    /// in-memory model: blob locks with INSERT OR IGNORE semantics, blob
    /// ref_counts, and one pending version row. Hash H is referenced by a
    /// live version as well as the pending one (ref_count 2); hash G only
    /// by the pending one (ref_count 1).
    struct CleanupFake {
        /// `(owner, expires_at)` per hash.
        locks: Mutex<HashMap<String, (String, String)>>,
        blobs: Mutex<HashMap<String, i64>>,
        sizes: Mutex<HashMap<String, i64>>,
        head_result: bool,
        version: Mutex<Option<CleanupVersion>>,
        deleted_objects: Mutex<Vec<String>>,
    }

    impl CleanupFake {
        fn new(expires_at: Option<&str>) -> Self {
            Self {
                locks: Mutex::new(HashMap::new()),
                blobs: Mutex::new(HashMap::from([
                    (CLEANUP_HASH_H.to_string(), 2),
                    (CLEANUP_HASH_G.to_string(), 1),
                ])),
                sizes: Mutex::new(HashMap::new()),
                head_result: false,
                version: Mutex::new(Some(CleanupVersion {
                    version_id: "v-pending".to_string(),
                    expires_at: expires_at.map(str::to_string),
                    manifest: Self::manifest(),
                    expected_base_version: Some(1),
                    current_version: 2,
                })),
                deleted_objects: Mutex::new(Vec::new()),
            }
        }

        fn manifest() -> String {
            serde_json::json!({
                "entrypoint": "index.html",
                "external_origins": [],
                "files": [
                    {"path": "index.html", "content_type": "text/html", "size_bytes": 1, "sha256": CLEANUP_HASH_H},
                    {"path": "data.json", "content_type": "application/json", "size_bytes": 2, "sha256": CLEANUP_HASH_G}
                ]
            })
            .to_string()
        }

        async fn cleanup(&self) -> PendingCleanupOutcome {
            self.cleanup_with_guard(PendingCleanupGuard::Expired).await
        }

        async fn cleanup_with_guard(&self, guard: PendingCleanupGuard) -> PendingCleanupOutcome {
            run_pending_cleanups(
                &DbBlobArtifactStore::new(self, self),
                &[PendingCleanup {
                    version_id: "v-pending".to_string(),
                    manifest: Self::manifest(),
                    guard,
                }],
                "row-1",
            )
            .await
            .unwrap()
        }
    }

    #[async_trait::async_trait]
    impl SqlDb for CleanupFake {
        fn dialect(&self) -> SqlDialect {
            SqlDialect::Sqlite
        }

        async fn query_json(&self, stmt: SqlStatement) -> Result<Vec<Value>, DbError> {
            if stmt.sql.contains("FROM blob_locks WHERE content_hash IN") {
                let locks = self.locks.lock().unwrap();
                return Ok(stmt
                    .params
                    .iter()
                    .filter_map(|param| match param {
                        SqlParam::Text(hash) => locks
                            .get(hash)
                            .map(|(owner, _)| serde_json::json!({ "content_hash": hash, "owner": owner })),
                        other => panic!("unexpected lock query param {other:?}"),
                    })
                    .collect());
            }
            if stmt.sql.contains(
                "SELECT b.content_hash AS content_hash, b.size_bytes AS size_bytes FROM blobs b",
            ) {
                let sizes = self.sizes.lock().unwrap();
                return Ok((0..stmt.params.len() - 2)
                    .filter_map(|index| {
                        let hash = cleanup_text_param(&stmt, index);
                        sizes.get(&hash).map(
                            |size| serde_json::json!({ "content_hash": hash, "size_bytes": size }),
                        )
                    })
                    .collect());
            }
            if stmt
                .sql
                .contains("SELECT content_hash, ref_count FROM blobs")
            {
                let blobs = self.blobs.lock().unwrap();
                return Ok(stmt
                    .params
                    .iter()
                    .filter_map(|param| match param {
                        SqlParam::Text(hash) => blobs.get(hash).map(
                            |count| serde_json::json!({ "content_hash": hash, "ref_count": count }),
                        ),
                        other => panic!("unexpected ref-count query param {other:?}"),
                    })
                    .collect());
            }
            Ok(self.query_first_json(stmt).await?.into_iter().collect())
        }

        async fn query_first_json(&self, stmt: SqlStatement) -> Result<Option<Value>, DbError> {
            if stmt.sql.contains("FROM artifact_versions v JOIN artifacts") {
                let version_id = cleanup_text_param(&stmt, 0);
                let version = self.version.lock().unwrap();
                return Ok(match version.as_ref() {
                    Some(version) if version.version_id == version_id => Some(serde_json::json!({
                        "expires_at": version.expires_at.clone(),
                        "manifest": version.manifest.clone(),
                        "expected_base_version": version.expected_base_version,
                        "current_version": version.current_version,
                    })),
                    _ => None,
                });
            }
            if stmt.sql.contains("SELECT ref_count AS count FROM blobs") {
                let hash = cleanup_text_param(&stmt, 0);
                return Ok(self
                    .blobs
                    .lock()
                    .unwrap()
                    .get(&hash)
                    .map(|count| serde_json::json!({ "count": count })));
            }
            panic!("unexpected query: {}", stmt.sql);
        }

        async fn execute(&self, stmt: SqlStatement) -> Result<ExecuteResult, DbError> {
            if stmt.sql.contains("DELETE FROM blob_locks") {
                if stmt.sql.contains("owner = ? AND content_hash IN") {
                    let owner = cleanup_text_param(&stmt, 0);
                    let mut locks = self.locks.lock().unwrap();
                    for index in 1..stmt.params.len() {
                        let hash = cleanup_text_param(&stmt, index);
                        if locks.get(&hash).is_some_and(|held| held.0 == owner) {
                            locks.remove(&hash);
                        }
                    }
                    return Ok(ExecuteResult::default());
                }
                let hash = cleanup_text_param(&stmt, 0);
                let owner = cleanup_text_param(&stmt, 1);
                let mut locks = self.locks.lock().unwrap();
                if locks.get(&hash).is_some_and(|held| held.0 == owner) {
                    locks.remove(&hash);
                }
                return Ok(ExecuteResult::default());
            }
            if stmt.sql.contains("DELETE FROM version_files") {
                return Ok(ExecuteResult::default());
            }
            if stmt.sql.contains("DELETE FROM artifact_versions") {
                let version_id = cleanup_text_param(&stmt, 0);
                let mut version = self.version.lock().unwrap();
                if version.as_ref().is_some_and(|v| v.version_id == version_id) {
                    *version = None;
                }
                return Ok(ExecuteResult::default());
            }
            if stmt.sql.contains("UPDATE blobs SET ref_count") {
                // Batched form: (hash, count) WHEN/THEN pairs, then the IN list.
                let mut blobs = self.blobs.lock().unwrap();
                let mut index = 0;
                while index + 1 < stmt.params.len() {
                    match (&stmt.params[index], &stmt.params[index + 1]) {
                        (SqlParam::Text(hash), SqlParam::Int(by)) => {
                            if let Some(count) = blobs.get_mut(hash) {
                                *count = (*count - *by).max(0);
                            }
                            index += 2;
                        }
                        _ => break,
                    }
                }
                return Ok(ExecuteResult::default());
            }
            if stmt.sql.contains("DELETE FROM blobs") {
                let mut blobs = self.blobs.lock().unwrap();
                for index in 0..stmt.params.len() {
                    blobs.remove(&cleanup_text_param(&stmt, index));
                }
                return Ok(ExecuteResult::default());
            }
            panic!("unexpected execute: {}", stmt.sql);
        }

        async fn batch(&self, stmts: Vec<SqlStatement>) -> Result<Vec<ExecuteResult>, DbError> {
            for stmt in &stmts {
                if stmt.sql.contains("INSERT INTO blob_locks")
                    || stmt.sql.contains("INSERT OR IGNORE INTO blob_locks")
                {
                    let mut locks = self.locks.lock().unwrap();
                    for row in (0..stmt.params.len()).step_by(3) {
                        let hash = cleanup_text_param(stmt, row);
                        let owner = cleanup_text_param(stmt, row + 1);
                        let expires_at = cleanup_text_param(stmt, row + 2);
                        locks.entry(hash).or_insert((owner, expires_at));
                    }
                } else if stmt.sql.contains("UPDATE blob_locks") {
                    // (owner, expires_at, hashes..., now, owner)
                    let owner = cleanup_text_param(stmt, 0);
                    let expires_at = cleanup_text_param(stmt, 1);
                    let now = cleanup_text_param(stmt, stmt.params.len() - 2);
                    let mut locks = self.locks.lock().unwrap();
                    for index in 2..stmt.params.len() - 2 {
                        let hash = cleanup_text_param(stmt, index);
                        let steal = match locks.get(&hash) {
                            None => false,
                            Some((held_owner, held_expires)) => {
                                *held_owner == owner || *held_expires <= now
                            }
                        };
                        if steal {
                            locks.insert(hash, (owner.clone(), expires_at.clone()));
                        }
                    }
                } else {
                    panic!("unexpected batch statement: {}", stmt.sql);
                }
            }
            Ok(stmts.iter().map(|_| ExecuteResult::default()).collect())
        }

        async fn sleep_ms(&self, _ms: u64) {}
    }

    #[async_trait::async_trait]
    impl BlobStore for CleanupFake {
        async fn head(&self, _key: &str) -> Result<bool, String> {
            Ok(self.head_result)
        }

        async fn get(&self, _key: &str) -> Result<Option<BlobObject>, String> {
            Ok(None)
        }

        async fn put(&self, _key: &str, _bytes: Vec<u8>, _ct: Option<&str>) -> Result<(), String> {
            Ok(())
        }

        async fn delete(&self, key: &str) -> Result<(), String> {
            self.deleted_objects.lock().unwrap().push(key.to_string());
            Ok(())
        }
    }

    #[tokio::test]
    async fn pending_cleanup_releases_every_manifest_hash_under_lock() {
        let fake = CleanupFake::new(Some("2000-01-01T00:00:00+00:00"));

        assert!(matches!(
            fake.cleanup().await,
            PendingCleanupOutcome::Cleaned
        ));
        assert!(fake.version.lock().unwrap().is_none());
        let blobs = fake.blobs.lock().unwrap();
        assert_eq!(blobs.get(CLEANUP_HASH_H), Some(&1));
        assert!(!blobs.contains_key(CLEANUP_HASH_G));
        drop(blobs);
        assert_eq!(
            *fake.deleted_objects.lock().unwrap(),
            vec![format!("blobs/{CLEANUP_HASH_G}")]
        );
        assert!(fake.locks.lock().unwrap().is_empty());
    }

    #[tokio::test]
    async fn pending_cleanup_refuses_and_leaves_blobs_untouched_when_a_manifest_hash_is_locked_elsewhere(
    ) {
        let fake = CleanupFake::new(Some("2000-01-01T00:00:00+00:00"));
        fake.locks.lock().unwrap().insert(
            CLEANUP_HASH_G.to_string(),
            (
                "other-owner".to_string(),
                "2999-01-01T00:00:00+00:00".to_string(),
            ),
        );

        assert!(matches!(
            fake.cleanup().await,
            PendingCleanupOutcome::Contention
        ));
        assert!(fake.version.lock().unwrap().is_some());
        let blobs = fake.blobs.lock().unwrap();
        assert_eq!(blobs.get(CLEANUP_HASH_H), Some(&2));
        assert_eq!(blobs.get(CLEANUP_HASH_G), Some(&1));
        drop(blobs);
        assert!(fake.deleted_objects.lock().unwrap().is_empty());
        let locks = fake.locks.lock().unwrap();
        assert_eq!(locks.len(), 1);
        assert_eq!(
            locks.get(CLEANUP_HASH_G).map(|held| held.0.as_str()),
            Some("other-owner")
        );
    }

    #[tokio::test]
    async fn pending_cleanup_recheck_leaves_an_unexpired_version_alone() {
        let fake = CleanupFake::new(Some("2999-01-01T00:00:00+00:00"));

        assert!(matches!(
            fake.cleanup().await,
            PendingCleanupOutcome::Cleaned
        ));
        assert!(fake.version.lock().unwrap().is_some());
        assert_eq!(fake.blobs.lock().unwrap().get(CLEANUP_HASH_G), Some(&1));
        assert!(fake.deleted_objects.lock().unwrap().is_empty());
        assert!(fake.locks.lock().unwrap().is_empty());
    }

    #[tokio::test]
    async fn pending_cleanup_stale_base_guard_cleans_when_current_version_differs() {
        let fake = CleanupFake::new(Some("2999-01-01T00:00:00+00:00"));

        assert!(matches!(
            fake.cleanup_with_guard(PendingCleanupGuard::StaleBase { expected_base: 1 })
                .await,
            PendingCleanupOutcome::Cleaned
        ));
        assert!(fake.version.lock().unwrap().is_none());
        assert!(!fake.blobs.lock().unwrap().contains_key(CLEANUP_HASH_G));
        assert!(fake.locks.lock().unwrap().is_empty());
    }

    #[tokio::test]
    async fn pending_cleanup_stale_base_guard_leaves_version_at_expected_base() {
        let fake = CleanupFake::new(Some("2999-01-01T00:00:00+00:00"));
        fake.version
            .lock()
            .unwrap()
            .as_mut()
            .unwrap()
            .current_version = 1;

        assert!(matches!(
            fake.cleanup_with_guard(PendingCleanupGuard::StaleBase { expected_base: 1 })
                .await,
            PendingCleanupOutcome::Cleaned
        ));
        assert!(fake.version.lock().unwrap().is_some());
        assert_eq!(fake.blobs.lock().unwrap().get(CLEANUP_HASH_G), Some(&1));
        assert!(fake.deleted_objects.lock().unwrap().is_empty());
        assert!(fake.locks.lock().unwrap().is_empty());
    }

    #[tokio::test]
    async fn pending_cleanup_steals_an_expired_foreign_lock() {
        let fake = CleanupFake::new(Some("2000-01-01T00:00:00+00:00"));
        fake.locks.lock().unwrap().insert(
            CLEANUP_HASH_G.to_string(),
            (
                "other-owner".to_string(),
                "2000-01-01T00:00:00+00:00".to_string(),
            ),
        );

        assert!(matches!(
            fake.cleanup().await,
            PendingCleanupOutcome::Cleaned
        ));
        assert!(fake.version.lock().unwrap().is_none());
        assert!(fake.locks.lock().unwrap().is_empty());
    }

    #[tokio::test]
    async fn batched_locks_release_and_reacquire_the_same_set() {
        let fake = CleanupFake::new(None);
        let store = DbBlobArtifactStore::new(&fake, &fake);
        let hashes = vec![CLEANUP_HASH_H.to_string(), CLEANUP_HASH_G.to_string()];

        let locks = store.acquire_content_locks(&hashes).await.unwrap();
        assert_eq!(locks.len(), 2);
        assert_eq!(locks[0].1, locks[1].1, "one set shares one owner token");
        store.release_content_locks(&locks).await.unwrap();
        assert!(fake.locks.lock().unwrap().is_empty());

        let reacquired = store.acquire_content_locks(&hashes).await.unwrap();
        assert_eq!(reacquired.len(), 2);
        assert_ne!(reacquired[0].1, locks[0].1);
        store.release_content_locks(&reacquired).await.unwrap();
        assert!(fake.locks.lock().unwrap().is_empty());
    }

    #[tokio::test]
    async fn blobs_reusable_in_org_matches_hash_and_size_pairs_in_batch() {
        let mut fake = CleanupFake::new(None);
        fake.head_result = true;
        fake.sizes
            .lock()
            .unwrap()
            .insert(CLEANUP_HASH_H.to_string(), 10);
        fake.sizes
            .lock()
            .unwrap()
            .insert(CLEANUP_HASH_G.to_string(), 20);
        let store = DbBlobArtifactStore::new(&fake, &fake);

        let reusable = store
            .blobs_reusable_in_org(
                "acme",
                &[
                    (CLEANUP_HASH_H.to_string(), 10),
                    (CLEANUP_HASH_G.to_string(), 999),
                    (CLEANUP_HASH_H.to_string(), 10),
                ],
            )
            .await
            .unwrap();
        assert_eq!(reusable, vec![true, false, true]);

        let absent_fake = CleanupFake::new(None);
        absent_fake
            .sizes
            .lock()
            .unwrap()
            .insert(CLEANUP_HASH_H.to_string(), 10);
        let absent_store = DbBlobArtifactStore::new(&absent_fake, &absent_fake);
        assert_eq!(
            absent_store
                .blobs_reusable_in_org("acme", &[(CLEANUP_HASH_H.to_string(), 10)])
                .await
                .unwrap(),
            vec![false],
            "a matched row without the stored object is not reusable"
        );
    }

    #[test]
    fn parse_sharing_path_matches_only_the_sharing_shape() {
        let id = "abcdefghijklm";
        assert_eq!(
            parse_sharing_path(&format!("/v1/artifacts/{id}/sharing")),
            Some(id)
        );
        for path in [
            "/v1/artifacts/abcdefghijklm",
            "/v1/artifacts/abcdefghijklm/versions",
            "/v1/artifacts//sharing",
            "/v1/artifacts/a/b/sharing",
            "/v1/artifacts/abcdefghijklm/sharing/extra",
        ] {
            assert_eq!(parse_sharing_path(path), None, "{path}");
        }
    }

    #[test]
    fn requested_sharing_prefers_sharing_over_tier_and_defaults_to_team() {
        let value = |raw: Value| requested_sharing(&raw);
        assert_eq!(value(serde_json::json!({})), Ok(Sharing::Team));
        assert_eq!(
            value(serde_json::json!({"tier": "public"})),
            Ok(Sharing::Public)
        );
        assert_eq!(
            value(serde_json::json!({"tier": "secure"})),
            Ok(Sharing::Team)
        );
        assert_eq!(
            value(serde_json::json!({"tier": "private"})),
            Ok(Sharing::Private)
        );
        assert_eq!(
            value(serde_json::json!({"tier": "public", "sharing": "private"})),
            Ok(Sharing::Private)
        );
        for bad in [
            serde_json::json!({"sharing": "banana"}),
            serde_json::json!({"sharing": 5}),
            serde_json::json!({"tier": "ephemeral"}),
        ] {
            assert!(value(bad.clone()).is_err(), "{bad}");
        }
    }

    #[test]
    fn requested_edit_access_defaults_to_view() {
        assert_eq!(
            requested_edit_access(&serde_json::json!({})),
            Ok(EditAccess::View)
        );
        assert_eq!(
            requested_edit_access(&serde_json::json!({"edit_access": "edit"})),
            Ok(EditAccess::Edit)
        );
        assert!(requested_edit_access(&serde_json::json!({"edit_access": "write"})).is_err());
        assert!(requested_edit_access(&serde_json::json!({"edit_access": 1})).is_err());
    }

    #[test]
    fn permanent_tier_from_database_fails_closed_to_private() {
        assert_eq!(permanent_tier_from_database("public"), ArtifactTier::Public);
        assert_eq!(permanent_tier_from_database("secure"), ArtifactTier::Secure);
        assert_eq!(
            permanent_tier_from_database("private"),
            ArtifactTier::Private
        );
        for unknown in ["", "bogus", "Public", "ephemeral", "open"] {
            assert_eq!(
                permanent_tier_from_database(unknown),
                ArtifactTier::Private,
                "{unknown}"
            );
        }
    }

    fn list_params(pairs: &[(&str, &str)]) -> std::collections::HashMap<String, String> {
        pairs
            .iter()
            .map(|(key, value)| (key.to_string(), value.to_string()))
            .collect()
    }

    #[test]
    fn parse_list_query_params_defaults_preserve_the_old_behaviour() {
        let parsed = parse_list_query_params(&list_params(&[])).expect("defaults are valid");
        assert_eq!(parsed.sort, store::ListSort::CreatedAsc);
        assert_eq!(parsed.sharing, None);
        assert_eq!(parsed.kind, None);
        assert!(!parsed.live);
        assert_eq!(parsed.ids, None);
        assert_eq!(parsed.updated_after, None);
        assert_eq!(parsed.title_contains, None);
    }

    #[test]
    fn parse_list_query_params_maps_sharing_to_the_stored_tier() {
        let tier = |raw: &str| {
            parse_list_query_params(&list_params(&[("sharing", raw)]))
                .expect("a known sharing value")
                .sharing
        };
        assert_eq!(tier("private"), Some("private".to_string()));
        assert_eq!(tier("team"), Some("secure".to_string()));
        assert_eq!(tier("public"), Some("public".to_string()));
    }

    #[test]
    fn parse_list_query_params_accepts_every_sort_and_kind() {
        for (raw, expected) in [
            ("created_asc", store::ListSort::CreatedAsc),
            ("created_desc", store::ListSort::CreatedDesc),
            ("updated_desc", store::ListSort::UpdatedDesc),
            ("title_asc", store::ListSort::TitleAsc),
        ] {
            let parsed = parse_list_query_params(&list_params(&[("sort", raw)])).unwrap();
            assert_eq!(parsed.sort, expected, "{raw}");
        }
        for kind in ["html", "markdown", "table"] {
            let parsed = parse_list_query_params(&list_params(&[("kind", kind)])).unwrap();
            assert_eq!(parsed.kind, Some(kind.to_string()));
        }
        assert!(
            parse_list_query_params(&list_params(&[("live", "true")]))
                .unwrap()
                .live
        );
        assert!(
            !parse_list_query_params(&list_params(&[("live", "false")]))
                .unwrap()
                .live
        );
    }

    #[test]
    fn parse_list_query_params_rejects_unknown_values() {
        for (key, value) in [
            ("sort", "sideways"),
            ("sharing", "friends"),
            ("kind", "pdf"),
            ("live", "yes"),
            ("live", "1"),
        ] {
            assert!(
                parse_list_query_params(&list_params(&[(key, value)])).is_err(),
                "{key}={value} must be rejected"
            );
        }
    }

    #[test]
    fn parse_list_query_params_validates_ids() {
        let legacy = "a".repeat(32);
        let parsed = parse_list_query_params(&list_params(&[("ids", "abcdefghijklm")]))
            .expect("a stable id is valid");
        assert_eq!(parsed.ids, Some(vec!["abcdefghijklm".to_string()]));
        let parsed =
            parse_list_query_params(&list_params(&[("ids", &format!("abcdefghijklm,{legacy}"))]))
                .expect("a mixed id list is valid");
        assert_eq!(parsed.ids, Some(vec!["abcdefghijklm".to_string(), legacy]));

        assert!(parse_list_query_params(&list_params(&[("ids", "not-an-id")])).is_err());
        assert!(parse_list_query_params(&list_params(&[("ids", "")])).is_err());

        let exactly_200: Vec<String> = (0..200).map(|index| format!("{index:013}")).collect();
        assert!(parse_list_query_params(&list_params(&[("ids", &exactly_200.join(","))])).is_ok());
        let over_200: Vec<String> = (0..201).map(|index| format!("{index:013}")).collect();
        assert!(parse_list_query_params(&list_params(&[("ids", &over_200.join(","))])).is_err());
    }
}
