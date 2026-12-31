// Runs beside Caddyfile.dmz: a public artifact opens and nothing else answers.
import { request as httpRequest } from 'node:http';
import { request as httpsRequest } from 'node:https';

import {
    APP,
    TEAM,
    accessToken,
    artifactUrl,
    check,
    databaseToken,
    journey,
    request,
    state,
} from './lib.mjs';

const refused = [
    ['GET', '/'],
    ['GET', '/login'],
    ['POST', '/login'],
    ['GET', '/setup'],
    ['POST', '/setup'],
    ['GET', `/settings/teams/${TEAM}`],
    ['GET', `/${TEAM}/dashboard`],
    ['GET', '/mcp'],
    ['POST', '/mcp'],
    ['POST', '/oauth/token'],
    ['GET', '/oauth/authorize'],
    ['GET', '/.well-known/oauth-authorization-server'],
    ['GET', '/v1/artifacts'],
    ['POST', '/v1/artifacts'],
    ['POST', '/v1/internal/org-settings'],
    ['POST', '/internal/worker-events'],
    ['POST', '/webhooks/polis'],
    ['GET', `/sso/${TEAM}/login`],
    ['GET', '/up'],
    ['GET', '/healthz'],
    ['GET', '/a-route-nobody-has-written-yet'],
];

/**
 * Sends one request to the internet side and the same one straight to the
 * engine. The engine's answer shows that a refused credential was a good one.
 */
async function compare(url, headers = {}) {
    const { host, pathname, search } = new URL(url);
    const engine = await new Promise((resolve, reject) => {
        httpRequest(
            {
                host: 'engine',
                port: 8080,
                path: pathname + search,
                headers: { host, ...headers },
            },
            (response) => resolve(response.resume().statusCode),
        )
            .on('error', reject)
            .end();
    });

    return `engine ${engine}, internet ${(await fetch(url, { headers })).status}`;
}

