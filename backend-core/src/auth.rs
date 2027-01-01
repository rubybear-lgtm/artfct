use super::*;

pub(crate) async fn require_org_credential<E: EngineEnv>(
    authorization: Option<&str>,
    env: &E,
) -> EngineResult<std::result::Result<OrgCredential, EngineResponse>> {
    match resolve_request_credential(authorization, env, Utc::now()).await {
        Ok(credential) => Ok(Ok(credential)),
        Err(error) => Ok(Err(credential_error_response(error)?)),
    }
}

pub(crate) async fn require_org_scope<E: EngineEnv>(
    authorization: Option<&str>,
    env: &E,
    required_scope: &str,
) -> EngineResult<std::result::Result<OrgCredential, EngineResponse>> {
    let credential = match require_org_credential(authorization, env).await? {
        Ok(credential) => credential,
        Err(refusal) => return Ok(Err(refusal)),
    };
    if !credential_has_scope(&credential, required_scope) {
        return Ok(Err(json_error(
            ErrorCode::Forbidden,
            "This organization credential lacks the required scope.",
            403,
        )?));
    }
    Ok(Ok(credential))
}

pub(crate) fn authorization_matches(expected: Option<&str>, authorization: Option<&str>) -> bool {
    let Some(expected) = expected.filter(|token| !token.is_empty()) else {
        return false;
    };
    let Some(actual) = authorization
        .and_then(|value| value.strip_prefix("Bearer "))
        .map(str::trim)
        .filter(|token| !token.is_empty())
    else {
        return false;
    };
    constant_time_equal(actual.as_bytes(), expected.as_bytes())
}

/// One key from a published JWKS, in the `n`/`e` (base64url, unpadded) form
/// `DecodingKey::from_rsa_components` expects — no PEM parsing needed.
#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq)]
pub(crate) struct JwkKey {
    pub(crate) kid: String,
    pub(crate) n: String,
    pub(crate) e: String,
}

/// The subset of a JWKS document this Worker needs. Cached in KV by an
/// out-of-band process (Laravel publishes, something populates the cache);
/// this Worker only ever reads the cache — see `cached_jwks`.
#[derive(Debug, Clone, Default, Deserialize, Serialize, PartialEq, Eq)]
pub(crate) struct Jwks {
    pub(crate) keys: Vec<JwkKey>,
}

/// Claims carried by both credential types (spec 07: `sessionJwt` and
/// `orgToken` share one shape; only `exp` distance differs).
#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq)]
pub(crate) struct OrgJwtClaims {
    pub(crate) iss: String,
    pub(crate) aud: String,
    pub(crate) org_id: String,
    pub(crate) user_id: String,
    pub(crate) role: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub(crate) scope: Option<String>,
    pub(crate) exp: i64,
    /// Not the registered `iat`: Laravel's JWT library refuses a token whose `iat`
    /// is ahead of its own clock, so replicas a second apart would refuse each
    /// other's tokens.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub(crate) issued_at: Option<i64>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub(crate) actor_id: Option<String>,
    pub(crate) jti: String,
}

/// A verified, non-revoked credential resolved for the current request.
/// `token_id` is the rate-limit/denylist key: the JWT's `jti`, or
/// `LEGACY_ORG_TOKEN_ID` for the pre-spec-07 static `ARTFCT_ORG_TOKEN`.
#[derive(Debug, Clone, PartialEq, Eq)]
pub(crate) struct OrgCredential {
    pub(crate) org_id: String,
    #[allow(dead_code, reason = "carried for future audit logging")]
    pub(crate) user_id: String,
    pub(crate) role: String,
    pub(crate) scope: Option<String>,
    pub(crate) token_id: String,
    pub(crate) issued_at: Option<i64>,
    pub(crate) actor_id: Option<String>,
}

/// Require a signed, refresh-stable `actor_id` JWT claim (`conn:<id>`,
/// `agent_token:<id>`, or `user:<id>`). Legacy tokens lacking `actor_id` are
/// refused with `401 actor_id_required` — never falling back to `user_id`.
pub(crate) fn require_actor_id(
    credential: &OrgCredential,
) -> EngineResult<std::result::Result<&str, EngineResponse>> {
    match credential.actor_id.as_deref().filter(|id| !id.is_empty()) {
        Some(actor_id) => Ok(Ok(actor_id)),
        None => Ok(Err(EngineResponse::from_json(
            &serde_json::json!({
                "error": {
                    "code": "actor_id_required",
                    "message": "This operation requires a credential with a signed actor_id claim. Re-authenticate or roll the token.",
                }
            }),
            401,
        )?)),
    }
}

