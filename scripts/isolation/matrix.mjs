// Phase 3: the route-driven matrix and its coverage guard.
//
// Laravel: every route with a {team} (or {current_team}) parameter is attacked
// automatically, by a signed-in user who is not a member, so a new team route
// is covered the moment it exists. Every other route must be classified in
// route-classification.json by how it is protected, and the class's own check
// is run. A route that is missing from the file (or a stale entry) fails.
//
// The operator console (every route at /ops or under /ops/) is never a team
// route, even where its URI carries {team}: it is split out first, must be
// classified `staff`, and is attacked signed out and as a signed-in user who
// is not staff. Both must be answered with a plain 404.
//
// Worker: every /v1 and /p path in openapi/artfct.yaml is attacked with the
// other team's credentials against the first team's real ids, by a rule on the
// path. A path no rule recognises fails, so it cannot slip in unchecked.
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { artisan, authed, check, laravel, worker } from './lib.mjs';

const TEAM_PARAMS = ['{team}', '{current_team}'];

/** The operator console (spec 17): `/ops` itself and everything under it. */
const isStaffRoute = (route) =>
    route.uri === '/ops' || route.uri.startsWith('/ops/');

const classificationFile = JSON.parse(
    readFileSync(
        new URL('./route-classification.json', import.meta.url),
        'utf8',
    ),
);
const classification = classificationFile.laravel;
const teamExceptions = Object.keys(classificationFile.team_exceptions).filter(
    (k) => !k.startsWith('_'),
);

function laravelRoutes() {
    const routes = [];

    for (const route of JSON.parse(artisan(['route:list', '--json']))) {
        for (const method of route.method
            .split('|')
            .filter((m) => m !== 'HEAD')) {
            routes.push({
                method,
                uri:
                    route.uri === '/'
                        ? '/'
                        : `/${route.uri.replace(/^\//, '')}`,
            });
        }
    }

    return routes;
}

/** The (method, path, x-status) of every operation in the OpenAPI contract, read line by line so CI needs no YAML library. */
function openapiPaths() {
    const operations = [];
    let inPaths = false;
    let path = null;
    let current = null;

    for (const line of readFileSync('openapi/artfct.yaml', 'utf8').split(
        '\n',
    )) {
        if (/^\S/.test(line)) {
            inPaths = line.startsWith('paths:');
            path = null;
            continue;
        }

        if (!inPaths) {
            continue;
        }

        const pathMatch = line.match(/^ {2}(\/\S*):\s*$/);

        if (pathMatch) {
            path = pathMatch[1];
            current = null;
            continue;
        }

        const methodMatch =
            path && line.match(/^ {4}(get|post|put|patch|delete):\s*$/);

        if (methodMatch) {
            current = {
                method: methodMatch[1].toUpperCase(),
                path,
                status: '',
            };
            operations.push(current);
            continue;
        }

        const statusMatch = current && line.match(/^ {6}x-status:\s*(\S+)/);

        if (statusMatch) {
            current.status = statusMatch[1];
        }
    }

    return operations;
}

const fill = (template, values) =>
    template.replace(/\{([^}]+)\}/g, (_, name) => values[name] ?? '1');

async function plain(method, url, { token, headers = {}, body } = {}) {
    return fetch(url, {
        method,
        redirect: 'manual',
        headers: {
            Accept: 'application/json',
            ...(body === undefined
                ? {}
                : { 'Content-Type': 'application/json' }),
            ...(token ? authed(token) : {}),
            ...headers,
        },
        body: ['GET', 'DELETE'].includes(method) ? undefined : (body ?? '{}'),
    });
}

