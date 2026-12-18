<?php

/**
 * Every published post opens in a real browser without a JavaScript error.
 *
 * BlogPermalinksTest and BlogFeatureStoriesTest cover the HTTP contract, and
 * BlogFeatureStoriesTest derives the post list from the files. This is the check
 * that the rendered body actually reaches a reader — a sentence and the FAQ
 * heading per post — which a prop assertion cannot see.
 *
 * The phrases are written out by hand on purpose: deriving them from the file
 * would only assert the file against itself.
 */
dataset('blog articles', [
    'stop-ai-tools-contradicting-each-other' => [
        'stop-ai-tools-contradicting-each-other',
        'Stopping Claude and Cursor contradicting each other',
        'The team is aligned. The tools are not.',
    ],
    'finding-what-your-ai-already-made' => [
        'finding-what-your-ai-already-made',
        'Finding the report your team already wrote',
        'the unit of memory is the tool',
    ],
    'who-sees-what-your-ai-makes' => [
        'who-sees-what-your-ai-makes',
        'Who sees what your AI makes, and when',
        'turn public links off entirely',
    ],
    'one-link-that-keeps-its-history' => [
        'one-link-that-keeps-its-history',
        'One link that keeps a version history',
        'Nearly identical is not identical',
    ],
    'artfct-vs-a-shared-drive-folder' => [
        'artfct-vs-a-shared-drive-folder',
        'Artfct vs a shared drive: what works better',
        'A shared drive is organized for human eyes',
    ],
    'artfct-vs-your-ai-tools-own-sharing' => [
        'artfct-vs-your-ai-tools-own-sharing',
        "Artfct vs your AI tool's own sharing",
        'The boundary is the vendor',
    ],
    'why-your-ai-tools-cannot-see-each-others-work' => [
        'why-your-ai-tools-cannot-see-each-others-work',
        "Why your AI tools cannot see each other's work",
        'The controls stop at the edge of the product',
    ],
    'what-is-an-ai-artifact' => [
        'what-is-an-ai-artifact',
        'What is an AI artifact? Meaning and examples',
        'it is the finished deliverable, not the conversation that produced it',
    ],
    'share-claude-code-codex-output-with-team' => [
        'share-claude-code-codex-output-with-team',
        'Share Claude Code or Codex output with your team',
        'It depends on what the output is.',
    ],
    'share-cursor-output-with-chatgpt-team' => [
        'share-cursor-output-with-chatgpt-team',
        'Share Cursor output with teammates in ChatGPT',
        'When engineers work in Cursor and product managers',
    ],
    'share-work-between-chatgpt-and-claude' => [
        'share-work-between-chatgpt-and-claude',
        'How to share work between ChatGPT and Claude',
        'When part of a team works in ChatGPT and the rest works in Claude',
    ],
    'share-copilot-antigravity-agent-output' => [
        'share-copilot-antigravity-agent-output',
        'Share VS Code Copilot and Antigravity output',
        'Engineering teams increasingly mix editor agents',
    ],
    'artfct-plugin-v1-5' => [
        'artfct-plugin-v1-5',
        'The Artfct plugin: when your AI tools share work',
        'Your Agent makes it, Artfct keeps it.',
    ],
    'artfct-pstack' => [
        'artfct-pstack',
        'artfct-pstack: pstack proof your whole team can see',
        'Your Agent makes it, Artfct keeps it.',
    ],
]);

test('each blog article renders without javascript errors', function (string $slug, string $title, string $body) {
    visit(route('blog.show', ['slug' => $slug]))
        ->assertSee($title)
        ->assertSee($body)
        ->assertSee('Frequently asked questions')
        ->assertNoJavaScriptErrors();
})->with('blog articles');

test('posts whose files carry figures render them cleanly', function () {
    visit(route('blog.show', ['slug' => 'stop-ai-tools-contradicting-each-other']))
        ->assertPresent('figure[aria-labelledby="fig1-cap"]')
        ->assertPresent('figure[aria-labelledby="fig2-cap"]')
        ->assertNoJavaScriptErrors();

    visit(route('blog.show', ['slug' => 'artfct-plugin-v1-5']))
        ->assertPresent('figure[aria-labelledby="fig-handoff-cap"]')
        ->assertPresent('figure[aria-labelledby="fig-mcp-cap"]')
        ->assertNoJavaScriptErrors();

    visit(route('blog.show', ['slug' => 'artfct-pstack']))
        ->assertPresent('figure[aria-labelledby="fig-pyramid-cap"]')
        ->assertPresent('figure[aria-labelledby="fig-pipe-cap"]')
        ->assertNoJavaScriptErrors();

    visit(route('blog.show', ['slug' => 'what-is-an-ai-artifact']))
        ->assertMissing('figure[aria-labelledby="fig1-cap"]')
        ->assertNoJavaScriptErrors();
});
