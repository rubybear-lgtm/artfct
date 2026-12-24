// Regulated Mode, turned on over data that was already there.
import {
    APP,
    artifactUrl,
    check,
    connectTool,
    journey,
    mcp,
    publish,
    request,
    continueAsAdmin,
    state,
} from './lib.mjs';

await journey(async (open) => {
    const { publicPage } = state;

    check(
        'a page that was public is refused to a visitor',
        (await fetch(artifactUrl(publicPage))).status,
        403,
    );
    check(
        'its viewer sends a visitor to sign in',
        (await request(`/a/${publicPage}`)).status,
        302,
    );

    const html = await (await request('/login')).text();
    check(
        'the sign-in page loads nothing from another host',
        [
            ...html.matchAll(
                /(?:src|href)="(https?:\/\/[^"]+)"|url\("?(https?:\/\/[^")]+)/g,
            ),
        ]
            .map((match) => match[1] ?? match[2])
            .filter((url) => !url.startsWith(APP)),
        (urls) => urls.length === 0,
    );

    const admin = await open();
    await continueAsAdmin(admin);
    await connectTool(admin);
    check(
        'an access token lasts 15 minutes at most',
        state.accessTokenSeconds,
        (seconds) => seconds > 0 && seconds <= 900,
    );

    const files = [{ path: 'index.html', content: '<h1>no</h1>' }];
    const shared = await mcp('deploy_artifact', {
        title: 'Public page',
        sharing: 'public',
        files,
    });
    check(
        'publishing to the public is refused',
        shared.text,
        (text) => !/"id":"[a-z0-9]{13}"/.test(text) && /public/i.test(text),
    );

    state.audited = await publish('Audited page', 'Read by the team.');
    await admin.setExtraHTTPHeaders({ 'x-forwarded-for': '203.0.113.77' });
    await admin.goto(`${APP}/a/${state.audited}`, { waitUntil: 'networkidle' });
    const frame = admin
        .frames()
        .find((candidate) =>
            candidate.url().includes('artfct-sandbox.localhost'),
        );
    check(
        'a teammate reads a team artifact',
        await frame?.locator('body').innerText(),
        (text) => text?.includes('Read by the team'),
    );
});
