use std::net::SocketAddr;

use artfct_server::http::{build_router, ServerEnv};
use artfct_server::pg::{connect_and_migrate, PgAuthStore, PgSqlDb};
use artfct_server::storage::ObjectStoreBlobStore;

#[tokio::main]
async fn main() {
    tracing_subscriber::fmt()
        .with_env_filter(
            tracing_subscriber::EnvFilter::try_from_default_env()
                .unwrap_or_else(|_| "artfct_server=info,tower_http=info".into()),
        )
        .init();

    let database_url = std::env::var("ARTFCT_DATABASE_URL")
        .or_else(|_| std::env::var("DATABASE_URL"))
        .expect("ARTFCT_DATABASE_URL or DATABASE_URL must be set");
    let storage_url = std::env::var("ARTFCT_STORAGE_URL").expect("ARTFCT_STORAGE_URL must be set");
    let bind_addr: SocketAddr = std::env::var("ARTFCT_BIND_ADDR")
        .unwrap_or_else(|_| "0.0.0.0:8080".to_string())
        .parse()
        .expect("ARTFCT_BIND_ADDR must be a valid socket address");

    let pool = connect_and_migrate(&database_url)
        .await
        .expect("failed to connect to Postgres and run engine migrations");
    let blobs =
        ObjectStoreBlobStore::from_url(&storage_url).expect("failed to initialize object store");
    let db = PgSqlDb::new(pool.clone());
    let auth = PgAuthStore::new(pool);
    let env = ServerEnv::from_process_env(db, blobs, auth);
    let _outbox_worker = env.spawn_outbox_worker();
    let app = build_router(env.clone());

    tracing::info!(addr = %bind_addr, "artfct-server listening");
    let listener = tokio::net::TcpListener::bind(bind_addr)
        .await
        .expect("failed to bind TCP listener");
    axum::serve(
        listener,
        app.into_make_service_with_connect_info::<SocketAddr>(),
    )
    .with_graceful_shutdown(shutdown_signal())
    .await
    .expect("server error");
    env.wait_until_idle().await;
}

async fn shutdown_signal() {
    let ctrl_c = async {
        tokio::signal::ctrl_c()
            .await
            .expect("failed to install Ctrl+C handler");
    };

    #[cfg(unix)]
    let terminate = async {
        tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
            .expect("failed to install SIGTERM handler")
            .recv()
            .await;
    };

    #[cfg(not(unix))]
    let terminate = std::future::pending::<()>();

    tokio::select! {
        _ = ctrl_c => {},
        _ = terminate => {},
    }
    tracing::info!("shutdown signal received");
}