pub(crate) fn credential_has_scope(credential: &OrgCredential, required_scope: &str) -> bool {
    let role_scopes = match credential.role.as_str() {
        "admin" | "member" => &[
            "artifacts:read",
            "artifacts:deploy",
            "artifacts:delete",
            "collections:read",
            "collections:write",
            "usage:read",
            "data:read",
            "data:write",
        ][..],
        "viewer" => &[
            "artifacts:read",
            "collections:read",
            "usage:read",
            "data:read",
        ][..],
        _ => &[][..],
    };
    role_scopes.contains(&required_scope)
        && credential.scope.as_deref().is_none_or(|scopes| {
            scopes
                .split_ascii_whitespace()
                .any(|scope| scope == required_scope)
        })
}

/// Every way a credential can fail to resolve. Callers map each variant to a
/// wire response; `Missing` maps to 401 `authentication_required`, every
/// other variant maps to 401 `unauthorized` (spec 07 DoD items 2, 5, 6).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum CredentialError {
    Missing,
    Malformed,
    UnknownKey,
    BadSignature,
    Expired,
    Revoked,
}

/// Extracts the bearer token from an `Authorization` header, or `None` for
/// anything else (missing header, wrong scheme, empty token).
pub(crate) fn bearer_token(authorization: Option<&str>) -> Option<&str> {
    authorization
        .and_then(|value| value.strip_prefix("Bearer "))
        .map(str::trim)
        .filter(|token| !token.is_empty())
}

/// Pure wrapper around `bearer_token` that maps an absent/malformed
/// `Authorization` header to `CredentialError::Missing` — factored out so
/// the no-credential -> 401 `authentication_required` mapping (spec 07 DoD
/// item 2) is unit-testable without an `Env`, not just the header-parsing
/// helper underneath it.
pub(crate) fn extract_bearer_token(
    authorization: Option<&str>,
) -> std::result::Result<&str, CredentialError> {
    bearer_token(authorization).ok_or(CredentialError::Missing)
}

/// Parses a JWKS document as cached in KV. Pure — no I/O, no `Env` — so the
/// caching layer (`cached_jwks`) and the parsing logic are independently
/// testable.
pub(crate) fn parse_jwks(raw: &str) -> Option<Jwks> {
    serde_json::from_str(raw).ok()
}

/// Verifies an org/session JWT's signature and expiry against an
/// already-resolved JWKS, at a caller-supplied "now". Deliberately takes no
/// `&Env` and performs no I/O of any kind — this is the function whose
/// signature is the proof for spec 07 DoD item 10 ("no origin round-trip"):
/// it cannot reach the network even if it wanted to. Revocation is checked
/// separately by the caller (`resolve_request_credential`), since that does
/// require a KV read.
pub(crate) fn decode_org_jwt(
    token: &str,
    jwks: &Jwks,
    now: chrono::DateTime<Utc>,
    issuer: &str,
    audience: &str,
) -> std::result::Result<OrgJwtClaims, CredentialError> {
    let header = decode_header(token).map_err(|_| CredentialError::Malformed)?;
    let kid = header.kid.ok_or(CredentialError::Malformed)?;
    let key = jwks
        .keys
        .iter()
        .find(|candidate| candidate.kid == kid)
        .ok_or(CredentialError::UnknownKey)?;
    let decoding_key =
        DecodingKey::from_rsa_components(&key.n, &key.e).map_err(|_| CredentialError::Malformed)?;
    let mut validation = Validation::new(Algorithm::RS256);
    // Expiry is checked explicitly below against the caller-supplied clock,
    // never the library's own wall-clock read, so tests never need to sleep
    // or mock global time.
    validation.validate_exp = false;
    validation.set_required_spec_claims(&["exp", "iss", "aud", "org_id", "user_id", "role", "jti"]);
    validation.set_issuer(&[issuer]);
    validation.set_audience(&[audience]);
    let data = decode::<OrgJwtClaims>(token, &decoding_key, &validation)
        .map_err(|_| CredentialError::BadSignature)?;
    if data.claims.exp <= now.timestamp() {
        return Err(CredentialError::Expired);
    }
    Ok(data.claims)
}

