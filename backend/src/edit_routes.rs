//! Exact source reads and partial edits of a permanent artifact (RUB-676).
//!
//! `GET /v1/artifacts/{id}/source` returns one text file of one completed
//! version, byte for byte. `POST /v1/artifacts/{id}/edits` replaces exact text
//! in one file and publishes the result as the next version, in one request.
//!
//! The edit runs here rather than in the app because `base_version` is only a
//! guard when it is checked with the write. It is compared again under the
//! artifact lock and once more inside the D1 batch, and an edit is never left
//! pending an upload, so two edits built on one version cannot both land.

use super::*;
use crate::sharing::{can_publish_version, can_view, EditAccess, Sharing, Viewer};
use crate::version_routes::{
    cross_org_guard_statement, is_cross_org_guard_violation, is_version_conflict, live_artifact,
    load_version, next_version, promotion_statements, tier_from_database, version_target,
    HighestVersionRow, LiveArtifactRow, VersionRow,
};

/// The largest text file these routes read or write. The MCP publish path caps
/// a whole bundle at the same size.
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
}

/// Why an edit list was refused. `index` is the zero-based failing edit.
#[derive(Debug, PartialEq, Eq)]
pub(crate) enum EditFailure {
    Empty { index: usize },
    NoMatch { index: usize },
    Ambiguous { index: usize },
    TooLarge,
}

/// Applies the edits in order, each to the text the previous one left. Every
/// `old_text` must occur exactly once at that point, and occurrences that
/// overlap count separately, so `aa` in `aaa` is ambiguous.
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

/// The manifest with one file's bytes changed and nothing else: entrypoint,
/// other files, content types, external origins and the database declaration
/// are carried as stored. `None` when the path is not in the manifest.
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

fn parse_suffixed_path<'a>(path: &'a str, suffix: &str) -> Option<&'a str> {
    let id = path.strip_prefix("/v1/artifacts/")?.strip_suffix(suffix)?;
    store::is_permanent_id(id).then_some(id)
}

/// `/v1/artifacts/{id}/source` -> the id.
pub(crate) fn parse_source_path(path: &str) -> Option<&str> {
    parse_suffixed_path(path, "/source")
}

/// `/v1/artifacts/{id}/edits` -> the id.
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
) -> Result<Response> {
    let mut definition = build_error_response(code, message, status);
    definition.body["error"]["details"] = details;
    definition.into_worker_response()
}

fn artifact_not_found() -> Result<Response> {
    json_error(ErrorCode::ArtifactNotFound, "Artifact not found.", 404)
}

fn stale_base(base_version: u32, live_version: u32) -> Result<Response> {
    error_with_details(
        ErrorCode::StaleBase,
        "The artifact is not at the version this edit was built on.",
        409,
        serde_json::json!({"base_version": base_version, "live_version": live_version}),
    )
}

fn edit_failure_response(failure: EditFailure) -> Result<Response> {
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

fn source_too_large() -> Result<Response> {
    error_with_details(
        ErrorCode::BodyTooLarge,
        "The file is too large to read or edit as text.",
        413,
        serde_json::json!({"limit_bytes": MAX_SOURCE_BYTES}),
    )
}

fn stored_manifest(row: &VersionRow) -> Result<PermanentManifest> {
    serde_json::from_str(&row.manifest).map_err(|error| worker::Error::RustError(error.to_string()))
}

/// The file `requested` names, or the entrypoint when it names none.
fn select_file<'a>(
    manifest: &'a PermanentManifest,
    requested: Option<&str>,
) -> Option<&'a PermanentManifestFile> {
    let path = requested.unwrap_or(&manifest.entrypoint);
    manifest.files.iter().find(|file| file.path == path)
}

