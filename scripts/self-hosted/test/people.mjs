// First run, identity provider, directory, invitation, MCP and search without a model.
import {
    APP,
    TEAM,
    check,
    connectTool,
    indexedText,
    journey,
    publish,
    search,
    setUp,
    signInWithSso,
    sql,
    state,
    until,
} from './lib.mjs';

const path = (page) => new URL(page.url()).pathname;
const inTeam = (value) => value.includes(TEAM);

async function connectProvider(page) {
    await page.goto(`${APP}/settings/teams/${TEAM}/authentication`);
    const metadata = await (
        await fetch('http://idp:4000/api/saml/metadata')
    ).text();
    await page.selectOption('#type', 'saml_xml');
    await page.fill('#metadata_xml', metadata);
    await page.getByRole('button', { name: 'Connect', exact: true }).click();
    await page.getByText('Test sign-in').waitFor();
    check('SAML connects from a metadata file', true, true);

    await page.getByRole('button', { name: 'Create directory' }).click();
    const details = page.locator('dd');
    await details.first().waitFor();
    state.scim = await details.nth(0).innerText();
    state.scimToken = await details.nth(1).innerText();
    await page.reload();
    check(
        'the directory token is shown once',
        await page.getByText(state.scimToken).count(),
        0,
    );

    // Proving a domain needs a public DNS record, which this network has no way to read.
    sql(
        "insert into team_domains(team_id,domain,verification_token,verified_at,created_at,updated_at) select id,'example.com','x',now(),now(),now() from teams",
    );
    await page.reload();
    await page
        .locator('div.rounded-md', { hasText: 'Standard sign-in or SSO' })
        .getByRole('button', { name: 'Switch' })
        .click();
    check(
        'SSO is on',
        await until(() => sql('select auth_mode from teams') === 'dual'),
        true,
    );
}

await journey(async (open) => {
    const admin = await open();
    await setUp(admin);
    await connectProvider(admin);

    const uninvited = await open();
    await signInWithSso(uninvited, 'nina');
    await uninvited.getByText('has not added you').waitFor();
    check(
        'SSO adds nobody on its own',
        sql("select count(*) from users where email='nina@example.com'"),
        '0',
    );

    const created = await fetch(`${state.scim}/Users`, {
        method: 'POST',
        headers: {
            authorization: `Bearer ${state.scimToken}`,
            'content-type': 'application/scim+json',
        },
        body: JSON.stringify({
            schemas: ['urn:ietf:params:scim:schemas:core:2.0:User'],
            userName: 'nina@example.com',
            name: { givenName: 'Nina', familyName: 'Nurse' },
            emails: [
                { primary: true, value: 'nina@example.com', type: 'work' },
            ],
            active: true,
        }),
    });
    check('the directory adds a person', created.status, 201);
    state.scimUser = (await created.json()).id;
    state.user = await until(() =>
        sql("select id from users where email='nina@example.com'"),
    );
    check(
        'the person arrives through the signed webhook',
        Number(state.user),
        (id) => id > 0,
    );

    const nina = await open();
    await signInWithSso(nina, 'nina');
    await nina.waitForURL(new RegExp(TEAM));
    check('the person signs in with SSO', path(nina), inTeam);
    state.cookies = await nina.context().cookies();

    sql(
        `insert into team_invitations(code,team_id,email,role,invited_by,expires_at,created_at,updated_at) select repeat('i',64),id,'omar@example.com','member',owner_user_id,now()+interval '1 day',now(),now() from teams`,
    );
    const omar = await open();
    await signInWithSso(omar, 'omar');
    await omar.waitForURL(new RegExp(TEAM));
    check('an invited person joins with SSO', path(omar), inTeam);

    await connectTool(nina);
    state.summary = await publish(
        'Quarter summary',
        'Quarterly revenue grew in the northern clinics.',
    );
    state.notes = await publish(
        'Incident notes',
        'The scheduling outage lasted forty minutes.',
    );

    for (const id of [state.summary, state.notes]) {
        check(
            'the sealed renderer reads the page',
            await indexedText(id),
            (text) =>
                text?.startsWith('true|') &&
                text.includes('outbound blocked') &&
                !text.includes('outbound reached'),
        );
    }

    check(
        'without a model, a word in the text finds it',
        await search('revenue'),
        (titles) => titles.join() === 'Quarter summary',
    );
    check(
        'without a model, a synonym finds nothing',
        await search('earnings'),
        (titles) => titles.length === 0,
    );
});
