use std::{
    collections::{BTreeMap, HashMap, HashSet},
    fmt,
    sync::{
        atomic::{AtomicU64, Ordering},
        Mutex,
    },
};

use chrono::Utc;
use getrandom::getrandom;
use serde::{Deserialize, Serialize};
use serde_json::Value;
use uuid::Uuid;

use crate::governance::GovernanceError;
use crate::runtime::{pick_sql, BlobStore, SqlDb, SqlDbExt, SqlDialect, SqlStatement};

pub const MAX_TENANT_SLUG_LENGTH: usize = 24;
pub const PUBLIC_ID_LENGTH: usize = 32;
/// Length of a stable artifact id. The two id shapes ([`STABLE_ID_LENGTH`]
/// base36 and [`PUBLIC_ID_LENGTH`] hex) never overlap, so a length alone is
/// enough to tell them apart.
pub const STABLE_ID_LENGTH: usize = 13;
/// The lowercase base36 alphabet (`0-9a-z`) a stable artifact id is drawn
/// from. Lowercase because the id becomes a hostname label in an isolated
/// origin and browsers lowercase hostnames.
const STABLE_ID_ALPHABET: &[u8; 36] = b"0123456789abcdefghijklmnopqrstuvwxyz";

#[derive(Clone, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub struct ArtifactId(pub String);

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct NewArtifact {
    pub org: String,
    pub content: Vec<u8>,
    pub content_type: String,
    pub entrypoint: String,
    pub provenance: Value,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct StoredRef {
    pub id: ArtifactId,
    pub content_hash: String,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct Artifact {
    pub row_id: u64,
    pub id: ArtifactId,
    pub org: String,
    pub content_hash: String,
    pub content: Vec<u8>,
    pub content_type: String,
    pub entrypoint: String,
    pub provenance: Value,
}

#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct ListFilter {
    pub org: Option<String>,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct Page<T> {
    pub items: Vec<T>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct ArtifactSummary {
    pub id: ArtifactId,
    pub org: String,
    pub content_hash: String,
}

/// One row of the admin console list view (spec 8). Deliberately narrower
/// than [`Artifact`] — a list request never loads blob content.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct ArtifactListItem {
    pub id: ArtifactId,
    pub org: String,
    pub content_hash: String,
    pub size_bytes: u64,
    pub agent: Option<String>,
    pub repo_url: Option<String>,
    pub commit_sha: Option<String>,
    /// Self-reported model from the provenance payload JSON, when present.
    pub model: Option<String>,
    pub title: Option<String>,
    pub description: Option<String>,
    pub created_at: String,
    pub revoked_at: Option<String>,
    /// The stored sharing tier (`public`/`secure`/`private`). Kept as the raw
    /// string so this stays a plain data row; visibility decisions go through
    /// `sharing::Sharing::from_tier`.
    pub tier: String,
    /// The artifact owner, `None` for rows published before owners existed.
    pub owner_user_id: Option<String>,
    /// The stored edit access (`view`/`edit`).
    pub edit_access: String,
    /// `COALESCE(updated_at, created_at)`: when the current version was
    /// published. A row whose first upload is still pending carries its
    /// `created_at`.
    pub updated_at: String,
    /// `artifacts.current_version`: the served and indexed version number.
    pub version: i64,
    /// The entrypoint's file type ([`entrypoint_kind`]), `None` for an
    /// extension the list doesn't classify.
    pub kind: Option<String>,
    /// Upload deadline of a pending first upload; `None` once the first
    /// version completed. Carried so [`artifact_matches_filter`] can express
    /// the `live` filter in pure logic exactly as the SQL does.
    pub expires_at: Option<String>,
    /// SQL-projected `db.collections` JSON object from the stored manifest,
    /// avoiding loading full file lists or seed rows during list queries.
    #[serde(default)]
    pub db_collections: Option<String>,
}

/// Filter predicate for the admin console list (spec 8: "filters that
/// matter... by person, by repo, by agent, by date range"). `org` is always
/// required — every other field is optional and additive (AND semantics).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct ArtifactListFilter {
    pub org: String,
    pub repo_url: Option<String>,
    pub agent: Option<String>,
    /// Inclusive lower bound on `created_at` (RFC 3339, comparable as text).
    pub created_after: Option<String>,
    /// Inclusive upper bound on `created_at`.
    pub created_before: Option<String>,
    /// Free-text search over title and description.
    pub query: Option<String>,
    /// The calling credential's user id, used only to decide whether a private
    /// artifact belongs to the caller.
    pub viewer_user_id: Option<String>,
    /// True when the viewer may see every private artifact in the org (a team
    /// admin, or a server-side read carrying the private scope).
    pub viewer_reads_private: bool,
    /// Inclusive lower bound on `COALESCE(updated_at, created_at)`.
    pub updated_after: Option<String>,
    /// Inclusive upper bound on `COALESCE(updated_at, created_at)`.
    pub updated_before: Option<String>,
    /// Only artifacts owned by this user id.
    pub owner_user_id: Option<String>,
    /// Only artifacts at this stored tier (`private`/`secure`/`public`). The
    /// API name `team` is mapped to `secure` before it reaches the filter.
    pub sharing: Option<String>,
    /// Regulated Mode: a stored `public` row is listed as a team one.
    pub public_counts_as_team: bool,
    /// Case-insensitive substring of the title. A `None` or absent title never
    /// matches.
    pub title_contains: Option<String>,
    /// Only artifacts whose entrypoint is this kind ([`entrypoint_kind`]).
    pub kind: Option<String>,
    /// Restrict to this exact set of permanent artifact ids. An empty list
    /// matches nothing.
    pub ids: Option<Vec<String>>,
    /// When true, revoked artifacts and artifacts whose first upload is still
    /// pending are excluded. Defaults to false (the admin console lists
    /// revoked rows).
    pub live: bool,
    /// The requested order. The cursor is bound to the sort it was issued for.
    pub sort: ListSort,
}

/// The orderings the org artifact list accepts. The cursor is bound to the
/// sort it was issued for; a cursor decoded for another sort is ignored so
/// paging restarts from the beginning.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Default)]
pub enum ListSort {
    /// Oldest first, `(created_at, id)` ascending. The historical default.
    #[default]
    CreatedAsc,
    /// Newest first, `(created_at, id)` descending.
    CreatedDesc,
    /// Newest version first, `(COALESCE(updated_at, created_at), id)`
    /// descending.
    UpdatedDesc,
    /// Title A–Z, `(COALESCE(lower(title), sentinel), id)` ascending, with
    /// untitled rows last.
    TitleAsc,
}

impl ListSort {
    /// Parses the API value (`created_asc`, `created_desc`, `updated_desc`,
    /// `title_asc`). Unknown values return `None` so the route answers 422.
    pub fn parse(value: &str) -> Option<Self> {
        match value {
            "created_asc" => Some(Self::CreatedAsc),
            "created_desc" => Some(Self::CreatedDesc),
            "updated_desc" => Some(Self::UpdatedDesc),
            "title_asc" => Some(Self::TitleAsc),
            _ => None,
        }
    }

    /// The API value, also used as the sort tag inside an encoded cursor.
    pub fn as_str(self) -> &'static str {
        match self {
            Self::CreatedAsc => "created_asc",
            Self::CreatedDesc => "created_desc",
            Self::UpdatedDesc => "updated_desc",
            Self::TitleAsc => "title_asc",
        }
    }

    /// Whether the `(key, id)` total order runs descending. Keeps the keyset
    /// comparison and the `ORDER BY` in agreement about direction.
    fn is_descending(self) -> bool {
        matches!(self, Self::CreatedDesc | Self::UpdatedDesc)
    }
}

/// Sort key for an artifact with no title, chosen so untitled rows sort after
/// every real title. U+10FFFF is the highest Unicode scalar value, so its
/// UTF-8 encoding compares greater than any other string under SQLite's
/// BINARY collation; the SQL `ORDER BY`/keyset use the same literal. A title
/// that itself begins with U+10FFFF ties and falls through to the `id`
/// tiebreaker.
pub const NULL_TITLE_SORT_KEY: &str = "\u{10ffff}";

/// A cursor pagination position. Opaque to callers — see
/// [`encode_list_cursor`]/[`decode_list_cursor`]. `sort` binds the cursor to
/// the ordering it was issued for, `key` is that ordering's first key
/// (`created_at`, `COALESCE(updated_at, created_at)`, or the lowercased
/// title, with the sentinel standing in for a missing title), and `id` is the
/// tiebreaker.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ListCursor {
    pub sort: ListSort,
    pub key: String,
    pub id: String,
}

/// Field separator used inside an encoded cursor. Neither an RFC 3339
/// timestamp, an artifact id nor the title sentinel can contain this byte, so
/// the split in `decode_list_cursor` is unambiguous.
const LIST_CURSOR_SEPARATOR: char = '\u{1f}';

/// Encodes a cursor as base64url (no padding) of `sort<US>key<US>id`, the
/// same encoding family the rest of this module already uses for opaque
/// tokens. Deliberately pure — no `Env`, no I/O — so it and its inverse are
/// unit-testable without a live Worker.
pub fn encode_list_cursor(cursor: &ListCursor) -> String {
    use base64::Engine;
    base64::engine::general_purpose::URL_SAFE_NO_PAD.encode(format!(
        "{}{LIST_CURSOR_SEPARATOR}{}{LIST_CURSOR_SEPARATOR}{}",
        cursor.sort.as_str(),
        cursor.key,
        cursor.id
    ))
}

/// Inverse of [`encode_list_cursor`]. Returns `None` for anything that
/// isn't a validly-encoded cursor (wrong base64, unknown sort, missing
/// separator) rather than panicking — a malformed `cursor` query parameter
/// is caller input.
pub fn decode_list_cursor(raw: &str) -> Option<ListCursor> {
    use base64::Engine;
    let bytes = base64::engine::general_purpose::URL_SAFE_NO_PAD
        .decode(raw)
        .ok()?;
    let text = String::from_utf8(bytes).ok()?;
    let mut parts = text.split(LIST_CURSOR_SEPARATOR);
    let sort = ListSort::parse(parts.next()?)?;
    let key = parts.next()?;
    let id = parts.next()?;
    if parts.next().is_some() || key.is_empty() || id.is_empty() {
        return None;
    }
    Some(ListCursor {
        sort,
        key: key.to_string(),
        id: id.to_string(),
    })
}

/// The list's classification of an artifact by its entrypoint's file type,
/// case-insensitively: `html` (`.html`, `.htm`), `markdown` (`.md`,
/// `.markdown`) or `table` (`.csv`, `.tsv`, `.json`). `None` for any other
/// extension. Pure so the SQL `.kind` filter and the response field are held
/// to one definition.
pub fn entrypoint_kind(entrypoint: &str) -> Option<&'static str> {
    let lower = entrypoint.to_ascii_lowercase();
    if lower.ends_with(".html") || lower.ends_with(".htm") {
        Some("html")
    } else if lower.ends_with(".md") || lower.ends_with(".markdown") {
        Some("markdown")
    } else if lower.ends_with(".csv") || lower.ends_with(".tsv") || lower.ends_with(".json") {
        Some("table")
    } else {
        None
    }
}

/// Pure filter-predicate matching, factored out of SQL `WHERE`-clause
/// construction so filter correctness (spec 8 DoD: "filtering by `repo_url`
/// returns only artifacts from that repo", same for `agent` and date range)
/// is unit-testable without D1. The real D1-backed list query
/// (`D1R2ArtifactStore::list_org_artifacts`) applies the equivalent
/// conditions in SQL for performance (indexed columns, no full scan); this
/// function is the single specification of what "matches" means that both
/// the SQL and the tests are held to.
pub fn artifact_matches_filter(item: &ArtifactListItem, filter: &ArtifactListFilter) -> bool {
    if item.org != filter.org {
        return false;
    }
    // Sharing is part of "matches": a private row belongs only to its owner,
    // and to a viewer with org-wide private reads. Decided with the same
    // `Sharing::from_tier` every other read path uses, so an unrecognised
    // stored tier counts as private rather than leaking.
    if !crate::sharing::can_view_listing(
        crate::sharing::Sharing::from_tier(&item.tier),
        item.owner_user_id.as_deref(),
        filter.viewer_user_id.as_deref(),
        filter.viewer_reads_private,
    ) {
        return false;
    }
    if let Some(repo_url) = &filter.repo_url {
        if item.repo_url.as_deref() != Some(repo_url.as_str()) {
            return false;
        }
    }
    if let Some(agent) = &filter.agent {
        if item.agent.as_deref() != Some(agent.as_str()) {
            return false;
        }
    }
    if let Some(after) = &filter.created_after {
        if item.created_at.as_str() < after.as_str() {
            return false;
        }
    }
    if let Some(before) = &filter.created_before {
        if item.created_at.as_str() > before.as_str() {
            return false;
        }
    }
    if let Some(after) = &filter.updated_after {
        if item.updated_at.as_str() < after.as_str() {
            return false;
        }
    }
    if let Some(before) = &filter.updated_before {
        if item.updated_at.as_str() > before.as_str() {
            return false;
        }
    }
    if let Some(owner) = &filter.owner_user_id {
        if item.owner_user_id.as_deref() != Some(owner.as_str()) {
            return false;
        }
    }
    if let Some(sharing) = &filter.sharing {
        // The stored tier, compared literally: the route has already mapped the
        // API name `team` to `secure`.
        if item.tier != *sharing {
            return false;
        }
    }
    if let Some(needle) = &filter.title_contains {
        // ASCII-only lowercasing, matching SQLite's built-in `lower()` that
        // the SQL filter uses.
        let needle = needle.to_ascii_lowercase();
        let found = item
            .title
            .as_deref()
            .map(|title| title.to_ascii_lowercase().contains(&needle))
            .unwrap_or(false);
        if !found {
            return false;
        }
    }
    if let Some(kind) = &filter.kind {
        if item.kind.as_deref() != Some(kind.as_str()) {
            return false;
        }
    }
    if let Some(ids) = &filter.ids {
        if !ids.iter().any(|id| id == &item.id.0) {
            return false;
        }
    }
    !(filter.live && (item.revoked_at.is_some() || item.expires_at.is_some()))
}

