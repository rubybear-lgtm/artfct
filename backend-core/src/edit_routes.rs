//! Exact source reads and partial edits of a permanent artifact (RUB-676).
//!
//! `GET /v1/artifacts/{id}/source` returns one text file of one completed
//! version, byte for byte. `POST /v1/artifacts/{id}/edits` replaces exact text
//! in one file and publishes the result as the next version, in one request.

use super::*;
use crate::sharing::{can_publish_version, can_view, EditAccess, Sharing, Viewer};
use crate::version_routes::{
    cross_org_guard_statement, is_cross_org_guard_violation, is_version_conflict, live_artifact,
    load_version, next_version, promotion_statements, tier_from_database, version_target,
    HighestVersionRow, LiveArtifactRow, VersionRow,
};

pub(crate) const MAX_SOURCE_BYTES: usize = 8 * 1024 * 1024;
pub(crate) const MAX_EDITS: usize = 100;

#[derive(Debug, Clone, Deserialize, PartialEq, Eq)]
pub(crate) struct TextEdit {
    pub(crate) old_text: String,
    pub(crate) new_text: String,
}

#[derive(Debug, Deserialize)]
struct EditRequest {
    base_version: u32,
    #[serde(default)]
    path: Option<String>,
    edits: Vec<TextEdit>,
    #[serde(default)]
    provenance: Option<Value>,
    #[serde(default)]
    expected_sharing: Option<String>,
    #[serde(default)]
    expected_title: Option<String>,
}

#[derive(Debug, PartialEq, Eq)]
pub(crate) enum EditFailure {
    Empty { index: usize },
    NoMatch { index: usize },
    Ambiguous { index: usize },
    TooLarge,
}

pub(crate) fn apply_text_edits(source: &str, edits: &[TextEdit]) -> Result<String, EditFailure> {
    let mut text = source.to_string();
    for (index, edit) in edits.iter().enumerate() {
        let Some(first_char) = edit.old_text.chars().next() else {
            return Err(EditFailure::Empty { index });
        };
        let Some(start) = text.find(&edit.old_text) else {
            return Err(EditFailure::NoMatch { index });
        };
        if text[start + first_char.len_utf8()..].contains(&edit.old_text) {
            return Err(EditFailure::Ambiguous { index });
        }
        if text.len() - edit.old_text.len() + edit.new_text.len() > MAX_SOURCE_BYTES {
            return Err(EditFailure::TooLarge);
        }
        text.replace_range(start..start + edit.old_text.len(), &edit.new_text);
    }
    Ok(text)
}

pub(crate) fn manifest_with_file(
    manifest: &PermanentManifest,
    path: &str,
    sha256: &str,
    size_bytes: usize,
) -> Option<PermanentManifest> {
    let mut edited = manifest.clone();
    let file = edited.files.iter_mut().find(|file| file.path == path)?;
    file.sha256 = sha256.to_string();
    file.size_bytes = size_bytes;
    Some(edited)
}

pub(crate) fn validate_edited_file_syntax(path: &str, content: &str) -> Result<(), String> {
    if path.to_ascii_lowercase().ends_with(".json") {
        let stripped = content.strip_prefix('\u{feff}').unwrap_or(content);
        serde_json::from_str::<serde::de::IgnoredAny>(stripped)
            .map_err(|error| format!("Edited JSON file `{path}` is not valid JSON: {error}"))?;
    }
    Ok(())
}

fn parse_suffixed_path<'a>(path: &'a str, suffix: &str) -> Option<&'a str> {
    let id = path.strip_prefix("/v1/artifacts/")?.strip_suffix(suffix)?;
    store::is_permanent_id(id).then_some(id)
}

pub(crate) fn parse_source_path(path: &str) -> Option<&str> {
    parse_suffixed_path(path, "/source")
}

pub(crate) fn parse_edits_path(path: &str) -> Option<&str> {
    parse_suffixed_path(path, "/edits")
}