/// Combines signature/expiry verification with the revocation check. The
/// denylist lookup is injected as a closure so this stays synchronous and
/// testable with a fake in-memory denylist; the real caller
/// (`resolve_request_credential`) supplies one backed by a KV read it
/// already performed.
pub(crate) fn resolve_org_credential(
    claims: OrgJwtClaims,
    is_denylisted: impl Fn(&str) -> bool,
) -> std::result::Result<OrgCredential, CredentialError> {
    if is_denylisted(&claims.jti) {
        return Err(CredentialError::Revoked);
    }
    Ok(OrgCredential {
        org_id: claims.org_id,
        user_id: claims.user_id,
        role: claims.role,
        scope: claims.scope,
        token_id: claims.jti,
        issued_at: claims.issued_at,
        actor_id: claims.actor_id,
    })
}

/// Tenancy always comes from the verified credential, never from the
/// request body (spec 07: "An `org_id` in a body or path is ignored if
/// present"). This function exists so that guarantee has one call site to
/// audit, and so `org_id_in_body_is_ignored` can assert it directly instead
/// of asserting the absence of a bug.
pub(crate) fn resolve_tenant_org(_raw: &Value, credential: &OrgCredential) -> String {
    credential.org_id.clone()
}

pub fn denylist_kv_key(jti: &str) -> String {
    format!("{DENYLIST_KV_PREFIX}{jti}")
}

pub(crate) fn rate_limit_kv_key_for_token(token_id: &str) -> String {
    format!("{RATE_LIMIT_TOKEN_KV_PREFIX}{token_id}")
}

/// Pure threshold check: `current_count` observed *before* this request, so
/// the request that reaches exactly the limit is the one that gets
/// rejected.
pub fn rate_limit_allows(current_count: u32, limit: u32) -> bool {
    current_count < limit
}

/// Resolves the request's credential end to end: extracts the bearer token,
/// tries the legacy static `ARTFCT_ORG_TOKEN` first (back-compat for specs
/// 03-05, which know nothing about JWTs), then falls back to JWT
/// verification against the cached JWKS plus a live denylist check. The
/// only network-shaped calls here are two KV reads (JWKS cache, denylist) —
/// both edge-local, neither an origin round-trip to Laravel.
pub(crate) async fn resolve_request_credential<E: EngineEnv>(
    authorization: Option<&str>,
    env: &E,
    now: chrono::DateTime<Utc>,
) -> std::result::Result<OrgCredential, CredentialError> {
    let token = extract_bearer_token(authorization)?;

    if let Some(expected) = env
        .var("ARTFCT_ORG_TOKEN")
        .filter(|value| !value.is_empty())
    {
        if constant_time_equal(token.as_bytes(), expected.as_bytes()) {
            return Ok(OrgCredential {
                org_id: env_string(env, "ARTFCT_ORG_SLUG", "default"),
                user_id: LEGACY_ORG_TOKEN_ID.to_string(),
                role: "admin".to_string(),
                scope: None,
                token_id: LEGACY_ORG_TOKEN_ID.to_string(),
                issued_at: None,
                actor_id: None,
            });
        }
    }

    let jwks = cached_jwks(env).await.ok_or(CredentialError::UnknownKey)?;
    // Decoded exactly once — `claims` is threaded into `resolve_org_credential`
    // rather than re-decoding, so the denylist check below and the one
    // inside `resolve_org_credential` are provably checking the same `jti`,
    // not just two decodes of the same token that happen to agree today.
    let issuer = env_string(env, "ARTFCT_JWT_ISSUER", "https://artfct.dev");
    let audience = env_string(env, "ARTFCT_JWT_AUDIENCE", "artfct-engine");
    let claims = decode_org_jwt(token, &jwks, now, &issuer, &audience)?;
    let jti = claims.jti.clone();
    // Fail closed on auth-store errors (RUB-464): a revoked JWT must not authenticate
    // because the denylist was briefly unreachable. JWKS reads already deny.
    let denylisted = env
        .auth()
        .is_jti_revoked(&jti)
        .await
        .map_err(|_| CredentialError::UnknownKey)?;
    resolve_org_credential(claims, |candidate_jti| candidate_jti == jti && denylisted)
}

/// The denylist value of an entry that refuses its subject for as long as it
/// lives, whatever was issued when. It is also what entries held before
/// [`UserRevocation`] existed.
pub(crate) const REVOKED_OUTRIGHT: &str = "1";

