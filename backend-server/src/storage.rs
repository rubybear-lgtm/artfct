use std::sync::Arc;

use artfct_backend_core::{BlobObject, BlobStore};
use object_store::aws::AmazonS3Builder;
use object_store::azure::MicrosoftAzureBuilder;
use object_store::gcp::GoogleCloudStorageBuilder;
use object_store::local::LocalFileSystem;
use object_store::path::Path as ObjectPath;
use object_store::{
    Attribute, Attributes, Error as ObjectStoreError, ObjectStore, PutOptions, PutPayload,
};
use url::Url;

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum StorageTarget {
    S3 {
        bucket: String,
        prefix: Option<String>,
    },
    Azure {
        container: String,
        prefix: Option<String>,
    },
    Gcs {
        bucket: String,
        prefix: Option<String>,
    },
    File {
        path: String,
    },
}

pub fn parse_storage_url(raw: &str) -> Result<StorageTarget, String> {
    let url = Url::parse(raw).map_err(|e| format!("invalid ARTFCT_STORAGE_URL: {e}"))?;
    let trimmed_prefix = |p: &str| {
        let trimmed = p.trim_matches('/');
        (!trimmed.is_empty()).then(|| trimmed.to_string())
    };
    match url.scheme() {
        "s3" => {
            let bucket = url
                .host_str()
                .filter(|b| !b.is_empty())
                .ok_or_else(|| "s3:// storage URL requires a bucket name".to_string())?;
            Ok(StorageTarget::S3 {
                bucket: bucket.to_string(),
                prefix: trimmed_prefix(url.path()),
            })
        }
        "az" => {
            let container = url
                .host_str()
                .filter(|c| !c.is_empty())
                .ok_or_else(|| "az:// storage URL requires a container name".to_string())?;
            Ok(StorageTarget::Azure {
                container: container.to_string(),
                prefix: trimmed_prefix(url.path()),
            })
        }
        "gs" => {
            let bucket = url
                .host_str()
                .filter(|b| !b.is_empty())
                .ok_or_else(|| "gs:// storage URL requires a bucket name".to_string())?;
            Ok(StorageTarget::Gcs {
                bucket: bucket.to_string(),
                prefix: trimmed_prefix(url.path()),
            })
        }
        "file" => {
            let path = url
                .to_file_path()
                .map_err(|_| "file:// storage URL must be a valid local path".to_string())?;
            Ok(StorageTarget::File {
                path: path.to_string_lossy().to_string(),
            })
        }
        other => Err(format!(
            "unsupported ARTFCT_STORAGE_URL scheme `{other}`; expected s3://, az://, gs://, or file://"
        )),
    }
}

#[derive(Clone)]
pub struct ObjectStoreBlobStore {
    store: Arc<dyn ObjectStore>,
    prefix: Option<String>,
    supports_attributes: bool,
}

impl ObjectStoreBlobStore {
    pub fn from_url(raw: &str) -> Result<Self, String> {
        let target = parse_storage_url(raw)?;
        match target {
            StorageTarget::S3 { bucket, prefix } => {
                let mut builder = AmazonS3Builder::from_env().with_bucket_name(bucket);
                if std::env::var("AWS_ALLOW_HTTP")
                    .ok()
                    .is_some_and(|v| v == "true" || v == "1")
                {
                    builder = builder.with_allow_http(true);
                }
                let store = builder
                    .build()
                    .map_err(|e| format!("failed to build S3 object store: {e}"))?;
                Ok(Self {
                    store: Arc::new(store),
                    prefix,
                    supports_attributes: true,
                })
            }
            StorageTarget::Azure { container, prefix } => {
                let store = MicrosoftAzureBuilder::from_env()
                    .with_container_name(container)
                    .build()
                    .map_err(|e| format!("failed to build Azure object store: {e}"))?;
                Ok(Self {
                    store: Arc::new(store),
                    prefix,
                    supports_attributes: true,
                })
            }
            StorageTarget::Gcs { bucket, prefix } => {
                let store = GoogleCloudStorageBuilder::from_env()
                    .with_bucket_name(bucket)
                    .build()
                    .map_err(|e| format!("failed to build GCS object store: {e}"))?;
                Ok(Self {
                    store: Arc::new(store),
                    prefix,
                    supports_attributes: true,
                })
            }
            StorageTarget::File { path } => {
                std::fs::create_dir_all(&path)
                    .map_err(|e| format!("failed to create file storage dir {path}: {e}"))?;
                let store = LocalFileSystem::new_with_prefix(&path)
                    .map_err(|e| format!("failed to build local object store: {e}"))?;
                Ok(Self {
                    store: Arc::new(store),
                    prefix: None,
                    supports_attributes: false,
                })
            }
        }
    }

