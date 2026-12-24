//! Concurrency checks for `PgSqlDb` against a real, disposable PostgreSQL 17.
//!
//! Ignored by default. Run with:
//! `ARTFCT_TEST_DATABASE_URL=postgres://... cargo test -p artfct-server --test pg_isolation -- --ignored`
//!
//! Each test holds a transaction open with `pg_sleep` so the conflicting write
//! always lands inside it.

use std::time::Duration;

use artfct_backend_core::{SqlDb, SqlDbExt, SqlStatement};
use artfct_server::pg::{connect_and_migrate, PgSqlDb};
use serde_json::Value;

async fn database(table_prefix: &str) -> PgSqlDb {
    let url = std::env::var("ARTFCT_TEST_DATABASE_URL")
        .expect("ARTFCT_TEST_DATABASE_URL names a disposable database");
    let db = PgSqlDb::new(connect_and_migrate(&url).await.expect("migrations run"));
    for sql in [
        format!("DROP TABLE IF EXISTS {table_prefix}_guard, {table_prefix}_rows"),
        format!("CREATE TABLE {table_prefix}_guard (allowed BOOLEAN NOT NULL)"),
        format!("CREATE TABLE {table_prefix}_rows (id BIGINT NOT NULL, tier TEXT NOT NULL)"),
        format!("INSERT INTO {table_prefix}_guard VALUES (TRUE)"),
    ] {
        db.execute(SqlStatement::new(sql)).await.expect("setup");
    }
    db
}

async fn rows(db: &PgSqlDb, sql: String) -> Vec<Value> {
    db.query_all(SqlStatement::new(sql)).await.expect("query")
}

fn hold_open() -> SqlStatement {
    SqlStatement::new("SELECT pg_sleep(0.5)")
}

/// `PATCH .../sharing` to public overlapping with the team turning public
/// sharing off must not leave a public row behind.
#[tokio::test]
#[ignore = "requires a disposable PostgreSQL 17"]
async fn a_guarded_write_cannot_slip_past_the_guard_being_turned_off() {
    let db = database("iso_skew").await;
    db.execute(SqlStatement::new(
        "INSERT INTO iso_skew_rows VALUES (1, 'secure')",
    ))
    .await
    .expect("seed");

    let share = db.batch(vec![
        SqlStatement::new(
            "UPDATE iso_skew_rows SET tier = 'public' WHERE id = 1 AND EXISTS (SELECT 1 FROM iso_skew_guard WHERE allowed)",
        ),
        hold_open(),
    ]);
    let turn_off = async {
        tokio::time::sleep(Duration::from_millis(150)).await;
        db.batch(vec![
            SqlStatement::new("UPDATE iso_skew_guard SET allowed = FALSE"),
            SqlStatement::new("UPDATE iso_skew_rows SET tier = 'secure' WHERE tier = 'public'"),
        ])
        .await
    };
    let (shared, turned_off) = tokio::join!(share, turn_off);
    shared.expect("the losing transaction is retried, not failed");
    turned_off.expect("the losing transaction is retried, not failed");

    assert_eq!(
        rows(&db, "SELECT tier FROM iso_skew_rows".to_string()).await[0]["tier"],
        "secure",
        "the row stayed public after public sharing was turned off"
    );
}

/// `promotion_statements` repeats one guard in every statement. Either all of
/// them apply or none do.
#[tokio::test]
#[ignore = "requires a disposable PostgreSQL 17"]
async fn a_batch_that_repeats_its_guard_applies_whole_or_not_at_all() {
    let db = database("iso_half").await;
    let guarded = |id: i64| {
        SqlStatement::new(
            "INSERT INTO iso_half_rows SELECT ?, 'v2' FROM iso_half_guard WHERE allowed",
        )
        .bind_i64(id)
    };
    let promote = db.batch(vec![guarded(1), hold_open(), guarded(2)]);
    let revoke = async {
        tokio::time::sleep(Duration::from_millis(150)).await;
        db.execute(SqlStatement::new(
            "UPDATE iso_half_guard SET allowed = FALSE",
        ))
        .await
    };
    let (promoted, revoked) = tokio::join!(promote, revoke);
    promoted.expect("the losing transaction is retried, not failed");
    revoked.expect("the losing transaction is retried, not failed");

    let written = rows(&db, "SELECT id FROM iso_half_rows".to_string()).await;
    assert_ne!(written.len(), 1, "the batch was half applied: {written:?}");
}

/// A statement that writes and returns rows goes through the query methods, so
/// it needs the same retry. Many writers on one row is what a rate-limit
/// counter sees in a burst.
#[tokio::test]
#[ignore = "requires a disposable PostgreSQL 17"]
async fn contended_returning_writes_all_succeed() {
    let db = database("iso_returning").await;
    db.execute(SqlStatement::new(
        "INSERT INTO iso_returning_rows VALUES (0, 'counter')",
    ))
    .await
    .expect("seed");

    let mut writers = tokio::task::JoinSet::new();
    for _ in 0..150 {
        let db = db.clone();
        writers.spawn(async move {
            for _ in 0..4 {
                db.query_first::<Value>(SqlStatement::new(
                    "UPDATE iso_returning_rows SET id = id + 1 RETURNING id",
                ))
                .await
                .expect("a contended write is retried")
                .expect("the row exists");
            }
        });
    }
    while let Some(writer) = writers.join_next().await {
        writer.expect("writer finished");
    }
    let total = rows(&db, "SELECT id FROM iso_returning_rows".to_string()).await;
    assert_eq!(total[0]["id"], 600);
}
