use super::*;

pub(crate) async fn create_artifact<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let raw = match req.json::<Value>().await {
        Ok(payload) => payload,
        Err(_) => {
            return json_error(ErrorCode::InvalidJson, "Invalid JSON request body.", 400);
        }
    };

    if raw.get("mode").and_then(Value::as_str) == Some("permanent") {
        let authorization = req.header("Authorization");
        return create_permanent_artifact(&raw, authorization, env).await;
    }

    json_error(
        ErrorCode::ValidationFailed,
        "The mode field must be \"permanent\": anonymous artifact creation has been removed.",
        422,
    )
}

/// Builds the transactional `event_outbox` insert for `artifact.created`.
/// `org` is the verified credential's org.
pub(crate) fn outbox_artifact_created_statement(
    org: &str,
    artifact_id: &str,
    tier: ArtifactTier,
    actor_id: Option<&str>,
    occurred_at: &str,
) -> SqlStatement {
    let tier = match tier {
        ArtifactTier::Public => "public",
        ArtifactTier::Secure => "secure",
        ArtifactTier::Private => "private",
    };
    let (event_id, unsigned_body) = events::build_unsigned_event(
        "artifact.created",
        org,
        occurred_at,
        serde_json::json!({
            "artifact_id": artifact_id,
            "tier": tier,
            "actor_id": actor_id,
        }),
    );
    events::insert_outbox_statement(
        &event_id,
        org,
        "artifact.created",
        &unsigned_body,
        occurred_at,
    )
}

/// Builds the transactional `event_outbox` insert for `artifact.version_created`
/// when a version is promoted to current. `org` is the artifact's owning org
/// and `editor_org` the credential's org, so Laravel can audit a cross-org
/// Public + edit write; `created_by` is the publisher's user id.
#[allow(
    clippy::too_many_arguments,
    reason = "one named event builder; every field is part of the audit payload"
)]
pub(crate) fn outbox_artifact_version_created_statement(
    org: &str,
    artifact_id: &str,
    version: u32,
    tier: ArtifactTier,
    editor_org: &str,
    created_by: &str,
    actor_id: Option<&str>,
    occurred_at: &str,
) -> SqlStatement {
    let tier = match tier {
        ArtifactTier::Public => "public",
        ArtifactTier::Secure => "secure",
        ArtifactTier::Private => "private",
    };
    let (event_id, unsigned_body) = events::build_unsigned_event(
        "artifact.version_created",
        org,
        occurred_at,
        serde_json::json!({
            "artifact_id": artifact_id,
            "version": version,
            "tier": tier,
            "editor_org": editor_org,
            "created_by": created_by,
            "actor_id": actor_id,
        }),
    );
    events::insert_outbox_statement(
        &event_id,
        org,
        "artifact.version_created",
        &unsigned_body,
        occurred_at,
    )
}

/// Builds the unsigned `(event_id, unsigned_body)` for `artifact.sharing_changed`.
/// `org` is the artifact's owning org; `actor_user_id` is the credential that
/// changed it. `from`/`to` use the API sharing names (`private`/`team`/`public`).
#[allow(
    clippy::too_many_arguments,
    reason = "one named event builder; every field is part of the audit payload"
)]
pub(crate) fn build_artifact_sharing_changed_outbox(
    org: &str,
    artifact_id: &str,
    from: &str,
    to: &str,
    from_edit_access: &str,
    to_edit_access: &str,
    actor_user_id: &str,
    actor_id: Option<&str>,
    occurred_at: &str,
) -> (String, String) {
    events::build_unsigned_event(
        "artifact.sharing_changed",
        org,
        occurred_at,
        serde_json::json!({
            "artifact_id": artifact_id,
            "from": from,
            "to": to,
            "from_edit_access": from_edit_access,
            "to_edit_access": to_edit_access,
            "actor_user_id": actor_user_id,
            "actor_id": actor_id,
        }),
    )
}

/// Builds the transactional `event_outbox` insert for `artifact.deleted`,
/// attaching `visibility_snapshot` (`private`/`team`/`public`) and
/// `owner_user_id` so Laravel can authorize delete tombstones accurately.
pub(crate) fn outbox_artifact_deleted_statement(
    org: &str,
    artifact_id: &str,
    visibility_snapshot: &str,
    owner_user_id: Option<&str>,
    actor_id: Option<&str>,
    occurred_at: &str,
) -> SqlStatement {
    let (event_id, unsigned_body) = events::build_unsigned_event(
        "artifact.deleted",
        org,
        occurred_at,
        serde_json::json!({
            "artifact_id": artifact_id,
            "visibility_snapshot": visibility_snapshot,
            "owner_user_id": owner_user_id,
            "actor_id": actor_id,
        }),
    );
    events::insert_outbox_statement(
        &event_id,
        org,
        "artifact.deleted",
        &unsigned_body,
        occurred_at,
    )
}

pub(crate) struct ArtifactView<'a> {
    pub org: &'a str,
    pub artifact_id: &'a str,
    pub viewer_user_id: Option<&'a str>,
    pub viewer_key: Option<&'a str>,
    pub ip: &'a str,
    pub version: Option<u32>,
    /// Sent only because auditing is on. It must not count toward usage, which
    /// search ranking reads, or turning auditing on would change the ranking.
    pub audit_only: bool,
}