/// Whether an artifact revoked at `revoked_at` should still be served.
/// Trivial, but named and tested on its own so the "revoke stops serving"
/// guarantee has one call site to audit rather than an inline `is_some()`
/// scattered across serving paths.
pub fn artifact_is_revoked(revoked_at: Option<&str>) -> bool {
    revoked_at.is_some()
}

/// The first sort key of `item` for `sort`, matching the SQL `ORDER BY`
/// expression exactly. Titles are lowercased ASCII-only because SQLite's
/// `lower()` is, and an untitled row uses [`NULL_TITLE_SORT_KEY`].
fn list_sort_key(item: &ArtifactListItem, sort: ListSort) -> String {
    match sort {
        ListSort::CreatedAsc | ListSort::CreatedDesc => item.created_at.clone(),
        ListSort::UpdatedDesc => item.updated_at.clone(),
        ListSort::TitleAsc => item
            .title
            .as_deref()
            .map(str::to_ascii_lowercase)
            .unwrap_or_else(|| NULL_TITLE_SORT_KEY.to_string()),
    }
}

/// Total order used for cursor pagination, matching the SQL `ORDER BY` for
/// `sort` including the direction of the `id` tiebreaker.
fn compare_list_items(
    left: &ArtifactListItem,
    right: &ArtifactListItem,
    sort: ListSort,
) -> std::cmp::Ordering {
    let order = list_sort_key(left, sort).cmp(&list_sort_key(right, sort));
    let order = if sort.is_descending() {
        order.reverse()
    } else {
        order
    };
    let id_order = left.id.0.cmp(&right.id.0);
    let id_order = if sort.is_descending() {
        id_order.reverse()
    } else {
        id_order
    };
    order.then(id_order)
}

/// Whether `item` sorts strictly after `cursor` under the cursor's own sort.
/// The keyset comparison mirrors the SQL `WHERE` clause bound to the cursor,
/// including the direction of both the key and the `id` tiebreaker.
fn list_item_after_cursor(item: &ArtifactListItem, cursor: &ListCursor) -> bool {
    use std::cmp::Ordering;
    let order = list_sort_key(item, cursor.sort)
        .as_str()
        .cmp(cursor.key.as_str());
    let order = if cursor.sort.is_descending() {
        order.reverse()
    } else {
        order
    };
    match order {
        Ordering::Greater => true,
        Ordering::Less => false,
        Ordering::Equal => {
            let id_order = item.id.0.as_str().cmp(cursor.id.as_str());
            let id_order = if cursor.sort.is_descending() {
                id_order.reverse()
            } else {
                id_order
            };
            id_order == Ordering::Greater
        }
    }
}

/// The next-page cursor for the last item of a page under `sort`.
pub fn cursor_for_item(item: &ArtifactListItem, sort: ListSort) -> ListCursor {
    ListCursor {
        sort,
        key: list_sort_key(item, sort),
        id: item.id.0.clone(),
    }
}

/// Sorts `items` by `sort` and returns the page starting just after `cursor`
/// (or the first page, if `cursor` is `None` or was issued for another sort),
/// plus the cursor for the next page (`None` once the last page is reached).
/// This is the page-boundary arithmetic the cursor tests exercise directly
/// against synthetic fixtures — no D1 needed to prove pages neither skip nor
/// repeat rows. `D1R2ArtifactStore::list_org_artifacts` performs the
/// equivalent sort and slice in SQL for the live path; this is the
/// specification it's built against.
pub fn paginate_sorted(
    items: &[ArtifactListItem],
    sort: ListSort,
    cursor: Option<&ListCursor>,
    page_size: usize,
) -> (Vec<ArtifactListItem>, Option<ListCursor>) {
    let mut sorted = items.to_vec();
    sorted.sort_by(|left, right| compare_list_items(left, right, sort));
    let start = match cursor {
        // A cursor from another sort is ignored: restart from the beginning.
        Some(cursor) if cursor.sort == sort => sorted
            .iter()
            .position(|item| list_item_after_cursor(item, cursor))
            .unwrap_or(sorted.len()),
        _ => 0,
    };
    let end = sorted.len().min(start.saturating_add(page_size));
    let page = sorted[start..end].to_vec();
    let next_cursor = if end < sorted.len() {
        page.last().map(|item| cursor_for_item(item, sort))
    } else {
        None
    };
    (page, next_cursor)
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum StoreError {
    Unsupported(&'static str),
    InvalidSlug(String),
    MissingArtifact,
    Contention,
    Backend(String),
}

impl fmt::Display for StoreError {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Unsupported(operation) => write!(formatter, "{operation} is not supported"),
            Self::InvalidSlug(message) => formatter.write_str(message),
            Self::MissingArtifact => formatter.write_str("artifact not found"),
            Self::Contention => formatter.write_str("content is busy; retry the operation"),
            Self::Backend(message) => formatter.write_str(message),
        }
    }
}

impl std::error::Error for StoreError {}

#[allow(async_fn_in_trait)]
#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
pub trait ArtifactStore {
    async fn put(&self, artifact: NewArtifact) -> Result<StoredRef, StoreError>;
    async fn get(&self, id: &ArtifactId) -> Result<Option<Artifact>, StoreError>;
    async fn delete(&self, id: &ArtifactId) -> Result<(), StoreError>;
    async fn list(&self, filter: ListFilter) -> Result<Page<ArtifactSummary>, StoreError>;
}

/// ArtifactStore implementation backed by a `SqlDb` and `BlobStore`.
pub struct DbBlobArtifactStore<'a, D: SqlDb, B: BlobStore> {
    pub(crate) database: &'a D,
    pub(crate) bucket: &'a B,
}

impl<'a, D: SqlDb, B: BlobStore> DbBlobArtifactStore<'a, D, B> {
    pub fn new(database: &'a D, bucket: &'a B) -> Self {
        Self { database, bucket }
    }

    pub fn dialect(&self) -> SqlDialect {
        self.database.dialect()
    }

    pub async fn acquire_content_lock(&self, content_hash: &str) -> Result<String, StoreError> {
        let locks = self
            .acquire_content_locks(&[content_hash.to_string()])
            .await?;
        Ok(locks
            .into_iter()
            .next()
            .expect("one requested hash yields one lock")
            .1)
    }

    pub async fn release_content_lock(
        &self,
        content_hash: &str,
        owner: &str,
    ) -> Result<(), StoreError> {
        self.database
            .execute(
                SqlStatement::new("DELETE FROM blob_locks WHERE content_hash = ? AND owner = ?")
                    .bind_str(content_hash)
                    .bind_str(owner),
            )
            .await
            .map_err(|error| StoreError::Backend(error.to_string()))?;
        Ok(())
    }

    /// Acquires every hash in sorted order under one owner token, in chunked
    /// multi-row statements instead of one round trip per hash. A 500-file
    /// manifest therefore costs a handful of statements, not a thousand,
    /// which is what keeps a many-file create inside the caller's time
    /// budget when each database call is slow. Only the unbroken prefix of
    /// the sorted list is ever held while waiting: keys taken beyond the
    /// first blocked key are released and later chunks are not attempted
    /// until a later round, so no acquirer ever holds a later key while
    /// waiting for an earlier one and no acquisition cycle can form. On
    /// contention after the polling budget, or on any backend error, every
    /// requested hash is released for this owner before returning, including
    /// a chunk whose upsert committed but whose reply failed. Each chunk
    /// uses one conditional upsert with RETURNING, so acquiring a normally
    /// uncontested upload lock does not pay a separate ownership round trip.
    pub async fn acquire_content_locks(
        &self,
        content_hashes: &[String],
    ) -> Result<Vec<(String, String)>, StoreError> {
        let mut hashes = content_hashes.to_vec();
        hashes.sort();
        hashes.dedup();
        if hashes.is_empty() {
            return Ok(Vec::new());
        }
        let owner = Uuid::new_v4().simple().to_string();
        let release_all: Vec<(String, String)> = hashes
            .iter()
            .map(|hash| (hash.clone(), owner.clone()))
            .collect();
        let mut held: HashSet<String> = HashSet::new();
        let mut pending: Vec<String> = hashes.clone();
        let mut attempt = 0;
        // The original 100 x 25ms delay was only a sleep budget. On D1,
        // each polling round also pays network/queue latency; cap elapsed
        // contention time between rounds rather than multiplying that latency
        // by 100. An in-flight database call can still exceed the deadline.
        let contention_deadline = Utc::now() + chrono::Duration::milliseconds(2500);
        while !pending.is_empty() {
            attempt += 1;
            for chunk in pending.chunks(LOCK_ACQUIRE_CHUNK) {
                let expires_at = (Utc::now() + chrono::Duration::minutes(15)).to_rfc3339();
                let now = Utc::now().to_rfc3339();
                let mut upsert = SqlStatement::new(format!(
                    "INSERT INTO blob_locks (content_hash, owner, expires_at) VALUES {} ON CONFLICT(content_hash) DO UPDATE SET owner = excluded.owner, expires_at = excluded.expires_at WHERE blob_locks.expires_at <= ? OR blob_locks.owner = excluded.owner RETURNING content_hash, owner",
                    multi_row_placeholders(chunk.len())
                ));
                for hash in chunk {
                    upsert = upsert.bind_str(hash).bind_str(&owner).bind_str(&expires_at);
                }
                let rows = match self
                    .database
                    .query_all::<LockOwnerHashRow>(upsert.bind_str(&now))
                    .await
                {
                    Ok(rows) => rows,
                    Err(error) => {
                        let _ = self.release_content_locks(&release_all).await;
                        return Err(StoreError::Backend(error.to_string()));
                    }
                };
                let mine: HashSet<String> = rows
                    .into_iter()
                    .filter(|row| row.owner == owner)
                    .map(|row| row.content_hash)
                    .collect();
                // Keep only the unbroken run from the start of this chunk.
                // Chunks run in sorted order and the loop breaks at the
                // first partial chunk, so held stays a prefix of the full
                // sorted list. Keys taken beyond the blocked one are
                // released instead of held while waiting for it.
                let prefix = chunk.iter().take_while(|hash| mine.contains(*hash)).count();
                held.extend(chunk[..prefix].iter().cloned());
                let beyond = chunk[prefix..]
                    .iter()
                    .filter(|hash| mine.contains(*hash))
                    .map(|hash| (hash.clone(), owner.clone()))
                    .collect::<Vec<_>>();
                if let Err(error) = self.release_content_locks(&beyond).await {
                    let _ = self.release_content_locks(&release_all).await;
                    return Err(error);
                }
                if prefix < chunk.len() {
                    break;
                }
            }
            pending.retain(|hash| !held.contains(hash));
            if pending.is_empty() {
                break;
            }
            if attempt >= 100 || Utc::now() >= contention_deadline {
                let _ = self.release_content_locks(&release_all).await;
                return Err(StoreError::Contention);
            }
            self.database.sleep_ms(25).await;
        }
        Ok(hashes
            .into_iter()
            .map(|hash| (hash, owner.clone()))
            .collect())
    }

    /// Releases locks in chunked `DELETE ... IN` statements grouped by
    /// owner instead of one round trip per hash. A failed chunk falls back
    /// to per-hash deletes so the first error still surfaces and every
    /// other lock is still released, as the per-hash loop behaved.
    pub async fn release_content_locks(
        &self,
        locks: &[(String, String)],
    ) -> Result<(), StoreError> {
        if locks.is_empty() {
            return Ok(());
        }
        let mut first_error: Option<StoreError> = None;
        for (owner, hashes) in lock_groups_by_owner(locks) {
            for chunk in hashes.chunks(LOCK_RELEASE_CHUNK) {
                let mut delete = SqlStatement::new(format!(
                    "DELETE FROM blob_locks WHERE owner = ? AND content_hash IN ({})",
                    in_placeholders(chunk.len())
                ))
                .bind_str(&owner);
                for hash in chunk {
                    delete = delete.bind_str(hash.as_str());
                }
                if let Err(error) = self.database.execute(delete).await {
                    if first_error.is_none() {
                        first_error = Some(StoreError::Backend(error.to_string()));
                    }
                    for hash in chunk {
                        if let Err(error) = self.release_content_lock(hash, &owner).await {
                            if first_error.is_none() {
                                first_error = Some(error);
                            }
                        }
                    }
                }
            }
        }
        first_error.map_or(Ok(()), Err)
    }