fn files_json(manifest: &PermanentManifest) -> Value {
    serde_json::json!(manifest
        .files
        .iter()
        .map(|file| serde_json::json!({
            "path": file.path,
            "sha256": file.sha256,
            "content_type": file.content_type,
            "size_bytes": file.size_bytes,
        }))
        .collect::<Vec<_>>())
}

pub(crate) fn build_source_response(
    artifact_id: &str,
    row: &VersionRow,
    current_version: u32,
    manifest: &PermanentManifest,
    file: &PermanentManifestFile,
    content: &str,
) -> Value {
    serde_json::json!({
        "id": artifact_id,
        "version": row.version.max(1),
        "current_version": current_version,
        "title": row.title,
        "entrypoint": manifest.entrypoint,
        "files": files_json(manifest),
        "database": manifest
            .db
            .as_ref()
            .filter(|db| !db.collections.is_empty())
            .map(crate::artifact_db::database_metadata_value)
            .unwrap_or(Value::Null),
        "path": file.path,
        "sha256": file.sha256,
        "content_type": file.content_type,
        "size_bytes": file.size_bytes,
        "content": content,
    })
}

#[allow(clippy::too_many_arguments, reason = "one flat response body")]
pub(crate) fn build_edit_response(
    artifact_id: &str,
    base_url: &str,
    version: u32,
    changed: bool,
    artifact: &LiveArtifactRow,
    manifest: &PermanentManifest,
    path: &str,
    content: &str,
) -> Value {
    serde_json::json!({
        "id": artifact_id,
        "version": version,
        "url": format!("{}/p/{artifact_id}/", base_url.trim_end_matches('/')),
        "changed": changed,
        "tier": tier_from_database(&artifact.tier),
        "sharing": Sharing::from_tier(&artifact.tier),
        "title": artifact.title,
        "entrypoint": manifest.entrypoint,
        "files": files_json(manifest),
        "path": path,
        "content": content,
    })
}

fn error_with_details(
    code: ErrorCode,
    message: &str,
    status: u16,
    details: Value,
) -> EngineResult<EngineResponse> {
    let mut definition = build_error_response(code, message, status);
    definition.body["error"]["details"] = details;
    definition.into_response()
}

fn artifact_not_found() -> EngineResult<EngineResponse> {
    json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404)
}

fn stale_base(base_version: u32, live_version: u32) -> EngineResult<EngineResponse> {
    error_with_details(
        ErrorCode::StaleBase,
        "The artifact is not at the version this edit was built on.",
        409,
        serde_json::json!({"base_version": base_version, "live_version": live_version}),
    )
}

fn edit_failure_response(failure: EditFailure) -> EngineResult<EngineResponse> {
    let (code, message, index) = match failure {
        EditFailure::Empty { index } => (
            ErrorCode::ValidationFailed,
            "The text to replace must not be empty.",
            index,
        ),
        EditFailure::NoMatch { index } => (
            ErrorCode::EditNoMatch,
            "The text to replace was not found in the file.",
            index,
        ),
        EditFailure::Ambiguous { index } => (
            ErrorCode::EditAmbiguousMatch,
            "The text to replace occurs more than once in the file.",
            index,
        ),
        EditFailure::TooLarge => return source_too_large(),
    };
    error_with_details(code, message, 422, serde_json::json!({"edit_index": index}))
}

fn source_too_large() -> EngineResult<EngineResponse> {
    error_with_details(
        ErrorCode::BodyTooLarge,
        "The file is too large to read or edit as text.",
        413,
        serde_json::json!({"limit_bytes": MAX_SOURCE_BYTES}),
    )
}

fn stored_manifest(row: &VersionRow) -> EngineResult<PermanentManifest> {
    serde_json::from_str(&row.manifest).map_err(|error| EngineError::new(error.to_string()))
}

fn select_file<'a>(
    manifest: &'a PermanentManifest,
    requested: Option<&str>,
) -> Option<&'a PermanentManifestFile> {
    let path = requested.unwrap_or(&manifest.entrypoint);
    manifest.files.iter().find(|file| file.path == path)
}

