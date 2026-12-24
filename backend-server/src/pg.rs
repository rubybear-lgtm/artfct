use std::time::Duration;

use artfct_backend_core::{
    AuthStore, DbError, ExecuteResult, SqlDb, SqlDialect, SqlParam, SqlStatement,
};
use serde_json::{Map, Value};
use sqlx::postgres::{PgArguments, PgConnectOptions, PgPoolOptions, PgQueryResult, PgRow};
use sqlx::query::Query;
use sqlx::{Column, PgPool, Postgres, Row, Transaction, TypeInfo, ValueRef};

pub const ENGINE_SCHEMA: &str = "artfct_engine";

/// Connect to PostgreSQL 17, ensure the isolated `artfct_engine` schema exists,
/// set `search_path TO artfct_engine` on every pooled connection so engine
/// tables never collide with Laravel's `public` schema, and run migrations.
pub async fn connect_and_migrate(database_url: &str) -> Result<PgPool, sqlx::Error> {
    let connect_options: PgConnectOptions = database_url.parse()?;
    let bootstrap_pool = PgPoolOptions::new()
        .max_connections(1)
        .connect_with(connect_options.clone())
        .await?;
    // `IF NOT EXISTS` still fails when two replicas create the schema at once.
    // Closing the pool releases the lock.
    sqlx::query("SELECT pg_advisory_lock(hashtext($1))")
        .bind(ENGINE_SCHEMA)
        .execute(&bootstrap_pool)
        .await?;
    sqlx::query(&format!("CREATE SCHEMA IF NOT EXISTS {ENGINE_SCHEMA}"))
        .execute(&bootstrap_pool)
        .await?;
    bootstrap_pool.close().await;

    let pool = PgPoolOptions::new()
        .max_connections(20)
        .after_connect(|conn, _meta| {
            Box::pin(async move {
                sqlx::query(&format!("SET search_path TO {ENGINE_SCHEMA}"))
                    .execute(conn)
                    .await?;
                Ok(())
            })
        })
        .connect_with(connect_options)
        .await?;

    sqlx::migrate!("./migrations").run(&pool).await?;
    Ok(pool)
}

/// Rewrites SQLite positional `?` placeholders to Postgres `$1, $2, ...`,
/// skipping single-quoted string literals (`'...'` with `''` escapes) and
/// double-quoted identifiers (`"..."` with `""` escapes).
pub fn rewrite_placeholders(sql: &str) -> String {
    let mut out = String::with_capacity(sql.len() + 16);
    let mut chars = sql.chars().peekable();
    let mut index = 0usize;
    let mut in_single = false;
    let mut in_double = false;

    while let Some(ch) = chars.next() {
        if in_single {
            out.push(ch);
            if ch == '\'' {
                if chars.peek() == Some(&'\'') {
                    out.push(chars.next().expect("peeked quote"));
                } else {
                    in_single = false;
                }
            }
            continue;
        }
        if in_double {
            out.push(ch);
            if ch == '"' {
                if chars.peek() == Some(&'"') {
                    out.push(chars.next().expect("peeked quote"));
                } else {
                    in_double = false;
                }
            }
            continue;
        }
        match ch {
            '\'' => {
                in_single = true;
                out.push(ch);
            }
            '"' => {
                in_double = true;
                out.push(ch);
            }
            '?' => {
                let mut digits = String::new();
                while let Some(next) = chars.peek().copied() {
                    if next.is_ascii_digit() {
                        digits.push(next);
                        chars.next();
                    } else {
                        break;
                    }
                }
                if !digits.is_empty() {
                    out.push('$');
                    out.push_str(&digits);
                } else {
                    index += 1;
                    out.push('$');
                    out.push_str(&index.to_string());
                }
            }
            other => out.push(other),
        }
    }
    out
}

fn bind_params<'q>(
    mut query: Query<'q, Postgres, PgArguments>,
    params: &'q [SqlParam],
) -> Query<'q, Postgres, PgArguments> {
    for param in params {
        query = match param {
            SqlParam::Null => query.bind(Option::<String>::None),
            SqlParam::NullInt => query.bind(Option::<i64>::None),
            SqlParam::Text(value) => query.bind(value.as_str()),
            SqlParam::Int(value) => query.bind(*value),
            SqlParam::Float(value) => query.bind(*value),
            SqlParam::Bool(value) => query.bind(*value),
        };
    }
    query
}

