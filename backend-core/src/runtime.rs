use std::borrow::Cow;
use std::fmt;
use std::sync::Mutex;

use serde::de::DeserializeOwned;
use serde::Serialize;
use serde_json::Value;

use crate::events::SignedEvent;

#[cfg(not(target_arch = "wasm32"))]
pub trait MaybeSendSync: Send + Sync {}

#[cfg(not(target_arch = "wasm32"))]
impl<T: Send + Sync + ?Sized> MaybeSendSync for T {}

#[cfg(target_arch = "wasm32")]
pub trait MaybeSendSync {}

#[cfg(target_arch = "wasm32")]
impl<T: ?Sized> MaybeSendSync for T {}

#[cfg(not(target_arch = "wasm32"))]
pub trait MaybeSend: Send {}

#[cfg(not(target_arch = "wasm32"))]
impl<T: Send + ?Sized> MaybeSend for T {}

#[cfg(target_arch = "wasm32")]
pub trait MaybeSend {}

#[cfg(target_arch = "wasm32")]
impl<T: ?Sized> MaybeSend for T {}

/// The largest request body any handler accepts.
pub const MAX_REQUEST_BODY_BYTES: usize = 64 * 1024 * 1024;

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum BodyError {
    TooLarge,
    Failed(String),
}

/// An unread request body, supplied by the platform adapter.
#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
pub trait BodySource: MaybeSend {
    /// Read the body, refusing one longer than `max_bytes`.
    async fn read(self: Box<Self>, max_bytes: usize) -> Result<Vec<u8>, BodyError>;
}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
impl BodySource for Vec<u8> {
    async fn read(self: Box<Self>, max_bytes: usize) -> Result<Vec<u8>, BodyError> {
        if self.len() > max_bytes {
            return Err(BodyError::TooLarge);
        }
        Ok(*self)
    }
}

/// A request body that is not received until a handler asks for it, so routing,
/// authentication and length checks all answer without waiting for the upload.
/// It can be read once.
pub struct RequestBody(Mutex<Option<Box<dyn BodySource>>>);

impl RequestBody {
    pub fn new(source: impl BodySource + 'static) -> Self {
        Self(Mutex::new(Some(Box::new(source))))
    }
}

impl fmt::Debug for RequestBody {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("RequestBody")
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum HttpMethod {
    Get,
    Post,
    Put,
    Patch,
    Delete,
    Head,
    Options,
    Other(String),
}

impl HttpMethod {
    pub fn from_str_lossy(raw: &str) -> Self {
        match raw.to_ascii_uppercase().as_str() {
            "GET" => Self::Get,
            "POST" => Self::Post,
            "PUT" => Self::Put,
            "PATCH" => Self::Patch,
            "DELETE" => Self::Delete,
            "HEAD" => Self::Head,
            "OPTIONS" => Self::Options,
            other => Self::Other(other.to_string()),
        }
    }

    pub fn as_str(&self) -> &str {
        match self {
            Self::Get => "GET",
            Self::Post => "POST",
            Self::Put => "PUT",
            Self::Patch => "PATCH",
            Self::Delete => "DELETE",
            Self::Head => "HEAD",
            Self::Options => "OPTIONS",
            Self::Other(other) => other.as_str(),
        }
    }
}

#[derive(Debug)]
pub struct EngineRequest {
    pub method: HttpMethod,
    pub url: String,
    pub path: String,
    pub query: Option<String>,
    pub headers: Vec<(String, String)>,
    pub body: RequestBody,
    pub peer_ip: Option<String>,
}

impl EngineRequest {
    pub fn header(&self, name: &str) -> Option<&str> {
        self.headers
            .iter()
            .find(|(k, _)| k.eq_ignore_ascii_case(name))
            .map(|(_, v)| v.as_str())
    }

    pub fn host(&self) -> Option<&str> {
        self.header("host")
    }

    pub fn query_param(&self, key: &str) -> Option<String> {
        let query = self.query.as_deref()?;
        url::form_urlencoded::parse(query.as_bytes())
            .find(|(k, _)| k == key)
            .map(|(_, v)| v.into_owned())
    }