    fn key_path(&self, key: &str) -> ObjectPath {
        match &self.prefix {
            Some(prefix) => ObjectPath::from(format!("{prefix}/{key}")),
            None => ObjectPath::from(key),
        }
    }
}

#[async_trait::async_trait]
impl BlobStore for ObjectStoreBlobStore {
    async fn head(&self, key: &str) -> Result<bool, String> {
        let path = self.key_path(key);
        match self.store.head(&path).await {
            Ok(_) => Ok(true),
            Err(ObjectStoreError::NotFound { .. }) => Ok(false),
            Err(error) => {
                tracing::error!(key = %key, error = %error, "object_store head error");
                Err(error.to_string())
            }
        }
    }

    async fn get(&self, key: &str) -> Result<Option<BlobObject>, String> {
        let path = self.key_path(key);
        let result = match self.store.get(&path).await {
            Ok(result) => result,
            Err(ObjectStoreError::NotFound { .. }) => return Ok(None),
            Err(error) => {
                tracing::error!(key = %key, error = %error, "object_store get error");
                return Err(error.to_string());
            }
        };
        let content_type = result
            .attributes
            .get(&Attribute::ContentType)
            .map(|v| v.to_string());
        let bytes = result
            .bytes()
            .await
            .map_err(|e| {
                tracing::error!(key = %key, error = %e, "object_store read bytes error");
                e.to_string()
            })?
            .to_vec();
        Ok(Some(BlobObject {
            bytes,
            content_type,
        }))
    }

    async fn put(
        &self,
        key: &str,
        bytes: Vec<u8>,
        content_type: Option<&str>,
    ) -> Result<(), String> {
        let path = self.key_path(key);
        if self.supports_attributes {
            if let Some(ct) = content_type {
                let mut attrs = Attributes::new();
                attrs.insert(Attribute::ContentType, ct.to_string().into());
                let opts = PutOptions {
                    attributes: attrs,
                    ..PutOptions::default()
                };
                self.store
                    .put_opts(&path, PutPayload::from(bytes), opts)
                    .await
                    .map_err(|e| {
                        tracing::error!(key = %key, content_type = %ct, error = %e, "object_store put_opts error");
                        e.to_string()
                    })?;
                return Ok(());
            }
        }
        self.store
            .put(&path, PutPayload::from(bytes))
            .await
            .map_err(|e| {
                tracing::error!(key = %key, error = %e, "object_store put error");
                e.to_string()
            })?;
        Ok(())
    }

    async fn delete(&self, key: &str) -> Result<(), String> {
        let path = self.key_path(key);
        match self.store.delete(&path).await {
            Ok(()) | Err(ObjectStoreError::NotFound { .. }) => Ok(()),
            Err(error) => {
                tracing::error!(key = %key, error = %error, "object_store delete error");
                Err(error.to_string())
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_supported_storage_urls_and_rejects_unknown_schemes() {
        assert_eq!(
            parse_storage_url("s3://my-bucket"),
            Ok(StorageTarget::S3 {
                bucket: "my-bucket".to_string(),
                prefix: None,
            })
        );
        assert_eq!(
            parse_storage_url("s3://my-bucket/artfct/blobs/"),
            Ok(StorageTarget::S3 {
                bucket: "my-bucket".to_string(),
                prefix: Some("artfct/blobs".to_string()),
            })
        );
        assert_eq!(
            parse_storage_url("az://container/prefix"),
            Ok(StorageTarget::Azure {
                container: "container".to_string(),
                prefix: Some("prefix".to_string()),
            })
        );
        assert_eq!(
            parse_storage_url("gs://gcs-bucket/"),
            Ok(StorageTarget::Gcs {
                bucket: "gcs-bucket".to_string(),
                prefix: None,
            })
        );
        assert!(parse_storage_url("file:///tmp/artfct-blobs").is_ok());
        assert!(parse_storage_url("ftp://example.com/bucket").is_err());
        assert!(parse_storage_url("s3://").is_err());
    }

    #[tokio::test]
    async fn file_backend_roundtrips_head_put_get_delete() {
        let dir = tempfile::tempdir().expect("temp dir");
        let url = format!("file://{}", dir.path().display());
        let store = ObjectStoreBlobStore::from_url(&url).expect("file store");
        let key = "blobs/abc123";

        assert!(!store.head(key).await.expect("head missing"));
        assert!(store.get(key).await.expect("get missing").is_none());

        store
            .put(key, b"hello world".to_vec(), Some("text/plain"))
            .await
            .expect("put");
        assert!(store.head(key).await.expect("head present"));
        let obj = store
            .get(key)
            .await
            .expect("get present")
            .expect("object exists");
        assert_eq!(obj.bytes, b"hello world");

        store.delete(key).await.expect("delete");
        store.delete(key).await.expect("delete idempotent");
        assert!(!store.head(key).await.expect("head after delete"));
    }
}
