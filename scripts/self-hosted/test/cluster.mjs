// The Helm chart on a real cluster: set up, connect a tool, publish, search.
import {
    check,
    connectTool,
    indexedText,
    journey,
    publish,
    search,
    setUp,
} from './lib.mjs';

await journey(async (open) => {
    const page = await open();
    await setUp(page);
    await connectTool(page);
    const id = await publish(
        'Cluster notes',
        'The marmot sleeps under the north rack.',
    );
    check(
        'the sealed renderer reads the page',
        await indexedText(id),
        (text) => text?.startsWith('true|') && text.includes('marmot'),
    );
    check('search finds its text', await search('marmot'), (titles) =>
        titles.includes('Cluster notes'),
    );
});