fn file_not_found(manifest: &PermanentManifest) -> Result<Response> {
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

/// Reads one stored file as text, or the refusal to return. Never lossy: bytes
/// that are not UTF-8 are refused, because they could not be written back.
async fn read_text(
    storage: &store::D1R2ArtifactStore,
    file: &PermanentManifestFile,
) -> Result<std::result::Result<String, Response>> {
    if file.size_bytes > MAX_SOURCE_BYTES {
        return source_too_large().map(Err);
    }
    let object = storage
        .bucket
        .get(format!("blobs/{}", file.sha256))
        .execute()
        .await?;
    let Some(body) = object.as_ref().and_then(|object| object.body()) else {
        return artifact_not_found().map(Err);
    };
    match String::from_utf8(body.bytes().await?) {
        Ok(text) => Ok(Ok(text)),
        Err(_) => json_error(
            ErrorCode::FileNotText,
            "That file is not UTF-8 text, so it cannot be read or edited as source.",
            422,
        )
        .map(Err),
    }
}

/// `GET /v1/artifacts/{id}/source?path=&version=`. Same access rule as every
/// version read: the credential's own org, then `can_view`, else 404.
pub(crate) async fn get_source(path: &str, req: &Request, env: &Env) -> Result<Response> {
    let Some(artifact_id) = parse_source_path(path) else {
        return not_found_response();
    };
    let authorization = req.headers().get("Authorization")?;
    let credential =
        match require_org_scope(authorization.as_deref(), env, "artifacts:read").await? {
            Ok(credential) => credential,
            Err(refusal) => return Ok(refusal),
        };
    let mut requested_path = None;
    let mut requested_version = None;
    for (name, value) in req.url()?.query_pairs() {
        match name.as_ref() {
            "path" => requested_path = Some(value.into_owned()),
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
    let storage =
        store::D1R2ArtifactStore::new(env.d1("ARTIFACTS_DB")?, env.bucket("ARTIFACTS_BUCKET")?);
    let Some(artifact) = live_artifact(&storage.database, &credential.org_id, artifact_id).await?
    else {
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
    let Some(row) = load_version(&storage.database, &artifact.row_id, version).await? else {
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
    .into_worker_response()
}

/// Whether the viewer may publish a version of this artifact: the same rule as
/// `POST /versions`.
fn may_edit(artifact: &LiveArtifactRow, viewer: &Viewer<'_>, same_org: bool) -> bool {
    can_publish_version(
        Sharing::from_tier(&artifact.tier),
        EditAccess::from_stored(&artifact.edit_access),
        artifact.user_id.as_deref(),
        viewer,
        same_org,
    )
}

fn edit_forbidden() -> Result<Response> {
    json_error(
        ErrorCode::Forbidden,
        "You may not publish a new version of this artifact.",
        403,
    )
}

/// The condition the write batch re-checks: the artifact is live, still at the
/// version the edit was built on, and still shared the way it was when the
/// caller's permission was decided. A sharing change takes no artifact lock, so
/// only the write itself can see one that landed meanwhile. Binds the artifact
/// row id once, as [`cross_org_guard_statement`] expects.
pub(crate) fn edit_write_guard(base_version: u32, tier: &str, edit_access: &str) -> String {
    let quote = |value: &str| value.replace('\'', "''");
    format!(
        "EXISTS (SELECT 1 FROM artifacts WHERE row_id = ? AND MAX(current_version, 1) = {base_version} AND tier = '{}' AND edit_access = '{}' AND revoked_at IS NULL)",
        quote(tier),
        quote(edit_access),
    )
}

/// `POST /v1/artifacts/{id}/edits`.
pub(crate) async fn post_edits(
    path: &str,
    req: &mut Request,
    env: &Env,
    ctx: &worker::Context,
) -> Result<Response> {
    let Some(artifact_id) = parse_edits_path(path) else {
        return not_found_response();
    };
    let authorization = req.headers().get("Authorization")?;
    let credential =
        match require_org_scope(authorization.as_deref(), env, "artifacts:deploy").await? {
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
    let storage =
        store::D1R2ArtifactStore::new(env.d1("ARTIFACTS_DB")?, env.bucket("ARTIFACTS_BUCKET")?);
    let org = credential.org_id.clone();
    let viewer = Viewer::from_credential(&credential);
    let Some((artifact, same_org)) =
        version_target(&storage.database, &org, artifact_id, &viewer).await?
    else {
        return artifact_not_found();
    };
    if !may_edit(&artifact, &viewer, same_org) {
        return edit_forbidden();
    }
    let live_version = artifact.current_version.max(1) as u32;
    if live_version != base_version {
        return stale_base(base_version, live_version);
    }
    let Some(row) = load_version(&storage.database, &artifact.row_id, base_version).await? else {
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
        .into_worker_response();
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
    // The same lock set as a version publish: every file the new version will
    // claim, the artifact, the bundle and the org quota.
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
        Err(error) => return Err(worker::Error::RustError(error.to_string())),
    };
    let operation: Result<Response> = async {
        // Everything above ran without the lock, so resolve the target again:
        // it may have moved on, been revoked or been unshared meanwhile.
        let Some((artifact, same_org)) =
            version_target(&storage.database, &org, artifact_id, &viewer).await?
        else {
            return artifact_not_found();
        };
        if !may_edit(&artifact, &viewer, same_org) {
            return edit_forbidden();
        }
        let live_version = artifact.current_version.max(1) as u32;
        if live_version != base_version {
            return stale_base(base_version, live_version);
        }
        if let Some(refusal) = quota_refusal(
            &storage.database,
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
        // The blob row goes in at ref_count 0 before the bytes, so a failure
        // from here on leaves something the orphan sweep already removes.
        storage
            .database
            .prepare("INSERT OR IGNORE INTO blobs (content_hash, size_bytes, content_type, ref_count, created_at) VALUES (?, ?, ?, 0, ?)")
            .bind(&[
                JsValue::from_str(&file_hash),
                JsValue::from_f64(edited.len() as f64),
                JsValue::from_str(&content_type),
                JsValue::from_str(&now),
            ])?
            .run()
            .await?;
        if !storage
            .blob_exists(&file_hash)
            .await
            .map_err(|error| worker::Error::RustError(error.to_string()))?
        {
            storage
                .bucket
                .put(format!("blobs/{file_hash}"), edited.clone().into_bytes())
                .http_metadata(worker::HttpMetadata {
                    content_type: Some(content_type.clone()),
                    ..Default::default()
                })
                .execute()
                .await?;
        }
        let highest = storage
            .database
            .prepare("SELECT COALESCE(MAX(version), 0) AS highest FROM artifact_versions WHERE artifact_row_id = ?")
            .bind(&[JsValue::from_str(&artifact.row_id)])?
            .first::<HighestVersionRow>(None)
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
        let text = |value: Option<&str>| value.map(JsValue::from_str).unwrap_or_else(JsValue::null);
        let mut statements = vec![
            cross_org_guard_statement(
                &storage.database,
                &artifact.row_id,
                &now,
                &edit_write_guard(base_version, &artifact.tier, &artifact.edit_access),
            )?,
            storage
                .database
                .prepare("INSERT OR IGNORE INTO users (id, created_at) VALUES (?, ?)")
                .bind(&[
                    JsValue::from_str(&credential.user_id),
                    JsValue::from_str(&now),
                ])?,
            storage
                .database
                .prepare("INSERT INTO artifact_versions (id, artifact_row_id, version, created_at, content_hash, entrypoint, manifest, title, description, created_by, agent, repo_url, commit_sha, provenance, expires_at, restored_from) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL)")
                .bind(&[
                    JsValue::from_str(&version_id),
                    JsValue::from_str(&artifact.row_id),
                    JsValue::from_f64(version as f64),
                    JsValue::from_str(&now),
                    JsValue::from_str(&bundle_hash),
                    JsValue::from_str(&manifest.entrypoint),
                    JsValue::from_str(&manifest_json),
                    text(artifact.title.as_deref()),
                    text(artifact.description.as_deref()),
                    JsValue::from_str(&credential.user_id),
                    text(provenance.get("agent").and_then(Value::as_str)),
                    text(provenance.get("repo_url").and_then(Value::as_str)),
                    text(provenance.get("commit_sha").and_then(Value::as_str)),
                    JsValue::from_str(&provenance.to_string()),
                ])?,
            storage
                .database
                .prepare("INSERT INTO version_files (version_id, path, content_hash, content_type, size_bytes) SELECT ?, json_extract(mf.value, '$.path'), json_extract(mf.value, '$.sha256'), json_extract(mf.value, '$.content_type'), json_extract(mf.value, '$.size_bytes') FROM json_each(?, '$.files') mf")
                .bind(&[
                    JsValue::from_str(&version_id),
                    JsValue::from_str(&manifest_json),
                ])?,
        ];
        for file in &manifest.files {
            statements.push(
                storage
                    .database
                    .prepare("UPDATE blobs SET ref_count = ref_count + 1 WHERE content_hash = ?")
                    .bind(&[JsValue::from_str(&file.sha256)])?,
            );
        }
        statements.extend(promotion_statements(
            &storage.database,
            &artifact.row_id,
            &version_id,
            version,
            live_version,
            &now,
            !same_org,
        )?);
        if let Err(error) = storage.execute_batch(statements).await {
            // Nothing in the batch landed; drop the new bytes unless another
            // version already uses them.
            release_blob_if_unreferenced(&storage, &file_hash).await?;
            let message = error.to_string();
            if is_cross_org_guard_violation(&message) {
                let live = version_target(&storage.database, &org, artifact_id, &viewer).await?;
                return match live {
                    None => artifact_not_found(),
                    Some((live, same_org)) if !may_edit(&live, &viewer, same_org) => {
                        edit_forbidden()
                    }
                    Some((live, _)) if live.current_version.max(1) as u32 != base_version => {
                        stale_base(base_version, live.current_version.max(1) as u32)
                    }
                    // Sharing changed but still allows the edit: try again.
                    Some(_) => retryable_contention_response(),
                };
            }
            if is_version_conflict(&message) {
                return json_error(
                    ErrorCode::VersionConflict,
                    "Another version of this artifact is being published.",
                    409,
                );
            }
            return Err(worker::Error::RustError(message));
        }
        emit_artifact_version_created(
            ctx,
            env,
            &artifact_org,
            artifact_id,
            version,
            tier_from_database(&artifact.tier),
            &credential.org_id,
            &credential.user_id,
        );
        JsonResponseDefinition::json(
            build_edit_response(
                artifact_id,
                &base_url,
                version,
                true,
                &artifact,
                &manifest,
                &file_path,
                &edited,
            ),
            201,
        )
        .into_worker_response()
    }
    .await;
    let release_result = storage.release_content_locks(&locks).await;
    let response = operation?;
    release_result.map_err(|error| worker::Error::RustError(error.to_string()))?;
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
        // CRLF, a trailing newline, multibyte text, backticks and underscores
        // all survive around the edit.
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
        // Overlapping occurrences are still two places the edit could land.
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
        assert!(manifest_with_file(&manifest, "gone.js", "x", 1).is_none());
    }

    #[test]
    fn the_write_guard_pins_the_version_and_the_sharing() {
        let guard = edit_write_guard(7, "secure", "edit");
        assert!(guard.contains("= 7"), "{guard}");
        assert!(guard.contains("revoked_at IS NULL"), "{guard}");
        assert!(guard.contains("tier = 'secure'"), "{guard}");
        assert!(guard.contains("edit_access = 'edit'"), "{guard}");
        assert_eq!(guard.matches('?').count(), 1);
        assert!(edit_write_guard(1, "a'b", "view").contains("'a''b'"));
    }
}
