//! Spec 20 — the artifact database HTTP surface, served on an artifact's own
//! isolated origin under `/__artfct/db/` or via `/v1/artifacts/{id}/db/...`.

use super::*;
use serde_json::json;

use crate::artifact_db::{
    bytes_added, db_allowed, db_role, db_token_issued_at, declared_db, exceeds_db_quota,
    guard_request, index_value, is_artifact_owner, is_db_path, mint_db_token, parse_agent_db_path,
    parse_db_path, parse_document_body, verify_db_token, within_write_rate, BodyRefusal, DbGrant,
    DbLimits, DbManifest, DbRollout, DbRoute, GuardFacts, DB_PATH_PREFIX, DB_REQUEST_HEADER,
    DB_TOKEN_TTL_SECS, DEFAULT_PAGE_LIMIT, MAX_BATCH_WRITES, MAX_BODY_BYTES, MAX_PAGE_LIMIT,
};
use crate::artifact_origin::{
    access_token_from_cookie, artifact_origin_suffix, artifact_token_secret,
    parse_isolated_hostname, verified_token_viewer, TokenViewer,
};
use crate::auth::{access_token_user_revoked, user_revoked};
use crate::sharing::{honoured_tier, EditAccess, Sharing};

const DB_ARTIFACT_SQL_SQLITE: &str = "SELECT a.id AS id, a.tier AS tier, a.user_id AS user_id, a.edit_access AS edit_access, a.manifest AS manifest, o.slug AS org FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > ?) AND NOT EXISTS (SELECT 1 FROM json_each(a.manifest, '$.files') mf WHERE NOT EXISTS (SELECT 1 FROM files complete WHERE complete.artifact_row_id = a.row_id AND complete.path = json_extract(mf.value, '$.path'))) ORDER BY a.row_id LIMIT 1";
const DB_ARTIFACT_SQL_PG: &str = "SELECT a.id AS id, a.tier AS tier, a.user_id AS user_id, a.edit_access AS edit_access, a.manifest AS manifest, o.slug AS org FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE a.id = ? AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > ?) AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements(a.manifest::jsonb -> 'files') AS mf(value) WHERE NOT EXISTS (SELECT 1 FROM files complete WHERE complete.artifact_row_id = a.row_id AND complete.path = mf.value ->> 'path')) ORDER BY a.row_id LIMIT 1";

#[derive(Debug, Deserialize)]
struct DbArtifactRow {
    id: String,
    tier: String,
    user_id: Option<String>,
    edit_access: Option<String>,
    manifest: String,
    org: String,
}

#[derive(Debug, Deserialize)]
struct DocRow {
    doc_id: String,
    body: String,
    version: f64,
    updated_at: String,
    updated_by: String,
}

#[derive(Debug, Deserialize)]
struct UsageRow {
    docs: f64,
    bytes: f64,
}

fn db_json(value: Value, status: u16) -> EngineResult<EngineResponse> {
    let mut response = EngineResponse::from_json(&value, status)?;
    response.set_header("X-Content-Type-Options", "nosniff");
    response.set_header("Cache-Control", "private, no-store");
    response.set_header("Referrer-Policy", "no-referrer");
    Ok(response)
}

fn db_error(code: &str, message: &str, status: u16) -> EngineResult<EngineResponse> {
    db_json(json!({"error": {"code": code, "message": message}}), status)
}

fn db_not_found() -> EngineResult<EngineResponse> {
    db_error("not_found", "Not found.", 404)
}

fn db_preflight_refused() -> EngineResult<EngineResponse> {
    Ok(EngineResponse::empty(405).with_header("Cache-Control", "no-store"))
}

fn bearer_token(req: &EngineRequest) -> Option<String> {
    req.header("Authorization")
        .and_then(|value| value.strip_prefix("Bearer "))
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .map(str::to_string)
}

fn if_version(req: &EngineRequest) -> std::result::Result<Option<u64>, ()> {
    match req.query_param("if_version") {
        None => Ok(None),
        Some(raw) => raw.parse::<u64>().map(Some).map_err(|_| ()),
    }
}

fn encode_body(map: &serde_json::Map<String, Value>) -> String {
    serde_json::to_string(map).unwrap_or_else(|_| "{}".to_string())
}

fn doc_json(collection: &str, row: &DocRow) -> Value {
    json!({
        "id": row.doc_id,
        "collection": collection,
        "data": serde_json::from_str::<Value>(&row.body).unwrap_or(Value::Null),
        "version": row.version as u64,
        "updated_at": row.updated_at,
        "updated_by": row.updated_by,
    })
}

const ROLLOUT_ENV: &str = "ARTFCT_ARTIFACT_DB_ENABLED";

pub(crate) fn db_rollout<E: EngineEnv>(env: &E) -> DbRollout {
    env.var(ROLLOUT_ENV)
        .map_or(DbRollout::Off, |value| DbRollout::parse(&value))
}

#[derive(Debug, Deserialize)]
struct OrgDbSettingRow {
    artifact_db_enabled: Option<i64>,
}

pub(crate) async fn db_enabled_for_org<D: SqlDb, E: EngineEnv>(
    database: &D,
    env: &E,
    org: &str,
) -> EngineResult<bool> {
    let rollout = db_rollout(env);
    if rollout == DbRollout::Off {
        return Ok(false);
    }
    let setting = database
        .query_first::<OrgDbSettingRow>(
            SqlStatement::new("SELECT artifact_db_enabled FROM org_settings WHERE org_id = ?")
                .bind_str(org),
        )
        .await?
        .and_then(|row| row.artifact_db_enabled)
        .map(|value| value != 0);
    Ok(db_allowed(rollout, setting))
}

pub(crate) async fn current_db_manifest<D: SqlDb>(
    database: &D,
    artifact_row_id: &str,
) -> EngineResult<Option<DbManifest>> {
    #[derive(Deserialize)]
    struct ManifestRow {
        manifest: String,
    }
    let row = database
        .query_first::<ManifestRow>(
            SqlStatement::new("SELECT manifest FROM artifacts WHERE row_id = ?")
                .bind_str(artifact_row_id),
        )
        .await?;
    Ok(row.and_then(|row| declared_db(&row.manifest)))
}

pub(crate) async fn artifact_db_route<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
) -> Option<EngineResult<EngineResponse>> {
    if let Some((artifact_id, rest)) = parse_agent_db_path(&req.path) {
        if db_rollout(env) == DbRollout::Off {
            return Some(db_not_found());
        }
        return Some(handle_agent(req, env, artifact_id, rest).await);
    }
    if !is_db_path(&req.path) {
        return None;
    }
    if db_rollout(env) == DbRollout::Off {
        return Some(db_not_found());
    }
    Some(handle(req, env, req.path.clone()).await)
}