pub fn pg_row_to_json(row: &PgRow) -> Result<Value, DbError> {
    let mut map = Map::with_capacity(row.columns().len());
    for (idx, col) in row.columns().iter().enumerate() {
        let name = col.name().to_string();
        let raw = row.try_get_raw(idx).map_err(|e| DbError(e.to_string()))?;
        let value = if raw.is_null() {
            Value::Null
        } else {
            let type_name = col.type_info().name();
            match type_name {
                "BOOL" => Value::Bool(row.try_get::<bool, _>(idx).map_err(map_decode_err)?),
                "INT2" => Value::from(row.try_get::<i16, _>(idx).map_err(map_decode_err)?),
                "INT4" => Value::from(row.try_get::<i32, _>(idx).map_err(map_decode_err)?),
                "INT8" => Value::from(row.try_get::<i64, _>(idx).map_err(map_decode_err)?),
                "FLOAT4" => row
                    .try_get::<f32, _>(idx)
                    .map_err(map_decode_err)
                    .map(|n| Value::from(f64::from(n)))?,
                "FLOAT8" => Value::from(row.try_get::<f64, _>(idx).map_err(map_decode_err)?),
                "JSON" | "JSONB" => {
                    row.try_get::<sqlx::types::Json<Value>, _>(idx)
                        .map_err(map_decode_err)?
                        .0
                }
                _ => Value::String(row.try_get::<String, _>(idx).map_err(map_decode_err)?),
            }
        };
        map.insert(name, value);
    }
    Ok(Value::Object(map))
}

fn map_sqlx_err(sql: &str, error: sqlx::Error) -> DbError {
    if let Some(db_err) = error.as_database_error() {
        if let Some(code) = db_err.code() {
            let code_str = code.to_string();
            if matches!(code_str.as_str(), "23505" | "23503" | "23514" | "P0001") {
                tracing::debug!(sql = %sql, code = %code_str, error = %db_err, "postgres constraint error");
            } else {
                tracing::error!(sql = %sql, code = %code_str, error = %db_err, "postgres query error");
            }
            return DbError(format!("{code_str}: {db_err}"));
        }
    }
    tracing::error!(sql = %sql, error = %error, "postgres error");
    DbError(error.to_string())
}

fn map_decode_err(error: sqlx::Error) -> DbError {
    tracing::error!(error = %error, "postgres row decode error");
    DbError(error.to_string())
}

/// How long a transaction may keep losing to concurrent writers before it is
/// reported as failed. The limit is a time and not a number of attempts because
/// a burst on one row, such as a rate-limit counter, lets one writer through
/// per collision, so the attempts needed grow with the burst.
const TX_RETRY_WINDOW: Duration = Duration::from_secs(10);

/// Postgres aborted the transaction so that another could commit. Nothing was
/// written, and running the whole transaction again is safe.
fn is_retryable(error: &sqlx::Error) -> bool {
    error
        .as_database_error()
        .and_then(|e| e.code())
        .is_some_and(|code| matches!(code.as_ref(), "40001" | "40P01"))
}

/// Exponential delay capped at 200 ms, with jitter so that transactions that
/// collided do not collide again.
fn retry_delay(attempt: u32) -> Duration {
    let ceiling_us = (4_000u64 << attempt.min(6)).min(200_000);
    let jitter = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map_or(0, |elapsed| u64::from(elapsed.subsec_nanos()) / 1_000);
    Duration::from_micros(ceiling_us / 2 + jitter % (ceiling_us / 2))
}

/// A lone `SELECT` sees one consistent snapshot already. Everything else may
/// write, including `INSERT ... RETURNING` and `WITH ... UPDATE`.
fn is_plain_select(sql: &str) -> bool {
    sql.trim_start()
        .get(..6)
        .is_some_and(|word| word.eq_ignore_ascii_case("select"))
}

#[derive(Clone)]
pub struct PgSqlDb {
    pool: PgPool,
}

impl PgSqlDb {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }

    pub fn pool(&self) -> &PgPool {
        &self.pool
    }

    /// Run statements as one SERIALIZABLE transaction.
    ///
    /// The shared engine SQL repeats its guards in every statement and relies
    /// on D1 running writes one at a time. READ COMMITTED gives each statement
    /// a new snapshot, so a concurrent write could satisfy a guard in one
    /// statement and fail it in the next.
    async fn run_serializable(
        &self,
        stmts: &[SqlStatement],
    ) -> Result<Vec<PgQueryResult>, DbError> {
        let prepared = prepare(stmts);
        retrying(|| async {
            let mut tx = begin_serializable(&self.pool).await?;
            let mut results = Vec::with_capacity(prepared.len());
            for (sql, params) in &prepared {
                let result = bind_params(sqlx::query(sql), params)
                    .execute(&mut *tx)
                    .await
                    .map_err(|e| (sql.clone(), e))?;
                results.push(result);
            }
            commit(tx).await?;
            Ok(results)
        })
        .await
    }

    /// Rows from one statement. A statement that writes and returns rows runs
    /// under the same isolation as `run_serializable`.
    async fn fetch_rows(&self, stmt: SqlStatement) -> Result<Vec<PgRow>, DbError> {
        let sql = rewrite_placeholders(&stmt.sql);
        if is_plain_select(&sql) {
            return bind_params(sqlx::query(&sql), &stmt.params)
                .fetch_all(&self.pool)
                .await
                .map_err(|e| map_sqlx_err(&sql, e));
        }
        retrying(|| async {
            let mut tx = begin_serializable(&self.pool).await?;
            let rows = bind_params(sqlx::query(&sql), &stmt.params)
                .fetch_all(&mut *tx)
                .await
                .map_err(|e| (sql.clone(), e))?;
            commit(tx).await?;
            Ok(rows)
        })
        .await
    }
}

