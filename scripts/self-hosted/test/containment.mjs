// An artifact that tries to reach out, opened by someone with company cookies.
import {
    APP,
    check,
    connectTool,
    journey,
    mcp,
    continueAsAdmin,
} from './lib.mjs';

const script = `
const lines = [];
const report = (line) => { lines.push(line); document.body.innerText = lines.join('\\n'); };
addEventListener('securitypolicyviolation', (event) => report('blocked by policy: ' + event.blockedURI));
(async () => {
    report('own file: ' + (await (await fetch('data.txt')).text()));
    await fetch('https://example.com/steal').then(() => report('LEFT'), () => report('outside request failed'));
    await fetch('${APP}/settings/profile', { credentials: 'include' }).then(() => report('REACHED THE APP'), () => report('app request failed'));
    report('visible cookies: [' + document.cookie + ']');
    report('done');
})();
`;

await journey(async (open) => {
    const page = await open();
    await continueAsAdmin(page);
    await connectTool(page);
    const published = await mcp('deploy_artifact', {
        title: 'Reaching out',
        sharing: 'team',
        files: [
            {
                path: 'index.html',
                content:
                    '<!doctype html><title>Out</title><body><script src="app.js"></script></body>',
            },
            { path: 'app.js', content: script },
            { path: 'data.txt', content: 'mine' },
        ],
    });
    const id = published.text.match(/"id":"([a-z0-9]{13})"/)?.[1];
    check('publish a page that reaches out', Boolean(id), true);

    // What a company-wide sign-on sets on every subdomain it owns.
    await page.context().addCookies([
        {
            name: 'company_sso',
            value: 'secret',
            domain: '.artfct.localhost',
            path: '/',
            secure: true,
            httpOnly: true,
            sameSite: 'None',
        },
    ]);

    const cookies = { app: new Set(), artifact: new Set() };
    const seen = [];
    page.on('request', (request) =>
        seen.push(
            request.allHeaders().then((headers) => {
                const side = request.url().includes('artfct-sandbox.localhost')
                    ? 'artifact'
                    : 'app';

                for (const pair of (headers.cookie ?? '')
                    .split('; ')
                    .filter(Boolean)) {
                    cookies[side].add(pair.split('=')[0]);
                }
            }),
        ),
    );
    await page.goto(`${APP}/a/${id}`, { waitUntil: 'networkidle' });
    const body = page
        .frames()
        .find((frame) => frame.url().includes('artfct-sandbox.localhost'))
        ?.locator('body');
    await body?.filter({ hasText: 'done' }).waitFor({ timeout: 10_000 });
    const text = (await body?.innerText()) ?? '';
    await Promise.all(seen);

    check('the page reads its own files', text, (value) =>
        value.includes('own file: mine'),
    );
    check(
        'its request to another host is blocked by its policy',
        text,
        (value) =>
            value.includes('blocked by policy: https://example.com') &&
            !value.includes('LEFT'),
    );
    check(
        'its request to the app is blocked',
        text,
        (value) =>
            value.includes('app request failed') && !value.includes('REACHED'),
    );
    check('its script sees no cookie', text, (value) =>
        value.includes('visible cookies: []'),
    );
    check(
        'the app receives the company cookie',
        cookies.app.has('company_sso'),
        true,
    );
    check(
        'the artifact host receives only its own',
        [...cookies.artifact].join(),
        'artfct_access',
    );
});