async fn handle_agent<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    artifact_id: String,
    rest: String,
) -> EngineResult<EngineResponse> {
    let method = &req.method;
    if *method == HttpMethod::Options {
        return db_preflight_refused();
    }
    let is_write = !matches!(method, HttpMethod::Get | HttpMethod::Head);
    let scope = if is_write { "data:write" } else { "data:read" };
    let authorization = req.header("Authorization");
    let credential = match crate::auth::require_org_scope(authorization, env, scope).await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(refusal),
    };
    if user_revoked(env, &credential.user_id, credential.issued_at).await {
        return db_error("forbidden", "This user session has been revoked.", 403);
    }
    let Some(route) = parse_db_path(&format!("{DB_PATH_PREFIX}{rest}")) else {
        return db_not_found();
    };
    if route == DbRoute::Session {
        return db_not_found();
    }
    if is_write
        && req
            .header("Content-Length")
            .and_then(|value| value.parse::<usize>().ok())
            .is_some_and(|length| length > MAX_BODY_BYTES * 4)
    {
        return body_refusal_response(BodyRefusal::TooLarge);
    }
    let database = env.db();
    let now = Utc::now();
    let artifact_sql = pick_sql(
        database.dialect(),
        DB_ARTIFACT_SQL_SQLITE,
        DB_ARTIFACT_SQL_PG,
    );
    let Some(mut row) = database
        .query_first::<DbArtifactRow>(
            SqlStatement::new(artifact_sql)
                .bind_str(&artifact_id)
                .bind_str(now.to_rfc3339()),
        )
        .await?
    else {
        return db_not_found();
    };
    row.tier = honoured_tier(env, row.tier);
    if row.org != credential.org_id || !db_enabled_for_org(database, env, &row.org).await? {
        return db_not_found();
    }
    let Some(declared) = declared_db(&row.manifest) else {
        return db_not_found();
    };
    let viewer = crate::sharing::Viewer::from_credential(&credential);
    let token_viewer = TokenViewer {
        viewer: Some(credential.user_id.clone()),
        sees_private: viewer.is_admin() || viewer.reads_private(),
    };
    let Some(role) = db_role(
        Some(&token_viewer),
        row.user_id.as_deref(),
        Sharing::from_tier(&row.tier),
        EditAccess::from_stored(row.edit_access.as_deref().unwrap_or("view")),
    ) else {
        return db_not_found();
    };
    let grant = DbGrant {
        viewer: credential
            .actor_id
            .clone()
            .unwrap_or_else(|| format!("agent:{}", credential.user_id))
            .chars()
            .take(64)
            .collect(),
        role,
    };
    dispatch(
        req, env, database, &row, &declared, route, method, &grant, now,
    )
    .await
}

async fn handle<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    path: String,
) -> EngineResult<EngineResponse> {
    let method = &req.method;
    if *method == HttpMethod::Options {
        return db_preflight_refused();
    }
    let host = req.host();
    let suffix = artifact_origin_suffix(env);
    let Some((host_slug, artifact_id)) =
        host.and_then(|host| parse_isolated_hostname(host, &suffix))
    else {
        return db_not_found();
    };

    let is_write = !matches!(method, HttpMethod::Get | HttpMethod::Head);
    let scheme = req
        .parsed_url()
        .map(|u| u.scheme().to_string())
        .unwrap_or_else(|_| "https".to_string());
    let facts = GuardFacts {
        is_write,
        scheme: &scheme,
        host,
        sec_fetch_site: req.header("Sec-Fetch-Site"),
        origin: req.header("Origin"),
        content_type: req.header("Content-Type"),
        request_header: req.header(DB_REQUEST_HEADER),
    };
    if guard_request(&facts).is_err() {
        return db_error(
            "forbidden",
            "This request is not allowed from this origin.",
            403,
        );
    }

    if is_write
        && req
            .header("Content-Length")
            .and_then(|value| value.parse::<usize>().ok())
            .is_some_and(|length| length > MAX_BODY_BYTES * 4)
    {
        return body_refusal_response(BodyRefusal::TooLarge);
    }

    let database = env.db();
    let now = Utc::now();
    let artifact_sql = pick_sql(
        database.dialect(),
        DB_ARTIFACT_SQL_SQLITE,
        DB_ARTIFACT_SQL_PG,
    );
    let Some(mut row) = database
        .query_first::<DbArtifactRow>(
            SqlStatement::new(artifact_sql)
                .bind_str(&artifact_id)
                .bind_str(now.to_rfc3339()),
        )
        .await?
    else {
        return db_not_found();
    };
    row.tier = honoured_tier(env, row.tier);
    if row.org != host_slug || row.id != artifact_id {
        return db_not_found();
    }
    if !db_enabled_for_org(database, env, &row.org).await? {
        return db_not_found();
    }
    let Some(declared) = declared_db(&row.manifest) else {
        return db_not_found();
    };
    let Some(route) = parse_db_path(&path) else {
        return db_not_found();
    };

    let secret = artifact_token_secret(env);
    if route == DbRoute::Session {
        if *method != HttpMethod::Get {
            return db_error("method_not_allowed", "Use GET.", 405);
        }
        return session(req, env, &row, secret.as_deref(), now).await;
    }

    let token = bearer_token(req).unwrap_or_default();
    let Some(grant) = verify_db_token(secret.as_deref(), &token, &row.id, now) else {
        return db_error("unauthorized", "A valid database token is required.", 401);
    };
    if grant.viewer == "anon" {
        if crate::events::regulated_mode_enabled(env) {
            return db_error("forbidden", "Sign in to use this artifact's data.", 403);
        }
    } else if user_revoked(env, &grant.viewer, db_token_issued_at(&token)).await {
        return db_error("forbidden", "This user session has been revoked.", 403);
    }
    dispatch(
        req, env, database, &row, &declared, route, method, &grant, now,
    )
    .await
}