    pub async fn blob_exists(&self, content_hash: &str) -> Result<bool, StoreError> {
        self.bucket
            .head(&format!("blobs/{content_hash}"))
            .await
            .map_err(StoreError::Backend)
    }

    /// Whether `org` may skip uploading `content_hash`: a live, non-revoked
    /// artifact of this org already references it at `declared_size`. Global
    /// object presence alone is not enough — that would be a cross-tenant
    /// existence oracle (RUB-464).
    pub async fn blob_reusable_in_org(
        &self,
        org: &str,
        content_hash: &str,
        declared_size: usize,
    ) -> Result<bool, StoreError> {
        Ok(self
            .blobs_reusable_in_org(org, &[(content_hash.to_string(), declared_size)])
            .await?
            .into_iter()
            .next()
            .unwrap_or(false))
    }

    /// Batch form of [`Self::blob_reusable_in_org`]: one chunked `IN`
    /// query for the whole manifest instead of one query per file, with
    /// the object-presence check still applied per matched hash. Results
    /// follow the input order, duplicates included. The `(hash, size)`
    /// pair must match a blob row exactly, as the single form required.
    pub async fn blobs_reusable_in_org(
        &self,
        org: &str,
        files: &[(String, usize)],
    ) -> Result<Vec<bool>, StoreError> {
        #[derive(Deserialize)]
        struct PresenceRow {
            content_hash: String,
            size_bytes: i64,
        }
        let mut matched: HashSet<(String, usize)> = HashSet::new();
        for chunk in files.chunks(REUSABLE_CHUNK) {
            let mut stmt = SqlStatement::new(format!(
                "SELECT b.content_hash AS content_hash, b.size_bytes AS size_bytes FROM blobs b \
                 WHERE b.content_hash IN ({}) AND ( \
                   EXISTS ( \
                     SELECT 1 FROM version_files vf \
                     JOIN artifact_versions v ON v.id = vf.version_id \
                     JOIN artifacts a ON a.row_id = v.artifact_row_id \
                     WHERE vf.content_hash = b.content_hash AND a.org_id = ? AND a.revoked_at IS NULL \
                   ) OR EXISTS ( \
                     SELECT 1 FROM files f \
                     JOIN artifacts a ON a.row_id = f.artifact_row_id \
                     WHERE f.content_hash = b.content_hash AND a.org_id = ? AND a.revoked_at IS NULL \
                   ) \
                 )",
                in_placeholders(chunk.len())
            ));
            for (hash, _) in chunk {
                stmt = stmt.bind_str(hash);
            }
            let rows = stmt.bind_str(org).bind_str(org);
            let rows = self
                .database
                .query_all::<PresenceRow>(rows)
                .await
                .map_err(|error| StoreError::Backend(error.to_string()))?;
            for row in rows {
                matched.insert((row.content_hash, row.size_bytes.max(0) as usize));
            }
        }
        let mut present: HashMap<String, bool> = HashMap::new();
        for (hash, _) in files {
            if matched.iter().any(|(matched_hash, _)| matched_hash == hash)
                && !present.contains_key(hash)
            {
                present.insert(hash.clone(), self.blob_exists(hash).await?);
            }
        }
        Ok(files
            .iter()
            .map(|(hash, size)| {
                matched.contains(&(hash.clone(), *size))
                    && present.get(hash).copied().unwrap_or(false)
            })
            .collect())
    }

    pub async fn execute_batch(&self, statements: Vec<SqlStatement>) -> Result<(), StoreError> {
        self.database
            .batch(statements)
            .await
            .map_err(|error| StoreError::Backend(error.to_string()))?;
        Ok(())
    }

    /// Admin console list (spec 8). Filters and paginates in SQL against the
    /// indexed `(org_id, created_at, id)` column set added by
    /// `0002_revocation.sql`, plus provenance's `agent`/`repo_url`.
    pub async fn list_org_artifacts(
        &self,
        filter: &ArtifactListFilter,
        cursor: Option<&ListCursor>,
        page_size: usize,
    ) -> Result<(Vec<ArtifactListItem>, Option<ListCursor>), StoreError> {
        let dialect = self.dialect();
        let like_op = pick_sql(dialect, "LIKE", "ILIKE");
        let mut clauses = vec!["o.slug = ?".to_string()];
        let mut stmt = SqlStatement::new("").bind_str(&filter.org);
        if !filter.viewer_reads_private {
            clauses.push("(a.tier IN ('public', 'secure') OR a.user_id = ?)".to_string());
            stmt = stmt.bind_str(filter.viewer_user_id.as_deref().unwrap_or(""));
        }
        if let Some(repo_url) = &filter.repo_url {
            clauses.push("p.repo_url = ?".to_string());
            stmt = stmt.bind_str(repo_url);
        }
        if let Some(agent) = &filter.agent {
            clauses.push("p.agent = ?".to_string());
            stmt = stmt.bind_str(agent);
        }
        if let Some(after) = &filter.created_after {
            clauses.push("a.created_at >= ?".to_string());
            stmt = stmt.bind_str(after);
        }
        if let Some(before) = &filter.created_before {
            clauses.push("a.created_at <= ?".to_string());
            stmt = stmt.bind_str(before);
        }
        if let Some(query) = &filter.query {
            clauses.push(format!(
                "(a.title {like_op} ? ESCAPE '\\' OR a.description {like_op} ? ESCAPE '\\')"
            ));
            let pattern = like_pattern(query);
            stmt = stmt.bind_str(&pattern).bind_str(&pattern);
        }
        if let Some(after) = &filter.updated_after {
            clauses.push("COALESCE(a.updated_at, a.created_at) >= ?".to_string());
            stmt = stmt.bind_str(after);
        }
        if let Some(before) = &filter.updated_before {
            clauses.push("COALESCE(a.updated_at, a.created_at) <= ?".to_string());
            stmt = stmt.bind_str(before);
        }
        if let Some(owner) = &filter.owner_user_id {
            clauses.push("a.user_id = ?".to_string());
            stmt = stmt.bind_str(owner);
        }
        if let Some(sharing) = &filter.sharing {
            clauses.push(
                if filter.public_counts_as_team {
                    "CASE WHEN a.tier = 'public' THEN 'secure' ELSE a.tier END = ?"
                } else {
                    "a.tier = ?"
                }
                .to_string(),
            );
            stmt = stmt.bind_str(sharing);
        }
        if let Some(needle) = &filter.title_contains {
            clauses.push("lower(a.title) LIKE ? ESCAPE '\\'".to_string());
            let pattern = like_pattern(&needle.to_ascii_lowercase());
            stmt = stmt.bind_str(&pattern);
        }
        if let Some(kind) = &filter.kind {
            let patterns = kind_like_patterns(kind);
            if patterns.is_empty() {
                clauses.push("1 = 0".to_string());
            } else {
                let comparisons = patterns
                    .iter()
                    .map(|_| "lower(a.entrypoint) LIKE ? ESCAPE '\\'")
                    .collect::<Vec<_>>()
                    .join(" OR ");
                clauses.push(format!("({comparisons})"));
                for pattern in patterns {
                    stmt = stmt.bind_str(*pattern);
                }
            }
        }
        if let Some(ids) = &filter.ids {
            clauses.push(
                pick_sql(
                    dialect,
                    "a.id IN (SELECT value FROM json_each(?))",
                    "a.id IN (SELECT value FROM jsonb_array_elements_text(?::jsonb) AS t(value))",
                )
                .to_string(),
            );
            stmt = stmt.bind_str(serde_json::Value::from(ids.clone()).to_string());
        }
        if filter.live {
            clauses.push("(a.revoked_at IS NULL AND a.expires_at IS NULL)".to_string());
        }
        if let Some(cursor) = cursor.filter(|cursor| cursor.sort == filter.sort) {
            match filter.sort {
                ListSort::CreatedAsc => {
                    clauses
                        .push("(a.created_at > ? OR (a.created_at = ? AND a.id > ?))".to_string());
                }
                ListSort::CreatedDesc => {
                    clauses
                        .push("(a.created_at < ? OR (a.created_at = ? AND a.id < ?))".to_string());
                }
                ListSort::UpdatedDesc => {
                    clauses.push(
                        "(COALESCE(a.updated_at, a.created_at) < ? OR \
                         (COALESCE(a.updated_at, a.created_at) = ? AND a.id < ?))"
                            .to_string(),
                    );
                }
                ListSort::TitleAsc => {
                    clauses.push(format!(
                        "(COALESCE(lower(a.title), '{NULL_TITLE_SORT_KEY}') > ? OR \
                         (COALESCE(lower(a.title), '{NULL_TITLE_SORT_KEY}') = ? AND a.id > ?))"
                    ));
                }
            }
            stmt = stmt
                .bind_str(&cursor.key)
                .bind_str(&cursor.key)
                .bind_str(&cursor.id);
        }
        let fetch_limit = page_size as i64 + 1;
        let order_by = match filter.sort {
            ListSort::CreatedAsc => "a.created_at ASC, a.id ASC".to_string(),
            ListSort::CreatedDesc => "a.created_at DESC, a.id DESC".to_string(),
            ListSort::UpdatedDesc => {
                "COALESCE(a.updated_at, a.created_at) DESC, a.id DESC".to_string()
            }
            ListSort::TitleAsc => {
                format!("COALESCE(lower(a.title), '{NULL_TITLE_SORT_KEY}') ASC, a.id ASC")
            }
        };
        let model_expr = pick_sql(
            dialect,
            "json_extract(p.payload, '$.model')",
            "p.payload::jsonb ->> 'model'",
        );
        let db_collections_expr = pick_sql(
            dialect,
            "CASE WHEN m.manifest LIKE '%\"db\"%' AND json_valid(m.manifest) THEN json_extract(m.manifest, '$.db.collections') ELSE NULL END",
            "CASE WHEN m.manifest LIKE '%\"db\"%' THEN CASE WHEN pg_input_is_valid(m.manifest, 'jsonb') THEN m.manifest::jsonb #>> '{db,collections}' ELSE NULL END ELSE NULL END",
        );
        let size_expr = pick_sql(
            dialect,
            "COALESCE(SUM(f.size_bytes), 0)",
            "COALESCE(SUM(f.size_bytes)::BIGINT, 0)",
        );
        let outer_order_by = order_by.replace("a.", "page.");
        // Keep the query a plain `SELECT` (so `artfct-server` skips a serializable
        // transaction) and fence the manifest projection outside the `LIMIT ?`
        // subquery so Postgres never detoasts/casts manifests beyond the page
        // size and `pg_input_is_valid` prevents NUL/malformed JSON from 500ing
        // the entire workspace list.
        let query = format!(
            "SELECT page.id, page.org, page.content_hash, page.created_at, page.revoked_at, \
             page.agent, page.repo_url, page.commit_sha, page.model, \
             page.title, page.description, \
             page.tier, page.user_id, page.edit_access, page.entrypoint, page.expires_at, \
             (SELECT {db_collections_expr} FROM artifacts m WHERE m.row_id = page.row_id) AS db_collections, \
             page.current_version, page.updated_at, page.size_bytes \
             FROM (\
                 SELECT a.row_id, a.id, o.slug AS org, a.content_hash, a.created_at, a.revoked_at, \
                 p.agent, p.repo_url, p.commit_sha, {model_expr} AS model, \
                 a.title, a.description, \
                 a.tier, a.user_id, a.edit_access, a.entrypoint, a.expires_at, \
                 a.current_version, COALESCE(a.updated_at, a.created_at) AS updated_at, \
                 (SELECT {size_expr} FROM files f WHERE f.artifact_row_id = a.row_id) AS size_bytes \
                 FROM artifacts a \
                 JOIN orgs o ON o.id = a.org_id \
                 LEFT JOIN provenance p ON p.artifact_row_id = a.row_id \
                 WHERE {} \
                 ORDER BY {} \
                 LIMIT ?\
             ) page \
             ORDER BY {}",
            clauses.join(" AND "),
            order_by,
            outer_order_by,
        );
        stmt.sql = query.into();
        stmt = stmt.bind_i64(fetch_limit);
        let mut items = self
            .database
            .query_all::<D1ListRow>(stmt)
            .await
            .map_err(|error| StoreError::Backend(error.to_string()))?
            .into_iter()
            .map(ArtifactListItem::from)
            .collect::<Vec<_>>();
        let next_cursor = if items.len() > page_size {
            items.truncate(page_size);
            items.last().map(|item| cursor_for_item(item, filter.sort))
        } else {
            None
        };
        Ok((items, next_cursor))
    }

