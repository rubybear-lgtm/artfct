// `accepted` or `refused`, depending on the license the app was started with.
import {
    APP,
    TEAM,
    artifactUrl,
    accessToken,
    check,
    connectTool,
    journey,
    mcp,
    continueAsAdmin,
    state,
} from './lib.mjs';

const accepted = process.argv[2] === 'accepted';

await journey(async (open) => {
    const admin = await open();
    await continueAsAdmin(admin);
    await admin.goto(`${APP}/settings/teams/${TEAM}`, {
        waitUntil: 'networkidle',
    });
    const banner = admin.getByTestId('license-banner');
    check(
        accepted
            ? 'a valid license shows no warning'
            : 'the admin is told what is wrong with the license',
        (await banner.count()) ? await banner.innerText() : 'none',
        (text) => (accepted ? text === 'none' : text.includes(process.argv[3])),
    );

    await connectTool(admin);
    const result = await mcp('deploy_artifact', {
        title: 'License check',
        sharing: 'team',
        files: [{ path: 'index.html', content: '<h1>License check</h1>' }],
    });
    check(
        accepted ? 'publishing works' : 'publishing is paused',
        result.text,
        (text) => /"id":"[a-z0-9]{13}"/.test(text) === accepted,
    );
    check(
        'existing artifacts still open',
        (
            await fetch(
                artifactUrl(state.teamPage, accessToken(state.teamPage, 1)),
            )
        ).status,
        200,
    );
});