#[allow(clippy::too_many_arguments, reason = "one argument per audit fact")]
fn emit_db_audit<E: EngineEnv>(
    env: &E,
    req: &EngineRequest,
    row: &DbArtifactRow,
    grant: &DbGrant,
    route: &DbRoute,
    method: &HttpMethod,
    is_write: bool,
    now: chrono::DateTime<Utc>,
) {
    let event_type = if is_write {
        "artifact_db.write"
    } else {
        "artifact_db.read"
    };
    let timestamp = now.to_rfc3339_opts(SecondsFormat::Secs, true);
    let ip = req.peer_ip.as_deref().unwrap_or("unknown");
    let (collection, doc_id) = match route {
        DbRoute::Doc { collection, doc_id } => (Some(collection.as_str()), Some(doc_id.as_str())),
        DbRoute::Collection { collection } => (Some(collection.as_str()), None),
        DbRoute::Schema | DbRoute::Batch | DbRoute::Session => (None, None),
    };
    events::emit_hipaa_audit(
        env,
        &events::HipaaAuditRecord {
            event: event_type,
            actor: &grant.viewer,
            org_id: &row.org,
            artifact_id: &row.id,
            ip,
            timestamp: &timestamp,
            action: Some(method.as_str()),
            collection,
            doc_id,
            version: None,
        },
    );
    if !events::audit_jsonl_enabled(env) {
        return;
    }
    if let (Some(secret), Some(url)) = (
        env.var(events::EVENT_SECRET_ENV),
        env.var(events::EVENT_URL_ENV),
    ) {
        let signed = events::build_event(
            &secret,
            event_type,
            &row.org,
            &timestamp,
            now.timestamp(),
            json!({
                "artifact_id": row.id,
                "actor": grant.viewer,
                "action": method.as_str(),
                "collection": collection,
                "doc_id": doc_id,
                "ip": ip,
            }),
        );
        env.events().emit(url, secret, signed);
    }
}

#[allow(clippy::too_many_arguments, reason = "one argument per request fact")]
async fn dispatch<D: SqlDb, E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    database: &D,
    row: &DbArtifactRow,
    declared: &DbManifest,
    route: DbRoute,
    method: &HttpMethod,
    grant: &DbGrant,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let is_write = !matches!(method, HttpMethod::Get | HttpMethod::Head);
    if is_write && !grant.role.can_write() {
        return db_error("forbidden", "This viewer cannot write.", 403);
    }
    let mut limits = DbLimits::default();
    if is_write {
        if crate::org_admin::load_org_limits(database, env, &row.org)
            .await?
            .read_only
        {
            return db_error("read_only", "This team's workspace is read-only.", 403);
        }
        if route != DbRoute::Batch
            && !charge_write_rate(database, &row.id, &grant.viewer, 1, now).await?
        {
            return rate_limited_response();
        }
        limits = load_db_limits(database, &row.org).await?;
    }

    let audit_route = route.clone();
    let response = match (route, method) {
        (DbRoute::Schema, HttpMethod::Get) => {
            db_json(json!({"collections": declared.collections}), 200)
        }
        (DbRoute::Doc { collection, doc_id }, HttpMethod::Get) => {
            read_doc(database, declared, row, &collection, &doc_id).await
        }
        (DbRoute::Collection { collection }, HttpMethod::Get) => {
            list_docs(req, database, declared, row, &collection).await
        }
        (DbRoute::Doc { collection, doc_id }, HttpMethod::Put) => {
            put_doc(
                req,
                env,
                database,
                declared,
                row,
                grant,
                &limits,
                &collection,
                &doc_id,
                now,
            )
            .await
        }
        (DbRoute::Doc { collection, doc_id }, HttpMethod::Patch) => {
            patch_doc(
                req,
                env,
                database,
                declared,
                row,
                grant,
                &limits,
                &collection,
                &doc_id,
                now,
            )
            .await
        }
        (DbRoute::Doc { collection, doc_id }, HttpMethod::Delete) => {
            delete_doc(
                req,
                env,
                database,
                declared,
                row,
                grant,
                &collection,
                &doc_id,
                now,
            )
            .await
        }
        (DbRoute::Batch, HttpMethod::Post) => {
            batch(req, env, database, declared, row, grant, &limits, now).await
        }
        _ => db_error(
            "method_not_allowed",
            "That method is not supported here.",
            405,
        ),
    };
    if let Ok(ref res) = response {
        if res.status < 400 || res.status == 403 {
            emit_db_audit(env, req, row, grant, &audit_route, method, is_write, now);
        }
    }
    response
}

async fn session<E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    row: &DbArtifactRow,
    secret: Option<&str>,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let cookie = access_token_from_cookie(req.header("Cookie")).unwrap_or_default();
    let token_viewer = verified_token_viewer(secret, &cookie, &row.id, now);
    if let Some(viewer_id) = token_viewer.as_ref().and_then(|tv| tv.viewer.as_deref()) {
        if access_token_user_revoked(env, viewer_id, &cookie).await {
            return db_error("forbidden", "This user session has been revoked.", 403);
        }
    }
    let sharing = Sharing::from_tier(&row.tier);
    let edit_access = EditAccess::from_stored(row.edit_access.as_deref().unwrap_or("view"));
    let Some(role) = db_role(
        token_viewer.as_ref(),
        row.user_id.as_deref(),
        sharing,
        edit_access,
    ) else {
        return db_error("forbidden", "No access to this artifact's data.", 403);
    };
    let viewer = token_viewer
        .as_ref()
        .and_then(|token| token.viewer.clone())
        .unwrap_or_else(|| "anon".to_string());
    let expires_at = now + chrono::Duration::seconds(DB_TOKEN_TTL_SECS);
    let Some(secret) = secret.filter(|value| !value.is_empty()) else {
        return db_error("unavailable", "Database access is not configured.", 503);
    };
    if viewer == "anon" && crate::events::regulated_mode_enabled(env) {
        return db_error("forbidden", "No access to this artifact's data.", 403);
    }
    let Some(token) = mint_db_token(secret, &row.id, expires_at, &viewer, role) else {
        return db_error("forbidden", "No access to this artifact's data.", 403);
    };
    let is_owner = is_artifact_owner(token_viewer.as_ref(), row.user_id.as_deref());
    db_json(
        json!({
            "token": token,
            "expires_at": expires_at.to_rfc3339_opts(SecondsFormat::Secs, true),
            "role": role.as_str(),
            "sharing": sharing.as_str(),
            "is_owner": is_owner,
        }),
        200,
    )
}

fn declared_collection<'a>(
    declared: &'a DbManifest,
    collection: &str,
) -> Option<&'a crate::artifact_db::DbCollectionDecl> {
    declared.collection(collection)
}

async fn fetch_doc<D: SqlDb>(
    database: &D,
    row: &DbArtifactRow,
    collection: &str,
    doc_id: &str,
) -> EngineResult<Option<DocRow>> {
    database
        .query_first::<DocRow>(
            SqlStatement::new(
                "SELECT doc_id, body, version, updated_at, updated_by FROM artifact_docs WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ?",
            )
            .bind_str(&row.org)
            .bind_str(&row.id)
            .bind_str(collection)
            .bind_str(doc_id),
        )
        .await
        .map_err(Into::into)
}