    pub async fn revoke_artifact(
        &self,
        org: &str,
        id: &ArtifactId,
    ) -> Result<Option<ArtifactListItem>, StoreError> {
        let now = Utc::now().to_rfc3339();
        self.database
            .execute(
                SqlStatement::new(
                    "UPDATE artifacts SET revoked_at = COALESCE(revoked_at, ?) \
                     WHERE id = ? AND org_id = (SELECT id FROM orgs WHERE slug = ? LIMIT 1)",
                )
                .bind_str(&now)
                .bind_str(&id.0)
                .bind_str(org),
            )
            .await
            .map_err(|error| StoreError::Backend(error.to_string()))?;
        let model_expr = pick_sql(
            self.dialect(),
            "json_extract(p.payload, '$.model')",
            "p.payload::jsonb ->> 'model'",
        );
        let size_expr = pick_sql(
            self.dialect(),
            "COALESCE(SUM(f.size_bytes), 0)",
            "COALESCE(SUM(f.size_bytes)::BIGINT, 0)",
        );
        let row = self
            .database
            .query_first::<D1ListRow>(
                SqlStatement::new(format!(
                    "SELECT a.id, o.slug AS org, a.content_hash, a.created_at, a.revoked_at, \
                     p.agent, p.repo_url, p.commit_sha, {model_expr} AS model, \
                     a.tier, a.user_id, a.edit_access, \
                     a.entrypoint, a.expires_at, a.current_version, \
                     COALESCE(a.updated_at, a.created_at) AS updated_at, \
                     (SELECT {size_expr} FROM files f WHERE f.artifact_row_id = a.row_id) AS size_bytes \
                     FROM artifacts a \
                     JOIN orgs o ON o.id = a.org_id \
                     LEFT JOIN provenance p ON p.artifact_row_id = a.row_id \
                     WHERE a.id = ? AND o.slug = ? ORDER BY a.row_id LIMIT 1"
                ))
                .bind_str(&id.0)
                .bind_str(org),
            )
            .await
            .map_err(|error| StoreError::Backend(error.to_string()))?;
        Ok(row.map(ArtifactListItem::from))
    }
}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
impl<'a, D: SqlDb, B: BlobStore> ArtifactStore for DbBlobArtifactStore<'a, D, B> {
    async fn put(&self, artifact: NewArtifact) -> Result<StoredRef, StoreError> {
        validate_slug(&artifact.org).map_err(StoreError::InvalidSlug)?;
        let hash = content_hash(&artifact.content);
        let id = ArtifactId(public_id(&artifact.org, &hash));
        let row_id = Uuid::new_v4().simple().to_string();
        let size_bytes = artifact.content.len();
        let now = Utc::now().to_rfc3339();
        let agent = artifact.provenance.get("agent").and_then(Value::as_str);
        let repo_url = artifact.provenance.get("repo_url").and_then(Value::as_str);
        let commit_sha = artifact
            .provenance
            .get("commit_sha")
            .and_then(Value::as_str);
        let manifest = serde_json::json!({
            "entrypoint": artifact.entrypoint.clone(),
            "files": [{
                "path": artifact.entrypoint.clone(),
                "content_type": artifact.content_type.clone(),
                "size_bytes": size_bytes,
                "sha256": hash,
            }],
            "external_origins": [],
        });
        let insert_org = pick_sql(
            self.dialect(),
            "INSERT OR IGNORE INTO orgs (id, slug, created_at) VALUES (?, ?, ?)",
            "INSERT INTO orgs (id, slug, created_at) VALUES (?, ?, ?) ON CONFLICT DO NOTHING",
        );
        let insert_blob = pick_sql(
            self.dialect(),
            "INSERT OR IGNORE INTO blobs (content_hash, size_bytes, content_type, ref_count, created_at) VALUES (?, ?, ?, 0, ?)",
            "INSERT INTO blobs (content_hash, size_bytes, content_type, ref_count, created_at) VALUES (?, ?, ?, 0, ?) ON CONFLICT DO NOTHING",
        );
        let lock_owner = self.acquire_content_lock(&hash).await?;
        let operation: Result<(), StoreError> = async {
            self.bucket
                .put(
                    &format!("blobs/{hash}"),
                    artifact.content,
                    Some(&artifact.content_type),
                )
                .await
                .map_err(StoreError::Backend)?;
            self.database
                .batch(vec![
                    SqlStatement::new(insert_org)
                        .bind_str(&artifact.org)
                        .bind_str(&artifact.org)
                        .bind_str(&now),
                    SqlStatement::new(insert_blob)
                        .bind_str(&hash)
                        .bind_i64(size_bytes as i64)
                        .bind_str(&artifact.content_type)
                        .bind_str(&now),
                    SqlStatement::new(
                        "UPDATE blobs SET ref_count = ref_count + 1 WHERE content_hash = ?",
                    )
                    .bind_str(&hash),
                    SqlStatement::new(
                        "INSERT INTO artifacts (row_id, id, org_id, content_hash, entrypoint, created_at, manifest) VALUES (?, ?, ?, ?, ?, ?, ?)",
                    )
                    .bind_str(&row_id)
                    .bind_str(&id.0)
                    .bind_str(&artifact.org)
                    .bind_str(&hash)
                    .bind_str(&artifact.entrypoint)
                    .bind_str(&now)
                    .bind_str(manifest.to_string()),
                    SqlStatement::new(
                        "INSERT INTO provenance (artifact_row_id, agent, repo_url, commit_sha, payload) VALUES (?, ?, ?, ?, ?)",
                    )
                    .bind_str(&row_id)
                    .bind_opt_str(agent)
                    .bind_opt_str(repo_url)
                    .bind_opt_str(commit_sha)
                    .bind_str(artifact.provenance.to_string()),
                    SqlStatement::new(
                        "INSERT INTO files (artifact_row_id, path, content_hash, content_type, size_bytes) VALUES (?, ?, ?, ?, ?)",
                    )
                    .bind_str(&row_id)
                    .bind_str(&artifact.entrypoint)
                    .bind_str(&hash)
                    .bind_str(&artifact.content_type)
                    .bind_i64(size_bytes as i64),
                ])
                .await
                .map_err(|error| StoreError::Backend(error.to_string()))?;
            Ok(())
        }
        .await;
        let release_result = self.release_content_lock(&hash, &lock_owner).await;
        operation?;
        release_result?;
        Ok(StoredRef {
            id,
            content_hash: hash,
        })
    }

    async fn get(&self, id: &ArtifactId) -> Result<Option<Artifact>, StoreError> {
        let row = self
            .database
            .query_first::<D1ArtifactRow>(
                SqlStatement::new(
                    "SELECT a.org_id AS org, a.content_hash, f.content_hash AS file_hash, a.entrypoint, f.content_type, p.payload FROM artifacts a JOIN files f ON f.artifact_row_id = a.row_id AND f.path = a.entrypoint JOIN provenance p ON p.artifact_row_id = a.row_id WHERE a.id = ? ORDER BY a.row_id LIMIT 1",
                )
                .bind_str(&id.0),
            )
            .await
            .map_err(|error| StoreError::Backend(error.to_string()))?;
        let Some(row) = row else { return Ok(None) };
        let object = self
            .bucket
            .get(&format!("blobs/{}", row.file_hash))
            .await
            .map_err(StoreError::Backend)?;
        let Some(object) = object else {
            return Ok(None);
        };
        Ok(Some(Artifact {
            row_id: 0,
            id: id.clone(),
            org: row.org,
            content_hash: row.content_hash,
            content: object.bytes,
            content_type: row.content_type,
            entrypoint: row.entrypoint,
            provenance: serde_json::from_str(&row.payload)
                .map_err(|error| StoreError::Backend(error.to_string()))?,
        }))
    }

    async fn delete(&self, id: &ArtifactId) -> Result<(), StoreError> {
        let row = self
            .database
            .query_first::<D1DeleteRow>(
                SqlStatement::new(
                    "SELECT row_id, manifest FROM artifacts WHERE id = ? ORDER BY row_id LIMIT 1",
                )
                .bind_str(&id.0),
            )
            .await
            .map_err(|error| StoreError::Backend(error.to_string()))?;
        let Some(row) = row else {
            return Err(StoreError::MissingArtifact);
        };
        let manifest: serde_json::Value = serde_json::from_str(&row.manifest)
            .map_err(|error| StoreError::Backend(error.to_string()))?;
        let hashes = manifest
            .get("files")
            .and_then(Value::as_array)
            .map(|files| {
                files
                    .iter()
                    .filter_map(|file| file.get("sha256").and_then(Value::as_str))
                    .map(str::to_string)
                    .collect::<Vec<_>>()
            })
            .unwrap_or_default();
        let dec_sql = pick_sql(
            self.dialect(),
            "UPDATE blobs SET ref_count = MAX(ref_count - 1, 0) WHERE content_hash = ?",
            "UPDATE blobs SET ref_count = GREATEST(ref_count - 1, 0) WHERE content_hash = ?",
        );
        let locks = self.acquire_content_locks(&hashes).await?;
        let operation: Result<(), StoreError> = async {
            self.database
                .execute(
                    SqlStatement::new("DELETE FROM artifacts WHERE row_id = ?")
                        .bind_str(&row.row_id),
                )
                .await
                .map_err(|error| StoreError::Backend(error.to_string()))?;
            let files = manifest
                .get("files")
                .and_then(Value::as_array)
                .cloned()
                .unwrap_or_default();
            for file in files {
                let Some(hash) = file.get("sha256").and_then(Value::as_str) else {
                    continue;
                };
                self.database
                    .execute(SqlStatement::new(dec_sql).bind_str(hash))
                    .await
                    .map_err(|error| StoreError::Backend(error.to_string()))?;
                let refs = self
                    .database
                    .query_first::<D1CountRow>(
                        SqlStatement::new(
                            "SELECT ref_count AS count FROM blobs WHERE content_hash = ?",
                        )
                        .bind_str(hash),
                    )
                    .await
                    .map_err(|error| StoreError::Backend(error.to_string()))?
                    .map(|value| value.count)
                    .unwrap_or(0);
                if refs == 0 {
                    self.database
                        .execute(
                            SqlStatement::new("DELETE FROM blobs WHERE content_hash = ?")
                                .bind_str(hash),
                        )
                        .await
                        .map_err(|error| StoreError::Backend(error.to_string()))?;
                    self.bucket
                        .delete(&format!("blobs/{hash}"))
                        .await
                        .map_err(StoreError::Backend)?;
                }
            }
            Ok(())
        }
        .await;
        let release_result = self.release_content_locks(&locks).await;
        operation?;
        release_result?;
        Ok(())
    }

    async fn list(&self, filter: ListFilter) -> Result<Page<ArtifactSummary>, StoreError> {
        let mut stmt = SqlStatement::new(
            "SELECT a.id, o.slug AS org, a.content_hash FROM artifacts a JOIN orgs o ON o.id = a.org_id",
        );
        if let Some(org) = filter.org {
            stmt.sql = "SELECT a.id, o.slug AS org, a.content_hash FROM artifacts a JOIN orgs o ON o.id = a.org_id WHERE o.slug = ?".into();
            stmt = stmt.bind_str(org);
        }
        let rows = self
            .database
            .query_all::<D1SummaryRow>(stmt)
            .await
            .map_err(|error| StoreError::Backend(error.to_string()))?;
        Ok(Page {
            items: rows
                .into_iter()
                .map(|row| ArtifactSummary {
                    id: ArtifactId(row.id),
                    org: row.org,
                    content_hash: row.content_hash,
                })
                .collect(),
        })
    }
}

#[derive(Debug, Deserialize)]
struct D1ArtifactRow {
    org: String,
    content_hash: String,
    file_hash: String,
    entrypoint: String,
    content_type: String,
    payload: String,
}
#[derive(Debug, Deserialize)]
struct D1DeleteRow {
    row_id: String,
    manifest: String,
}
#[derive(Debug, Deserialize)]
struct D1CountRow {
    count: i64,
}
#[derive(Debug, Deserialize)]
struct LockOwnerHashRow {
    content_hash: String,
    owner: String,
}

/// Hashes per multi-row lock statement. 25 hashes bind 76 parameters on
/// the insert, inside the parameter limits of both engines (D1 binds far
/// fewer parameters per statement than SQLite or Postgres).
const LOCK_ACQUIRE_CHUNK: usize = 25;

/// Hashes per batched lock release (`owner = ?` plus the `IN` list).
const LOCK_RELEASE_CHUNK: usize = 50;

/// Hashes per batched reuse query (the `IN` list plus two org binds).
const REUSABLE_CHUNK: usize = 30;

/// Groups lock pairs by owner for batched release statements.
fn lock_groups_by_owner(locks: &[(String, String)]) -> Vec<(String, Vec<String>)> {
    let mut by_owner: BTreeMap<String, Vec<String>> = BTreeMap::new();
    for (hash, owner) in locks {
        by_owner
            .entry(owner.clone())
            .or_default()
            .push(hash.clone());
    }
    by_owner.into_iter().collect()
}

/// The chunked `DELETE` statements that release `locks`, for callers that
/// fold the release into a batch they are already running (the upload
/// path stores the file and frees its locks in one transaction).
pub(crate) fn release_lock_statements(locks: &[(String, String)]) -> Vec<SqlStatement> {
    let mut statements = Vec::new();
    for (owner, hashes) in lock_groups_by_owner(locks) {
        for chunk in hashes.chunks(LOCK_RELEASE_CHUNK) {
            let mut delete = SqlStatement::new(format!(
                "DELETE FROM blob_locks WHERE owner = ? AND content_hash IN ({})",
                in_placeholders(chunk.len())
            ))
            .bind_str(&owner);
            for hash in chunk {
                delete = delete.bind_str(hash.as_str());
            }
            statements.push(delete);
        }
    }
    statements
}

fn in_placeholders(count: usize) -> String {
    vec!["?"; count].join(",")
}