type TxError = (String, sqlx::Error);

fn prepare(stmts: &[SqlStatement]) -> Vec<(String, &[SqlParam])> {
    stmts
        .iter()
        .map(|stmt| (rewrite_placeholders(&stmt.sql), stmt.params.as_slice()))
        .collect()
}

async fn begin_serializable(pool: &PgPool) -> Result<Transaction<'static, Postgres>, TxError> {
    pool.begin_with("BEGIN ISOLATION LEVEL SERIALIZABLE")
        .await
        .map_err(|e| ("BEGIN".to_string(), e))
}

async fn commit(tx: Transaction<'static, Postgres>) -> Result<(), TxError> {
    tx.commit().await.map_err(|e| ("COMMIT".to_string(), e))
}

/// Repeat a whole transaction while Postgres aborts it for a concurrent one.
async fn retrying<T, F, Fut>(mut transaction: F) -> Result<T, DbError>
where
    F: FnMut() -> Fut + Send,
    Fut: std::future::Future<Output = Result<T, TxError>> + Send,
{
    let started = std::time::Instant::now();
    let mut attempt = 0;
    loop {
        match transaction().await {
            Err((_, error)) if is_retryable(&error) && started.elapsed() < TX_RETRY_WINDOW => {
                tokio::time::sleep(retry_delay(attempt)).await;
                attempt += 1;
            }
            outcome => return outcome.map_err(|(sql, error)| map_sqlx_err(&sql, error)),
        }
    }
}

#[async_trait::async_trait]
impl SqlDb for PgSqlDb {
    fn dialect(&self) -> SqlDialect {
        SqlDialect::Postgres
    }

    async fn query_json(&self, stmt: SqlStatement) -> Result<Vec<Value>, DbError> {
        let rows = self.fetch_rows(stmt).await?;
        rows.iter().map(pg_row_to_json).collect()
    }

    async fn query_first_json(&self, stmt: SqlStatement) -> Result<Option<Value>, DbError> {
        let rows = self.fetch_rows(stmt).await?;
        rows.first().map(pg_row_to_json).transpose()
    }

    async fn execute(&self, stmt: SqlStatement) -> Result<ExecuteResult, DbError> {
        let results = self.batch(vec![stmt]).await?;
        Ok(results.first().copied().unwrap_or_default())
    }

    async fn batch(&self, stmts: Vec<SqlStatement>) -> Result<Vec<ExecuteResult>, DbError> {
        let results = self.run_serializable(&stmts).await?;
        Ok(results
            .iter()
            .map(|result| ExecuteResult {
                rows_affected: result.rows_affected(),
            })
            .collect())
    }

    async fn sleep_ms(&self, ms: u64) {
        tokio::time::sleep(Duration::from_millis(ms)).await;
    }
}

#[derive(Clone)]
pub struct PgAuthStore {
    pool: PgPool,
}

impl PgAuthStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

#[async_trait::async_trait]
impl AuthStore for PgAuthStore {
    async fn get_jwks(&self) -> Result<Option<String>, String> {
        let row = sqlx::query("SELECT jwks_json FROM jwks_cache WHERE id = $1")
            .bind(artfct_backend_core::JWKS_KV_KEY)
            .fetch_optional(&self.pool)
            .await
            .map_err(|e| {
                tracing::error!(error = %e, "postgres get_jwks error");
                e.to_string()
            })?;
        match row {
            Some(r) => {
                let raw = r.try_get::<String, _>(0).map_err(|e| {
                    tracing::error!(error = %e, "postgres get_jwks decode error");
                    e.to_string()
                })?;
                Ok(Some(raw))
            }
            None => Ok(None),
        }
    }

    async fn put_jwks(&self, raw: &str) -> Result<(), String> {
        sqlx::query(
            "INSERT INTO jwks_cache (id, jwks_json, updated_at) VALUES ($1, $2, NOW()) \
             ON CONFLICT (id) DO UPDATE SET jwks_json = EXCLUDED.jwks_json, updated_at = NOW()",
        )
        .bind(artfct_backend_core::JWKS_KV_KEY)
        .bind(raw)
        .execute(&self.pool)
        .await
        .map_err(|e| {
            tracing::error!(error = %e, "postgres put_jwks error");
            e.to_string()
        })?;
        Ok(())
    }