    pub fn parsed_url(&self) -> Result<url::Url, url::ParseError> {
        url::Url::parse(&self.url)
    }

    pub fn query_pairs(&self) -> Vec<(String, String)> {
        let Some(query) = self.query.as_deref() else {
            return Vec::new();
        };
        url::form_urlencoded::parse(query.as_bytes())
            .into_owned()
            .collect()
    }

    /// Receive the body. Call this only after the request is authorized.
    pub async fn read_body(&self, max_bytes: usize) -> Result<Vec<u8>, BodyError> {
        let declared_too_large = self
            .header("Content-Length")
            .and_then(|value| value.parse::<usize>().ok())
            .is_some_and(|length| length > max_bytes);
        if declared_too_large {
            return Err(BodyError::TooLarge);
        }
        let source = self
            .body
            .0
            .lock()
            .map_err(|_| BodyError::Failed("request body lock poisoned".to_string()))?
            .take()
            .ok_or_else(|| BodyError::Failed("request body already read".to_string()))?;
        source.read(max_bytes).await
    }

    pub async fn json<T: DeserializeOwned>(&self) -> Result<T, EngineError> {
        let bytes = self.read_body(MAX_REQUEST_BODY_BYTES).await?;
        Ok(serde_json::from_slice(&bytes)?)
    }
}

#[derive(Debug, Clone)]
pub struct EngineResponse {
    pub status: u16,
    pub headers: Vec<(String, String)>,
    pub body: Vec<u8>,
}

impl EngineResponse {
    pub fn empty(status: u16) -> Self {
        Self {
            status,
            headers: Vec::new(),
            body: Vec::new(),
        }
    }

    pub fn from_bytes(bytes: Vec<u8>, status: u16) -> Self {
        Self {
            status,
            headers: Vec::new(),
            body: bytes,
        }
    }

    pub fn from_text(text: impl Into<String>, status: u16) -> Self {
        Self {
            status,
            headers: vec![(
                "Content-Type".to_string(),
                "text/plain;charset=UTF-8".to_string(),
            )],
            body: text.into().into_bytes(),
        }
    }

    pub fn from_html(html: impl Into<String>, status: u16) -> Self {
        Self {
            status,
            headers: vec![(
                "Content-Type".to_string(),
                "text/html; charset=utf-8".to_string(),
            )],
            body: html.into().into_bytes(),
        }
    }

    pub fn from_json<T: Serialize>(value: &T, status: u16) -> EngineResult<Self> {
        let body = serde_json::to_vec(value).map_err(|e| EngineError::new(e.to_string()))?;
        Ok(Self {
            status,
            headers: vec![("Content-Type".to_string(), "application/json".to_string())],
            body,
        })
    }

    pub fn set_header(&mut self, name: impl Into<String>, value: impl Into<String>) {
        let name = name.into();
        let value = value.into();
        self.headers.retain(|(k, _)| !k.eq_ignore_ascii_case(&name));
        self.headers.push((name, value));
    }

    pub fn append_header(&mut self, name: impl Into<String>, value: impl Into<String>) {
        self.headers.push((name.into(), value.into()));
    }

    pub fn with_header(mut self, name: impl Into<String>, value: impl Into<String>) -> Self {
        self.set_header(name, value);
        self
    }

