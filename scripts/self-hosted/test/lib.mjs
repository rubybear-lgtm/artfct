// Shared by the browser journeys that scripts/self-hosted-local.sh runs beside a
// proxy. State that one journey hands to the next is kept in /state.
import { execFileSync } from 'node:child_process';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';

import { chromium } from 'playwright-core';

const env = process.env;
export const APP = env.APP_URL;
export const PASSWORD = 'correct horse battery';
export const ADMIN = 'ada@example.com';
export const TEAM = 'acme-health';

const STATE_FILE = '/state/state.json';
export const state = existsSync(STATE_FILE)
    ? JSON.parse(readFileSync(STATE_FILE, 'utf8'))
    : {};

export function check(name, actual, expected) {
    const passed =
        typeof expected === 'function' ? expected(actual) : actual === expected;
    console.log(
        `${passed ? 'ok  ' : 'FAIL'} ${name}${passed ? '' : ` (got ${JSON.stringify(actual)?.slice(0, 400)})`}`,
    );

    if (!passed) {
        throw new Error(name);
    }
}

export async function until(read, attempts = 80) {
    let value;

    for (let attempt = 0; attempt < attempts && !value; attempt += 1) {
        value = await read();

        if (!value) {
            await new Promise((resolve) => setTimeout(resolve, 500));
        }
    }

    return value;
}

export function sql(query) {
    return execFileSync(
        'psql',
        [
            '-h',
            env.DB_HOST,
            '-U',
            env.DB_USERNAME,
            env.DB_DATABASE,
            '-Atc',
            query,
        ],
        { env: { ...env, PGPASSWORD: env.DB_PASSWORD }, encoding: 'utf8' },
    ).trim();
}

export function request(path, options = {}) {
    return fetch(new URL(path, APP), { redirect: 'manual', ...options });
}

const json = (body) => ({
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify(body),
});
export const post = (path, body) => request(path, json(body));

export function artifactUrl(id, token = '') {
    return `https://${TEAM}--${id}${env.ARTFCT_ARTIFACT_ORIGIN_SUFFIX}/p/${id}/${token && `?token=${token}`}`;
}

/** A link like the ones the app signs for a teammate. */
export function accessToken(id, user) {
    const claims = `${id}.${Math.floor(Date.now() / 1000) + 600}.${user}.m`;
    const signature = createHmac('sha256', env.ARTFCT_ARTIFACT_TOKEN_SECRET)
        .update(claims)
        .digest('hex');

    return `${claims}.${signature}`;
}

/** A database token like the ones the engine gives a page for five minutes. */
export function databaseToken(id, user, role) {
    const expiry = Math.floor(Date.now() / 1000) + 300;
    const signature = createHmac('sha256', env.ARTFCT_ARTIFACT_TOKEN_SECRET)
        .update(`db.${id}.${expiry}.${user}.${role}`)
        .digest('hex');

    return `${expiry}.${user}.${role}.${signature}`;
}

export async function mcp(tool, args = {}) {
    const response = await request('/mcp', {
        method: 'POST',
        headers: {
            'content-type': 'application/json',
            accept: 'application/json, text/event-stream',
            authorization: `Bearer ${state.accessToken}`,
            ...(state.session && { 'mcp-session-id': state.session }),
        },
        body: JSON.stringify({
            jsonrpc: '2.0',
            id: 1,
            ...(tool === 'initialize'
                ? {
                      method: 'initialize',
                      params: {
                          protocolVersion: '2025-06-18',
                          capabilities: {},
                          clientInfo: { name: 'journey', version: '1' },
                      },
                  }
                : {
                      method: 'tools/call',
                      params: { name: tool, arguments: args },
                  }),
        }),
    });
    const body = await response.text();
    state.session = response.headers.get('mcp-session-id') ?? state.session;

    try {
        const message = JSON.parse(
            body.startsWith('{')
                ? body
                : body
                      .split('\n')
                      .find((line) => line.startsWith('data:'))
                      .slice(5),
        );

        return {
            status: response.status,
            text: message.result?.content?.[0]?.text ?? body,
        };
    } catch {
        return { status: response.status, text: body };
    }
}

const path = (page) => new URL(page.url()).pathname;

/** Fills in the first-run page. */
export async function setUp(page) {
    await page.goto(`${APP}/login`);
    check('a fresh deployment opens setup', path(page), '/setup');

    const submit = async (token) => {
        const fields = {
            setup_token: token,
            organization: 'Acme Health',
            name: 'Ada Admin',
            email: ADMIN,
            password: PASSWORD,
            password_confirmation: PASSWORD,
        };

        for (const [id, value] of Object.entries(fields)) {
            await page.fill(`#${id}`, value);
        }

        await page.click('button[type=submit]');
    };

    await submit('not-the-setup-token');
    await page.waitForSelector('#setup_token-error');
    check(
        'a wrong setup token creates nobody',
        sql('select count(*) from users'),
        '0',
    );
    await submit(process.env.ARTFCT_SETUP_TOKEN);
    await page.waitForURL(new RegExp(TEAM));
    check('setup signs the admin in', path(page), (value) =>
        value.includes(TEAM),
    );
    check('setup closes', (await request('/setup')).status, 302);
}