async fn read_doc<D: SqlDb>(
    database: &D,
    declared: &DbManifest,
    row: &DbArtifactRow,
    collection: &str,
    doc_id: &str,
) -> EngineResult<EngineResponse> {
    if declared_collection(declared, collection).is_none() {
        return db_error(
            "unknown_collection",
            "That collection is not declared.",
            422,
        );
    }
    match fetch_doc(database, row, collection, doc_id).await? {
        Some(doc) => db_json(doc_json(collection, &doc), 200),
        None => db_not_found(),
    }
}

async fn list_docs<D: SqlDb>(
    req: &EngineRequest,
    database: &D,
    declared: &DbManifest,
    row: &DbArtifactRow,
    collection: &str,
) -> EngineResult<EngineResponse> {
    let Some(declaration) = declared_collection(declared, collection) else {
        return db_error(
            "unknown_collection",
            "That collection is not declared.",
            422,
        );
    };
    let limit = req
        .query_param("limit")
        .and_then(|raw| raw.parse::<u32>().ok())
        .unwrap_or(DEFAULT_PAGE_LIMIT)
        .clamp(1, MAX_PAGE_LIMIT);
    let cursor = req.query_param("cursor").unwrap_or_default();
    let index_eq = req.query_param("index_eq");
    if index_eq.is_some() && declaration.index.is_none() {
        return db_error("no_index", "That collection declares no index field.", 422);
    }
    let mut sql = String::from(
        "SELECT doc_id, body, version, updated_at, updated_by FROM artifact_docs WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id > ?",
    );
    let mut stmt = SqlStatement::new("")
        .bind_str(&row.org)
        .bind_str(&row.id)
        .bind_str(collection)
        .bind_str(&cursor);
    if let Some(value) = &index_eq {
        sql.push_str(" AND index_value = ?");
        stmt = stmt.bind_str(value);
    }
    sql.push_str(" ORDER BY doc_id LIMIT ?");
    stmt.sql = sql.into();
    stmt = stmt.bind_i64(i64::from(limit) + 1);
    let docs = database.query_all::<DocRow>(stmt).await?;
    let has_more = docs.len() > limit as usize;
    let page: Vec<&DocRow> = docs.iter().take(limit as usize).collect();
    let next_cursor = has_more
        .then(|| page.last().map(|doc| doc.doc_id.clone()))
        .flatten();
    db_json(
        json!({
            "collection": collection,
            "documents": page.iter().map(|doc| doc_json(collection, doc)).collect::<Vec<_>>(),
            "next_cursor": next_cursor,
        }),
        200,
    )
}

pub(crate) async fn usage<D: SqlDb>(database: &D, org: &str, id: &str) -> EngineResult<(u64, u64)> {
    let sql = pick_sql(
        database.dialect(),
        "SELECT (SELECT COUNT(*) FROM artifact_docs WHERE org_id = ? AND artifact_id = ?) AS docs, (SELECT COALESCE(SUM(LENGTH(CAST(body AS BLOB))), 0) FROM artifact_docs WHERE org_id = ?) AS bytes",
        "SELECT (SELECT COUNT(*) FROM artifact_docs WHERE org_id = ? AND artifact_id = ?) AS docs, (SELECT COALESCE(SUM(octet_length(body))::BIGINT, 0) FROM artifact_docs WHERE org_id = ?) AS bytes",
    );
    let usage = database
        .query_first::<UsageRow>(
            SqlStatement::new(sql)
                .bind_str(org)
                .bind_str(id)
                .bind_str(org),
        )
        .await?;
    Ok(usage.map_or((0, 0), |usage| (usage.docs as u64, usage.bytes as u64)))
}

#[derive(Debug, Deserialize)]
struct RateRow {
    writes: f64,
}

pub(crate) fn rate_limited_response() -> EngineResult<EngineResponse> {
    db_error("rate_limited", "Too many writes. Try again shortly.", 429)
}

pub(crate) async fn charge_write_rate<D: SqlDb>(
    database: &D,
    artifact_id: &str,
    viewer: &str,
    writes: u64,
    now: chrono::DateTime<Utc>,
) -> EngineResult<bool> {
    let minute = now.timestamp() / 60;
    let row = database
        .query_first::<RateRow>(
            SqlStatement::new(
                "INSERT INTO artifact_db_rate (artifact_id, viewer, minute, writes) VALUES (?, ?, ?, ?) ON CONFLICT(artifact_id, viewer, minute) DO UPDATE SET writes = artifact_db_rate.writes + excluded.writes RETURNING writes",
            )
            .bind_str(artifact_id)
            .bind_str(viewer)
            .bind_i64(minute)
            .bind_i64(writes as i64),
        )
        .await?;
    let total = row.map_or(writes, |row| row.writes as u64);
    if total == writes {
        database
            .execute(
                SqlStatement::new(
                    "DELETE FROM artifact_db_rate WHERE artifact_id = ? AND viewer = ? AND minute < ?",
                )
                .bind_str(artifact_id)
                .bind_str(viewer)
                .bind_i64(minute - 5),
            )
            .await?;
    }
    Ok(within_write_rate(total))
}

#[derive(Debug, Deserialize)]
struct DbLimitsRow {
    db_docs_per_artifact: Option<i64>,
    db_bytes_per_org: Option<i64>,
}

pub(crate) async fn load_db_limits<D: SqlDb>(database: &D, org: &str) -> EngineResult<DbLimits> {
    let row = database
        .query_first::<DbLimitsRow>(
            SqlStatement::new(
                "SELECT db_docs_per_artifact, db_bytes_per_org FROM org_limits WHERE org_id = ?",
            )
            .bind_str(org),
        )
        .await?;
    Ok(row.map_or_else(DbLimits::default, |row| {
        DbLimits::from_pushed(row.db_docs_per_artifact, row.db_bytes_per_org)
    }))
}

pub(crate) fn body_refusal_response(refusal: BodyRefusal) -> EngineResult<EngineResponse> {
    match refusal {
        BodyRefusal::TooLarge => db_error(
            "too_large",
            &format!("A document may be at most {MAX_BODY_BYTES} bytes."),
            413,
        ),
        BodyRefusal::NotJson => db_error("invalid_json", "The body is not valid JSON.", 400),
        BodyRefusal::NotAnObject => {
            db_error("invalid_document", "A document must be a JSON object.", 422)
        }
        BodyRefusal::ServerFieldPresent(field) => db_error(
            "reserved_field",
            &format!("`{field}` is set by the server and cannot be written."),
            422,
        ),
    }
}

fn conflict(current: &DocRow, collection: &str) -> EngineResult<EngineResponse> {
    db_json(
        json!({
            "error": {"code": "version_conflict", "message": "The document changed."},
            "current": doc_json(collection, current),
        }),
        409,
    )
}

pub(crate) fn quota_response() -> EngineResult<EngineResponse> {
    db_error(
        "quota_exceeded",
        "This artifact's database is full. Delete documents to write more.",
        429,
    )
}

