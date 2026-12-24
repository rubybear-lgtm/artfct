// Runs beside Caddyfile.dmz: a public artifact opens and nothing else answers.
import {
    APP,
    TEAM,
    accessToken,
    artifactUrl,
    check,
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
    check(
        'a team artifact page needs a signed link',
        (await fetch(artifactUrl(teamPage))).status,
        403,
    );
    check(
        'a signed link works',
        (await fetch(artifactUrl(teamPage, accessToken(teamPage, 1)))).status,
        200,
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