/// Queues `artifact.viewed` after a permanent artifact is served. The event
/// carries only the owning org, artifact id, an optional verified viewer id,
/// and — only when no verified viewer id was resolved — a daily-salted
/// pseudonymous `viewer_key` (see `artifact_routes::derive_visitor_key`) so
/// Laravel can still count distinct anonymous viewers (Slack opens, shared
/// links) for spec 16's usage ranking (RUB-314). It never includes content,
/// bearer tokens, or query-string access tokens.
///
/// This function never dedups: every successful view queues an event, even
/// a reload by the same visitor a second later. "One event per visitor per
/// artifact per day" is enforced Laravel-side instead, on a unique index
/// over `(team_id, artifact_id, viewer_key, event_type)` — `viewer_key`
/// already changes once per UTC day, so that uniqueness constraint alone
/// gives the per-day dedup, and (unlike a Worker-side skip keyed on
/// in-memory or KV state) it is naturally idempotent against redelivery of
/// this same event, which the Worker->Laravel channel already has to
/// tolerate elsewhere (see `worker_events_received`'s replay handling).
pub(crate) fn emit_artifact_viewed<E: EngineEnv>(env: &E, view: &ArtifactView<'_>) {
    let (Some(secret), Some(url)) = (
        env.var(events::EVENT_SECRET_ENV),
        env.var(events::EVENT_URL_ENV),
    ) else {
        return;
    };
    let now = Utc::now();
    let mut data = serde_json::json!({
        "artifact_id": view.artifact_id,
        "viewer_user_id": view.viewer_user_id,
        "viewer_key": view.viewer_key,
        "source": "worker_preview",
    });
    if view.audit_only {
        data["audit_only"] = true.into();
    }
    if events::audit_jsonl_enabled(env) {
        data["ip"] = view.ip.into();
        data["version"] = view.version.into();
    }
    let event = events::build_event(
        &secret,
        "artifact.viewed",
        view.org,
        &now.to_rfc3339_opts(SecondsFormat::Secs, true),
        now.timestamp(),
        data,
    );
    env.events().emit(url, secret, event);
}

/// Records that a credential, rather than a browser, was given an artifact's
/// content. The app reads as `system` on behalf of the indexer or of a person,
/// and records the person itself, so a `system` read stays out of the export.
pub(crate) fn record_content_read<E: EngineEnv>(
    env: &E,
    req: &EngineRequest,
    credential: &OrgCredential,
    artifact_id: &str,
    action: &str,
    version: Option<u32>,
) {
    let ip = req.peer_ip.as_deref().unwrap_or("unknown");
    events::emit_hipaa_audit(
        env,
        &events::HipaaAuditRecord {
            event: "artifact.viewed",
            actor: &credential.user_id,
            org_id: &credential.org_id,
            artifact_id,
            ip,
            timestamp: &Utc::now().to_rfc3339_opts(SecondsFormat::Secs, true),
            action: Some(action),
            collection: None,
            doc_id: None,
            version,
        },
    );
    if events::audit_jsonl_enabled(env) && credential.user_id != "system" {
        emit_artifact_viewed(
            env,
            &ArtifactView {
                org: &credential.org_id,
                artifact_id,
                viewer_user_id: Some(&credential.user_id),
                viewer_key: None,
                ip,
                version,
                audit_only: true,
            },
        );
    }
}

pub(crate) async fn resolve_artifact<E: EngineEnv>(
    path: &str,
    req: &EngineRequest,
    env: &E,
) -> EngineResult<EngineResponse> {
    let suffix = path.trim_start_matches("/p/");
    let (artifact_id, requested_path) =
        suffix.split_once('/').map_or((suffix, None), |(id, file)| {
            (id, (!file.is_empty()).then_some(file))
        });
    if store::is_permanent_id(artifact_id) {
        // A leading `v:{n}` segment selects a specific version: `/p/{id}/v:2/`
        // and `/p/{id}/v:2/a/b.css`. An invalid segment (`v:0`, `v:x`) parses
        // to `(None, None)`, which only a version-shaped request can produce,
        // so it is a 404 rather than a fallthrough to the current version.
        let (version, version_path) = match requested_path {
            Some(path) => split_version_segment(path),
            None => (None, None),
        };
        if requested_path.is_some() && version.is_none() && version_path.is_none() {
            return expired_response();
        }
        return resolve_permanent_artifact(artifact_id, version_path, version, req, env).await;
    }
    expired_response()
}