fn file_not_found(manifest: &PermanentManifest) -> EngineResult<EngineResponse> {
    let paths: Vec<&str> = manifest
        .files
        .iter()
        .map(|file| file.path.as_str())
        .collect();
    error_with_details(
        ErrorCode::FileNotFound,
        "That file is not in this version of the artifact.",
        404,
        serde_json::json!({"paths": paths}),
    )
}

async fn read_text<D: SqlDb, B: BlobStore>(
    storage: &store::DbBlobArtifactStore<'_, D, B>,
    file: &PermanentManifestFile,
) -> EngineResult<std::result::Result<String, EngineResponse>> {
    if file.size_bytes > MAX_SOURCE_BYTES {
        return source_too_large().map(Err);
    }
    let Some(object) = storage
        .bucket
        .get(&format!("blobs/{}", file.sha256))
        .await
        .map_err(EngineError::new)?
    else {
        return artifact_not_found().map(Err);
    };
    match String::from_utf8(object.bytes) {
        Ok(text) => Ok(Ok(text)),
        Err(_) => json_error(
            ErrorCode::FileNotText,
            "That file is not UTF-8 text, so it cannot be read or edited as source.",
            422,
        )
        .map(Err),
    }
}

pub(crate) async fn get_source<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let Some(artifact_id) = parse_source_path(path) else {
        return not_found_response();
    };
    let authorization = req.header("Authorization");
    let credential = match require_org_scope(authorization, env, "artifacts:read").await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    let mut requested_path = None;
    let mut requested_version = None;
    for (name, value) in req.query_pairs() {
        match name.as_str() {
            "path" => requested_path = Some(value),
            "version" => match value.parse::<u32>() {
                Ok(version) if version >= 1 => requested_version = Some(version),
                _ => {
                    return json_error(
                        ErrorCode::ValidationFailed,
                        "The version must be a positive integer.",
                        422,
                    )
                }
            },
            _ => {}
        }
    }
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let Some(artifact) = live_artifact(env, &credential.org_id, artifact_id).await? else {
        return artifact_not_found();
    };
    if !can_view(
        Sharing::from_tier(&artifact.tier),
        artifact.user_id.as_deref(),
        &Viewer::from_credential(&credential),
    ) {
        return artifact_not_found();
    }
    let current_version = artifact.current_version.max(1) as u32;
    let version = requested_version.unwrap_or(current_version);
    let Some(row) = load_version(storage.database, &artifact.row_id, version).await? else {
        return json_error(ErrorCode::VersionNotFound, "Version not found.", 404);
    };
    let manifest = stored_manifest(&row)?;
    let Some(file) = select_file(&manifest, requested_path.as_deref()) else {
        return file_not_found(&manifest);
    };
    let content = match read_text(&storage, file).await? {
        Ok(content) => content,
        Err(refusal) => return Ok(refusal),
    };
    record_content_read(
        env,
        req,
        &credential,
        artifact_id,
        "GET_SOURCE",
        Some(version),
    );
    JsonResponseDefinition::json(
        build_source_response(
            artifact_id,
            &row,
            current_version,
            &manifest,
            file,
            &content,
        ),
        200,
    )
    .into_response()
}

fn may_edit(artifact: &LiveArtifactRow, viewer: &Viewer<'_>, same_org: bool) -> bool {
    can_publish_version(
        Sharing::from_tier(&artifact.tier),
        EditAccess::from_stored(&artifact.edit_access),
        artifact.user_id.as_deref(),
        viewer,
        same_org,
    )
}

fn edit_forbidden() -> EngineResult<EngineResponse> {
    json_error(
        ErrorCode::Forbidden,
        "You may not publish a new version of this artifact.",
        403,
    )
}

pub(crate) fn edit_write_guard(
    dialect: SqlDialect,
    base_version: u32,
    tier: &str,
    edit_access: &str,
) -> String {
    let quote = |value: &str| value.replace('\'', "''");
    let max_fn = pick_sql(dialect, "MAX", "GREATEST");
    format!(
        "EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND {max_fn}(current_version, 1) = {base_version} AND tier = '{}' AND edit_access = '{}' AND revoked_at IS NULL)",
        quote(tier),
        quote(edit_access),
    )
}