fn multi_row_placeholders(rows: usize) -> String {
    vec!["(?, ?, ?)"; rows].join(", ")
}
#[derive(Debug, Deserialize)]
struct D1SummaryRow {
    id: String,
    org: String,
    content_hash: String,
}
#[derive(Debug, Deserialize)]
struct D1ListRow {
    id: String,
    org: String,
    content_hash: String,
    created_at: String,
    revoked_at: Option<String>,
    agent: Option<String>,
    repo_url: Option<String>,
    commit_sha: Option<String>,
    #[serde(default)]
    model: Option<String>,
    #[serde(default)]
    title: Option<String>,
    #[serde(default)]
    description: Option<String>,
    size_bytes: i64,
    #[serde(default)]
    tier: String,
    #[serde(default)]
    user_id: Option<String>,
    #[serde(default)]
    edit_access: String,
    #[serde(default)]
    entrypoint: String,
    #[serde(default)]
    expires_at: Option<String>,
    #[serde(default)]
    db_collections: Option<String>,
    #[serde(default = "default_current_version")]
    current_version: i64,
    #[serde(default)]
    updated_at: String,
}

/// A row written before versioning has no `current_version`; the migration
/// backfills 1, and this keeps deserialization tolerant of a NULL column.
fn default_current_version() -> i64 {
    1
}

impl From<D1ListRow> for ArtifactListItem {
    fn from(row: D1ListRow) -> Self {
        ArtifactListItem {
            id: ArtifactId(row.id),
            org: row.org,
            content_hash: row.content_hash,
            size_bytes: row.size_bytes.max(0) as u64,
            agent: row.agent,
            repo_url: row.repo_url,
            commit_sha: row.commit_sha,
            model: row.model,
            title: row.title,
            description: row.description,
            created_at: row.created_at,
            revoked_at: row.revoked_at,
            tier: row.tier,
            owner_user_id: row.user_id,
            edit_access: row.edit_access,
            updated_at: row.updated_at,
            version: row.current_version.max(1),
            kind: entrypoint_kind(&row.entrypoint).map(str::to_string),
            expires_at: row.expires_at,
            db_collections: row.db_collections,
        }
    }
}

/// The `LIKE` patterns (against `lower(a.entrypoint)`) that select a kind's
/// extensions, mirroring [`entrypoint_kind`]. The API validates `kind`, so an
/// unknown value is only reachable from a directly-constructed filter and
/// matches nothing.
fn kind_like_patterns(kind: &str) -> &'static [&'static str] {
    match kind {
        "html" => &["%.html", "%.htm"],
        "markdown" => &["%.md", "%.markdown"],
        "table" => &["%.csv", "%.tsv", "%.json"],
        _ => &[],
    }
}

/// A `LIKE` pattern matching `query` anywhere, with the wildcard characters
/// in the query itself escaped (`\\` is the ESCAPE character).
pub fn like_pattern(query: &str) -> String {
    let escaped = query
        .replace('\\', "\\\\")
        .replace('%', "\\%")
        .replace('_', "\\_");
    format!("%{escaped}%")
}

/// A pure-logic test double for store behavior that does not exercise D1 or R2.
///
/// Production persistence guarantees, including leases, SQL refcounts, and
/// object lifecycle behavior, are covered separately by the ignored local
/// Wrangler integration suite in `backend/tests/storage_integration.rs`.
#[derive(Default)]
pub struct MemoryArtifactStore {
    artifacts: Mutex<HashMap<u64, Artifact>>,
    next_row_id: AtomicU64,
    /// Row ids revoked via [`MemoryArtifactStore::revoke`]. Kept separate
    /// from `Artifact` itself (rather than adding a `revoked_at` field to
    /// that struct) so this in-memory soft-delete proof doesn't ripple into
    /// the `D1R2ArtifactStore` `Artifact` shape, which
    /// spec 8 doesn't otherwise touch.
    revoked: Mutex<HashSet<u64>>,
    /// Row ids currently under legal hold (spec 11). Same "kept separate"
    /// rationale as `revoked`.
    legal_hold: Mutex<HashSet<u64>>,
    /// Reference count per content hash, incremented on every `put()` that
    /// resolves to that hash (including a dedup hit) and decremented on
    /// `hard_delete`. Models the dedup accounting spec 11 requires: "a
    /// shared blob survives deletion of one referencing artifact and is
    /// removed on deletion of the last."
    blob_refs: Mutex<HashMap<String, u64>>,
}

impl MemoryArtifactStore {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn export(&self, org: &str) -> Result<Vec<(String, Vec<u8>)>, StoreError> {
        let artifacts = self.artifacts.lock().expect("artifact store lock poisoned");
        let mut seen = HashSet::new();
        Ok(artifacts
            .values()
            .filter(|artifact| artifact.org == org)
            .filter(|artifact| seen.insert(artifact.content_hash.clone()))
            .map(|artifact| (artifact.content_hash.clone(), artifact.content.clone()))
            .collect())
    }

    /// Soft delete (spec 8): marks the artifact revoked without removing
    /// its row or content. Idempotent — revoking twice is not an error.
    pub fn revoke(&self, id: &ArtifactId) -> Result<(), StoreError> {
        let artifacts = self.artifacts.lock().expect("artifact store lock poisoned");
        let row_id = artifacts
            .values()
            .filter(|artifact| &artifact.id == id)
            .min_by_key(|artifact| artifact.row_id)
            .map(|artifact| artifact.row_id)
            .ok_or(StoreError::MissingArtifact)?;
        self.revoked
            .lock()
            .expect("revoked-set lock poisoned")
            .insert(row_id);
        Ok(())
    }

    /// Places a legal hold on an artifact (spec 11: "overrides everything,
    /// including a user-initiated delete"). Idempotent.
    pub fn place_legal_hold(&self, id: &ArtifactId) -> Result<(), StoreError> {
        let row_id = self.row_id_of(id)?;
        self.legal_hold
            .lock()
            .expect("legal-hold lock poisoned")
            .insert(row_id);
        Ok(())
    }

    /// Releases a legal hold. Idempotent; not an error if none was held.
    pub fn release_legal_hold(&self, id: &ArtifactId) -> Result<(), StoreError> {
        let row_id = self.row_id_of(id)?;
        self.legal_hold
            .lock()
            .expect("legal-hold lock poisoned")
            .remove(&row_id);
        Ok(())
    }

    pub fn is_under_legal_hold(&self, id: &ArtifactId) -> bool {
        let Ok(row_id) = self.row_id_of(id) else {
            return false;
        };
        self.legal_hold
            .lock()
            .expect("legal-hold lock poisoned")
            .contains(&row_id)
    }

    fn row_id_of(&self, id: &ArtifactId) -> Result<u64, StoreError> {
        self.artifacts
            .lock()
            .expect("artifact store lock poisoned")
            .values()
            .filter(|artifact| &artifact.id == id)
            .min_by_key(|artifact| artifact.row_id)
            .map(|artifact| artifact.row_id)
            .ok_or(StoreError::MissingArtifact)
    }

    /// Current reference count for a content hash — 0 once the last
    /// referencing artifact has been hard-deleted, at which point the blob
    /// itself is considered removed (spec 11: "the blob is removed only at
    /// refcount zero").
    pub fn blob_ref_count(&self, content_hash: &str) -> u64 {
        *self
            .blob_refs
            .lock()
            .expect("blob-refs lock poisoned")
            .get(content_hash)
            .unwrap_or(&0)
    }

    pub fn blob_exists(&self, content_hash: &str) -> bool {
        self.blob_ref_count(content_hash) > 0
    }

    /// Hard-deletes an artifact row and decrements its blob's refcount,
    /// removing the blob only once the refcount reaches zero. Refuses —
    /// without deleting anything — when the artifact is under legal hold
    /// (spec 11 DoD: "An artifact under legal hold cannot be hard-deleted
    /// by any path; the attempt is refused").
    pub fn hard_delete(&self, id: &ArtifactId) -> Result<(), GovernanceError> {
        if self.is_under_legal_hold(id) {
            return Err(GovernanceError::LegalHold {
                artifact_id: id.0.clone(),
            });
        }
        let mut artifacts = self.artifacts.lock().expect("artifact store lock poisoned");
        let row = artifacts
            .values()
            .find(|artifact| &artifact.id == id)
            .cloned()
            .ok_or(GovernanceError::NotFound)?;
        artifacts.remove(&row.row_id);
        drop(artifacts);
        let mut refs = self.blob_refs.lock().expect("blob-refs lock poisoned");
        if let Some(count) = refs.get_mut(&row.content_hash) {
            *count = count.saturating_sub(1);
            if *count == 0 {
                refs.remove(&row.content_hash);
            }
        }
        Ok(())
    }

    /// Whether the artifact both exists and has not been revoked — the
    /// in-memory equivalent of the `revoked_at IS NULL` gate
    /// `resolve_permanent_artifact` applies on the live serving path.
    pub fn is_servable(&self, id: &ArtifactId) -> bool {
        let artifacts = self.artifacts.lock().expect("artifact store lock poisoned");
        let Some(row_id) = artifacts
            .values()
            .filter(|artifact| &artifact.id == id)
            .min_by_key(|artifact| artifact.row_id)
            .map(|artifact| artifact.row_id)
        else {
            return false;
        };
        !self
            .revoked
            .lock()
            .expect("revoked-set lock poisoned")
            .contains(&row_id)
    }
}

#[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
#[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
impl ArtifactStore for MemoryArtifactStore {
    async fn put(&self, artifact: NewArtifact) -> Result<StoredRef, StoreError> {
        validate_slug(&artifact.org).map_err(StoreError::InvalidSlug)?;
        let hash = content_hash(&artifact.content);
        let id = ArtifactId(public_id(&artifact.org, &hash));
        let row_id = self.next_row_id.fetch_add(1, Ordering::Relaxed);
        let stored = Artifact {
            row_id,
            id: id.clone(),
            org: artifact.org,
            content_hash: hash.clone(),
            content: artifact.content,
            content_type: artifact.content_type,
            entrypoint: artifact.entrypoint,
            provenance: artifact.provenance,
        };
        self.artifacts
            .lock()
            .expect("artifact store lock poisoned")
            .insert(row_id, stored);
        *self
            .blob_refs
            .lock()
            .expect("blob-refs lock poisoned")
            .entry(hash.clone())
            .or_insert(0) += 1;
        Ok(StoredRef {
            id,
            content_hash: hash,
        })
    }

    async fn get(&self, id: &ArtifactId) -> Result<Option<Artifact>, StoreError> {
        Ok(self
            .artifacts
            .lock()
            .expect("artifact store lock poisoned")
            .values()
            .filter(|artifact| &artifact.id == id)
            .min_by_key(|artifact| artifact.row_id)
            .cloned())
    }

    async fn delete(&self, id: &ArtifactId) -> Result<(), StoreError> {
        let mut artifacts = self.artifacts.lock().expect("artifact store lock poisoned");
        let row_id = artifacts
            .values()
            .filter(|artifact| &artifact.id == id)
            .min_by_key(|artifact| artifact.row_id)
            .map(|artifact| artifact.row_id)
            .ok_or(StoreError::MissingArtifact)?;
        artifacts.remove(&row_id);
        Ok(())
    }

    async fn list(&self, filter: ListFilter) -> Result<Page<ArtifactSummary>, StoreError> {
        let artifacts = self.artifacts.lock().expect("artifact store lock poisoned");
        Ok(Page {
            items: artifacts
                .values()
                .filter(|artifact| filter.org.as_ref().is_none_or(|org| org == &artifact.org))
                .map(|artifact| ArtifactSummary {
                    id: artifact.id.clone(),
                    org: artifact.org.clone(),
                    content_hash: artifact.content_hash.clone(),
                })
                .collect(),
        })
    }
}

pub fn validate_slug(slug: &str) -> Result<(), String> {
    if slug.is_empty() || slug.len() > MAX_TENANT_SLUG_LENGTH {
        return Err(format!(
            "tenant slug must be between 1 and {MAX_TENANT_SLUG_LENGTH} characters"
        ));
    }
    if slug.contains("--") {
        return Err("tenant slug cannot contain '--'".to_string());
    }
    if !slug.is_ascii() {
        return Err("tenant slug must contain only ASCII characters".to_string());
    }
    if slug.starts_with('-') || slug.ends_with('-') {
        return Err("tenant slug cannot start or end with '-'".to_string());
    }
    if !slug
        .bytes()
        .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit() || byte == b'-')
    {
        return Err("tenant slug must contain only lowercase letters, digits, and '-'".to_string());
    }
    Ok(())
}

pub fn hostname_label(slug: &str, id: &ArtifactId) -> Result<String, String> {
    validate_slug(slug)?;
    let label = format!("{slug}--{}", id.0);
    if label.len() > 63 {
        return Err("artifact hostname label exceeds 63 characters".to_string());
    }
    Ok(label)
}

pub fn content_hash(content: &[u8]) -> String {
    sha256(content)
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
}

/// HMAC-SHA256 (RFC 2104), built on the local `sha256` implementation so
/// access-token signing needs no additional crate.
pub fn hmac_sha256(key: &[u8], message: &[u8]) -> [u8; 32] {
    const BLOCK_SIZE: usize = 64;
    let mut block_key = [0u8; BLOCK_SIZE];
    if key.len() > BLOCK_SIZE {
        block_key[..32].copy_from_slice(&sha256(key));
    } else {
        block_key[..key.len()].copy_from_slice(key);
    }

    let mut inner_pad = [0x36u8; BLOCK_SIZE];
    let mut outer_pad = [0x5cu8; BLOCK_SIZE];
    for index in 0..BLOCK_SIZE {
        inner_pad[index] ^= block_key[index];
        outer_pad[index] ^= block_key[index];
    }

    let mut inner_message = inner_pad.to_vec();
    inner_message.extend_from_slice(message);
    let inner_digest = sha256(&inner_message);

    let mut outer_message = outer_pad.to_vec();
    outer_message.extend_from_slice(&inner_digest);
    sha256(&outer_message)
}

