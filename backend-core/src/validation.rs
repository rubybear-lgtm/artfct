use super::*;

pub(crate) fn is_valid_relative_path(path: &str) -> bool {
    !path.is_empty()
        && path.len() <= MAX_PATH_BYTES
        && !path.starts_with('/')
        && !path.contains('\\')
        && !path.contains(':')
        && !path
            .split('/')
            .any(|segment| segment == ".." || segment.is_empty())
}

pub(crate) fn normalized_content_type(value: &str) -> String {
    if value.len() > 128 || !value.bytes().all(|byte| (0x20..=0x7E).contains(&byte)) {
        return "application/octet-stream".to_string();
    }
    let value = value.trim().to_ascii_lowercase();
    let mut parts = value.splitn(2, ';');
    let base = parts.next().unwrap_or(&value).trim();
    if matches!(
        base,
        "text/markdown" | "text/x-markdown" | "application/markdown"
    ) {
        return match parts.next() {
            None => base.to_string(),
            Some(param) => {
                let param = param.trim();
                match param.strip_prefix("charset=") {
                    Some(charset)
                        if !charset.is_empty()
                            && charset.bytes().all(|byte| {
                                byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_' | b'.')
                            }) =>
                    {
                        format!("{base}; charset={charset}")
                    }
                    _ => "application/octet-stream".to_string(),
                }
            }
        };
    }
    if matches!(
        value.as_str(),
        "text/html"
            | "text/html; charset=utf-8"
            | "text/css"
            | "text/javascript"
            | "application/javascript"
            | "application/json"
            | "application/wasm"
            | "text/csv"
            | "text/csv; charset=utf-8"
            | "text/plain"
            | "text/plain; charset=utf-8"
            | "image/svg+xml"
            | "image/png"
            | "image/jpeg"
            | "image/gif"
            | "image/webp"
            | "font/woff"
            | "font/woff2"
            | "font/ttf"
            | "font/otf"
    ) {
        value
    } else {
        "application/octet-stream".to_string()
    }
}

pub(crate) fn uploaded_file_error(
    expected_hash: &str,
    expected_size: usize,
    bytes: &[u8],
) -> Option<ErrorCode> {
    if bytes.len() > MAX_FILE_BYTES {
        return Some(ErrorCode::BundleTooLarge);
    }
    if store::content_hash(bytes) != expected_hash {
        return Some(ErrorCode::HashMismatch);
    }
    (bytes.len() != expected_size).then_some(ErrorCode::ValidationFailed)
}

pub(crate) fn missing_manifest_files(
    manifest: &PermanentManifest,
    present: &[bool],
) -> Vec<String> {
    let mut missing = manifest
        .files
        .iter()
        .zip(present.iter().copied())
        .filter(|(_, is_present)| !*is_present)
        .map(|(file, _)| file.sha256.clone())
        .collect::<Vec<_>>();
    missing.sort();
    missing.dedup();
    missing
}

#[allow(dead_code)]
pub(crate) fn manifest_is_complete(manifest: &PermanentManifest, uploaded_paths: &[&str]) -> bool {
    manifest
        .files
        .iter()
        .all(|file| uploaded_paths.contains(&file.path.as_str()))
}

pub(crate) fn upload_expired(expires_at: Option<&str>, now: chrono::DateTime<Utc>) -> bool {
    expires_at
        .and_then(|value| chrono::DateTime::parse_from_rfc3339(value).ok())
        .is_some_and(|value| value.with_timezone(&Utc) <= now)
}