pub(crate) async fn post_edits<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let Some(artifact_id) = parse_edits_path(path) else {
        return not_found_response();
    };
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
    let Ok(raw) = req.json::<Value>().await else {
        return json_error(ErrorCode::InvalidJson, "Invalid JSON request body.", 400);
    };
    let mut handoff_fence =
        match crate::handoff_routes::parse_handoff_fence(raw.get("handoff_fence")) {
            Ok(fence) => fence,
            Err(message) => return json_error(ErrorCode::ValidationFailed, message, 422),
        };
    if let Some(fence) = &mut handoff_fence {
        fence.identity =
            crate::handoff_routes::RequestIdentity::new("edit_artifact", artifact_id, &raw)?;
    }
    let request = match serde_json::from_value::<EditRequest>(raw) {
        Ok(request)
            if request.base_version >= 1
                && !request.edits.is_empty()
                && request.edits.len() <= MAX_EDITS =>
        {
            request
        }
        _ => {
            return json_error(
                ErrorCode::ValidationFailed,
                "An edit needs base_version and 1 to 100 edits with old_text and new_text.",
                422,
            )
        }
    };
    let base_version = request.base_version;
    let storage = store::DbBlobArtifactStore::new(env.db(), env.blobs());
    let org = credential.org_id.clone();
    let viewer = Viewer::from_credential(&credential);
    let Some((artifact, same_org)) = version_target(env, &org, artifact_id, &viewer).await? else {
        return artifact_not_found();
    };
    if !may_edit(&artifact, &viewer, same_org) {
        return edit_forbidden();
    }
    if let Some(fence) = &handoff_fence {
        if let Some(cached) =
            crate::handoff_routes::check_fence_idempotency(env, &credential, fence).await?
        {
            return Ok(cached);
        }
    }
    let live_version = artifact.current_version.max(1) as u32;
    if live_version != base_version {
        return stale_base(base_version, live_version);
    }
    let Some(row) = load_version(storage.database, &artifact.row_id, base_version).await? else {
        return artifact_not_found();
    };
    let manifest = stored_manifest(&row)?;
    let Some(file) = select_file(&manifest, request.path.as_deref()) else {
        return file_not_found(&manifest);
    };
    let source = match read_text(&storage, file).await? {
        Ok(source) => source,
        Err(refusal) => return Ok(refusal),
    };
    let edited = match apply_text_edits(&source, &request.edits) {
        Ok(edited) => edited,
        Err(failure) => return edit_failure_response(failure),
    };
    if let Err(message) = validate_edited_file_syntax(&file.path, &edited) {
        return json_error(ErrorCode::ValidationFailed, &message, 422);
    }
    let base_url = env_string(env, "ARTFCT_PUBLIC_BASE_URL", DEFAULT_BASE_URL);
    if edited == source {
        return JsonResponseDefinition::json(
            build_edit_response(
                artifact_id,
                &base_url,
                live_version,
                false,
                &artifact,
                &manifest,
                &file.path,
                &edited,
            ),
            200,
        )
        .into_response();
    }
    let file_path = file.path.clone();
    let content_type = file.content_type.clone();
    let file_hash = store::content_hash(edited.as_bytes());
    let Some(manifest) = manifest_with_file(&manifest, &file_path, &file_hash, edited.len()) else {
        return file_not_found(&manifest);
    };
    let declared = quota::declared_bytes(manifest.files.iter().map(|file| file.size_bytes));
    if declared > MAX_BUNDLE_BYTES as u64 {
        return json_error(
            ErrorCode::BundleTooLarge,
            "The permanent bundle is too large.",
            413,
        );
    }
    let bundle_hash = store::content_hash(&serde_json::to_vec(&manifest)?);
    let artifact_org = artifact.org_id.clone();
    let mut lock_keys: Vec<String> = manifest
        .files
        .iter()
        .map(|file| file.sha256.clone())
        .collect();
    lock_keys.push(artifact_lock_key(&artifact.row_id));
    lock_keys.push(bundle_lock_key(&artifact_org, &bundle_hash));
    lock_keys.push(org_quota_lock_key(&artifact_org));
    let locks = match storage.acquire_content_locks(&lock_keys).await {
        Ok(locks) => locks,
        Err(store::StoreError::Contention) => return retryable_contention_response(),
        Err(error) => return Err(EngineError::new(error.to_string())),
    };
    let dialect = storage.dialect();
    let insert_blob = pick_sql(
        dialect,
        "INSERT OR IGNORE INTO blobs (content_hash, size_bytes, content_type, ref_count, created_at) VALUES (?, ?, ?, 0, ?)",
        "INSERT INTO blobs (content_hash, size_bytes, content_type, ref_count, created_at) VALUES (?, ?, ?, 0, ?) ON CONFLICT DO NOTHING",
    );
    let insert_user = pick_sql(
        dialect,
        "INSERT OR IGNORE INTO users (id, created_at) VALUES (?, ?)",
        "INSERT INTO users (id, created_at) VALUES (?, ?) ON CONFLICT DO NOTHING",
    );
    let insert_version_files = pick_sql(
        dialect,
        "INSERT INTO version_files (version_id, path, content_hash, content_type, size_bytes) SELECT ?, json_extract(mf.value, '$.path'), json_extract(mf.value, '$.sha256'), json_extract(mf.value, '$.content_type'), json_extract(mf.value, '$.size_bytes') FROM json_each(?, '$.files') mf",
        "INSERT INTO version_files (version_id, path, content_hash, content_type, size_bytes) SELECT ?, mf.value ->> 'path', mf.value ->> 'sha256', mf.value ->> 'content_type', (mf.value ->> 'size_bytes')::BIGINT FROM jsonb_array_elements(?::jsonb -> 'files') AS mf(value)",
    );
    let operation: EngineResult<EngineResponse> = async {
        let Some((artifact, same_org)) =
            version_target(env, &org, artifact_id, &viewer).await?
        else {
            return artifact_not_found();
        };
        if !may_edit(&artifact, &viewer, same_org) {
            return edit_forbidden();
        }
        let live_version = artifact.current_version.max(1) as u32;
        if let Some(fence) = &handoff_fence {
            if let Some(cached) =
                crate::handoff_routes::check_fence_idempotency(env, &credential, fence).await?
            {
                return Ok(cached);
            }
        }
        if live_version != base_version {
            return stale_base(base_version, live_version);
        }
        let effective_tier = crate::sharing::honoured_tier(env, artifact.tier.clone());
        if let Err((message, details)) = crate::version_routes::check_public_overwrite_guard(
            Sharing::from_tier(&effective_tier),
            artifact.title.as_deref(),
            request.expected_sharing.as_deref(),
            request.expected_title.as_deref(),
        ) {
            return error_with_details(ErrorCode::VersionConflict, &message, 409, details);
        }
        if let Some(refusal) = quota_refusal(
            storage.database,
            env,
            &artifact_org,
            declared,
            quota::AddKind::Create,
        )
        .await?
        {
            return Ok(refusal);
        }
        let now = Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true);
        storage
            .database
            .execute(
                SqlStatement::new(insert_blob)
                    .bind_str(&file_hash)
                    .bind_i64(edited.len() as i64)
                    .bind_str(&content_type)
                    .bind_str(&now),
            )
            .await?;
        if !storage
            .blob_exists(&file_hash)
            .await
            .map_err(|error| EngineError::new(error.to_string()))?
        {
            storage
                .bucket
                .put(
                    &format!("blobs/{file_hash}"),
                    edited.clone().into_bytes(),
                    Some(&content_type),
                )
                .await
                .map_err(EngineError::new)?;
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
        let manifest_json = serde_json::to_string(&manifest)?;
        let provenance = request
            .provenance
            .clone()
            .unwrap_or_else(|| serde_json::json!({}));
        let mut statements = crate::version_routes::public_overwrite_transaction_guard(
            &artifact.row_id,
            &now,
            request.expected_sharing.as_deref(),
            request.expected_title.as_deref(),
            events::regulated_mode_enabled(env),
        );
        statements.extend([
            cross_org_guard_statement(
                &artifact.row_id,
                &now,
                &edit_write_guard(
                    dialect,
                    base_version,
                    &artifact.stored_tier,
                    &artifact.edit_access,
                ),
            ),
            SqlStatement::new(insert_user)
                .bind_str(&credential.user_id)
                .bind_str(&now),
            SqlStatement::new(
                "INSERT INTO artifact_versions (id, artifact_row_id, version, created_at, content_hash, entrypoint, manifest, title, description, created_by, agent, repo_url, commit_sha, provenance, expires_at, restored_from) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL)",
            )
            .bind_str(&version_id)
            .bind_str(&artifact.row_id)
            .bind_i64(version as i64)
            .bind_str(&now)
            .bind_str(&bundle_hash)
            .bind_str(&manifest.entrypoint)
            .bind_str(&manifest_json)
            .bind_opt_str(artifact.title.as_deref())
            .bind_opt_str(artifact.description.as_deref())
            .bind_str(&credential.user_id)
            .bind_opt_str(provenance.get("agent").and_then(Value::as_str))
            .bind_opt_str(provenance.get("repo_url").and_then(Value::as_str))
            .bind_opt_str(provenance.get("commit_sha").and_then(Value::as_str))
            .bind_str(provenance.to_string()),
            SqlStatement::new(insert_version_files)
                .bind_str(&version_id)
                .bind_str(&manifest_json),
        ]);
        for file in &manifest.files {
            statements.push(
                SqlStatement::new(
                    "UPDATE blobs SET ref_count = ref_count + 1 WHERE content_hash = ?",
                )
                .bind_str(&file.sha256),
            );
        }

        let mut response_handoff_version: Option<u64> = None;
        if let Some(ref fence) = handoff_fence {
            let prep = crate::handoff_routes::prepare_fenced_commit(
                env,
                &credential,
                fence,
                artifact_id,
                live_version,
                version,
                true,
                |hv| {
                    let mut body = build_edit_response(
                        artifact_id,
                        &base_url,
                        version,
                        true,
                        &artifact,
                        &manifest,
                        &file_path,
                        &edited,
                    );
                    if let Some(obj) = body.as_object_mut() {
                        obj.insert("handoff_version".to_string(), serde_json::json!(hv));
                    }
                    body
                },
                Utc::now(),
            )
            .await?;
            match prep {
                crate::handoff_routes::FencePreparation::Cached(resp)
                | crate::handoff_routes::FencePreparation::Refused(resp) => {
                    release_blob_if_unreferenced(&storage, &file_hash).await?;
                    return Ok(resp);
                }
                crate::handoff_routes::FencePreparation::Ready(prepared) => {
                    response_handoff_version = Some(prepared.handoff_version);
                    statements.extend(prepared.statements);
                }
            }
        }
        statements.extend(promotion_statements(
            &artifact.row_id,
            &version_id,
            version,
            live_version,
            &now,
            !same_org,
            None,
        ));
        let outbox_now = events::now_utc_iso_millis();
        statements.push(outbox_artifact_version_created_statement(
            &artifact_org,
            artifact_id,
            version,
            tier_from_database(&artifact.tier),
            &credential.org_id,
            &credential.user_id,
            credential.actor_id.as_deref(),
            &outbox_now,
        ));
        if let Err(error) = storage.execute_batch(statements).await {
            release_blob_if_unreferenced(&storage, &file_hash).await?;
            let message = error.to_string();
            if crate::version_routes::is_public_overwrite_guard_violation(&message) {
                return crate::version_routes::public_overwrite_commit_refusal(
                    env,
                    &org,
                    artifact_id,
                    &artifact.row_id,
                    &viewer,
                    request.expected_sharing.as_deref(),
                    request.expected_title.as_deref(),
                )
                .await;
            }
            if is_cross_org_guard_violation(&message) {
                let live = version_target(env, &org, artifact_id, &viewer).await?;
                return match live {
                    None => artifact_not_found(),
                    Some((live, same_org)) if !may_edit(&live, &viewer, same_org) => {
                        edit_forbidden()
                    }
                    Some((live, _)) if live.current_version.max(1) as u32 != base_version => {
                        stale_base(base_version, live.current_version.max(1) as u32)
                    }
                    Some((live, _)) => {
                        let live_tier = crate::sharing::honoured_tier(env, live.tier.clone());
                        if let Err((guard_message, details)) =
                            crate::version_routes::check_public_overwrite_guard(
                                Sharing::from_tier(&live_tier),
                                live.title.as_deref(),
                                request.expected_sharing.as_deref(),
                                request.expected_title.as_deref(),
                            )
                        {
                            return error_with_details(
                                ErrorCode::VersionConflict,
                                &guard_message,
                                409,
                                details,
                            );
                        }
                        retryable_contention_response()
                    }
                };
            }
            if crate::handoff_routes::is_handoff_fence_guard_violation(&message) {
                release_blob_if_unreferenced(&storage, &file_hash).await?;
                return crate::handoff_routes::claim_fenced_error_response();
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
        let mut response_body = build_edit_response(
            artifact_id,
            &base_url,
            version,
            true,
            &artifact,
            &manifest,
            &file_path,
            &edited,
        );
        if let (Some(hv), Some(obj)) = (response_handoff_version, response_body.as_object_mut()) {
            obj.insert("handoff_version".to_string(), serde_json::json!(hv));
        }
        JsonResponseDefinition::json(response_body, 201).into_response()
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

    fn edit(old_text: &str, new_text: &str) -> TextEdit {
        TextEdit {
            old_text: old_text.to_string(),
            new_text: new_text.to_string(),
        }
    }

    #[test]
    fn paths_parse_strictly() {
        assert_eq!(
            parse_source_path("/v1/artifacts/abcdefghijklm/source"),
            Some("abcdefghijklm")
        );
        assert_eq!(
            parse_edits_path("/v1/artifacts/abcdefghijklm/edits"),
            Some("abcdefghijklm")
        );
        for path in [
            "/v1/artifacts/abcdefghijklm",
            "/v1/artifacts//source",
            "/v1/artifacts/abc1234567/source",
            "/v1/artifacts/abcdefghijklm/x/source",
            "/v1/artifacts/abcdefghijklm/source/x",
        ] {
            assert_eq!(parse_source_path(path), None, "{path}");
        }
        assert_eq!(parse_edits_path("/v1/artifacts/abcdefghijklm/source"), None);
    }

    #[test]
    fn edits_change_only_the_named_text() {
        let source = "# Log\r\n\r\n- `pest_browser` caf\u{e9} \u{1f980}\r\n- end  \n\n";
        let edited = apply_text_edits(source, &[edit("- end", "- new\r\n- end")]).unwrap();
        assert_eq!(
            edited,
            "# Log\r\n\r\n- `pest_browser` caf\u{e9} \u{1f980}\r\n- new\r\n- end  \n\n"
        );
    }

    #[test]
    fn edits_apply_in_order_and_may_delete() {
        assert_eq!(
            apply_text_edits("a b c", &[edit("b", "x"), edit("x c", "")]).unwrap(),
            "a "
        );
    }

    #[test]
    fn missing_ambiguous_and_empty_matches_are_refused() {
        assert_eq!(
            apply_text_edits("one two", &[edit("one", "1"), edit("three", "3")]),
            Err(EditFailure::NoMatch { index: 1 })
        );
        assert_eq!(
            apply_text_edits("x x", &[edit("x", "y")]),
            Err(EditFailure::Ambiguous { index: 0 })
        );
        assert_eq!(
            apply_text_edits("aaa", &[edit("aa", "b")]),
            Err(EditFailure::Ambiguous { index: 0 })
        );
        assert_eq!(
            apply_text_edits("\u{e9}\u{e9}\u{e9}", &[edit("\u{e9}\u{e9}", "b")]),
            Err(EditFailure::Ambiguous { index: 0 })
        );
        assert_eq!(
            apply_text_edits("x", &[edit("", "y")]),
            Err(EditFailure::Empty { index: 0 })
        );
    }

    #[test]
    fn an_edit_may_not_grow_a_file_past_the_limit() {
        let big = "y".repeat(MAX_SOURCE_BYTES);
        assert_eq!(
            apply_text_edits("x", &[edit("x", &big)]).map(|text| text.len()),
            Ok(MAX_SOURCE_BYTES)
        );
        assert_eq!(
            apply_text_edits("xz", &[edit("x", &big)]),
            Err(EditFailure::TooLarge)
        );
    }

    #[test]
    fn the_manifest_changes_only_the_edited_file() {
        let manifest: PermanentManifest = serde_json::from_value(serde_json::json!({
            "entrypoint": "index.html",
            "files": [
                {"path": "app.js", "content_type": "text/javascript", "size_bytes": 3, "sha256": "b".repeat(64)},
                {"path": "index.html", "content_type": "text/html", "size_bytes": 5, "sha256": "a".repeat(64)},
            ],
            "external_origins": ["https://example.com"],
            "unsafe_eval": true,
            "db": {"collections": {"cards": {"index": "column"}}, "seed": []},
        }))
        .unwrap();
        let edited = manifest_with_file(&manifest, "app.js", &"c".repeat(64), 9).unwrap();
        assert_eq!(edited.files[0].sha256, "c".repeat(64));
        assert_eq!(edited.files[0].size_bytes, 9);
        assert_eq!(edited.files[0].content_type, "text/javascript");
        let mut restored = edited;
        restored.files[0] = manifest.files[0].clone();
        assert_eq!(restored, manifest);
        assert_eq!(
            manifest_with_file(&manifest, "missing.js", &"c".repeat(64), 9),
            None
        );
    }

    #[test]
    fn edit_write_guard_uses_dialect_max_function() {
        let sqlite = edit_write_guard(SqlDialect::Sqlite, 2, "public", "edit");
        assert!(sqlite.contains("MAX(current_version, 1) = 2"));
        let pg = edit_write_guard(SqlDialect::Postgres, 2, "public", "edit");
        assert!(pg.contains("GREATEST(current_version, 1) = 2"));
    }

    #[test]
    fn json_edits_fail_closed_when_result_is_malformed() {
        assert!(validate_edited_file_syntax("data.json", r#"{"ok":true}"#).is_ok());
        assert!(
            validate_edited_file_syntax("data.json", "\u{feff}{\"status\":\"closed\"}").is_ok()
        );
        let deep = format!("{}{}", "[".repeat(130), "]".repeat(130));
        assert!(
            validate_edited_file_syntax("data.json", &deep).is_ok(),
            "deeply nested JSON should be accepted without materialising Value"
        );
        assert!(
            validate_edited_file_syntax("data.json", r#"{"s":"\ud83d"}"#).is_ok(),
            "lone surrogate escape should be accepted like JSON.parse"
        );
        assert!(
            validate_edited_file_syntax("data.json", r#"{"n":1e400}"#).is_ok(),
            "large exponent number should be accepted like JSON.parse"
        );
        assert!(validate_edited_file_syntax("nested/DATA.JSON", r#"{"broken": }"#).is_err());
        assert!(validate_edited_file_syntax("data.json", r#"[1,2"#).is_err());
        assert!(validate_edited_file_syntax("data.json", r#"[1,2,]"#).is_err());
        assert!(validate_edited_file_syntax("data.json", r#"{"a":1} trailing"#).is_err());
        assert!(validate_edited_file_syntax("index.html", "<div>not json</div>").is_ok());
    }
}
