// Deactivating a person in the directory ends every kind of access they had.
import {
    APP,
    TEAM,
    accessToken,
    artifactUrl,
    check,
    connectTool,
    journey,
    mcp,
    post,
    publish,
    signInWithPassword,
    signInWithSso,
    sql,
    state,
    until,
} from './lib.mjs';

await journey(async (open) => {
    const link = artifactUrl(
        state.summary,
        accessToken(state.summary, state.user),
    );
    const opens = async () => (await fetch(link)).status;
    const page = await open();
    await page.context().addCookies(state.cookies);
    const visit = async () => {
        await page.goto(`${APP}/${TEAM}/dashboard`).catch(() => {});

        return new URL(page.url()).pathname;
    };

    check('before: MCP answers', (await mcp('get_connection')).status, 200);
    check('before: the artifact link opens', await opens(), 200);
    check(
        'before: the browser is signed in',
        await visit(),
        (path) => !path.startsWith('/login'),
    );

    const answer = await fetch(`${state.scim}/Users/${state.scimUser}`, {
        method: 'PATCH',
        headers: {
            authorization: `Bearer ${state.scimToken}`,
            'content-type': 'application/scim+json',
        },
        body: JSON.stringify({
            schemas: ['urn:ietf:params:scim:api:messages:2.0:PatchOp'],
            Operations: [{ op: 'replace', path: 'active', value: false }],
        }),
    });
    check('the directory deactivates the person', answer.status, 200);
    check(
        'the account is deactivated',
        await until(
            () =>
                sql(
                    `select deactivated_at is not null from users where id=${state.user}`,
                ) === 't',
        ),
        true,
    );
    await until(async () => (await opens()) !== 200, 20);

    check('after: MCP refuses', (await mcp('get_connection')).status, 401);
    check('after: the same artifact link is refused', await opens(), 403);
    check(
        'after: the refresh token is refused',
        (
            await post('/oauth/token', {
                grant_type: 'refresh_token',
                refresh_token: state.refreshToken,
                client_id: state.client,
            })
        ).status,
        400,
    );
    check('after: the browser is signed out', await visit(), (path) =>
        path.startsWith('/login'),
    );

    const again = await open();
    await signInWithSso(again, 'nina');
    await again.waitForLoadState('networkidle');
    await again.goto(`${APP}/${TEAM}/dashboard`).catch(() => {});
    check(
        'after: SSO does not let them back in',
        new URL(again.url()).pathname,
        '/login',
    );

    const admin = await open();
    await signInWithPassword(admin);
    check('the admin still signs in with a password', true, true);
    state.adminSession = await admin.context().cookies(APP);
    await connectTool(admin);
    const rows = (text) => ({
        collections: { notes: {} },
        seed: [{ collection: 'notes', doc_id: 'first', body: { text } }],
    });
    state.publicPage = await publish(
        'Public notice',
        'Clinics close at noon on Friday.',
        'public',
        rows('Open again on Monday'),
    );
    state.teamPage = await publish(
        'Team plan',
        'Move the booking desk in May.',
        'team',
        rows('Budget is not approved'),
    );

    const note = { id: state.teamPage, collection: 'notes', doc_id: 'second' };
    await mcp('db_set', { ...note, data: { text: 'Ask about parking' } });
    check(
        'an AI tool reads back the data it wrote',
        (await mcp('db_get', note)).text,
        (text) => text.includes('Ask about parking'),
    );
});