    async fn revocation(&self, jti: &str) -> Result<Option<String>, String> {
        // Fail closed: any database error propagates as Err -> CredentialError::UnknownKey.
        sqlx::query_scalar::<_, String>(
            "SELECT value FROM revoked_jtis WHERE jti = $1 AND expires_at > NOW() LIMIT 1",
        )
        .bind(jti)
        .fetch_optional(&self.pool)
        .await
        .map_err(|e| {
            tracing::error!(error = %e, "postgres revocation error");
            e.to_string()
        })
    }

    async fn revoke_jti(&self, jti: &str, value: &str, ttl_seconds: u64) -> Result<(), String> {
        const MAX_TTL_SECONDS: u64 = 10 * 365 * 86_400;
        let ttl = ttl_seconds.min(MAX_TTL_SECONDS) as f64;
        sqlx::query(
            "INSERT INTO revoked_jtis (jti, value, expires_at) VALUES ($1, $2, NOW() + ($3 * INTERVAL '1 second')) \
             ON CONFLICT (jti) DO UPDATE SET value = EXCLUDED.value, expires_at = GREATEST(revoked_jtis.expires_at, EXCLUDED.expires_at)",
        )
        .bind(jti)
        .bind(value)
        .bind(ttl)
        .execute(&self.pool)
        .await
        .map_err(|e| {
            tracing::error!(error = %e, "postgres revoke_jti error");
            e.to_string()
        })?;
        if let Err(e) = sqlx::query("DELETE FROM revoked_jtis WHERE expires_at <= NOW()")
            .execute(&self.pool)
            .await
        {
            tracing::warn!(error = %e, "postgres revoked_jtis cleanup error");
        }
        Ok(())
    }

    async fn check_and_increment_rate_limit(
        &self,
        key: &str,
        limit: u32,
        window_seconds: u64,
    ) -> Result<bool, String> {
        const MAX_WINDOW_SECONDS: u64 = 365 * 86_400;
        let window = window_seconds.min(MAX_WINDOW_SECONDS) as f64;
        let row = sqlx::query(
            "INSERT INTO rate_limits (key, count, expires_at) \
             VALUES ($1, 1, NOW() + ($2 * INTERVAL '1 second')) \
             ON CONFLICT (key) DO UPDATE SET \
               count = CASE WHEN rate_limits.expires_at <= NOW() THEN 1 ELSE rate_limits.count + 1 END, \
               expires_at = CASE WHEN rate_limits.expires_at <= NOW() THEN NOW() + ($2 * INTERVAL '1 second') ELSE rate_limits.expires_at END \
             RETURNING count",
        )
        .bind(key)
        .bind(window)
        .fetch_one(&self.pool)
        .await
        .map_err(|e| {
            tracing::error!(error = %e, "postgres rate limit error");
            e.to_string()
        })?;
        let count: i32 = row.try_get(0).map_err(|e| {
            tracing::error!(error = %e, "postgres rate limit decode error");
            e.to_string()
        })?;
        if count == 1 {
            if let Err(e) = sqlx::query("DELETE FROM rate_limits WHERE expires_at <= NOW()")
                .execute(&self.pool)
                .await
            {
                tracing::warn!(error = %e, "postgres rate_limits cleanup error");
            }
        }
        Ok(i64::from(count) <= i64::from(limit))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_a_lone_select_skips_the_serializable_transaction() {
        assert!(is_plain_select("  select 1"));
        assert!(!is_plain_select("INSERT INTO t VALUES (1) RETURNING id"));
        assert!(!is_plain_select(
            "WITH gone AS (DELETE FROM t RETURNING id) SELECT id FROM gone"
        ));
    }

    #[test]
    fn rewrites_positional_placeholders_skipping_literals() {
        assert_eq!(
            rewrite_placeholders("SELECT * FROM t WHERE a = ? AND b = '?' AND c = ?"),
            "SELECT * FROM t WHERE a = $1 AND b = '?' AND c = $2"
        );
        assert_eq!(
            rewrite_placeholders("SELECT '?' || '' || '?' AS x, \"col?name\" FROM t WHERE id = ?"),
            "SELECT '?' || '' || '?' AS x, \"col?name\" FROM t WHERE id = $1"
        );
        assert_eq!(
            rewrite_placeholders("SELECT * FROM t WHERE a = ?1 AND (?2 IS NULL OR b < ?2)"),
            "SELECT * FROM t WHERE a = $1 AND ($2 IS NULL OR b < $2)"
        );
        assert_eq!(
            rewrite_placeholders("SELECT 'it''s ?' AS s, id FROM t WHERE k = ?"),
            "SELECT 'it''s ?' AS s, id FROM t WHERE k = $1"
        );
    }
}