fn written(
    collection: &str,
    doc_id: &str,
    version: u64,
    updated_at: &str,
) -> EngineResult<EngineResponse> {
    db_json(
        json!({
            "id": doc_id,
            "collection": collection,
            "version": version,
            "updated_at": updated_at,
        }),
        200,
    )
}

#[allow(clippy::too_many_arguments, reason = "one argument per column written")]
fn upsert_statement(
    row: &DbArtifactRow,
    collection: &str,
    doc_id: &str,
    body: &str,
    index: Option<&str>,
    grant: &DbGrant,
    updated_at: &str,
) -> SqlStatement {
    SqlStatement::new(
        "INSERT INTO artifact_docs (org_id, artifact_id, collection, doc_id, body, index_value, version, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?) ON CONFLICT(org_id, artifact_id, collection, doc_id) DO UPDATE SET body = excluded.body, index_value = excluded.index_value, version = artifact_docs.version + 1, updated_at = excluded.updated_at, updated_by = excluded.updated_by",
    )
    .bind_str(&row.org)
    .bind_str(&row.id)
    .bind_str(collection)
    .bind_str(doc_id)
    .bind_str(body)
    .bind_opt_str(index)
    .bind_str(updated_at)
    .bind_str(&grant.viewer)
}

#[derive(Debug, Deserialize)]
struct VersionRow {
    version: f64,
}

#[allow(clippy::too_many_arguments, reason = "one argument per column written")]
async fn write_doc<D: SqlDb>(
    database: &D,
    row: &DbArtifactRow,
    collection: &str,
    doc_id: &str,
    body: &str,
    index: Option<&str>,
    grant: &DbGrant,
    updated_at: &str,
    expected: Option<u64>,
    existing_version: Option<u64>,
) -> EngineResult<Option<u64>> {
    let event_id = uuid::Uuid::new_v4().to_string();
    let actor_id = Some(grant.viewer.as_str());

    if database.dialect() == SqlDialect::Postgres {
        let (cte_dml, mut stmt) = match expected {
            Some(0) => (
                "INSERT INTO artifact_docs (org_id, artifact_id, collection, doc_id, body, index_value, version, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?) ON CONFLICT(org_id, artifact_id, collection, doc_id) DO NOTHING RETURNING version",
                SqlStatement::new("")
                    .bind_str(&row.org)
                    .bind_str(&row.id)
                    .bind_str(collection)
                    .bind_str(doc_id)
                    .bind_str(body)
                    .bind_opt_str(index)
                    .bind_str(updated_at)
                    .bind_str(&grant.viewer),
            ),
            Some(version) => (
                "UPDATE artifact_docs SET body = ?, index_value = ?, version = version + 1, updated_at = ?, updated_by = ? WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ? AND version = ? RETURNING version",
                SqlStatement::new("")
                    .bind_str(body)
                    .bind_opt_str(index)
                    .bind_str(updated_at)
                    .bind_str(&grant.viewer)
                    .bind_str(&row.org)
                    .bind_str(&row.id)
                    .bind_str(collection)
                    .bind_str(doc_id)
                    .bind_i64(version as i64),
            ),
            None => (
                "INSERT INTO artifact_docs (org_id, artifact_id, collection, doc_id, body, index_value, version, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?) ON CONFLICT(org_id, artifact_id, collection, doc_id) DO UPDATE SET body = excluded.body, index_value = excluded.index_value, version = artifact_docs.version + 1, updated_at = excluded.updated_at, updated_by = excluded.updated_by RETURNING version",
                SqlStatement::new("")
                    .bind_str(&row.org)
                    .bind_str(&row.id)
                    .bind_str(collection)
                    .bind_str(doc_id)
                    .bind_str(body)
                    .bind_opt_str(index)
                    .bind_str(updated_at)
                    .bind_str(&grant.viewer),
            ),
        };
        let sql = format!(
            "WITH mutated AS ({cte_dml}), outbox AS (INSERT INTO event_outbox (event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at) SELECT ?, ?, 'artifact_db.mutated', jsonb_build_object('id', ?, 'type', 'artifact_db.mutated', 'org_id', ?, 'occurred_at', ?, 'data', jsonb_build_object('artifact_id', ?, 'actor_id', ?, 'mutations', jsonb_build_array(jsonb_build_object('action', 'put', 'collection', ?, 'doc_id', ?, 'version', mutated.version))))::text, ?, 0, ? FROM mutated) SELECT version FROM mutated"
        );
        stmt.sql = sql.into();
        stmt = stmt
            .bind_str(&event_id)
            .bind_str(&row.org)
            .bind_str(&event_id)
            .bind_str(&row.org)
            .bind_str(updated_at)
            .bind_str(&row.id)
            .bind_opt_str(actor_id)
            .bind_str(collection)
            .bind_str(doc_id)
            .bind_str(updated_at)
            .bind_str(updated_at);
        return Ok(database
            .query_first::<VersionRow>(stmt)
            .await?
            .map(|written| written.version as u64));
    }

    // SQLite / D1 path: run the write and conditional outbox insert in one atomic batch.
    let next_version = match (expected, existing_version) {
        (Some(0), _) => 1,
        (Some(version), _) => version + 1,
        (None, Some(current)) => current + 1,
        (None, None) => 1,
    };
    let write_stmt = match expected {
        Some(0) => SqlStatement::new(
            "INSERT INTO artifact_docs (org_id, artifact_id, collection, doc_id, body, index_value, version, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?) ON CONFLICT(org_id, artifact_id, collection, doc_id) DO NOTHING",
        )
        .bind_str(&row.org)
        .bind_str(&row.id)
        .bind_str(collection)
        .bind_str(doc_id)
        .bind_str(body)
        .bind_opt_str(index)
        .bind_str(updated_at)
        .bind_str(&grant.viewer),
        Some(version) => SqlStatement::new(
            "UPDATE artifact_docs SET body = ?, index_value = ?, version = version + 1, updated_at = ?, updated_by = ? WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ? AND version = ?",
        )
        .bind_str(body)
        .bind_opt_str(index)
        .bind_str(updated_at)
        .bind_str(&grant.viewer)
        .bind_str(&row.org)
        .bind_str(&row.id)
        .bind_str(collection)
        .bind_str(doc_id)
        .bind_i64(version as i64),
        None => upsert_statement(row, collection, doc_id, body, index, grant, updated_at),
    };
    let mutation = events::DbMutationEvent {
        action: "put".to_string(),
        collection: collection.to_string(),
        doc_id: doc_id.to_string(),
        version: next_version,
    };
    let (ev_id, unsigned_body) = events::build_artifact_db_mutated_event(
        &row.org,
        &row.id,
        actor_id,
        &[mutation],
        updated_at,
    );
    let outbox_stmt = events::insert_outbox_if_changed_sqlite_statement(
        &ev_id,
        &row.org,
        "artifact_db.mutated",
        &unsigned_body,
        updated_at,
    );
    let results = database.batch(vec![write_stmt, outbox_stmt]).await?;
    if results.first().is_none_or(|r| r.rows_affected == 0) {
        return Ok(None);
    }
    if expected.is_none() {
        let actual = fetch_doc(database, row, collection, doc_id)
            .await?
            .map_or(next_version, |doc| doc.version as u64);
        return Ok(Some(actual));
    }
    Ok(Some(next_version))
}