/// The denylist value of a `user:{id}` entry. It ends what the user already
/// held and nothing issued later, so a user who is removed and added back can
/// open artifacts at once while their old links stay dead.
#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq)]
pub(crate) struct UserRevocation {
    pub(crate) revoked_at: i64,
    /// Artifact access tokens carry an expiry and no issue time. All of them
    /// live this long, so the issue time is the expiry minus this.
    pub(crate) access_token_ttl: i64,
}

fn issued_after(revocation: &UserRevocation, issued_at: Option<i64>) -> bool {
    issued_at.is_some_and(|issued_at| issued_at > revocation.revoked_at)
}

/// Whether a user's credential was ended by a `user:{id}` denylist entry. Fails
/// closed on a denylist error, a credential with no issue time, and an entry
/// that does not say when it was written.
pub(crate) async fn user_revoked<E: EngineEnv>(
    env: &E,
    user_id: &str,
    issued_at: Option<i64>,
) -> bool {
    user_revoked_unless(env, user_id, |entry| issued_after(entry, issued_at)).await
}

/// [`user_revoked`] for a verified artifact access token.
pub(crate) async fn access_token_user_revoked<E: EngineEnv>(
    env: &E,
    user_id: &str,
    token: &str,
) -> bool {
    let expires_at = token
        .split('.')
        .nth(1)
        .and_then(|raw| raw.parse::<i64>().ok());
    user_revoked_unless(env, user_id, |entry| {
        issued_after(entry, expires_at.map(|at| at - entry.access_token_ttl))
    })
    .await
}

async fn user_revoked_unless<E: EngineEnv>(
    env: &E,
    user_id: &str,
    still_good: impl Fn(&UserRevocation) -> bool,
) -> bool {
    match env.auth().revocation(&format!("user:{user_id}")).await {
        Ok(None) => false,
        Ok(Some(raw)) => {
            !serde_json::from_str::<UserRevocation>(&raw).is_ok_and(|entry| still_good(&entry))
        }
        Err(_) => true,
    }
}

/// Whether the denylist KV get indicates a hit. `Err` is fail-closed so a
/// transient KV failure cannot revive a revoked credential (RUB-464).
pub fn denylist_hit(
    result: std::result::Result<Option<String>, ()>,
) -> std::result::Result<bool, CredentialError> {
    match result {
        Ok(Some(_)) => Ok(true),
        Ok(None) => Ok(false),
        Err(()) => Err(CredentialError::UnknownKey),
    }
}

/// Reads the JWKS from KV. No fetch fallback: publishing/refreshing the
/// JWKS into KV is an out-of-band concern (Laravel's `.well-known` endpoint
/// plus a job that populates the cache), deliberately outside this
/// function and outside the hot request path (spec 07 DoD item 10).
pub(crate) async fn cached_jwks<E: EngineEnv>(env: &E) -> Option<Jwks> {
    let raw = env.auth().get_jwks().await.ok().flatten()?;
    parse_jwks(&raw)
}

/// Checks and increments the per-token rate-limit counter. Not atomic
/// (Workers KV has no compare-and-swap primitive) — an accepted race under
/// heavy concurrent bursts from the same token, same tradeoff class as the
/// eventual-consistency window already accepted for revocation.
pub(crate) async fn check_and_increment_rate_limit<E: EngineEnv>(
    env: &E,
    token_id: &str,
) -> EngineResult<bool> {
    env.auth()
        .check_and_increment_rate_limit(
            &rate_limit_kv_key_for_token(token_id),
            RATE_LIMIT_MAX_PER_TOKEN,
            RATE_LIMIT_WINDOW_SECONDS,
        )
        .await
        .map_err(EngineError::new)
}

pub(crate) fn credential_error_response(error: CredentialError) -> EngineResult<EngineResponse> {
    match error {
        CredentialError::Missing => json_error(
            ErrorCode::AuthenticationRequired,
            "An organization token or session credential is required.",
            401,
        ),
        CredentialError::Revoked => json_error(
            ErrorCode::Unauthorized,
            "This credential has been revoked.",
            401,
        ),
        CredentialError::Expired => {
            json_error(ErrorCode::Unauthorized, "This credential has expired.", 401)
        }
        CredentialError::Malformed
        | CredentialError::UnknownKey
        | CredentialError::BadSignature => {
            json_error(ErrorCode::Unauthorized, "Invalid organization token.", 401)
        }
    }
}