    pub fn with_status(mut self, status: u16) -> Self {
        self.status = status;
        self
    }
}

#[derive(Debug, Clone)]
pub struct EngineError(pub String);

impl EngineError {
    pub fn new(message: impl Into<String>) -> Self {
        Self(message.into())
    }
}

impl fmt::Display for EngineError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for EngineError {}

impl From<DbError> for EngineError {
    fn from(error: DbError) -> Self {
        Self(error.0)
    }
}

impl From<BodyError> for EngineError {
    fn from(error: BodyError) -> Self {
        Self(match error {
            BodyError::TooLarge => "request body too large".to_string(),
            BodyError::Failed(message) => message,
        })
    }
}

impl From<serde_json::Error> for EngineError {
    fn from(error: serde_json::Error) -> Self {
        Self(error.to_string())
    }
}

impl From<String> for EngineError {
    fn from(error: String) -> Self {
        Self(error)
    }
}

impl From<&str> for EngineError {
    fn from(error: &str) -> Self {
        Self(error.to_string())
    }
}

impl From<std::str::Utf8Error> for EngineError {
    fn from(error: std::str::Utf8Error) -> Self {
        Self(error.to_string())
    }
}

impl From<std::string::FromUtf8Error> for EngineError {
    fn from(error: std::string::FromUtf8Error) -> Self {
        Self(error.to_string())
    }
}

impl From<url::ParseError> for EngineError {
    fn from(error: url::ParseError) -> Self {
        Self(error.to_string())
    }
}

pub type EngineResult<T> = Result<T, EngineError>;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SqlDialect {
    Sqlite,
    Postgres,
}

#[derive(Debug, Clone, PartialEq)]
pub enum SqlParam {
    Null,
    NullInt,
    Text(String),
    Int(i64),
    Float(f64),
    Bool(bool),
}

#[derive(Debug, Clone)]
pub struct SqlStatement {
    pub sql: Cow<'static, str>,
    pub params: Vec<SqlParam>,
}

impl SqlStatement {
    pub fn new(sql: impl Into<Cow<'static, str>>) -> Self {
        Self {
            sql: sql.into(),
            params: Vec::new(),
        }
    }

    pub fn bind_str(mut self, value: impl Into<String>) -> Self {
        self.params.push(SqlParam::Text(value.into()));
        self
    }

    pub fn bind_opt_str(mut self, value: Option<&str>) -> Self {
        match value {
            Some(s) => self.params.push(SqlParam::Text(s.to_string())),
            None => self.params.push(SqlParam::Null),
        }
        self
    }

    pub fn bind_i64(mut self, value: i64) -> Self {
        self.params.push(SqlParam::Int(value));
        self
    }

    pub fn bind_opt_i64(mut self, value: Option<i64>) -> Self {
        match value {
            Some(n) => self.params.push(SqlParam::Int(n)),
            None => self.params.push(SqlParam::NullInt),
        }
        self
    }

    pub fn bind_f64(mut self, value: f64) -> Self {
        self.params.push(SqlParam::Float(value));
        self
    }

    pub fn bind_bool(mut self, value: bool) -> Self {
        self.params.push(SqlParam::Bool(value));
        self
    }

    pub fn bind_null(mut self) -> Self {
        self.params.push(SqlParam::Null);
        self
    }

    pub fn bind_param(mut self, param: SqlParam) -> Self {
        self.params.push(param);
        self
    }

    pub fn bind_all(mut self, params: Vec<SqlParam>) -> Self {
        self.params.extend(params);
        self
    }
}

#[derive(Debug, Clone, Copy, Default)]
pub struct ExecuteResult {
    pub rows_affected: u64,
}

#[derive(Debug, Clone)]
pub struct DbError(pub String);

impl fmt::Display for DbError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for DbError {}

#[derive(Debug, Clone)]
pub struct BlobObject {
    pub bytes: Vec<u8>,
    pub content_type: Option<String>,
}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
pub trait SqlDb: MaybeSendSync {
    fn dialect(&self) -> SqlDialect;

    async fn query_json(&self, stmt: SqlStatement) -> Result<Vec<Value>, DbError>;

    async fn query_first_json(&self, stmt: SqlStatement) -> Result<Option<Value>, DbError>;

    async fn execute(&self, stmt: SqlStatement) -> Result<ExecuteResult, DbError>;

    async fn batch(&self, stmts: Vec<SqlStatement>) -> Result<Vec<ExecuteResult>, DbError>;

    async fn sleep_ms(&self, ms: u64);
}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
pub trait SqlDbExt: SqlDb {
    async fn query_all<T: DeserializeOwned>(&self, stmt: SqlStatement) -> Result<Vec<T>, DbError> {
        let rows = self.query_json(stmt).await?;
        rows.into_iter()
            .map(|row| serde_json::from_value(row).map_err(|e| DbError(e.to_string())))
            .collect()
    }