#[allow(clippy::too_many_arguments, reason = "one argument per request fact")]
async fn put_doc<D: SqlDb, E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    database: &D,
    declared: &DbManifest,
    row: &DbArtifactRow,
    grant: &DbGrant,
    limits: &DbLimits,
    collection: &str,
    doc_id: &str,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(declaration) = declared_collection(declared, collection) else {
        return db_error(
            "unknown_collection",
            "That collection is not declared.",
            422,
        );
    };
    if declaration.protected_handoffs {
        return db_error(
            "protected_handoff_route",
            "Generic writes are blocked on protected_handoffs collections; use the named handoff_* operations.",
            403,
        );
    }
    let Ok(expected) = if_version(req) else {
        return db_error(
            "invalid_if_version",
            "`if_version` must be an integer.",
            400,
        );
    };
    let bytes = match read_db_body(req).await? {
        Ok(bytes) => bytes,
        Err(refusal) => return body_refusal_response(refusal),
    };
    let body = match parse_document_body(&bytes) {
        Ok(body) => body,
        Err(refusal) => return body_refusal_response(refusal),
    };
    let existing = fetch_doc(database, row, collection, doc_id).await?;
    match (&existing, expected) {
        (Some(current), Some(version)) if current.version as u64 != version => {
            return conflict(current, collection);
        }
        (None, Some(version)) if version != 0 => return db_not_found(),
        (Some(current), Some(0)) => return conflict(current, collection),
        _ => {}
    }
    let encoded = encode_body(&body);
    let added = bytes_added(
        encoded.len() as u64,
        existing.as_ref().map(|current| current.body.len() as u64),
    );
    if existing.is_none() || added > 0 {
        let (docs, org_bytes) = usage(database, &row.org, &row.id).await?;
        if exceeds_db_quota(
            limits,
            docs,
            org_bytes,
            u64::from(existing.is_none()),
            added,
        ) {
            return quota_response();
        }
    }
    let updated_at = now.to_rfc3339_opts(SecondsFormat::Millis, true);
    let index = declaration
        .index
        .as_deref()
        .and_then(|field| index_value(&body, field));
    let Some(version) = write_doc(
        database,
        row,
        collection,
        doc_id,
        &encoded,
        index.as_deref(),
        grant,
        &updated_at,
        expected,
        existing.as_ref().map(|current| current.version as u64),
    )
    .await?
    else {
        return match fetch_doc(database, row, collection, doc_id).await? {
            Some(latest) => conflict(&latest, collection),
            None => db_not_found(),
        };
    };
    env.events().wake_outbox();
    written(collection, doc_id, version, &updated_at)
}

#[allow(clippy::too_many_arguments, reason = "one argument per request fact")]
async fn patch_doc<D: SqlDb, E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    database: &D,
    declared: &DbManifest,
    row: &DbArtifactRow,
    grant: &DbGrant,
    limits: &DbLimits,
    collection: &str,
    doc_id: &str,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(declaration) = declared_collection(declared, collection) else {
        return db_error(
            "unknown_collection",
            "That collection is not declared.",
            422,
        );
    };
    if declaration.protected_handoffs {
        return db_error(
            "protected_handoff_route",
            "Generic writes are blocked on protected_handoffs collections; use the named handoff_* operations.",
            403,
        );
    }
    let Ok(expected) = if_version(req) else {
        return db_error(
            "invalid_if_version",
            "`if_version` must be an integer.",
            400,
        );
    };
    let bytes = match read_db_body(req).await? {
        Ok(bytes) => bytes,
        Err(refusal) => return body_refusal_response(refusal),
    };
    let patch = match parse_document_body(&bytes) {
        Ok(body) => body,
        Err(refusal) => return body_refusal_response(refusal),
    };
    let attempts = if expected.is_some() { 1 } else { 4 };
    for _ in 0..attempts {
        let Some(current) = fetch_doc(database, row, collection, doc_id).await? else {
            return db_not_found();
        };
        if expected.is_some_and(|version| version != current.version as u64) {
            return conflict(&current, collection);
        }
        let mut merged = match serde_json::from_str::<Value>(&current.body) {
            Ok(Value::Object(map)) => map,
            _ => serde_json::Map::new(),
        };
        for (key, value) in &patch {
            merged.insert(key.clone(), value.clone());
        }
        let encoded = encode_body(&merged);
        if encoded.len() > MAX_BODY_BYTES {
            return body_refusal_response(BodyRefusal::TooLarge);
        }
        let added = bytes_added(encoded.len() as u64, Some(current.body.len() as u64));
        if added > 0 {
            let (docs, org_bytes) = usage(database, &row.org, &row.id).await?;
            if exceeds_db_quota(limits, docs, org_bytes, 0, added) {
                return quota_response();
            }
        }
        let updated_at = now.to_rfc3339_opts(SecondsFormat::Millis, true);
        let index = declaration
            .index
            .as_deref()
            .and_then(|field| index_value(&merged, field));
        let next_version = current.version as u64 + 1;
        let mutation = events::DbMutationEvent {
            action: "patch".to_string(),
            collection: collection.to_string(),
            doc_id: doc_id.to_string(),
            version: next_version,
        };
        let (event_id, unsigned_body) = events::build_artifact_db_mutated_event(
            &row.org,
            &row.id,
            Some(grant.viewer.as_str()),
            &[mutation],
            &updated_at,
        );
        let succeeded = if database.dialect() == SqlDialect::Postgres {
            database
                .query_first::<VersionRow>(
                    SqlStatement::new(
                        "WITH mutated AS (UPDATE artifact_docs SET body = ?, index_value = ?, version = version + 1, updated_at = ?, updated_by = ? WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ? AND version = ? RETURNING version), outbox AS (INSERT INTO event_outbox (event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at) SELECT ?, ?, 'artifact_db.mutated', ?, ?, 0, ? FROM mutated) SELECT version FROM mutated",
                    )
                    .bind_str(&encoded)
                    .bind_opt_str(index.as_deref())
                    .bind_str(&updated_at)
                    .bind_str(&grant.viewer)
                    .bind_str(&row.org)
                    .bind_str(&row.id)
                    .bind_str(collection)
                    .bind_str(doc_id)
                    .bind_i64(current.version as i64)
                    .bind_str(&event_id)
                    .bind_str(&row.org)
                    .bind_str(&unsigned_body)
                    .bind_str(&updated_at)
                    .bind_str(&updated_at),
                )
                .await?
                .is_some()
        } else {
            let update_stmt = SqlStatement::new(
                "UPDATE artifact_docs SET body = ?, index_value = ?, version = version + 1, updated_at = ?, updated_by = ? WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ? AND version = ?",
            )
            .bind_str(&encoded)
            .bind_opt_str(index.as_deref())
            .bind_str(&updated_at)
            .bind_str(&grant.viewer)
            .bind_str(&row.org)
            .bind_str(&row.id)
            .bind_str(collection)
            .bind_str(doc_id)
            .bind_i64(current.version as i64);
            let outbox_stmt = events::insert_outbox_if_changed_sqlite_statement(
                &event_id,
                &row.org,
                "artifact_db.mutated",
                &unsigned_body,
                &updated_at,
            );
            let results = database.batch(vec![update_stmt, outbox_stmt]).await?;
            results.first().is_some_and(|r| r.rows_affected > 0)
        };
        if succeeded {
            env.events().wake_outbox();
            return written(collection, doc_id, next_version, &updated_at);
        }
    }
    match fetch_doc(database, row, collection, doc_id).await? {
        Some(latest) => conflict(&latest, collection),
        None => db_not_found(),
    }
}