/// The public artifact id: the first `PUBLIC_ID_LENGTH` hex characters of
/// `sha256("{org}:{content_hash}")`. Scoping the id to the org keeps two orgs
/// that publish byte-identical bundles from sharing one `/p/{id}`, while the
/// same org re-publishing the same bundle still gets the same id. Blobs stay
/// keyed by content hash, so storage dedupe is unchanged. Ids minted before
/// this change (bare content-hash prefixes) keep resolving because lookups go
/// by stored id.
pub fn public_id(org: &str, hash: &str) -> String {
    content_hash(format!("{org}:{hash}").as_bytes())
        .chars()
        .take(PUBLIC_ID_LENGTH)
        .collect()
}

/// Mints a new stable artifact id: [`STABLE_ID_LENGTH`] characters of
/// lowercase base36, giving about 67 bits of entropy. Rejection sampling
/// keeps every character uniform instead of folding a biased modulo, and the
/// id is random rather than derived from content so that publishing a new
/// version of an artifact keeps its id.
pub fn mint_stable_id() -> String {
    // Largest multiple of 36 that fits a byte (36 * 7 = 252): values in
    // 252..=255 are rejected so every accepted byte maps uniformly.
    const BYTE_LIMIT: u16 = 36 * (256 / 36);
    let mut id = String::with_capacity(STABLE_ID_LENGTH);
    let mut buffer = [0u8; 16];
    while id.len() < STABLE_ID_LENGTH {
        getrandom(&mut buffer).expect("getrandom failed");
        for byte in buffer {
            if id.len() == STABLE_ID_LENGTH {
                break;
            }
            let value = u16::from(byte);
            if value < BYTE_LIMIT {
                id.push(STABLE_ID_ALPHABET[(value % 36) as usize] as char);
            }
        }
    }
    id
}

/// Whether `id` is a stable artifact id: exactly [`STABLE_ID_LENGTH`]
/// lowercase base36 characters.
pub fn is_stable_id(id: &str) -> bool {
    id.len() == STABLE_ID_LENGTH
        && id
            .bytes()
            .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit())
}

/// Whether `id` is a pre-versioning permanent artifact id: exactly
/// [`PUBLIC_ID_LENGTH`] lowercase hex characters.
pub fn is_legacy_public_id(id: &str) -> bool {
    id.len() == PUBLIC_ID_LENGTH
        && id
            .bytes()
            .all(|byte| byte.is_ascii_hexdigit() && !byte.is_ascii_uppercase())
}

/// Whether `id` names a permanent artifact, whichever id shape it was minted
/// with. Ephemeral (KV) ids are deliberately excluded.
pub fn is_permanent_id(id: &str) -> bool {
    is_stable_id(id) || is_legacy_public_id(id)
}