await journey(async (open) => {
    const { publicPage, teamPage } = state;

    const page = await open();
    const answers = [];
    page.on('response', (response) => answers.push(response));
    await page.goto(`${APP}/a/${publicPage}`, { waitUntil: 'networkidle' });
    const frame = page
        .frames()
        .find((candidate) =>
            candidate.url().includes('artfct-sandbox.localhost'),
        );
    check(
        'a visitor opens a public artifact',
        await frame?.locator('body').innerText(),
        (text) => text?.includes('Clinics close at noon'),
    );
    check(
        'the page needs nothing the proxy refuses',
        answers
            .filter((answer) => answer.status() >= 400)
            .map(
                (answer) =>
                    `${answer.status()} ${answer.request().method()} ${answer.url()}`,
            ),
        (failures) => failures.length === 0,
    );
    check(
        'the app sets no cookie out here',
        (await page.context().cookies(APP)).map((cookie) => cookie.name),
        (names) => names.length === 0,
    );

    for (const [method, path] of refused) {
        check(
            `${method} ${path} is refused`,
            (await request(path, { method })).status,
            404,
        );
    }

    for (const path of [
        `/a/${publicPage}/open`,
        `/a/${publicPage}/download`,
        `/a/${publicPage}/../../login`,
        `/a/${publicPage}%2f..%2f..%2flogin`,
        `//login`,
    ]) {
        check(
            `GET ${path} is refused`,
            (await request(APP + path)).status,
            404,
        );
    }

    check(
        'POST to a public artifact is refused',
        (await request(`/a/${publicPage}`, { method: 'POST' })).status,
        404,
    );

    // The admin's real session, taken from the inside, is worth nothing here.
    const withSession = await request(`/a/${teamPage}`, {
        headers: {
            cookie: state.adminSession
                .map(({ name, value }) => `${name}=${value}`)
                .join('; '),
        },
    });
    check(
        'a team artifact stays closed even with a session',
        withSession.status,
        302,
    );
    check(
        'and no cookie comes back',
        withSession.headers.getSetCookie().length,
        0,
    );

    const origin = new URL(artifactUrl(teamPage)).origin;
    const teamUrl = artifactUrl(teamPage);
    const link = accessToken(teamPage, 1);
    check(
        'a team artifact page is refused',
        (await fetch(teamUrl)).status,
        403,
    );
    check(
        'a signed link to it is refused',
        await compare(`${teamUrl}?token=${link}`),
        'engine 200, internet 403',
    );
    check(
        'and so is the link with its parameter encoded',
        await compare(`${teamUrl}?%74oken=${link}`),
        'engine 200, internet 403',
    );
    check(
        'and its cookie',
        await compare(teamUrl, { cookie: `artfct_access=${link}` }),
        'engine 200, internet 403',
    );
    check(
        'and its token in a header',
        await compare(teamUrl, { authorization: `Bearer ${link}` }),
        'engine 200, internet 403',
    );

    const data = '/__artfct/db/notes';
    const read = await frame.evaluate(async (path) => {
        const headers = { 'X-Artfct-Db': '1' };
        const session = await (
            await fetch('/__artfct/db/session', { headers })
        ).json();
        headers.Authorization = `Bearer ${session.token}`;

        return {
            role: session.role,
            rows: await (await fetch(path, { headers })).text(),
            write: (
                await fetch(`${path}/first`, {
                    method: 'PUT',
                    headers: { ...headers, 'Content-Type': 'application/json' },
                    body: '{"text":"changed"}',
                })
            ).status,
        };
    }, data);
    check('a public page reads its data', read.rows, (rows) =>
        rows.includes('Open again on Monday'),
    );
    check('as a reader', read.role, 'reader');
    check('and cannot change it', read.write, 404);

    const db = { 'X-Artfct-Db': '1' };
    check(
        'a session for team data is refused, even with the cookie',
        await compare(`${origin}/__artfct/db/session`, {
            ...db,
            cookie: `artfct_access=${link}`,
        }),
        'engine 200, internet 403',
    );
    const member = `Bearer ${databaseToken(teamPage, '1', 'writer')}`;
    check(
        'a data token issued inside is refused',
        await compare(origin + data, { ...db, authorization: member }),
        'engine 200, internet 404',
    );

    // fetch joins repeated headers into one, so this needs a plain request.
    const anonymous = `Bearer ${databaseToken(publicPage, 'anon', 'reader')}`;

    for (const pair of [
        [member, anonymous],
        [anonymous, member],
    ]) {
        const status = await new Promise((resolve, reject) => {
            httpsRequest(
                origin + data,
                { headers: { ...db, authorization: pair } },
                (response) => resolve(response.resume().statusCode),
            )
                .on('error', reject)
                .end();
        });
        check('nor does it pass beside an anonymous one', status, 401);
    }

    check(
        'first-party fonts are served on an artifact host',
        (await fetch(`${origin}/__artfct/fonts/manrope.css`)).status,
        200,
    );
    check(
        'first-party fonts answer HEAD on an artifact host',
        (await fetch(`${origin}/__artfct/fonts/manrope.css`, { method: 'HEAD' }))
            .status,
        200,
    );
    check(
        'POST to first-party fonts is refused on an artifact host',
        (await fetch(`${origin}/__artfct/fonts/manrope.css`, { method: 'POST' }))
            .status,
        404,
    );
    check(
        'viewer runtime is served on an artifact host',
        (await fetch(`${origin}/__artfct/runtime.js`)).status,
        200,
    );
    check(
        'viewer runtime answers HEAD on an artifact host',
        (await fetch(`${origin}/__artfct/runtime.js`, { method: 'HEAD' }))
            .status,
        200,
    );
    check(
        'POST to viewer runtime is refused on an artifact host',
        (await fetch(`${origin}/__artfct/runtime.js`, { method: 'POST' }))
            .status,
        404,
    );
    check(
        'the API is refused on an artifact host',
        (await fetch(`${origin}/v1/artifacts`)).status,
        404,
    );
    check(
        'the app is refused on an artifact host',
        (await fetch(`${origin}/login`)).status,
        404,
    );
});