/// Splits a `/p/{id}/` remainder into an optional version and the file path
/// within that version. Manifest paths may not contain a colon (see the
/// contract's `RelativePath`), so a leading `v:` segment can never collide
/// with a real bundle path.
///
/// - `v:2/` -> `(Some(2), None)` (the version's entrypoint)
/// - `v:2/a/b.css` -> `(Some(2), Some("a/b.css"))`
/// - `v:0/`, `v:x/` -> `(None, None)`, the caller's not-found sentinel
/// - `index.html` -> `(None, Some("index.html"))`
///
/// Pure so the parsing is unit-tested without a live Worker.
pub(crate) fn split_version_segment(rest: &str) -> (Option<u32>, Option<&str>) {
    let Some(after) = rest.strip_prefix("v:") else {
        return (None, Some(rest));
    };
    let (number, remainder) = after
        .split_once('/')
        .map_or((after, ""), |(number, remainder)| (number, remainder));
    let Ok(version) = number.parse::<u32>() else {
        return (None, None);
    };
    if version == 0 {
        return (None, None);
    }
    (Some(version), (!remainder.is_empty()).then_some(remainder))
}

#[derive(Debug, Deserialize)]
pub(crate) struct PermanentHashRow {
    #[serde(default)]
    pub(crate) legal_hold: i64,
    #[serde(default)]
    pub(crate) tier: String,
    #[serde(default)]
    pub(crate) user_id: Option<String>,
}

#[derive(Debug, Deserialize)]
pub(crate) struct PresenceRow {
    #[allow(dead_code)]
    present: i64,
}
#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn split_version_segment_reads_the_three_shapes() {
        assert_eq!(split_version_segment("v:2/"), (Some(2), None));
        assert_eq!(
            split_version_segment("v:2/a/b.css"),
            (Some(2), Some("a/b.css"))
        );
        assert_eq!(
            split_version_segment("index.html"),
            (None, Some("index.html"))
        );
        assert_eq!(split_version_segment("a/b.css"), (None, Some("a/b.css")));
    }

    #[test]
    fn split_version_segment_treats_invalid_versions_as_not_found() {
        assert_eq!(split_version_segment("v:0/"), (None, None));
        assert_eq!(split_version_segment("v:0"), (None, None));
        assert_eq!(split_version_segment("v:x/"), (None, None));
        assert_eq!(split_version_segment("v:/"), (None, None));
        assert_eq!(
            split_version_segment("v:99999999999999999999/"),
            (None, None)
        );
    }

    #[test]
    fn lifecycle_outbox_builders_carry_required_fields_and_delete_tombstone_metadata() {
        let created = outbox_artifact_created_statement(
            "acme",
            "art-1",
            ArtifactTier::Secure,
            Some("conn:42"),
            "2026-12-31T00:00:00.000Z",
        );
        assert!(created.sql.contains("INSERT INTO event_outbox"));
        let created_json: Value = match &created.params[3] {
            runtime::SqlParam::Text(raw) => serde_json::from_str(raw).unwrap(),
            other => panic!("expected text unsigned_body, got {other:?}"),
        };
        assert_eq!(created_json["type"], "artifact.created");
        assert_eq!(created_json["org_id"], "acme");
        assert_eq!(created_json["data"]["artifact_id"], "art-1");
        assert_eq!(created_json["data"]["tier"], "secure");
        assert_eq!(created_json["data"]["actor_id"], "conn:42");

        let versioned = outbox_artifact_version_created_statement(
            "acme",
            "art-1",
            2,
            ArtifactTier::Public,
            "acme",
            "7",
            Some("agent_token:9"),
            "2026-12-31T00:00:01.000Z",
        );
        let versioned_json: Value = match &versioned.params[3] {
            runtime::SqlParam::Text(raw) => serde_json::from_str(raw).unwrap(),
            other => panic!("expected text unsigned_body, got {other:?}"),
        };
        assert_eq!(versioned_json["type"], "artifact.version_created");
        assert_eq!(versioned_json["data"]["version"], 2);
        assert_eq!(versioned_json["data"]["created_by"], "7");
        assert_eq!(versioned_json["data"]["actor_id"], "agent_token:9");

        let (_ev_id, sharing_body) = build_artifact_sharing_changed_outbox(
            "acme",
            "art-1",
            "private",
            "team",
            "view",
            "edit",
            "7",
            Some("conn:42"),
            "2026-12-31T00:00:02.000Z",
        );
        let sharing_json: Value = serde_json::from_str(&sharing_body).unwrap();
        assert_eq!(sharing_json["type"], "artifact.sharing_changed");
        assert_eq!(sharing_json["data"]["from"], "private");
        assert_eq!(sharing_json["data"]["to"], "team");
        assert_eq!(sharing_json["data"]["actor_id"], "conn:42");

        let deleted = outbox_artifact_deleted_statement(
            "acme",
            "art-1",
            "team",
            Some("7"),
            Some("conn:42"),
            "2026-12-31T00:00:03.000Z",
        );
        let deleted_json: Value = match &deleted.params[3] {
            runtime::SqlParam::Text(raw) => serde_json::from_str(raw).unwrap(),
            other => panic!("expected text unsigned_body, got {other:?}"),
        };
        assert_eq!(deleted_json["type"], "artifact.deleted");
        assert_eq!(deleted_json["data"]["artifact_id"], "art-1");
        assert_eq!(deleted_json["data"]["visibility_snapshot"], "team");
        assert_eq!(deleted_json["data"]["owner_user_id"], "7");
        assert_eq!(deleted_json["data"]["actor_id"], "conn:42");
    }
}