#[allow(clippy::too_many_arguments, reason = "one argument per request fact")]
async fn delete_doc<D: SqlDb, E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    database: &D,
    declared: &DbManifest,
    row: &DbArtifactRow,
    grant: &DbGrant,
    collection: &str,
    doc_id: &str,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let Some(declaration) = declared_collection(declared, collection) else {
        return db_error(
            "unknown_collection",
            "That collection is not declared.",
            422,
        );
    };
    if declaration.protected_handoffs {
        return db_error(
            "protected_handoff_route",
            "Generic writes are blocked on protected_handoffs collections; use the named handoff_* operations.",
            403,
        );
    }
    let Ok(expected) = if_version(req) else {
        return db_error(
            "invalid_if_version",
            "`if_version` must be an integer.",
            400,
        );
    };
    let Some(current) = fetch_doc(database, row, collection, doc_id).await? else {
        return db_json(
            json!({"id": doc_id, "collection": collection, "deleted": false}),
            200,
        );
    };
    if expected.is_some_and(|version| version != current.version as u64) {
        return conflict(&current, collection);
    }
    let occurred_at = now.to_rfc3339_opts(SecondsFormat::Millis, true);
    let mutation = events::DbMutationEvent {
        action: "delete".to_string(),
        collection: collection.to_string(),
        doc_id: doc_id.to_string(),
        version: current.version as u64,
    };
    let (event_id, unsigned_body) = events::build_artifact_db_mutated_event(
        &row.org,
        &row.id,
        Some(grant.viewer.as_str()),
        &[mutation],
        &occurred_at,
    );
    let deleted = if database.dialect() == SqlDialect::Postgres {
        let mut dml = String::from(
            "DELETE FROM artifact_docs WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ?",
        );
        let mut stmt = SqlStatement::new("")
            .bind_str(&row.org)
            .bind_str(&row.id)
            .bind_str(collection)
            .bind_str(doc_id);
        if let Some(version) = expected {
            dml.push_str(" AND version = ?");
            stmt = stmt.bind_i64(version as i64);
        }
        dml.push_str(" RETURNING version");
        let sql = format!(
            "WITH mutated AS ({dml}), outbox AS (INSERT INTO event_outbox (event_id, org_id, event_type, unsigned_body, created_at, attempts, next_attempt_at) SELECT ?, ?, 'artifact_db.mutated', ?, ?, 0, ? FROM mutated) SELECT version FROM mutated"
        );
        stmt.sql = sql.into();
        stmt = stmt
            .bind_str(&event_id)
            .bind_str(&row.org)
            .bind_str(&unsigned_body)
            .bind_str(&occurred_at)
            .bind_str(&occurred_at);
        database.query_first::<VersionRow>(stmt).await?.is_some()
    } else {
        let mut sql = String::from(
            "DELETE FROM artifact_docs WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ?",
        );
        let mut stmt = SqlStatement::new("")
            .bind_str(&row.org)
            .bind_str(&row.id)
            .bind_str(collection)
            .bind_str(doc_id);
        if let Some(version) = expected {
            sql.push_str(" AND version = ?");
            stmt = stmt.bind_i64(version as i64);
        }
        stmt.sql = sql.into();
        let outbox_stmt = events::insert_outbox_if_changed_sqlite_statement(
            &event_id,
            &row.org,
            "artifact_db.mutated",
            &unsigned_body,
            &occurred_at,
        );
        let results = database.batch(vec![stmt, outbox_stmt]).await?;
        results.first().is_some_and(|r| r.rows_affected > 0)
    };
    if !deleted && expected.is_some() {
        return match fetch_doc(database, row, collection, doc_id).await? {
            Some(latest) => conflict(&latest, collection),
            None => db_json(
                json!({"id": doc_id, "collection": collection, "deleted": false}),
                200,
            ),
        };
    }
    if deleted {
        env.events().wake_outbox();
    }
    db_json(
        json!({"id": doc_id, "collection": collection, "deleted": deleted}),
        200,
    )
}

#[derive(Debug, Deserialize)]
struct BatchRequest {
    writes: Vec<BatchWrite>,
}

#[derive(Debug, Deserialize)]
struct BatchWrite {
    op: String,
    collection: String,
    doc_id: String,
    #[serde(default)]
    data: Option<Value>,
    #[serde(default)]
    if_version: Option<u64>,
}

pub(crate) async fn read_db_body(
    req: &EngineRequest,
) -> EngineResult<Result<Vec<u8>, BodyRefusal>> {
    match req.read_body(MAX_BODY_BYTES * 4).await {
        Ok(bytes) => Ok(Ok(bytes)),
        Err(BodyError::TooLarge) => Ok(Err(BodyRefusal::TooLarge)),
        Err(error) => Err(error.into()),
    }
}

