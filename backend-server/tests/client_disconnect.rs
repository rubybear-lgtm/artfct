//! A client that leaves mid-request must not cancel the engine call.
//!
//! Ignored by default. Run with:
//! `ARTFCT_TEST_DATABASE_URL=postgres://... cargo test -p artfct-server --test client_disconnect -- --ignored`

use std::collections::HashMap;
use std::io::Write;
use std::time::Duration;

use artfct_server::http::{build_router, ReqwestEventSink, ServerEnv};
use artfct_server::pg::{connect_and_migrate, PgAuthStore, PgSqlDb};
use artfct_server::storage::ObjectStoreBlobStore;
use tokio::time::{sleep, timeout};

const REVOCATION_CREDENTIAL: &str = "disconnect-test-credential";

/// The route inserts a revocation, then deletes expired ones. The test blocks
/// the insert on a table lock, so the delete runs only if the call outlives
/// the client.
#[tokio::test]
#[ignore = "requires a disposable PostgreSQL 17"]
async fn a_request_finishes_after_its_client_disconnects() {
    let url = std::env::var("ARTFCT_TEST_DATABASE_URL")
        .expect("ARTFCT_TEST_DATABASE_URL names a disposable database");
    let pool = connect_and_migrate(&url).await.expect("migrations run");
    sqlx::query(
        "INSERT INTO revoked_jtis (jti, expires_at) VALUES ('disconnect-expired', NOW() - INTERVAL '1 hour') \
         ON CONFLICT (jti) DO UPDATE SET expires_at = EXCLUDED.expires_at",
    )
    .execute(&pool)
    .await
    .expect("seed");

    let storage = tempfile::tempdir().expect("temp dir");
    let env = ServerEnv::new(
        PgSqlDb::new(pool.clone()),
        ObjectStoreBlobStore::from_url(&format!("file://{}", storage.path().display()))
            .expect("file storage"),
        PgAuthStore::new(pool.clone()),
        ReqwestEventSink::new(),
        HashMap::from([(
            "ARTFCT_REVOCATION_WRITE_SECRET".to_string(),
            REVOCATION_CREDENTIAL.to_string(),
        )]),
    );
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0")
        .await
        .expect("bind");
    let address = listener.local_addr().expect("address");
    let app = build_router(env.clone());
    tokio::spawn(async move { axum::serve(listener, app).await });

    let mut lock = pool.begin().await.expect("begin");
    sqlx::query("LOCK TABLE revoked_jtis IN ACCESS EXCLUSIVE MODE")
        .execute(&mut *lock)
        .await
        .expect("lock");

    let body = r#"{"jti":"disconnect-new","expires_at_unix":4102444800}"#;
    let mut client = std::net::TcpStream::connect(address).expect("connect");
    write!(
        client,
        "POST /v1/internal/revocations HTTP/1.1\r\nHost: {address}\r\nAuthorization: Bearer {REVOCATION_CREDENTIAL}\r\nContent-Type: application/json\r\nContent-Length: {}\r\n\r\n{body}",
        body.len()
    )
    .expect("send");
    let reached_the_lock = async {
        loop {
            let waiting: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM pg_locks WHERE NOT granted AND relation = 'revoked_jtis'::regclass",
            )
            .fetch_one(&pool)
            .await
            .expect("pg_locks");
            if waiting > 0 {
                break;
            }
            sleep(Duration::from_millis(20)).await;
        }
    };
    timeout(Duration::from_secs(10), reached_the_lock)
        .await
        .expect("the request blocks on the table lock");

    drop(client);
    assert!(
        timeout(Duration::from_millis(300), env.wait_until_idle())
            .await
            .is_err(),
        "shutdown waits for a call whose client has left"
    );

    lock.commit().await.expect("release the lock");
    timeout(Duration::from_secs(10), env.wait_until_idle())
        .await
        .expect("the call finishes");
    let expired: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM revoked_jtis WHERE jti = 'disconnect-expired'")
            .fetch_one(&pool)
            .await
            .expect("query");
    assert_eq!(expired, 0, "the call ran to its end");
}