pub(crate) fn validate_permanent_manifest(
    raw: &Value,
) -> Result<(PermanentManifest, String), ErrorCode> {
    let Some(manifest) = raw.get("manifest").and_then(Value::as_object) else {
        return Err(ErrorCode::ValidationFailed);
    };
    let Some(entrypoint) = manifest.get("entrypoint").and_then(Value::as_str) else {
        return Err(ErrorCode::EntrypointMissing);
    };
    if !is_valid_relative_path(entrypoint) {
        return Err(ErrorCode::InvalidPath);
    }
    let Some(files) = manifest.get("files").and_then(Value::as_array) else {
        return Err(ErrorCode::ValidationFailed);
    };
    if files.is_empty() {
        return Err(ErrorCode::ValidationFailed);
    }
    if files.len() > MAX_BUNDLE_FILES {
        return Err(ErrorCode::FileCountExceeded);
    }
    let mut external_origins = manifest
        .get("external_origins")
        .and_then(Value::as_array)
        .ok_or(ErrorCode::ValidationFailed)?
        .iter()
        .map(|origin| {
            origin
                .as_str()
                .filter(|value| {
                    value.starts_with("https://") && !value.chars().any(char::is_whitespace)
                })
                .map(str::to_string)
                .ok_or(ErrorCode::ValidationFailed)
        })
        .collect::<Result<Vec<_>, _>>()?;
    external_origins.sort();
    external_origins.dedup();
    let unsafe_eval = match manifest.get("unsafe_eval") {
        None => false,
        Some(Value::Bool(value)) => *value,
        Some(_) => return Err(ErrorCode::ValidationFailed),
    };
    let db = match manifest.get("db") {
        None | Some(Value::Null) => None,
        Some(raw) => {
            let declared = serde_json::from_value::<crate::artifact_db::DbManifest>(raw.clone())
                .map_err(|_| ErrorCode::ValidationFailed)?;
            crate::artifact_db::validate_db_manifest(&declared)
                .map_err(|_| ErrorCode::ValidationFailed)?;
            Some(declared)
        }
    };
    let mut paths = std::collections::HashSet::new();
    let mut total = 0usize;
    let mut parsed = Vec::with_capacity(files.len());
    for file in files {
        let path = file.get("path").and_then(Value::as_str).unwrap_or_default();
        if !is_valid_relative_path(path) || crate::artifact_db::is_reserved_bundle_path(path) {
            return Err(ErrorCode::InvalidPath);
        }
        if !paths.insert(path.to_string()) {
            return Err(ErrorCode::DuplicatePath);
        }
        let size_bytes = file
            .get("size_bytes")
            .and_then(Value::as_u64)
            .and_then(|size| usize::try_from(size).ok())
            .ok_or(ErrorCode::ValidationFailed)?;
        if size_bytes > MAX_FILE_BYTES {
            return Err(ErrorCode::BundleTooLarge);
        }
        total = total.saturating_add(size_bytes);
        if total > MAX_BUNDLE_BYTES {
            return Err(ErrorCode::BundleTooLarge);
        }
        let sha256 = file
            .get("sha256")
            .and_then(Value::as_str)
            .unwrap_or_default();
        if sha256.len() != 64
            || !sha256
                .bytes()
                .all(|byte| byte.is_ascii_hexdigit() && !byte.is_ascii_uppercase())
        {
            return Err(ErrorCode::ValidationFailed);
        }
        let content_type = file
            .get("content_type")
            .and_then(Value::as_str)
            .unwrap_or("application/octet-stream");
        parsed.push(PermanentManifestFile {
            path: path.to_string(),
            content_type: normalized_content_type(content_type),
            size_bytes,
            sha256: sha256.to_string(),
        });
    }
    if !paths.contains(entrypoint) {
        return Err(ErrorCode::EntrypointMissing);
    }
    parsed.sort_by(|left, right| left.path.cmp(&right.path));
    let manifest = PermanentManifest {
        entrypoint: entrypoint.to_string(),
        files: parsed,
        external_origins,
        unsafe_eval,
        db,
    };
    let canonical = serde_json::to_vec(&manifest).map_err(|_| ErrorCode::ValidationFailed)?;
    Ok((manifest, store::content_hash(&canonical)))
}

/// Title / description maxima used by permanent creates (RUB-465).
pub(crate) const MAX_TITLE_CHARS: usize = 200;
pub(crate) const MAX_DESCRIPTION_CHARS: usize = 1000;
/// A string field trimmed to `max` characters; empty or non-string is `None`.
pub(crate) fn clipped_text(value: Option<&Value>, max: usize) -> Option<String> {
    let text = value?.as_str()?.trim();
    (!text.is_empty()).then(|| text.chars().take(max).collect())
}

/// Version publish: an omitted / empty request field keeps the previous value
/// so a content-only update does not wipe title or description (RUB-515).
pub(crate) fn coalesce_clipped_text(
    request_value: Option<&Value>,
    max: usize,
    previous: Option<&str>,
) -> Option<String> {
    clipped_text(request_value, max).or_else(|| previous.map(str::to_string))
}

#[cfg(test)]
mod tests {
    use super::normalized_content_type;

    #[test]
    fn normalized_content_type_preserves_csv_and_plain_text() {
        for allowed in [
            "text/csv",
            "text/csv; charset=utf-8",
            "text/plain",
            "text/plain; charset=utf-8",
        ] {
            assert_eq!(normalized_content_type(allowed), allowed);
        }
        assert_eq!(
            normalized_content_type("TEXT/CSV; CHARSET=UTF-8"),
            "text/csv; charset=utf-8"
        );
        assert_eq!(
            normalized_content_type("text/csv; charset=latin1"),
            "application/octet-stream"
        );
    }
}