#[allow(clippy::too_many_arguments, reason = "one argument per request fact")]
async fn batch<D: SqlDb, E: EngineEnv>(
    req: &EngineRequest,
    env: &E,
    database: &D,
    declared: &DbManifest,
    row: &DbArtifactRow,
    grant: &DbGrant,
    limits: &DbLimits,
    now: chrono::DateTime<Utc>,
) -> EngineResult<EngineResponse> {
    let bytes = match read_db_body(req).await? {
        Ok(bytes) => bytes,
        Err(refusal) => return body_refusal_response(refusal),
    };
    let Ok(request) = serde_json::from_slice::<BatchRequest>(&bytes) else {
        return db_error("invalid_json", "The body is not a valid batch.", 400);
    };
    if request.writes.is_empty() || request.writes.len() > MAX_BATCH_WRITES {
        return db_error(
            "invalid_batch",
            &format!("A batch has 1 to {MAX_BATCH_WRITES} writes."),
            422,
        );
    }
    if !charge_write_rate(
        database,
        &row.id,
        &grant.viewer,
        request.writes.len() as u64,
        now,
    )
    .await?
    {
        return rate_limited_response();
    }
    let updated_at = now.to_rfc3339_opts(SecondsFormat::Millis, true);
    let mut statements = Vec::with_capacity(request.writes.len() + 1);
    let mut mutations = Vec::with_capacity(request.writes.len());
    let mut new_docs = 0u64;
    let mut new_bytes = 0u64;
    let mut seen = std::collections::BTreeSet::new();
    for write in &request.writes {
        let Some(declaration) = declared_collection(declared, &write.collection) else {
            return db_error(
                "unknown_collection",
                "That collection is not declared.",
                422,
            );
        };
        if declaration.protected_handoffs {
            return db_error(
                "protected_handoff_route",
                "Generic writes are blocked on protected_handoffs collections; use the named handoff_* operations.",
                403,
            );
        }
        if !crate::artifact_db::valid_doc_id(&write.doc_id)
            || !seen.insert((write.collection.clone(), write.doc_id.clone()))
        {
            return db_error(
                "invalid_batch",
                "Each write needs a valid, distinct doc_id.",
                422,
            );
        }
        let existing = fetch_doc(database, row, &write.collection, &write.doc_id).await?;
        match (&existing, write.if_version) {
            (Some(current), Some(version)) if current.version as u64 != version => {
                return conflict(current, &write.collection);
            }
            (None, Some(version)) if version != 0 => return db_not_found(),
            (Some(current), Some(0)) => return conflict(current, &write.collection),
            _ => {}
        }
        match write.op.as_str() {
            "set" => {
                let Some(data) = &write.data else {
                    return db_error("invalid_batch", "`set` needs `data`.", 422);
                };
                let raw = serde_json::to_vec(data).unwrap_or_default();
                let body = match parse_document_body(&raw) {
                    Ok(body) => body,
                    Err(refusal) => return body_refusal_response(refusal),
                };
                if existing.is_none() {
                    new_docs += 1;
                }
                new_bytes += bytes_added(
                    raw.len() as u64,
                    existing.as_ref().map(|current| current.body.len() as u64),
                );
                let index = declaration
                    .index
                    .as_deref()
                    .and_then(|field| index_value(&body, field));
                statements.push(upsert_statement(
                    row,
                    &write.collection,
                    &write.doc_id,
                    &encode_body(&body),
                    index.as_deref(),
                    grant,
                    &updated_at,
                ));
                mutations.push(events::DbMutationEvent {
                    action: "put".to_string(),
                    collection: write.collection.clone(),
                    doc_id: write.doc_id.clone(),
                    version: existing.as_ref().map_or(1, |c| c.version as u64 + 1),
                });
            }
            "delete" => {
                if let Some(current) = &existing {
                    statements.push(
                        SqlStatement::new(
                            "DELETE FROM artifact_docs WHERE org_id = ? AND artifact_id = ? AND collection = ? AND doc_id = ?",
                        )
                        .bind_str(&row.org)
                        .bind_str(&row.id)
                        .bind_str(&write.collection)
                        .bind_str(&write.doc_id),
                    );
                    mutations.push(events::DbMutationEvent {
                        action: "delete".to_string(),
                        collection: write.collection.clone(),
                        doc_id: write.doc_id.clone(),
                        version: current.version as u64,
                    });
                }
            }
            _ => {
                return db_error("invalid_batch", "`op` must be `set` or `delete`.", 422);
            }
        }
    }
    if new_docs > 0 || new_bytes > 0 {
        let (docs, org_bytes) = usage(database, &row.org, &row.id).await?;
        if exceeds_db_quota(limits, docs, org_bytes, new_docs, new_bytes) {
            return quota_response();
        }
    }
    let has_mutations = !mutations.is_empty();
    if has_mutations {
        let (event_id, unsigned_body) = events::build_artifact_db_mutated_event(
            &row.org,
            &row.id,
            Some(grant.viewer.as_str()),
            &mutations,
            &updated_at,
        );
        statements.push(events::insert_outbox_statement(
            &event_id,
            &row.org,
            "artifact_db.mutated",
            &unsigned_body,
            &updated_at,
        ));
    }
    if !statements.is_empty() {
        database.batch(statements).await?;
    }
    if has_mutations {
        env.events().wake_outbox();
    }
    db_json(json!({"applied": request.writes.len()}), 200)
}

pub(crate) fn seed_statements(
    dialect: SqlDialect,
    org_slug: &str,
    artifact_id: &str,
    manifest: &DbManifest,
    created_at: &str,
) -> Vec<SqlStatement> {
    let sql = pick_sql(
        dialect,
        "INSERT OR IGNORE INTO artifact_docs (org_id, artifact_id, collection, doc_id, body, index_value, version, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, 'seed')",
        "INSERT INTO artifact_docs (org_id, artifact_id, collection, doc_id, body, index_value, version, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, 'seed') ON CONFLICT DO NOTHING",
    );
    manifest
        .seed
        .iter()
        .map(|seed| {
            let index = manifest
                .collection(&seed.collection)
                .and_then(|declaration| declaration.index.as_deref())
                .and_then(|field| index_value(&seed.body, field));
            SqlStatement::new(sql)
                .bind_str(org_slug)
                .bind_str(artifact_id)
                .bind_str(&seed.collection)
                .bind_str(&seed.doc_id)
                .bind_str(encode_body(&seed.body))
                .bind_opt_str(index.as_deref())
                .bind_str(created_at)
        })
        .collect()
}

pub(crate) fn delete_all_statements(org_slug: &str, artifact_id: &str) -> Vec<SqlStatement> {
    vec![
        SqlStatement::new("DELETE FROM artifact_docs WHERE org_id = ? AND artifact_id = ?")
            .bind_str(org_slug)
            .bind_str(artifact_id),
        SqlStatement::new("DELETE FROM handoff_idempotency WHERE org_id = ? AND artifact_id = ?")
            .bind_str(org_slug)
            .bind_str(artifact_id),
        SqlStatement::new("DELETE FROM artifact_db_rate WHERE artifact_id = ?")
            .bind_str(artifact_id),
    ]
}
