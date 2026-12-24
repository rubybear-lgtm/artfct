use crate::artifact_origin::{
    mint_access_token, mint_viewer_access_token, verified_token_viewer, verify_access_token,
};
use crate::auth::{decode_org_jwt, parse_jwks, CredentialError};
use crate::events;
use chrono::{DateTime, Utc};
use serde_json::Value;

#[test]
fn shared_engine_auth_signing_vectors_pass_and_fail_closed() {
    let fixture: Value = serde_json::from_str(include_str!(
        "../../tests/Fixtures/engine-auth-signing-vectors.json"
    ))
    .expect("fixture JSON parses");
    let now_unix = fixture["now_unix"].as_i64().expect("now_unix");
    let now = DateTime::<Utc>::from_timestamp(now_unix, 0).expect("valid timestamp");

    let jwt = &fixture["jwt"];
    let issuer = jwt["issuer"].as_str().expect("issuer");
    let audience = jwt["audience"].as_str().expect("audience");
    let jwks_raw = serde_json::to_string(&jwt["jwks"]).expect("jwks JSON");
    let jwks = parse_jwks(&jwks_raw).expect("jwks parses");

    let claims = decode_org_jwt(
        jwt["valid_token"].as_str().expect("valid_token"),
        &jwks,
        now,
        issuer,
        audience,
    )
    .expect("valid RS256 JWT verifies");
    assert_eq!(
        claims.org_id,
        jwt["valid_claims"]["org_id"].as_str().unwrap()
    );
    assert_eq!(
        claims.user_id,
        jwt["valid_claims"]["user_id"].as_str().unwrap()
    );
    assert_eq!(claims.role, jwt["valid_claims"]["role"].as_str().unwrap());
    assert_eq!(claims.jti, jwt["valid_claims"]["jti"].as_str().unwrap());
    assert_eq!(
        claims.scope.as_deref(),
        jwt["valid_claims"]["scope"].as_str()
    );

    assert_eq!(
        decode_org_jwt(
            jwt["expired_token"].as_str().unwrap(),
            &jwks,
            now,
            issuer,
            audience
        ),
        Err(CredentialError::Expired)
    );
    assert_eq!(
        decode_org_jwt(
            jwt["wrong_audience_token"].as_str().unwrap(),
            &jwks,
            now,
            issuer,
            audience
        ),
        Err(CredentialError::BadSignature)
    );
    assert_eq!(
        decode_org_jwt(
            jwt["wrong_issuer_token"].as_str().unwrap(),
            &jwks,
            now,
            issuer,
            audience
        ),
        Err(CredentialError::BadSignature)
    );
    assert_eq!(
        decode_org_jwt(
            jwt["unknown_kid_token"].as_str().unwrap(),
            &jwks,
            now,
            issuer,
            audience
        ),
        Err(CredentialError::UnknownKey)
    );
    assert_eq!(
        decode_org_jwt(
            jwt["tampered_token"].as_str().unwrap(),
            &jwks,
            now,
            issuer,
            audience
        ),
        Err(CredentialError::BadSignature)
    );
    assert_eq!(
        decode_org_jwt(
            jwt["unsigned_token"].as_str().unwrap(),
            &jwks,
            now,
            issuer,
            audience
        ),
        Err(CredentialError::Malformed)
    );

    let access = &fixture["access_token"];
    let secret = access["secret"].as_str().unwrap();
    let artifact_id = access["artifact_id"].as_str().unwrap();
    let exp = DateTime::<Utc>::from_timestamp(access["expires_at_unix"].as_i64().unwrap(), 0)
        .expect("valid expiry");
    let viewer = access["viewer"].as_str().unwrap();
    let sees_private = access["viewer_sees_private"].as_bool().unwrap();

    let legacy_token = access["legacy_token"].as_str().unwrap();
    let empty_secret_token = mint_access_token("", artifact_id, exp);
    assert_eq!(mint_access_token(secret, artifact_id, exp), legacy_token);
    assert!(verify_access_token(
        Some(secret),
        legacy_token,
        artifact_id,
        now
    ));
    assert!(!verify_access_token(
        Some(""),
        legacy_token,
        artifact_id,
        now
    ));
    assert!(!verify_access_token(
        Some(""),
        &empty_secret_token,
        artifact_id,
        now
    ));
    assert!(!verify_access_token(None, legacy_token, artifact_id, now));
    assert!(!verify_access_token(
        Some(secret),
        legacy_token,
        artifact_id,
        exp
    ));

    let viewer_token = access["viewer_token"].as_str().unwrap();
    assert_eq!(
        mint_viewer_access_token(secret, artifact_id, exp, viewer, sees_private),
        viewer_token
    );
    let parsed_viewer =
        verified_token_viewer(Some(secret), viewer_token, artifact_id, now).expect("viewer token");
    assert_eq!(parsed_viewer.viewer.as_deref(), Some(viewer));
    assert_eq!(parsed_viewer.sees_private, sees_private);

    let tampered_access = access["tampered_token"].as_str().unwrap();
    assert!(!verify_access_token(
        Some(secret),
        tampered_access,
        artifact_id,
        now
    ));

    let event = &fixture["worker_event"];
    assert_eq!(
        events::sign(
            event["secret"].as_str().unwrap(),
            event["timestamp"].as_i64().unwrap(),
            event["body"].as_str().unwrap(),
        ),
        event["signature"].as_str().unwrap()
    );
}