// `as_chunks` (clippy's suggested replacement) landed after this crate's
// pinned toolchain; keeping `chunks_exact` here so this still builds on
// older stable Rust rather than picking up a newer MSRV for a hash
// computation with no behavior to gain from the rewrite.
#[allow(unknown_lints, clippy::chunks_exact_to_as_chunks)]
fn sha256(input: &[u8]) -> [u8; 32] {
    let mut state: [u32; 8] = [
        0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab,
        0x5be0cd19,
    ];
    let mut message = input.to_vec();
    let bit_length = (message.len() as u64) * 8;
    message.push(0x80);
    while message.len() % 64 != 56 {
        message.push(0);
    }
    message.extend_from_slice(&bit_length.to_be_bytes());

    const K: [u32; 64] = [
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4,
        0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe,
        0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f,
        0x4a7484aa, 0x5cb0a9dc, 0x76f988da, 0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7,
        0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc,
        0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b,
        0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070, 0x19a4c116,
        0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
        0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7,
        0xc67178f2,
    ];

    for chunk in message.chunks_exact(64) {
        let mut words = [0u32; 64];
        for (index, bytes) in chunk.chunks_exact(4).take(16).enumerate() {
            words[index] = u32::from_be_bytes(bytes.try_into().expect("word is four bytes"));
        }
        for index in 16..64 {
            let s0 = words[index - 15].rotate_right(7)
                ^ words[index - 15].rotate_right(18)
                ^ (words[index - 15] >> 3);
            let s1 = words[index - 2].rotate_right(17)
                ^ words[index - 2].rotate_right(19)
                ^ (words[index - 2] >> 10);
            words[index] = words[index - 16]
                .wrapping_add(s0)
                .wrapping_add(words[index - 7])
                .wrapping_add(s1);
        }
        let mut working = state;
        for index in 0..64 {
            let [a, b, c, d, e, f, g, h] = working;
            let s1 = e.rotate_right(6) ^ e.rotate_right(11) ^ e.rotate_right(25);
            let choice = (e & f) ^ ((!e) & g);
            let temp1 = h
                .wrapping_add(s1)
                .wrapping_add(choice)
                .wrapping_add(K[index])
                .wrapping_add(words[index]);
            let s0 = a.rotate_right(2) ^ a.rotate_right(13) ^ a.rotate_right(22);
            let majority = (a & b) ^ (a & c) ^ (b & c);
            let temp2 = s0.wrapping_add(majority);
            working = [
                temp1.wrapping_add(temp2),
                a,
                b,
                c,
                d.wrapping_add(temp1),
                e,
                f,
                g,
            ];
        }
        for index in 0..8 {
            state[index] = state[index].wrapping_add(working[index]);
        }
    }

    let mut output = [0u8; 32];
    for (index, word) in state.iter().enumerate() {
        output[index * 4..index * 4 + 4].copy_from_slice(&word.to_be_bytes());
    }
    output
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::{BlobObject, DbError, ExecuteResult};
    use std::{
        future::Future,
        pin::pin,
        task::{Context, Poll, RawWaker, RawWakerVTable, Waker},
    };

    fn block_on<F: Future>(future: F) -> F::Output {
        fn no_op(_: *const ()) {}
        fn clone(_: *const ()) -> RawWaker {
            RawWaker::new(std::ptr::null(), &VTABLE)
        }
        static VTABLE: RawWakerVTable = RawWakerVTable::new(clone, no_op, no_op, no_op);

        let waker = unsafe { Waker::from_raw(RawWaker::new(std::ptr::null(), &VTABLE)) };
        let mut context = Context::from_waker(&waker);
        let mut future = pin!(future);
        loop {
            if let Poll::Ready(value) = future.as_mut().poll(&mut context) {
                return value;
            }
        }
    }

    fn artifact(org: &str, content: &[u8]) -> NewArtifact {
        NewArtifact {
            org: org.to_string(),
            content: content.to_vec(),
            content_type: "text/html".to_string(),
            entrypoint: "index.html".to_string(),
            provenance: serde_json::json!({"agent": "cli", "unknown": "retained"}),
        }
    }

    #[test]
    fn content_hash_is_32_lowercase_hex() {
        let hash = content_hash(b"hello");
        assert_eq!(
            hash,
            "2cf24dba5fb0a30e26e83b2ac5b9e29e1b161e5c1fa7425e73043362938b9824"
        );
        let id = public_id("acme", &hash);
        assert_eq!(id.len(), 32);
        assert!(id
            .bytes()
            .all(|byte| byte.is_ascii_hexdigit() && !byte.is_ascii_uppercase()));
    }

    #[test]
    fn hmac_sha256_matches_known_test_vector() {
        // RFC 4231 test case 1.
        let key = [0x0bu8; 20];
        let mac = hmac_sha256(&key, b"Hi There");
        let hex = mac
            .iter()
            .map(|byte| format!("{byte:02x}"))
            .collect::<String>();
        assert_eq!(
            hex,
            "b0344c61d8db38535ca8afceaf0bf12b881dc200c9833da726e9376c2e32cff7"
        );
    }

    #[test]
    fn hostname_label_fits_63_chars_at_max_slug() {
        let slug = "a".repeat(MAX_TENANT_SLUG_LENGTH);
        let label = hostname_label(&slug, &ArtifactId("a".repeat(PUBLIC_ID_LENGTH))).unwrap();
        assert!(label.len() <= 63);
    }

    #[test]
    fn hostname_label_fits_63_chars_at_max_slug_with_stable_id() {
        let slug = "a".repeat(MAX_TENANT_SLUG_LENGTH);
        let label = hostname_label(&slug, &ArtifactId(mint_stable_id())).unwrap();
        assert!(label.len() <= 63);
    }

    #[test]
    fn mint_stable_id_is_13_lowercase_base36_chars() {
        let id = mint_stable_id();
        assert_eq!(id.len(), STABLE_ID_LENGTH);
        assert!(id
            .bytes()
            .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit()));
    }

    #[test]
    fn mint_stable_id_mints_distinct_ids() {
        let ids: HashSet<String> = (0..1000).map(|_| mint_stable_id()).collect();
        assert_eq!(ids.len(), 1000);
    }

    #[test]
    fn is_stable_id_accepts_only_13_lowercase_base36() {
        assert!(is_stable_id(&"a".repeat(STABLE_ID_LENGTH)));
        assert!(is_stable_id("0123456789abc"));
        assert!(!is_stable_id(&"A".repeat(STABLE_ID_LENGTH)));
        assert!(!is_stable_id(&"a".repeat(STABLE_ID_LENGTH - 1)));
        assert!(!is_stable_id(&"a".repeat(STABLE_ID_LENGTH + 1)));
        assert!(!is_stable_id("abcdefghijkl!"));
    }

    #[test]
    fn is_legacy_public_id_accepts_only_32_lowercase_hex() {
        assert!(is_legacy_public_id(&"0".repeat(PUBLIC_ID_LENGTH)));
        assert!(is_legacy_public_id("0123456789abcdef0123456789abcdef"));
        assert!(!is_legacy_public_id(&"F".repeat(PUBLIC_ID_LENGTH)));
        assert!(!is_legacy_public_id(&"a".repeat(PUBLIC_ID_LENGTH - 1)));
        assert!(!is_legacy_public_id(&"a".repeat(PUBLIC_ID_LENGTH + 1)));
        assert!(!is_legacy_public_id(&"g".repeat(PUBLIC_ID_LENGTH)));
    }

    #[test]
    fn is_permanent_id_covers_both_shapes_but_not_ten_characters() {
        assert!(is_permanent_id(&mint_stable_id()));
        assert!(is_permanent_id(&"a".repeat(PUBLIC_ID_LENGTH)));
        // The 10-character ids of the removed free tool are not artifact ids.
        assert!(!is_permanent_id(&"a".repeat(10)));
        assert!(!is_permanent_id(&"A".repeat(STABLE_ID_LENGTH)));
        assert!(!is_permanent_id(""));
    }

    #[test]
    fn slug_with_double_hyphen_rejected() {
        assert!(validate_slug("acme--corp").is_err());
    }

    #[test]
    fn slug_with_non_ascii_rejected() {
        assert!(validate_slug("acmé").is_err());
    }

    #[test]
    fn identical_content_dedupes_to_one_blob() {
        let store = MemoryArtifactStore::new();
        let first = block_on(store.put(artifact("acme", b"same"))).unwrap();
        let second = block_on(store.put(artifact("acme", b"same"))).unwrap();
        assert_eq!(first.content_hash, second.content_hash);
        assert_eq!(
            block_on(store.list(ListFilter::default()))
                .unwrap()
                .items
                .len(),
            2
        );
        assert_eq!(store.export("acme").unwrap().len(), 1);
    }

    #[test]
    fn delete_decrements_refcount_not_blob() {
        let store = MemoryArtifactStore::new();
        let first = block_on(store.put(artifact("acme", b"same"))).unwrap();
        let second = block_on(store.put(artifact("acme", b"same"))).unwrap();
        block_on(store.delete(&first.id)).unwrap();
        assert!(block_on(store.get(&second.id)).unwrap().is_some());
    }

    #[test]
    fn delete_last_reference_removes_blob() {
        let store = MemoryArtifactStore::new();
        let first = block_on(store.put(artifact("acme", b"same"))).unwrap();
        block_on(store.delete(&first.id)).unwrap();
        assert!(store.export("acme").unwrap().is_empty());
    }

    #[test]
    fn provenance_columns_populated_from_request() {
        let store = MemoryArtifactStore::new();
        let reference = block_on(store.put(artifact("acme", b"same"))).unwrap();
        let stored = block_on(store.get(&reference.id)).unwrap().unwrap();
        assert_eq!(stored.provenance["agent"], "cli");
    }

    #[test]
    fn provenance_json_tail_survives_unknown_fields() {
        let store = MemoryArtifactStore::new();
        let reference = block_on(store.put(artifact("acme", b"same"))).unwrap();
        let stored = block_on(store.get(&reference.id)).unwrap().unwrap();
        assert_eq!(stored.provenance["unknown"], "retained");
    }

    fn list_item(
        id: &str,
        created_at: &str,
        updated_at: &str,
        title: Option<&str>,
    ) -> ArtifactListItem {
        ArtifactListItem {
            id: ArtifactId(id.to_string()),
            org: "acme".to_string(),
            content_hash: "a".repeat(64),
            size_bytes: 1,
            agent: None,
            repo_url: None,
            commit_sha: None,
            model: None,
            title: title.map(str::to_string),
            description: None,
            created_at: created_at.to_string(),
            revoked_at: None,
            tier: "secure".to_string(),
            owner_user_id: None,
            edit_access: "view".to_string(),
            updated_at: updated_at.to_string(),
            version: 1,
            kind: Some("html".to_string()),
            expires_at: None,
            db_collections: None,
        }
    }

    /// 40 items with distinct ids, timestamps and titles, ordered by index.
    fn sample_items(count: usize) -> Vec<ArtifactListItem> {
        (0..count)
            .map(|index| {
                let stamp = format!("2026-01-01T00:00:{:02}Z", index);
                list_item(
                    &format!("id{index:03}"),
                    &stamp,
                    &stamp,
                    Some(&format!("Title {index:03}")),
                )
            })
            .collect()
    }

    #[test]
    fn entrypoint_kind_recognises_known_extensions_case_insensitively() {
        assert_eq!(entrypoint_kind("index.html"), Some("html"));
        assert_eq!(entrypoint_kind("dir/page.HTM"), Some("html"));
        assert_eq!(entrypoint_kind("notes.md"), Some("markdown"));
        assert_eq!(entrypoint_kind("notes.MarkDown"), Some("markdown"));
        assert_eq!(entrypoint_kind("data.csv"), Some("table"));
        assert_eq!(entrypoint_kind("data.tsv"), Some("table"));
        assert_eq!(entrypoint_kind("sheet.JSON"), Some("table"));
        assert_eq!(entrypoint_kind("index"), None);
        assert_eq!(entrypoint_kind("archive.txt"), None);
        assert_eq!(entrypoint_kind(""), None);
        // `htm` must not match the wider `html` suffix.
        assert_eq!(entrypoint_kind("index.htms"), None);
    }

    #[test]
    fn kind_like_patterns_only_cover_validated_kinds() {
        assert_eq!(kind_like_patterns("html"), &["%.html", "%.htm"]);
        assert_eq!(kind_like_patterns("markdown"), &["%.md", "%.markdown"]);
        assert_eq!(kind_like_patterns("table"), &["%.csv", "%.tsv", "%.json"]);
        assert!(kind_like_patterns("bogus").is_empty());
    }

    #[test]
    fn list_cursor_round_trips_for_every_sort() {
        for sort in [
            ListSort::CreatedAsc,
            ListSort::CreatedDesc,
            ListSort::UpdatedDesc,
            ListSort::TitleAsc,
        ] {
            let cursor = ListCursor {
                sort,
                key: "2026-01-01T00:00:00Z".to_string(),
                id: "abcdefghijklm".to_string(),
            };
            let encoded = encode_list_cursor(&cursor);
            assert!(
                !encoded.contains(['=', '+', '/']),
                "cursor must be base64url without padding: {encoded}"
            );
            assert_eq!(decode_list_cursor(&encoded), Some(cursor));
        }
    }

    #[test]
    fn decode_list_cursor_rejects_malformed_input() {
        use base64::Engine;
        let encode =
            |text: &str| base64::engine::general_purpose::URL_SAFE_NO_PAD.encode(text.as_bytes());
        assert_eq!(decode_list_cursor("not base64!"), None);
        // Too few fields.
        assert_eq!(decode_list_cursor(&encode("created_asc\u{1f}key")), None);
        // Unknown sort.
        assert_eq!(
            decode_list_cursor(&encode("sideways\u{1f}key\u{1f}id")),
            None
        );
        // Empty key and empty id.
        assert_eq!(
            decode_list_cursor(&encode("created_asc\u{1f}\u{1f}id")),
            None
        );
        assert_eq!(
            decode_list_cursor(&encode("created_asc\u{1f}key\u{1f}")),
            None
        );
        // Extra fields.
        assert_eq!(
            decode_list_cursor(&encode("created_asc\u{1f}key\u{1f}id\u{1f}extra")),
            None
        );
    }

    #[test]
    fn paginate_sorted_follows_each_sort_and_puts_untitled_last() {
        let items = vec![
            list_item(
                "b",
                "2026-01-01T00:00:02Z",
                "2026-01-01T00:00:01Z",
                Some("Beta"),
            ),
            list_item(
                "a",
                "2026-01-01T00:00:01Z",
                "2026-01-01T00:00:02Z",
                Some("Alpha"),
            ),
            list_item("c", "2026-01-01T00:00:03Z", "2026-01-01T00:00:03Z", None),
        ];
        let ids = |sort| {
            paginate_sorted(&items, sort, None, 10)
                .0
                .into_iter()
                .map(|item| item.id.0)
                .collect::<Vec<_>>()
        };
        assert_eq!(ids(ListSort::CreatedAsc), vec!["a", "b", "c"]);
        assert_eq!(ids(ListSort::CreatedDesc), vec!["c", "b", "a"]);
        // updated_at: b (00:01), a (00:02), c (00:03) -> desc: c, a, b.
        assert_eq!(ids(ListSort::UpdatedDesc), vec!["c", "a", "b"]);
        // Title asc: Alpha, Beta, then the untitled row last.
        assert_eq!(ids(ListSort::TitleAsc), vec!["a", "b", "c"]);
    }

    #[test]
    fn paginate_sorted_ignores_a_cursor_from_another_sort() {
        let items = sample_items(30);
        let first = paginate_sorted(&items, ListSort::CreatedAsc, None, 5).0;
        let cursor = cursor_for_item(
            first.last().expect("a non-empty page"),
            ListSort::CreatedAsc,
        );
        let (restarted, _) = paginate_sorted(&items, ListSort::CreatedDesc, Some(&cursor), 5);
        let (expected, _) = paginate_sorted(&items, ListSort::CreatedDesc, None, 5);
        assert_eq!(restarted, expected);
        assert_ne!(first, restarted);
    }

    #[test]
    fn paginate_sorted_has_no_gaps_or_duplicates_for_every_sort() {
        for sort in [
            ListSort::CreatedAsc,
            ListSort::CreatedDesc,
            ListSort::UpdatedDesc,
            ListSort::TitleAsc,
        ] {
            let items = sample_items(1000);
            let page_size = 37; // deliberately not a divisor of the total
            let mut cursor = None;
            let mut seen: HashMap<String, usize> = HashMap::new();
            loop {
                let (page, next) = paginate_sorted(&items, sort, cursor.as_ref(), page_size);
                if page.is_empty() {
                    assert!(next.is_none(), "an empty page must be the last page");
                    break;
                }
                for item in page {
                    *seen.entry(item.id.0).or_insert(0) += 1;
                }
                match next {
                    Some(next) => cursor = Some(next),
                    None => break,
                }
            }
            assert_eq!(seen.len(), items.len(), "{sort:?} skipped rows");
            assert!(
                seen.values().all(|count| *count == 1),
                "{sort:?} returned a row more than once"
            );
        }
    }

    #[test]
    fn created_and_title_sorts_stay_stable_when_a_row_is_inserted_between_pages() {
        for sort in [
            ListSort::CreatedAsc,
            ListSort::CreatedDesc,
            ListSort::TitleAsc,
        ] {
            let items = sample_items(40);
            let page_size = 6;
            let mut seen: HashMap<String, usize> = HashMap::new();
            let mut cursor = None;
            for _ in 0..3 {
                let (page, next) = paginate_sorted(&items, sort, cursor.as_ref(), page_size);
                for item in page {
                    *seen.entry(item.id.0).or_insert(0) += 1;
                }
                cursor = next;
            }
            // A row created after paging started. Depending on the sort it
            // may land before or after the cursor; either way it must not
            // disturb the rows already in or still ahead of the page window.
            let mut with_insert = items.clone();
            with_insert.push(list_item(
                "inserted",
                "2026-01-01T00:00:20Z",
                "2026-01-01T00:00:20Z",
                Some("Zzz inserted"),
            ));
            loop {
                let (page, next) = paginate_sorted(&with_insert, sort, cursor.as_ref(), page_size);
                if page.is_empty() {
                    break;
                }
                for item in page {
                    *seen.entry(item.id.0).or_insert(0) += 1;
                }
                match next {
                    Some(next) => cursor = Some(next),
                    None => break,
                }
            }
            for item in &items {
                assert_eq!(
                    seen.get(&item.id.0).copied().unwrap_or(0),
                    1,
                    "{sort:?} duplicated or skipped {}",
                    item.id.0
                );
            }
        }
    }

    #[test]
    fn updated_desc_never_duplicates_or_skips_untouched_rows_across_an_update() {
        let sort = ListSort::UpdatedDesc;
        let items = sample_items(40);
        let page_size = 6;
        let mut seen: HashMap<String, usize> = HashMap::new();
        let mut cursor = None;
        for _ in 0..3 {
            let (page, next) = paginate_sorted(&items, sort, cursor.as_ref(), page_size);
            for item in page {
                *seen.entry(item.id.0).or_insert(0) += 1;
            }
            cursor = next;
        }
        // Bump a not-yet-seen row to the front. That row may be skipped, but
        // every other row must still be returned exactly once.
        let moved_id = items
            .iter()
            .find(|item| !seen.contains_key(&item.id.0))
            .expect("a row beyond the cursor")
            .id
            .0
            .clone();
        let mut updated = items.clone();
        for item in &mut updated {
            if item.id.0 == moved_id {
                item.updated_at = "2999-01-01T00:00:00Z".to_string();
            }
        }
        loop {
            let (page, next) = paginate_sorted(&updated, sort, cursor.as_ref(), page_size);
            if page.is_empty() {
                break;
            }
            for item in page {
                *seen.entry(item.id.0).or_insert(0) += 1;
            }
            match next {
                Some(next) => cursor = Some(next),
                None => break,
            }
        }
        for item in &items {
            let count = seen.get(&item.id.0).copied().unwrap_or(0);
            if item.id.0 == moved_id {
                assert!(count <= 1, "the moved row must not be returned twice");
            } else {
                assert_eq!(count, 1, "updated_desc skipped or duplicated {}", item.id.0);
            }
        }
    }

    #[derive(Clone, Copy, Debug, PartialEq, Eq)]
    enum LockFakeFail {
        BeforeApply,
        AfterApply,
    }

    /// In-memory `blob_locks` model for `acquire_content_locks` tests:
    /// Conditional UPSERT RETURNING semantics and owner-scoped DELETEs.
    /// `sleep_ms` really sleeps so acquirer threads interleave between rounds.
    #[derive(Clone)]
    struct LockFakeDb {
        locks: std::sync::Arc<Mutex<HashMap<String, (String, String)>>>,
        fail: std::sync::Arc<Mutex<Option<LockFakeFail>>>,
    }

    impl LockFakeDb {
        fn new(fail: Option<LockFakeFail>) -> Self {
            Self {
                locks: std::sync::Arc::new(Mutex::new(HashMap::new())),
                fail: std::sync::Arc::new(Mutex::new(fail)),
            }
        }

        fn text_param(stmt: &SqlStatement, index: usize) -> String {
            match &stmt.params[index] {
                crate::runtime::SqlParam::Text(value) => value.clone(),
                other => panic!("unexpected lock param at {index}: {other:?}"),
            }
        }
    }

    #[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
    #[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
    impl SqlDb for LockFakeDb {
        fn dialect(&self) -> SqlDialect {
            SqlDialect::Sqlite
        }

        async fn query_json(&self, stmt: SqlStatement) -> Result<Vec<Value>, DbError> {
            if stmt.sql.contains("INSERT INTO blob_locks") && stmt.sql.contains("RETURNING") {
                {
                    let mut fail = self.fail.lock().unwrap();
                    if *fail == Some(LockFakeFail::BeforeApply) {
                        *fail = None;
                        return Err(DbError("injected lock statement failure".to_string()));
                    }
                }
                let mut locks = self.locks.lock().unwrap();
                let now = Self::text_param(&stmt, stmt.params.len() - 1);
                let mut rows = Vec::new();
                for row in (0..stmt.params.len() - 1).step_by(3) {
                    let hash = Self::text_param(&stmt, row);
                    let owner = Self::text_param(&stmt, row + 1);
                    let expires_at = Self::text_param(&stmt, row + 2);
                    if locks.get(&hash).is_none_or(|(held_owner, held_expires)| {
                        *held_owner == owner || *held_expires <= now
                    }) {
                        locks.insert(hash.clone(), (owner.clone(), expires_at));
                        rows.push(serde_json::json!({ "content_hash": hash, "owner": owner }));
                    }
                }
                let mut fail = self.fail.lock().unwrap();
                if *fail == Some(LockFakeFail::AfterApply) {
                    *fail = None;
                    return Err(DbError(
                        "injected lock reply failure after apply".to_string(),
                    ));
                }
                return Ok(rows);
            }
            panic!("unexpected query: {}", stmt.sql);
        }

        async fn query_first_json(&self, _stmt: SqlStatement) -> Result<Option<Value>, DbError> {
            Ok(None)
        }

        async fn execute(&self, stmt: SqlStatement) -> Result<ExecuteResult, DbError> {
            if stmt.sql.contains("DELETE FROM blob_locks") {
                let mut locks = self.locks.lock().unwrap();
                if stmt.sql.contains("owner = ? AND content_hash IN") {
                    let owner = Self::text_param(&stmt, 0);
                    for index in 1..stmt.params.len() {
                        let hash = Self::text_param(&stmt, index);
                        if locks.get(&hash).is_some_and(|held| held.0 == owner) {
                            locks.remove(&hash);
                        }
                    }
                } else {
                    let hash = Self::text_param(&stmt, 0);
                    let owner = Self::text_param(&stmt, 1);
                    if locks.get(&hash).is_some_and(|held| held.0 == owner) {
                        locks.remove(&hash);
                    }
                }
                return Ok(ExecuteResult::default());
            }
            panic!("unexpected execute: {}", stmt.sql);
        }

        async fn batch(&self, _stmts: Vec<SqlStatement>) -> Result<Vec<ExecuteResult>, DbError> {
            panic!("lock acquisition must not use a separate batch");
        }

        async fn sleep_ms(&self, ms: u64) {
            // Per-thread override so concurrent acquirers in a test can
            // run at incommensurate round rates and drift out of phase.
            let ms = LOCK_FAKE_SLEEP_MS.with(|cell| if cell.get() == 0 { ms } else { cell.get() });
            std::thread::sleep(std::time::Duration::from_millis(ms));
        }
    }

    std::thread_local! {
        static LOCK_FAKE_SLEEP_MS: std::cell::Cell<u64> = const { std::cell::Cell::new(0) };
    }

    struct LockFakeBlobs;

    #[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
    #[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
    impl BlobStore for LockFakeBlobs {
        async fn head(&self, _key: &str) -> Result<bool, String> {
            Ok(false)
        }
        async fn get(&self, _key: &str) -> Result<Option<BlobObject>, String> {
            Ok(None)
        }
        async fn put(&self, _key: &str, _bytes: Vec<u8>, _ct: Option<&str>) -> Result<(), String> {
            Ok(())
        }
        async fn delete(&self, _key: &str) -> Result<(), String> {
            Ok(())
        }
    }

    #[test]
    fn failed_lock_upsert_or_reply_releases_every_requested_lock() {
        for fail in [LockFakeFail::BeforeApply, LockFakeFail::AfterApply] {
            let db = LockFakeDb::new(Some(fail));
            let blobs = LockFakeBlobs;
            let store = DbBlobArtifactStore::new(&db, &blobs);
            let hashes: Vec<String> = (0..10).map(|index| format!("{index:064}")).collect();

            let result = block_on(store.acquire_content_locks(&hashes));

            assert!(result.is_err(), "{fail:?} must fail the acquire");
            assert!(
                db.locks.lock().unwrap().is_empty(),
                "{fail:?} left locks behind: {:?}",
                db.locks.lock().unwrap()
            );
        }
    }

    #[test]
    fn many_file_lock_sets_return_each_unique_key_and_release_in_chunks() {
        let db = LockFakeDb::new(None);
        let blobs = LockFakeBlobs;
        let store = DbBlobArtifactStore::new(&db, &blobs);
        let mut keys: Vec<String> = (0..74).rev().map(|index| format!("{index:064x}")).collect();
        keys.push("org:acme:quota".to_string());
        keys.push("bundle:acme:bundle".to_string());
        keys.push(keys[0].clone());

        let locks = block_on(store.acquire_content_locks(&keys)).unwrap();
        assert_eq!(locks.len(), 76);
        assert!(locks.windows(2).all(|pair| pair[0].0 < pair[1].0));
        assert_eq!(db.locks.lock().unwrap().len(), 76);

        block_on(store.release_content_locks(&locks)).unwrap();
        assert!(db.locks.lock().unwrap().is_empty());
    }

    #[test]
    fn contention_preserves_other_owner_and_releases_the_waiters_prefix() {
        let db = LockFakeDb::new(None);
        let blobs = LockFakeBlobs;
        let store = DbBlobArtifactStore::new(&db, &blobs);
        let first = "1".repeat(64);
        let blocked = "2".repeat(64);
        let org = "org:acme:quota".to_string();
        db.locks.lock().unwrap().insert(
            blocked.clone(),
            ("other".to_string(), "2999-01-01T00:00:00+00:00".to_string()),
        );

        let result = block_on(store.acquire_content_locks(&[org, blocked.clone(), first]));

        assert!(matches!(result, Err(StoreError::Contention)));
        let held = db.locks.lock().unwrap();
        assert_eq!(held.len(), 1);
        assert_eq!(held.get(&blocked).unwrap().0, "other");
    }

    #[test]
    fn an_expired_lock_can_be_stolen_and_released_by_the_new_owner() {
        let db = LockFakeDb::new(None);
        let blobs = LockFakeBlobs;
        let store = DbBlobArtifactStore::new(&db, &blobs);
        let hash = "1".repeat(64);
        db.locks.lock().unwrap().insert(
            hash.clone(),
            ("old".to_string(), "2000-01-01T00:00:00+00:00".to_string()),
        );

        let locks = block_on(store.acquire_content_locks(std::slice::from_ref(&hash))).unwrap();
        assert_ne!(locks[0].1, "old");
        block_on(store.release_content_lock(&hash, "old")).unwrap();
        assert_eq!(db.locks.lock().unwrap().len(), 1);
        block_on(store.release_content_locks(&locks)).unwrap();
        assert!(db.locks.lock().unwrap().is_empty());
    }

    #[test]
    fn two_acquirers_waiting_on_a_third_holder_take_only_the_sorted_prefix() {
        // Sorted sets are [file, artifact, org] for each acquirer. While a
        // third party holds org, the acquirer that loses artifact must not
        // keep org: holding it would cycle with the artifact holder, which
        // is waiting for org. Both must complete once the third party lets
        // go instead of one exhausting its rounds with Contention.
        for (round, (sleep_a, sleep_b)) in [(25, 37), (31, 25), (25, 43), (41, 29)]
            .into_iter()
            .enumerate()
        {
            let db = LockFakeDb::new(None);
            let file_a = "1".repeat(64);
            let file_b = "2".repeat(64);
            let artifact = "artifact:row-1".to_string();
            let org = "org:acme:quota".to_string();
            db.locks.lock().unwrap().insert(
                org.clone(),
                (
                    "third-party".to_string(),
                    "2999-01-01T00:00:00+00:00".to_string(),
                ),
            );
            let sets = [
                vec![file_a.clone(), artifact.clone(), org.clone()],
                vec![file_b.clone(), artifact.clone(), org.clone()],
            ];
            let (sender, receiver) = std::sync::mpsc::channel();
            for (set, sleep_ms) in sets.iter().zip([sleep_a, sleep_b]) {
                let db = db.clone();
                let blobs = LockFakeBlobs;
                let set = set.clone();
                let sender = sender.clone();
                std::thread::spawn(move || {
                    LOCK_FAKE_SLEEP_MS.with(|cell| cell.set(sleep_ms));
                    let store = DbBlobArtifactStore::new(&db, &blobs);
                    let result = match block_on(store.acquire_content_locks(&set)) {
                        Ok(locks) => {
                            let hashes = locks
                                .iter()
                                .map(|(hash, _)| hash.clone())
                                .collect::<Vec<_>>();
                            // Release before signalling, as real callers
                            // do, so the other acquirer can take the shared
                            // artifact and org keys.
                            let _ = block_on(store.release_content_locks(&locks));
                            Ok(hashes)
                        }
                        Err(error) => Err(error.to_string()),
                    };
                    let _ = sender.send(result);
                });
            }
            drop(sender);

            let deadline = std::time::Instant::now() + std::time::Duration::from_secs(10);
            loop {
                let locks = db.locks.lock().unwrap();
                let reached = locks.contains_key(&file_a)
                    && locks.contains_key(&file_b)
                    && locks.contains_key(&artifact)
                    && locks.get(&org).is_some_and(|held| held.0 == "third-party");
                drop(locks);
                if reached {
                    break;
                }
                assert!(
                    std::time::Instant::now() < deadline,
                    "round {round}: acquirers never reached the contested locks"
                );
                std::thread::sleep(std::time::Duration::from_millis(5));
            }
            // Let both acquirers run several rounds against the third
            // holder, then release org the way its owner would.
            std::thread::sleep(std::time::Duration::from_millis(150));
            db.locks.lock().unwrap().remove(&org);

            let mut acquired = Vec::new();
            for _ in 0..2 {
                let result = receiver
                    .recv_timeout(std::time::Duration::from_secs(20))
                    .unwrap_or_else(|_| panic!("round {round}: an acquirer never finished"));
                acquired.push(result.unwrap_or_else(|error| {
                    panic!("round {round}: acquirer failed instead of both completing: {error}")
                }));
            }
            acquired.sort();
            let mut expected = sets.clone();
            expected.sort();
            assert_eq!(acquired, expected, "round {round}");

            assert!(
                db.locks.lock().unwrap().is_empty(),
                "round {round}: both acquirers released every lock"
            );
        }
    }

    struct CaptureListDb {
        dialect: SqlDialect,
        last_sql: std::sync::Mutex<Option<String>>,
    }

    #[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
    #[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
    impl SqlDb for CaptureListDb {
        fn dialect(&self) -> SqlDialect {
            self.dialect
        }

        async fn query_json(&self, stmt: SqlStatement) -> Result<Vec<serde_json::Value>, DbError> {
            *self.last_sql.lock().unwrap() = Some(stmt.sql.into_owned());
            Ok(vec![serde_json::json!({
                "id": "abcdefghijklm",
                "org": "acme",
                "content_hash": "a".repeat(64),
                "created_at": "2026-01-01T00:00:00Z",
                "revoked_at": null,
                "agent": null,
                "repo_url": null,
                "commit_sha": null,
                "model": null,
                "title": "Bad JSON",
                "description": null,
                "tier": "secure",
                "user_id": "u1",
                "edit_access": "view",
                "entrypoint": "index.html",
                "expires_at": null,
                "db_collections": null,
                "current_version": 1,
                "updated_at": "2026-01-01T00:00:00Z",
                "size_bytes": 10
            })])
        }

        async fn query_first_json(
            &self,
            _stmt: SqlStatement,
        ) -> Result<Option<serde_json::Value>, DbError> {
            Ok(None)
        }

        async fn execute(&self, _stmt: SqlStatement) -> Result<ExecuteResult, DbError> {
            Ok(ExecuteResult::default())
        }

        async fn batch(&self, _stmts: Vec<SqlStatement>) -> Result<Vec<ExecuteResult>, DbError> {
            Ok(Vec::new())
        }

        async fn sleep_ms(&self, _ms: u64) {}
    }

    #[test]
    fn list_artifacts_fences_db_collections_projection_and_guards_invalid_json() {
        struct NoopBlobs;
        #[cfg_attr(target_arch = "wasm32", async_trait::async_trait(?Send))]
        #[cfg_attr(not(target_arch = "wasm32"), async_trait::async_trait)]
        impl BlobStore for NoopBlobs {
            async fn head(&self, _key: &str) -> Result<bool, String> {
                Ok(false)
            }
            async fn get(&self, _key: &str) -> Result<Option<BlobObject>, String> {
                Ok(None)
            }
            async fn put(
                &self,
                _key: &str,
                _bytes: Vec<u8>,
                _content_type: Option<&str>,
            ) -> Result<(), String> {
                Ok(())
            }
            async fn delete(&self, _key: &str) -> Result<(), String> {
                Ok(())
            }
        }

        let blobs = NoopBlobs;
        for sort in [
            ListSort::CreatedAsc,
            ListSort::CreatedDesc,
            ListSort::UpdatedDesc,
            ListSort::TitleAsc,
        ] {
            let filter = ArtifactListFilter {
                org: "acme".to_string(),
                sort,
                ..Default::default()
            };
            for (dialect, expected_guard) in [
                (
                    SqlDialect::Postgres,
                    "pg_input_is_valid(m.manifest, 'jsonb')",
                ),
                (SqlDialect::Sqlite, "json_valid(m.manifest)"),
            ] {
                let db = CaptureListDb {
                    dialect,
                    last_sql: std::sync::Mutex::new(None),
                };
                let store = DbBlobArtifactStore::new(&db, &blobs);
                let (items, _cursor) =
                    block_on(store.list_org_artifacts(&filter, None, 20)).unwrap();
                assert_eq!(items.len(), 1);
                assert_eq!(items[0].db_collections, None);
                let sql = db.last_sql.lock().unwrap().clone().unwrap();
                assert!(
                    sql.trim_start().starts_with("SELECT "),
                    "must stay a plain SELECT for pg.rs: {sql}"
                );
                assert!(
                    sql.contains(") page") && sql.contains("ORDER BY "),
                    "must fence db.collections outside LIMIT subquery: {sql}"
                );
                assert!(
                    sql.contains(expected_guard),
                    "missing guard {expected_guard} in {sql}"
                );
                assert!(
                    !sql.contains("a.manifest"),
                    "must not touch a.manifest before LIMIT: {sql}"
                );
                let after_page = sql.split(") page").nth(1).unwrap();
                assert!(
                    !after_page.contains("a."),
                    "outer ORDER BY leaked inner alias `a.` in {after_page}"
                );
            }
        }
    }
}