export async function matrix(world) {
    const { bob, b, slugA, idA, slugV, idV, victimIds, a } = world;

    // ── Laravel ──────────────────────────────────────────────────────────────
    const routes = laravelRoutes();
    const staff = routes.filter(isStaffRoute);
    const rest = routes.filter((r) => !isStaffRoute(r));
    const team = rest.filter((r) => TEAM_PARAMS.some((p) => r.uri.includes(p)));
    const other = rest.filter(
        (r) => !TEAM_PARAMS.some((p) => r.uri.includes(p)),
    );

    const known = new Set(Object.keys(classification));
    const present = new Set(
        other.map((r) =>
            `${r.method} ${r.uri.replace(/^\//, '')}`.replace(/ $/, ''),
        ),
    );
    // The home page is the only route whose URI is "/" itself.
    const key = (r) =>
        r.uri === '/' ? `${r.method} /` : `${r.method} ${r.uri.slice(1)}`;
    const classified = [...other, ...staff];
    const unclassified = classified.filter((r) => !known.has(key(r))).map(key);
    const stale = [...known].filter(
        (k) =>
            !classified.some((r) => key(r) === k) &&
            // A production build does not register these at all.
            !(process.env.SUITE_PASSWORD && classification[k] === 'dev-only'),
    );
    check(
        'every non-team Laravel route is classified',
        unclassified.length === 0,
        `unclassified: ${unclassified.join(', ')}`,
    );
    check(
        'the route classification has no stale entries',
        stale.length === 0,
        `stale: ${stale.join(', ')}`,
    );
    void present;

    const notStaff = staff
        .filter((r) => classification[key(r)] !== 'staff')
        .map(key);
    check(
        'every /ops route is classified staff',
        notStaff.length === 0,
        `not staff: ${notStaff.join(', ')}`,
    );
    const strayStaff = Object.entries(classification)
        .filter(
            ([routeKey, cls]) =>
                cls === 'staff' && !/^[A-Z]+ ops(\/|$)/.test(routeKey),
        )
        .map(([routeKey]) => routeKey);
    check(
        'only /ops routes are classified staff',
        strayStaff.length === 0,
        `outside /ops: ${strayStaff.join(', ')}`,
    );
    check(
        `the matrix found ${staff.length} /ops routes`,
        staff.length > 0,
        'none registered',
    );

    const values = {
        team: slugV,
        current_team: slugV,
        artifactId: idV,
        collection: victimIds.collection,
        connection: victimIds.connection,
        token: victimIds.token,
        user: victimIds.alice,
        path: 'x',
    };

    for (const route of team) {
        const response = await bob.request(fill(route.uri, values), {
            method: route.method,
            json: ['GET', 'DELETE'].includes(route.method) ? undefined : {},
            headers: {
                Accept:
                    route.method === 'GET' ? 'text/html' : 'application/json',
            },
        });
        const routeKey = `${route.method} ${route.uri.replace(/^\//, '')}`;
        const allowed = teamExceptions.includes(routeKey)
            ? [302, 404]
            : [403, 404];
        const body = teamExceptions.includes(routeKey)
            ? (await response.text()).slice(0, 4000)
            : '';
        check(
            `matrix: non-member bob is refused ${route.method} ${route.uri}${allowed.includes(302) ? ' (SSO sign-in: redirect only)' : ''}`,
            allowed.includes(response.status) &&
                !body.includes(slugV + '-secret') &&
                !body.includes(idV),
            `got ${response.status}`,
        );
    }

    check(
        `the matrix attacked ${team.length} team routes`,
        team.length >= 40,
        `only ${team.length}`,
    );
    const missingExceptions = teamExceptions.filter(
        (k) =>
            !team.some((r) => `${r.method} ${r.uri.replace(/^\//, '')}` === k),
    );
    check(
        'every team-route exception still exists',
        missingExceptions.length === 0,
        `gone: ${missingExceptions.join(', ')}`,
    );

    // The class checks for everything that is not a team route.
    const anonymous = (r) =>
        plain(r.method, `${laravel}${fill(r.uri, values)}`);

    for (const route of other) {
        const cls = classification[key(route)];

        if (cls === 'user') {
            const response = await anonymous(route);
            check(
                `class user: anonymous is refused ${route.method} ${route.uri}`,
                [302, 401, 403, 419].includes(response.status),
                `got ${response.status}`,
            );
        } else if (cls === 'token') {
            const response = await anonymous(route);
            check(
                `class token: no bearer is refused ${route.method} ${route.uri}`,
                [401, 403, 405].includes(response.status),
                `got ${response.status}`,
            );
        } else if (cls === 'mcp-oauth') {
            const call = (name) =>
                plain(route.method, `${laravel}${route.uri}`, {
                    body: JSON.stringify({
                        jsonrpc: '2.0',
                        id: 1,
                        method: 'tools/call',
                        params: { name },
                    }),
                });

            const signIn = await call('get_connection');
            const { result } = await signIn.json();
            check(
                `class mcp-oauth: anonymous sign-in gets an OAuth challenge ${route.uri}`,
                signIn.status === 200 &&
                    result?.isError === true &&
                    result?._meta?.['mcp/www_authenticate']?.length > 0 &&
                    result.structuredContent === undefined,
                `got ${signIn.status}`,
            );

            const protectedCall = await call('search_artifacts');
            await protectedCall.arrayBuffer();
            check(
                `class mcp-oauth: anonymous protected call is refused ${route.uri}`,
                protectedCall.status === 401,
                `got ${protectedCall.status}`,
            );
        } else if (cls === 'signed') {
            const response = await anonymous(route);
            check(
                `class signed: unsigned is refused ${route.method} ${route.uri}`,
                response.status >= 400 && response.status < 500,
                `got ${response.status}`,
            );
        } else if (cls === 'member' || cls === 'browser') {
            // Scoped to one artifact: signed out is refused, and so is a
            // signed-in user of another team, with the victim artifact's id.
            const signedOut = await anonymous(route);
            check(
                `class ${cls}: anonymous is refused ${route.method} ${route.uri}`,
                [302, 401, 403, 419].includes(signedOut.status),
                `got ${signedOut.status}`,
            );
            await signedOut.arrayBuffer();

            const outsider = await bob.request(fill(route.uri, values), {
                method: route.method,
                json: ['GET', 'DELETE'].includes(route.method) ? undefined : {},
                headers: {
                    Accept:
                        route.method === 'GET'
                            ? 'text/html'
                            : 'application/json',
                },
            });
            // The refusal page may repeat the requested URL, id included, so
            // the leak to look for is the victim's title and content.
            const outsiderBody = await outsider.text();
            check(
                `class ${cls}: another team's user is refused ${route.method} ${route.uri}`,
                [403, 404].includes(outsider.status) &&
                    !outsiderBody.includes('isolation probe') &&
                    !outsiderBody.includes(slugV + '-secret'),
                `got ${outsider.status}`,
            );

            if (cls === 'browser') {
                // Alice's own valid token for team A, on an artifact of A she
                // may open: the refusal is the browser-only rule, not membership.
                const bearer = await plain(
                    route.method,
                    `${laravel}${fill(route.uri, { ...values, artifactId: idA })}`,
                    { token: a.token, body: '{}' },
                );
                const location = bearer.headers.get('location') ?? '';
                check(
                    `class browser: a member's API token is refused ${route.method} ${route.uri}`,
                    [302, 401, 403, 419].includes(bearer.status) &&
                        !location.includes('/review'),
                    `got ${bearer.status}${location ? ` to ${location}` : ''}`,
                );
                await bearer.arrayBuffer();
            }
        } else if (cls === 'public' && route.method === 'GET') {
            const response = await anonymous(route);
            check(
                `class public: anonymous GET does not error ${route.uri}`,
                response.status < 500,
                `got ${response.status}`,
            );
        }
    }

    // The operator console must not reveal that it exists: a signed-out visitor
    // and a signed-in user who is not staff get the same plain 404 as an unknown
    // URL, on every method, with no redirect.
    for (const route of staff) {
        if (classification[key(route)] !== 'staff') {
            continue;
        }

        const path = fill(route.uri, { ...values, team: slugA });
        const hasBody = !['GET', 'DELETE'].includes(route.method);
        const signedOut = await plain(route.method, `${laravel}${path}`);
        check(
            `class staff: anonymous gets 404 ${route.method} ${route.uri}`,
            signedOut.status === 404 && !signedOut.headers.has('location'),
            `got ${signedOut.status}${signedOut.headers.get('location') ? ` to ${signedOut.headers.get('location')}` : ''}`,
        );
        // Node 22's fetch asserts when a response body is left unread.
        await signedOut.arrayBuffer();

        const signedIn = await bob.request(path, {
            method: route.method,
            json: hasBody ? {} : undefined,
            headers: {
                Accept:
                    route.method === 'GET' ? 'text/html' : 'application/json',
            },
        });
        check(
            `class staff: non-staff bob gets 404 ${route.method} ${route.uri}`,
            signedIn.status === 404 && !signedIn.headers.has('location'),
            `got ${signedIn.status}${signedIn.headers.get('location') ? ` to ${signedIn.headers.get('location')}` : ''}`,
        );
        await signedIn.arrayBuffer();
    }

    // The artifact viewer (RUB-438 / RUB-439) names an artifact without a
    // team: bob, signed in to his own team, must get the same 404 a missing
    // artifact gets for the victim's id, and never its content. A signed-out
    // visitor gets the sign-in redirect instead, with the same non-oracle
    // body.
    for (const [method, path] of [
        ['GET', `/a/${idV}`],
        ['GET', `/a/${idV}/download`],
        ['PATCH', `/a/${idV}/sharing`],
    ]) {
        const response = await bob.request(path, {
            method,
            json: method === 'GET' ? undefined : { sharing: 'public' },
            headers: {
                Accept: method === 'GET' ? 'text/html' : 'application/json',
            },
        });
        const body = (await response.text()).slice(0, 4000);
        check(
            `viewer: bob cannot reach the victim's artifact ${method} ${path}`,
            response.status === 404 && !body.includes(slugV + '-secret'),
            `got ${response.status}`,
        );
    }

    const anonymousViewer = await plain('GET', `${laravel}/a/${idV}`, {
        headers: { Accept: 'text/html' },
    });
    const anonymousViewerBody = (await anonymousViewer.text()).slice(0, 4000);
    check(
        "viewer: a signed-out visitor is sent to sign in, never shown the victim's artifact",
        [302, 303].includes(anonymousViewer.status) &&
            (anonymousViewer.headers.get('location') ?? '').includes(
                '/login',
            ) &&
            !anonymousViewerBody.includes('isolation probe') &&
            !anonymousViewerBody.includes(idV),
        `got ${anonymousViewer.status}`,
    );

    // Token routes that take another team's id: bob's token, the victim's id.
    const foreignCollection = await plain(
        'POST',
        `${laravel}/api/collections/${victimIds.collection}/artifacts`,
        { token: b.token, body: JSON.stringify({ artifact_id: idV }) },
    );
    check(
        "token route: bob's token cannot add to the victim's collection",
        [403, 404].includes(foreignCollection.status),
        `got ${foreignCollection.status}`,
    );

    // ── Worker ───────────────────────────────────────────────────────────────
    const sha = createHash('sha256')
        .update(`<h1>acme secret ${world.run ?? ''}</h1>`)
        .digest('hex');
    void sha;
    const operations = openapiPaths().filter(
        (o) => o.path.startsWith('/v1/') || o.path.startsWith('/p/'),
    );
    const attackValues = {
        org: slugA,
        id: idA,
        sha256: '0'.repeat(64),
        path: 'index.html',
    };
    const handled = [];

    for (const op of operations) {
        const url = `${worker}${fill(op.path, attackValues)}`;
        let rule;
        let expected;
        let token = b.token;

        if (op.path.startsWith('/v1/internal/')) {
            rule = 'internal';
            expected = [401, 403, 404];
        } else if (op.path.startsWith('/v1/orgs/{org}/')) {
            rule = 'org';
            expected = [403, 404];
        } else if (op.path === '/v1/artifacts' && op.method === 'POST') {
            rule = 'own-org';
        } else if (op.path === '/v1/artifacts' || op.path === '/v1/search') {
            rule = op.status === 'unimplemented' ? 'unimplemented' : null;
        } else if (op.path.startsWith('/v1/artifacts/{id}')) {
            rule = 'artifact';
            expected = [403, 404];
        } else if (op.path.startsWith('/v1/public/artifacts/')) {
            // Unauthenticated public read: an id that is not a live public
            // permanent artifact is the same 404 here as everywhere else.
            rule = 'public-read';
            expected = [404];
        } else if (op.path.startsWith('/v1/blobs/{sha256}')) {
            rule = 'blob';
            expected = [403, 404];
        } else if (op.path.startsWith('/p/{id}')) {
            rule = 'serve';
            expected = [401, 403, 404];
        } else {
            rule = null;
        }

        handled.push({ op, rule });

        if (!rule) {
            check(
                `every Worker path has a rule: ${op.method} ${op.path}`,
                false,
                'no rule recognises this path',
            );
            continue;
        }

        if (!expected) {
            continue;
        }

        const validBodies = {
            'PATCH /v1/orgs/{org}/artifacts/{id}': JSON.stringify({
                revoked_at: '2026-01-01T00:00:00Z',
            }),
        };
        const body =
            op.method === 'PUT'
                ? 'x'
                : ['GET', 'DELETE'].includes(op.method)
                  ? undefined
                  : (validBodies[`${op.method} ${op.path}`] ?? '{}');
        const withBob = await fetch(url, {
            method: op.method,
            redirect: 'manual',
            headers: {
                ...(token ? authed(token) : {}),
                ...(body && body.startsWith('{')
                    ? { 'Content-Type': 'application/json' }
                    : {}),
            },
            body,
        });
        check(
            `worker matrix: bob is refused ${op.method} ${op.path} (${rule})`,
            expected.includes(withBob.status),
            `got ${withBob.status}`,
        );

        if (rule === 'internal') {
            const bare = await fetch(url, {
                method: op.method,
                redirect: 'manual',
                body,
            });
            check(
                `worker matrix: no credential is refused ${op.method} ${op.path} (${rule})`,
                expected.includes(bare.status),
                `got ${bare.status}`,
            );
        }
    }

    check(
        `the Worker matrix covered ${handled.filter((h) => h.rule).length} of ${operations.length} contract operations`,
        handled.every((h) => h.rule),
    );

    // alice's data is intact after the whole matrix.
    const intact = await fetch(`${worker}/p/${idA}`, {
        headers: authed(a.token),
    });
    check(
        "alice's artifact is intact after the matrix",
        intact.status === 200,
        `got ${intact.status}`,
    );
    void bob;
}
