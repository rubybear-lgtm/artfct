/**
 * The three Search Console calls the index watcher needs, without a client library.
 */

import { createSign } from 'node:crypto';

const TOKEN_URL = 'https://oauth2.googleapis.com/token';
const SCOPE = 'https://www.googleapis.com/auth/webmasters';

/**
 * Accepts the two credential files Google issues: a service account key, or an
 * `authorized_user` file holding a refresh token.
 *
 * @param {string} credentialsJson
 * @param {typeof fetch} fetchImpl
 * @param {Date} now
 */
export async function accessToken(credentialsJson, fetchImpl, now = new Date()) {
    let credentials;

    try {
        credentials = JSON.parse(credentialsJson);
    } catch {
        // The parser's own message can quote the input, which is a secret.
        throw new Error('GSC_CREDENTIALS_JSON is not valid JSON.');
    }

    const grant =
        credentials.type === 'authorized_user'
            ? {
                  grant_type: 'refresh_token',
                  client_id: credentials.client_id,
                  client_secret: credentials.client_secret,
                  refresh_token: credentials.refresh_token,
              }
            : {
                  grant_type: 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                  assertion: signedAssertion(credentials, now),
              };

    const response = await fetchImpl(TOKEN_URL, {
        method: 'POST',
        body: new URLSearchParams(grant),
    });

    if (!response.ok) {
        throw new Error(`Google refused the credentials (HTTP ${response.status}).`);
    }

    return (await response.json()).access_token;
}

/**
 * @param {{ client_email: string, private_key: string }} credentials
 * @param {Date} now
 */
function signedAssertion(credentials, now) {
    const issuedAt = Math.floor(now.getTime() / 1000);
    const encode = (value) => Buffer.from(JSON.stringify(value)).toString('base64url');
    const unsigned = `${encode({ alg: 'RS256', typ: 'JWT' })}.${encode({
        iss: credentials.client_email,
        scope: SCOPE,
        aud: TOKEN_URL,
        iat: issuedAt,
        exp: issuedAt + 3600,
    })}`;

    return `${unsigned}.${createSign('RSA-SHA256').update(unsigned).sign(credentials.private_key, 'base64url')}`;
}

/**
 * @param {{ token: string, siteUrl: string, fetchImpl: typeof fetch }} options
 */
export function searchConsole({ token, siteUrl, fetchImpl }) {
    const sitemapUrl = (loc) =>
        `https://www.googleapis.com/webmasters/v3/sites/${encodeURIComponent(siteUrl)}/sitemaps/${encodeURIComponent(loc)}`;

    const call = async (url, init = {}) =>
        fetchImpl(url, {
            ...init,
            headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
        });

    return {
        /** @param {string} loc */
        async sitemap(loc) {
            const response = await call(sitemapUrl(loc));

            if (response.status === 404) {
                return null;
            }

            if (!response.ok) {
                throw new Error(`Reading the sitemap status returned HTTP ${response.status}.`);
            }

            return response.json();
        },

        /** @param {string} loc */
        async submitSitemap(loc) {
            const response = await call(sitemapUrl(loc), { method: 'PUT' });

            if (!response.ok) {
                throw new Error(`Submitting the sitemap returned HTTP ${response.status}.`);
            }
        },

        /** @param {string} loc */
        async inspect(loc) {
            const response = await call(
                'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
                { method: 'POST', body: JSON.stringify({ inspectionUrl: loc, siteUrl }) },
            );
            const status = response.ok
                ? (await response.json()).inspectionResult?.indexStatusResult
                : null;

            if (!status) {
                throw new Error(`Inspecting a URL returned HTTP ${response.status}.`);
            }

            return status;
        },
    };
}