/** Picks up the admin's session, because an account gets five sign-ins a minute. */
export async function continueAsAdmin(page) {
    await page.context().addCookies(state.adminSession);
}

/** Registers an AI tool and approves it on the consent page, as a person would. */
export async function connectTool(page) {
    const redirect = 'http://127.0.0.1:55999/callback';
    const client = await (
        await post('/oauth/register', {
            client_name: 'Journey',
            redirect_uris: [redirect],
            grant_types: ['authorization_code', 'refresh_token'],
            response_types: ['code'],
            token_endpoint_auth_method: 'none',
        })
    ).json();
    const verifier = randomBytes(48).toString('base64url');
    let code;
    const callback = createServer((incoming, response) => {
        code ??= new URL(incoming.url, redirect).searchParams.get('code');
        response.end('ok');
    }).listen(55999, '127.0.0.1');

    await page.goto(
        `${APP}/oauth/authorize?${new URLSearchParams({
            client_id: client.client_id,
            redirect_uri: redirect,
            response_type: 'code',
            scope:
                client.scope ??
                'artifacts:read artifacts:deploy data:read data:write',
            state: 's',
            code_challenge: createHash('sha256')
                .update(verifier)
                .digest('base64url'),
            code_challenge_method: 'S256',
        })}`,
    );
    await page
        .getByRole('button', { name: /^(approve|allow|connect)/i })
        .first()
        .click();
    await until(() => code);
    callback.close();

    const exchange = await post('/oauth/token', {
        grant_type: 'authorization_code',
        code,
        client_id: client.client_id,
        redirect_uri: redirect,
        code_verifier: verifier,
    });
    const answer = await exchange.text();
    check(
        'the approval is exchanged for a token',
        exchange.ok || `${exchange.status} ${answer}`,
        true,
    );
    const tokens = JSON.parse(answer);
    Object.assign(state, {
        client: client.client_id,
        accessToken: tokens.access_token,
        accessTokenSeconds: tokens.expires_in,
        session: undefined,
        refreshToken: tokens.refresh_token,
    });
    check(
        'an AI tool connects over MCP',
        (await mcp('initialize')).status,
        200,
    );
}

/** Publishes a page whose text exists only after its script has run. */
export async function publish(title, text, sharing = 'team', db = undefined) {
    const script = `
        const add = (line) => document.body.append(Object.assign(document.createElement('p'), { textContent: line }));
        add(${JSON.stringify(text)});
        fetch('https://example.com/').then(() => add('outbound reached'), () => add('outbound blocked'));
    `;
    const result = await mcp('deploy_artifact', {
        title,
        sharing,
        db,
        files: [
            {
                path: 'index.html',
                content: `<!doctype html><title>${title}</title><body><script src="app.js"></script></body>`,
            },
            { path: 'app.js', content: script },
        ],
    });
    let id;

    try {
        id = JSON.parse(result.text).id;
    } catch {
        // The check below reports the answer.
    }

    check(`publish "${title}" (${sharing})`, id ?? result.text, (value) =>
        /^[a-z0-9]{13}$/.test(value),
    );

    return id;
}

export function indexedText(id) {
    return until(() =>
        sql(
            `select rendered||'|'||extracted_text from artifact_index_entries where artifact_id='${id}'`,
        ),
    );
}

export async function search(query) {
    const result = JSON.parse((await mcp('search_artifacts', { query })).text);

    return (result.results ?? result.artifacts ?? result).map(
        (artifact) => artifact.title,
    );
}

export async function signInAtProvider(page, person) {
    await page.waitForURL(/idp\.localhost/);
    await page.locator('input[name=username], #username').first().fill(person);
    await page
        .locator('button[type=submit], input[type=submit]')
        .first()
        .click();
}

export async function signInWithSso(page, person) {
    await page.goto(`${APP}/login`);
    await page.getByText('Continue with Acme Health').click();
    await signInAtProvider(page, person);
}

export async function signInWithPassword(page) {
    await page.goto(`${APP}/login`);
    await page.fill('#email', ADMIN);
    await page.fill('#password', PASSWORD);
    await page.getByRole('button', { name: 'Log in with password' }).click();
    await page.waitForURL(new RegExp(TEAM));
}

export async function journey(run) {
    const browser = await chromium.launch();
    const open = async () => {
        const context = await browser.newContext({ ignoreHTTPSErrors: true });
        const page = await context.newPage();
        page.setDefaultTimeout(20000);
        page.on('pageerror', (error) => {
            console.log(`FAIL page error: ${error.message}`);
            process.exitCode = 1;
        });

        return page;
    };

    try {
        await run(open);
        writeFileSync(STATE_FILE, JSON.stringify(state));
    } catch (error) {
        console.log(
            `STOPPED ${error.message.slice(0, 1500)} ${error.cause ?? ''}`,
        );
        process.exitCode = 1;

        for (const context of browser.contexts()) {
            for (const page of context.pages()) {
                console.log(`at ${page.url()}`);
                await page
                    .screenshot({ path: '/state/failure.png', fullPage: true })
                    .catch(() => {});
            }
        }
    }

    await browser.close();
}