    async fn query_first<T: DeserializeOwned>(
        &self,
        stmt: SqlStatement,
    ) -> Result<Option<T>, DbError> {
        let row = self.query_first_json(stmt).await?;
        row.map(|value| serde_json::from_value(value).map_err(|e| DbError(e.to_string())))
            .transpose()
    }
}

impl<T: SqlDb + ?Sized> SqlDbExt for T {}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
pub trait BlobStore: MaybeSendSync {
    async fn head(&self, key: &str) -> Result<bool, String>;

    async fn get(&self, key: &str) -> Result<Option<BlobObject>, String>;

    async fn put(
        &self,
        key: &str,
        bytes: Vec<u8>,
        content_type: Option<&str>,
    ) -> Result<(), String>;

    async fn delete(&self, key: &str) -> Result<(), String>;
}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
pub trait AuthStore: MaybeSendSync {
    async fn get_jwks(&self) -> Result<Option<String>, String>;

    async fn put_jwks(&self, raw: &str) -> Result<(), String>;

    /// The value stored for a live denylist entry, or `None` when there is none.
    async fn revocation(&self, jti: &str) -> Result<Option<String>, String>;

    async fn revoke_jti(&self, jti: &str, value: &str, ttl_seconds: u64) -> Result<(), String>;

    async fn is_jti_revoked(&self, jti: &str) -> Result<bool, String> {
        crate::denylist_hit(self.revocation(jti).await.map_err(|_| ()))
            .map_err(|_| "denylist unavailable".to_string())
    }

    async fn check_and_increment_rate_limit(
        &self,
        key: &str,
        limit: u32,
        window_seconds: u64,
    ) -> Result<bool, String>;
}

pub trait EventSink: MaybeSendSync {
    fn emit(&self, url: String, secret: String, event: SignedEvent);

    fn emit_audit_jsonl(&self, _line: &str) {}

    /// Signal the host's outbox flusher that one or more rows were committed to
    /// `event_outbox`. Hosts that run a background loop wake immediately.
    fn wake_outbox(&self) {}
}

pub trait EngineEnv: MaybeSendSync {
    type Db: SqlDb;
    type Blobs: BlobStore;
    type Auth: AuthStore;
    type Events: EventSink;

    fn var(&self, key: &str) -> Option<String>;
    fn db(&self) -> &Self::Db;
    fn blobs(&self) -> &Self::Blobs;
    fn auth(&self) -> &Self::Auth;
    fn events(&self) -> &Self::Events;
}

/// Select the SQL literal appropriate for the active dialect.
pub fn pick_sql(dialect: SqlDialect, sqlite: &'static str, postgres: &'static str) -> &'static str {
    match dialect {
        SqlDialect::Sqlite => sqlite,
        SqlDialect::Postgres => postgres,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    struct NeverArrives;

    #[async_trait::async_trait]
    impl BodySource for NeverArrives {
        async fn read(self: Box<Self>, _max_bytes: usize) -> Result<Vec<u8>, BodyError> {
            std::future::pending().await
        }
    }

    fn request(headers: &[(&str, &str)], body: RequestBody) -> EngineRequest {
        EngineRequest {
            method: HttpMethod::Put,
            url: "https://artfct.test/".to_string(),
            path: "/".to_string(),
            query: None,
            headers: headers
                .iter()
                .map(|(name, value)| (name.to_string(), value.to_string()))
                .collect(),
            body,
            peer_ip: None,
        }
    }

    #[tokio::test]
    async fn a_declared_oversized_body_is_refused_without_reading_it() {
        let req = request(&[("Content-Length", "11")], RequestBody::new(NeverArrives));
        assert_eq!(req.read_body(10).await, Err(BodyError::TooLarge));
    }

    #[tokio::test]
    async fn an_undeclared_oversized_body_is_refused() {
        let req = request(&[], RequestBody::new(vec![0; 11]));
        assert_eq!(req.read_body(10).await, Err(BodyError::TooLarge));
    }

    #[tokio::test]
    async fn a_body_is_read_once() {
        let req = request(&[], RequestBody::new(b"hello".to_vec()));
        assert_eq!(req.read_body(5).await, Ok(b"hello".to_vec()));
        assert!(matches!(req.read_body(5).await, Err(BodyError::Failed(_))));
    }
}
