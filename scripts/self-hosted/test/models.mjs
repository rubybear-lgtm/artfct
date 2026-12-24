// Search with an embeddings server and a reranker.
import {
    check,
    indexedText,
    journey,
    publish,
    search,
    sql,
    until,
} from './lib.mjs';

await journey(async () => {
    const id = await publish(
        'Clinic takings',
        'Sales rose across every clinic in the spring.',
    );
    check('the page is indexed', await indexedText(id), (text) =>
        text?.startsWith('true|'),
    );
    check(
        'its text has a vector',
        await until(
            () =>
                sql(
                    `select count(*) from artifact_chunks where embedding is not null`,
                ) !== '0',
        ),
        true,
    );
    check(
        'a synonym finds it',
        await search('earnings'),
        (titles) => titles[0] === 'Clinic takings',
    );
    check(
        'text indexed without a model is still found',
        await search('scheduling'),
        (titles) => titles.includes('Incident notes'),
    );
});
