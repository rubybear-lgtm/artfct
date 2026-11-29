<?php

use App\Enums\TeamRole;
use App\Jobs\IndexArtifactJob;
use App\Models\ArtifactIndexEntry;
use App\Models\ArtifactIndexingFailure;
use App\Models\Team;
use App\Services\Indexing\Chunker;
use App\Services\Indexing\EmbeddingsContract;
use App\Services\Indexing\ExtractionHeuristics;
use App\Services\Indexing\FakeEmbeddings;
use App\Services\Indexing\FakeRenderer;
use App\Services\Indexing\FakeVectorIndex;
use App\Services\Indexing\IndexingService;
use App\Services\Indexing\RendererContract;
use App\Services\Indexing\RenderResult;
use App\Services\Indexing\RenderTimeoutException;
use App\Services\Indexing\VectorIndexContract;
use App\Services\Search\SearchSnippet;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

test('js_heavy_artifact_indexes_post_hydration_text', function () {
    $team = Team::factory()->create();
    $html = '<div id="root"></div><script src="/app.js"></script>';

    /** @var FakeRenderer $renderer */
    $renderer = app(RendererContract::class);
    $renderer->seedRender($html, new RenderResult(
        text: 'Q3 revenue grew 40% year over year.',
        title: 'Dashboard',
        headings: ['Revenue'],
    ));

    $entry = app(IndexingService::class)->indexArtifact($team, 'artifact-js', $html, []);

    expect($entry->rendered)->toBeTrue();
    expect($entry->extracted_text)->toContain('Q3 revenue grew 40%');
    expect($renderer->callCount)->toBe(1);
});

test('a_rendered_artifact_with_no_body_text_is_still_found_by_its_title', function () {
    $team = Team::factory()->create();
    $html = '<div id="root"></div><script src="/app.js"></script>';

    /** @var FakeRenderer $renderer */
    $renderer = app(RendererContract::class);
    $renderer->seedRender($html, new RenderResult(text: '', title: 'Billing dashboard July 2026', headings: ['Revenue']));

    app(IndexingService::class)->indexArtifact($team, 'artifact-title-only', $html, []);

    /** @var FakeVectorIndex $index */
    $index = app(VectorIndexContract::class);
    $embeddings = app(EmbeddingsContract::class);
    $hits = $index->query($team->slug, $embeddings->embedQuery('Billing dashboard July 2026'), 10);

    expect(array_map(fn ($hit) => $hit->chunk->artifactId, $hits))->toContain('artifact-title-only');
});

test('a_rendered_artifacts_title_is_searchable_even_when_body_text_omits_it', function () {
    $team = Team::factory()->create();
    $html = '<div id="root"></div><script src="/app.js"></script>';

    /** @var FakeRenderer $renderer */
    $renderer = app(RendererContract::class);
    $renderer->seedRender($html, new RenderResult(text: 'Q3 revenue grew 40% year over year.', title: 'Customer health scorecard', headings: []));

    $entry = app(IndexingService::class)->indexArtifact($team, 'artifact-title-prefix', $html, []);

    // The stored extraction stays the rendered text; only the embedded text gains the title.
    expect($entry->extracted_text)->toBe('Q3 revenue grew 40% year over year.');

    /** @var FakeVectorIndex $index */
    $index = app(VectorIndexContract::class);
    $hits = $index->queryText($team->slug, 'Customer health scorecard', 10);

    expect(array_map(fn ($hit) => $hit->chunk->artifactId, $hits))->toContain('artifact-title-prefix');
});

test('static_artifact_indexes_without_render', function () {
    $team = Team::factory()->create();
    $html = '<html><body><h1>Quarterly Report</h1><p>'.str_repeat('Revenue was strong across every region this quarter. ', 3).'</p></body></html>';

    /** @var FakeRenderer $renderer */
    $renderer = app(RendererContract::class);

    $entry = app(IndexingService::class)->indexArtifact($team, 'artifact-static', $html, []);

    expect($entry->rendered)->toBeFalse();
    // Title is stored separately; extracted text must not lead with a duplicate.
    expect($entry->title)->toBe('Quarterly Report')
        ->and($entry->headings)->toBe(['Quarterly Report'])
        ->and($entry->extracted_text)->toContain('Revenue was strong')
        ->and($entry->extracted_text)->not->toStartWith('Quarterly Report');
    expect($renderer->callCount)->toBe(0);
});

test('static_html_extracts_h1_and_h2_headings_without_browser_rendering', function () {
    $team = Team::factory()->create();
    $html = '<html><body><h1>Launch plan</h1><h2>Timeline</h2><p>'.str_repeat('Ship the beta to design partners next week. ', 3).'</p></body></html>';

    $entry = app(IndexingService::class)->indexArtifact($team, 'artifact-headings', $html, []);

    expect($entry->rendered)->toBeFalse()
        ->and($entry->headings)->toBe(['Launch plan', 'Timeline'])
        ->and($entry->title)->toBe('Launch plan');
});

test('starter_leading_comment_is_not_indexed_or_snipped', function () {
    $team = Team::factory()->create();
    // Mirrors skills/artfct-team-doc/assets/doc-starter/index.html: a
    // multi-line head comment naming slot tags (`<header>`, `<h1>`), whose
    // `>` characters used to break tag-stripping (RUB-590).
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        .'<title>Document title</title>'
        .'<!-- Artfct doc starter (doc@1). Fill the four content slots and nothing else: '
        .'title <header class="doc-title"> heading and kicker '
        .'body <article class="doc-body"> text and <h1> headings. '
        .'Upgrade rule: replace doc.css and export.js only, never this file. -->'
        .'<link rel="stylesheet" href="doc.css"></head>'
        .'<body><main class="sheet"><header class="doc-title"><h1>Document title</h1></header>'
        .'<article class="doc-body"><p>Write the document here. Keep each paragraph short and say what it settles.</p></article>'
        .'</main></body></html>';

    $entry = app(IndexingService::class)->indexArtifact($team, 'artifact-starter-comment', $html, []);

    expect($entry->rendered)->toBeFalse()
        ->and($entry->extracted_text)->not->toContain('Artfct doc starter')
        ->and($entry->extracted_text)->not->toContain('heading and kicker')
        ->and($entry->extracted_text)->not->toContain('Upgrade rule')
        ->and($entry->extracted_text)->not->toContain('-->')
        ->and($entry->extracted_text)->toContain('Write the document here.')
        ->and($entry->headings)->toBe(['Document title']);

    $snippet = SearchSnippet::make($entry->extracted_text, 'What does the document settle?', $entry->title);

    expect($snippet)->not->toContain('heading and kicker')
        ->not->toContain('Upgrade rule')
        ->and($snippet)->toContain('Write the document here.');
});

test('markdown_indexes_as_plain_text_with_headings_and_no_markup', function () {
    $team = Team::factory()->create();
    $markdown = "# Design partners\n\n## Pipeline\n\n| Name | Stage |\n| --- | --- |\n| Acme | Pilot |\n\nNext steps for the team.";

    /** @var FakeRenderer $renderer */
    $renderer = app(RendererContract::class);

    $entry = app(IndexingService::class)->indexArtifact($team, 'artifact-md', $markdown, []);

    expect($entry->rendered)->toBeFalse()
        ->and($renderer->callCount)->toBe(0)
        ->and($entry->title)->toBe('Design partners')
        ->and($entry->headings)->toBe(['Design partners', 'Pipeline'])
        ->and($entry->extracted_text)->toContain('Acme')
        ->and($entry->extracted_text)->toContain('Next steps')
        ->and($entry->extracted_text)->not->toContain('#')
        ->and($entry->extracted_text)->not->toContain('|---');
});

test('indexing_does_not_block_deploy', function () {
    Queue::fake();

    /** @var FakeRenderer $renderer */
    $renderer = app(RendererContract::class);

    IndexArtifactJob::dispatch(1, 'artifact-1', '<div id="root"></div>', []);

    Queue::assertPushed(IndexArtifactJob::class);
    // The job was queued, not executed inline — the renderer was never
    // touched by the dispatch call itself.
    expect($renderer->callCount)->toBe(0);
});

test('render_timeout_retries_then_dead_letters', function () {
    $team = Team::factory()->create();
    $html = '<div id="root"></div>';

    /** @var FakeRenderer $renderer */
    $renderer = app(RendererContract::class);
    $renderer->timeoutOnNextRender($html);

    $job = new IndexArtifactJob($team->id, 'artifact-timeout', $html, []);

    expect(fn () => $job->handle(app(IndexingService::class)))
        ->toThrow(RenderTimeoutException::class);

    // Simulates the queue worker exhausting $tries and invoking the
    // failure hook — this is what dead-letters the attempt.
    $job->failed(new RenderTimeoutException('Render timed out.'));

    $failure = ArtifactIndexingFailure::query()->where('artifact_id', 'artifact-timeout')->firstOrFail();
    expect($failure->reason)->toContain('Render timed out');
    expect($job->backoff())->toBe([10, 30, 60]);
    expect($job->tries)->toBe(3);
});

test('database_queue_applies_backoff_and_dead_letters_after_three_render_timeouts', function () {
    $team = Team::factory()->create();
    $artifactId = 'artifact-queue-timeout';
    $html = '<div id="root"></div>';
    $renderer = Mockery::mock(RendererContract::class);
    $renderer->shouldReceive('render')->times(3)->andThrow(new RenderTimeoutException('Browser Rendering timed out.'));
    app()->instance(RendererContract::class, $renderer);

    $reindexCacheKey = IndexArtifactJob::reindexCacheKey($team->id, $artifactId);
    Cache::put($reindexCacheKey, true, now()->addMinutes(10));
    IndexArtifactJob::dispatch($team->id, $artifactId, $html, [])->onConnection('database')->onQueue('indexing');

    foreach ([10, 30] as $expectedBackoff) {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'indexing', '--once' => true, '--tries' => 3, '--sleep' => 0, '--no-interaction' => true]);

        $queued = DB::table('jobs')->where('queue', 'indexing')->sole();
        expect($queued->attempts)->toBe($expectedBackoff === 10 ? 1 : 2)
            ->and($queued->available_at - now()->timestamp)->toBeGreaterThanOrEqual($expectedBackoff - 1)
            ->toBeLessThanOrEqual($expectedBackoff)
            ->and(Cache::has($reindexCacheKey))->toBeTrue()
            ->and(ArtifactIndexingFailure::query()->where('team_id', $team->id)->where('artifact_id', $artifactId)->exists())->toBeFalse();

        DB::table('jobs')->where('id', $queued->id)->update(['available_at' => now()->subSecond()->timestamp]);
    }

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'indexing', '--once' => true, '--tries' => 3, '--sleep' => 0, '--no-interaction' => true]);

    $failure = ArtifactIndexingFailure::query()->where('team_id', $team->id)->where('artifact_id', $artifactId)->sole();
    expect($failure->attempts)->toBe(3)
        ->and($failure->reason)->toContain('Browser Rendering timed out')
        ->and(DB::table('jobs')->where('queue', 'indexing')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(Cache::has($reindexCacheKey))->toBeFalse();
});

test('successful_retry_clears_its_dead_letter', function () {
    $team = Team::factory()->create();
    $artifactId = 'artifact-retried';
    ArtifactIndexingFailure::query()->create([
        'team_id' => $team->id,
        'artifact_id' => $artifactId,
        'attempts' => 3,
        'reason' => 'embedding failed',
        'failed_at' => now(),
    ]);
    Cache::put("reindex:{$team->id}:{$artifactId}", true, now()->addMinutes(10));

    $html = '<html><body><p>'.str_repeat('Indexing can succeed after a transient provider failure. ', 3).'</p></body></html>';
    (new IndexArtifactJob($team->id, $artifactId, $html, []))->handle(app(IndexingService::class));

    expect(ArtifactIndexingFailure::query()->where('team_id', $team->id)->where('artifact_id', $artifactId)->exists())->toBeFalse();
    expect(Cache::has("reindex:{$team->id}:{$artifactId}"))->toBeFalse();
});

test('dead_lettered_artifact_still_serves', function () {
    ArtifactIndexingFailure::query()->create([
        'team_id' => Team::factory()->create()->id,
        'artifact_id' => '1234567890',
        'attempts' => 3,
        'reason' => 'Render timed out.',
        'failed_at' => now(),
    ]);

    $team = Team::factory()->create(['slug' => 'test-org']);
    $admin = memberOfTeam($team, TeamRole::Admin);

    // The console (the serving/listing path) is entirely unaffected by a
    // dead-lettered indexing attempt — different table, different service.
    $response = test()->actingAs($admin)->get("/settings/teams/{$team->slug}/console");
    $response->assertOk();
    $response->assertInertia(fn ($page) => $page->where('artifacts.0.id', '1234567890'));
});

test('extracted_text_persisted_for_reembedding', function () {
    $team = Team::factory()->create();
    $html = '<html><body><p>'.str_repeat('Persisted extraction content for later reuse. ', 3).'</p></body></html>';

    /** @var FakeRenderer $renderer */
    $renderer = app(RendererContract::class);
    /** @var FakeEmbeddings $embeddings */
    $embeddings = app(EmbeddingsContract::class);

    app(IndexingService::class)->indexArtifact($team, 'artifact-reembed', $html, ['agent' => 'cursor']);
    expect(ArtifactIndexEntry::query()->where('artifact_id', 'artifact-reembed')->exists())->toBeTrue();

    $embedCallsBeforeReembed = $embeddings->callCount;
    $renderCallsBeforeReembed = $renderer->callCount;

    app(IndexingService::class)->reembed($team, 'artifact-reembed', ['agent' => 'cursor']);

    expect($embeddings->callCount)->toBeGreaterThan($embedCallsBeforeReembed);
    expect($renderer->callCount)->toBe($renderCallsBeforeReembed); // no re-render
});

test('chunks_carry_provenance_metadata', function () {
    $team = Team::factory()->create(['slug' => 'prov-org']);
    $html = '<html><body><p>'.str_repeat('Chunk provenance metadata content. ', 5).'</p></body></html>';

    app(IndexingService::class)->indexArtifact($team, 'artifact-prov', $html, [
        'agent' => 'claude-code',
        'repo_url' => 'https://github.com/acme/dashboard',
        'commit_sha' => 'abc123',
    ]);

    /** @var FakeVectorIndex $vectorIndex */
    $vectorIndex = app(VectorIndexContract::class);
    $chunks = $vectorIndex->allVectorsForOrg('prov-org');

    expect($chunks)->not->toBeEmpty();
    foreach ($chunks as $chunk) {
        expect($chunk->orgId)->toBe('prov-org');
        expect($chunk->artifactId)->toBe('artifact-prov');
        expect($chunk->agent)->toBe('claude-code');
        expect($chunk->repoUrl)->toBe('https://github.com/acme/dashboard');
        expect($chunk->commitSha)->toBe('abc123');
        expect($chunk->createdAt)->not->toBeEmpty();
    }
});

test('tenant_index_contains_no_foreign_vectors', function () {
    $teamA = Team::factory()->create(['slug' => 'org-a']);
    $teamB = Team::factory()->create(['slug' => 'org-b']);
    $html = '<html><body><p>'.str_repeat('Tenant isolation content for the vector index. ', 5).'</p></body></html>';

    app(IndexingService::class)->indexArtifact($teamA, 'artifact-a', $html, []);
    app(IndexingService::class)->indexArtifact($teamB, 'artifact-b', $html, []);

    /** @var FakeVectorIndex $vectorIndex */
    $vectorIndex = app(VectorIndexContract::class);

    $orgAVectors = $vectorIndex->allVectorsForOrg('org-a');
    expect($orgAVectors)->not->toBeEmpty();
    foreach ($orgAVectors as $chunk) {
        expect($chunk->orgId)->toBe('org-a');
        expect($chunk->artifactId)->not->toBe('artifact-b');
    }
});

test('artifact_deletion_removes_vectors', function () {
    $team = Team::factory()->create(['slug' => 'delete-org']);
    $html = '<html><body><p>'.str_repeat('Content that will be deleted from the index. ', 5).'</p></body></html>';

    app(IndexingService::class)->indexArtifact($team, 'artifact-delete', $html, []);

    /** @var FakeVectorIndex $vectorIndex */
    $vectorIndex = app(VectorIndexContract::class);
    expect($vectorIndex->artifactHasVectors('delete-org', 'artifact-delete'))->toBeTrue();

    app(IndexingService::class)->removeFromIndex($team, 'artifact-delete');

    expect($vectorIndex->artifactHasVectors('delete-org', 'artifact-delete'))->toBeFalse();
});

test('indexing_outage_degrades_search_not_serving', function () {
    // No index entries exist at all for this org — simulating a total
    // indexing outage — yet the console (serving/listing) still works,
    // because it reads from ArtifactDirectory, never from the index.
    $team = Team::factory()->create(['slug' => 'test-org']);
    $admin = memberOfTeam($team, TeamRole::Admin);

    expect(ArtifactIndexEntry::query()->where('team_id', $team->id)->exists())->toBeFalse();

    $response = test()->actingAs($admin)->get("/settings/teams/{$team->slug}/console");
    $response->assertOk();
    $response->assertInertia(fn ($page) => $page->where('artifacts.0.id', '1234567890'));
});

// --- Pure heuristics --------------------------------------------------

test('extraction_heuristics_needs_render_for_hydration_shell', function () {
    expect(ExtractionHeuristics::needsRender('<div id="root"></div><script src="/app.js"></script>'))->toBeTrue();
});

test('extraction_heuristics_skips_render_for_real_content', function () {
    $html = '<html><body><h1>Report</h1><p>'.str_repeat('Real static content. ', 5).'</p></body></html>';
    expect(ExtractionHeuristics::needsRender($html))->toBeFalse();
});

test('extraction_heuristics_keeps_body_text_when_script_contains_comment_opener', function () {
    $html = '<!doctype html><html><head><title>Q3</title>'
        .'<script>var s = "x"; if (/^<!--/.test(s)) { console.log("legacy"); }</script></head>'
        .'<body><h1>Q3 plan</h1><h2>Risks</h2>'
        .'<p>Quarterly roadmap and risk review notes for the team.</p><!-- footer --></body></html>';

    expect(ExtractionHeuristics::visibleText($html))->toContain('Quarterly roadmap and risk review notes')
        ->and(ExtractionHeuristics::visibleText($html))->not->toContain('console.log')
        ->and(ExtractionHeuristics::headingsFromHtml($html))->toBe(['Q3 plan', 'Risks'])
        ->and(ExtractionHeuristics::needsRender($html))->toBeFalse();
});

test('extraction_heuristics_closes_comment_at_abrupt_closing', function () {
    $html = '<p><!--> Visible paragraph text that a browser shows <!-- note --></p>';

    expect(ExtractionHeuristics::visibleText($html))->toContain('Visible paragraph text that a browser shows')
        ->and(ExtractionHeuristics::visibleText($html))->not->toContain('note');
});

test('extraction_heuristics_drops_unterminated_script_and_comment_tails', function () {
    $html = '<p>Lead paragraph stays.</p><script>var s = 1;';

    expect(ExtractionHeuristics::visibleText($html))->toBe('Lead paragraph stays.')
        ->and(ExtractionHeuristics::visibleText($html.' trailing <!-- never closed'))->toBe('Lead paragraph stays.');
});

test('extraction_heuristics_keeps_body_text_after_custom_style_or_script_elements', function () {
    $html = '<html><body><h1>Brand guide</h1><style-swatch color="oxblood"></style-swatch>'
        .'<h2>Colours</h2><p>Use oxblood for the single accent and bone for the canvas across every document.</p>'
        .'<script-runner mode="demo"></script-runner><h2>Results</h2>'
        .'<p>The pilot cut weekly reporting time for every team.</p></body></html>';

    expect(ExtractionHeuristics::visibleText($html))
        ->toContain('Use oxblood for the single accent')
        ->toContain('The pilot cut weekly reporting time')
        ->and(ExtractionHeuristics::headingsFromHtml($html))->toBe(['Brand guide', 'Colours', 'Results'])
        ->and(ExtractionHeuristics::needsRender($html))->toBeFalse();
});

test('extraction_heuristics_detects_markdown_and_strips_markup', function () {
    $markdown = "# Title\n\n| A | B |\n| --- | --- |\n| 1 | 2 |";

    expect(ExtractionHeuristics::looksLikeMarkdown($markdown))->toBeTrue()
        ->and(ExtractionHeuristics::needsRender($markdown))->toBeFalse()
        ->and(ExtractionHeuristics::plainTextFromMarkdown($markdown))->not->toContain('#')
        ->and(ExtractionHeuristics::plainTextFromMarkdown($markdown))->not->toContain('---')
        ->and(ExtractionHeuristics::headingsFromMarkdown($markdown))->toBe(['Title']);
});

test('chunker_splits_long_text_with_overlap', function () {
    $text = str_repeat('a', 1000);
    $chunks = Chunker::chunk($text, chunkSize: 400, overlap: 50);

    expect(count($chunks))->toBeGreaterThan(1);
    foreach ($chunks as $chunk) {
        expect(mb_strlen($chunk))->toBeLessThanOrEqual(400);
    }
});

test('chunker_returns_single_chunk_for_short_text', function () {
    expect(Chunker::chunk('short text'))->toBe(['short text']);
});

test('extracted table text keeps one row per line with separated cells', function () {
    $html = '<h2>Q3 churn</h2><table><thead><tr><th>Plan</th><th>Q2</th><th>Q3</th></tr></thead>'
        .'<tbody><tr><td>Starter</td> <td>4.2%</td><td></td></tr><tr><td><p>Team</p><td>2.6%<td>2.0%</tbody></table><p>Small teams churn faster.</p>';

    expect(ExtractionHeuristics::visibleText($html))
        ->toBe("Q3 churn\nPlan | Q2 | Q3\nStarter | 4.2% |\nTeam | 2.6% | 2.0%\nSmall teams churn faster.");
});

test('an empty table shell still needs a render pass', function () {
    $html = '<div id="root"><table>'.str_repeat('<tr><td></td><td></td></tr>', 40).'</table></div><script src="/app.js"></script>';

    expect(ExtractionHeuristics::needsRender($html))->toBeTrue();
});

test('markdown table rows keep their own lines', function () {
    $markdown = "# Churn\n\nBy plan:\n\n| Plan | Q2 | Q3 |\n| --- | --- | --- |\n| Starter | 4.2% | |\n\nSmall teams churn faster.";

    expect(ExtractionHeuristics::plainTextFromMarkdown($markdown))
        ->toBe("Churn By plan:\nPlan | Q2 | Q3\nStarter | 4.2% |\nSmall teams churn faster.");
});

test('page text cannot forge a cell break with an entity', function () {
    expect(ExtractionHeuristics::visibleText('<table><tr><td>one&#31;two&#30;three</td></tr></table>'))
        ->not->toContain('|')
        ->not->toContain("\n");
});

test('a table first cell that matches the title is kept', function () {
    expect(ExtractionHeuristics::withoutLeadingTitle("Plan | Q2\nTeam | 2%", 'Plan'))->toBe("Plan | Q2\nTeam | 2%")
        ->and(ExtractionHeuristics::withoutLeadingTitle("Plan\nTeam | 2%", 'Plan'))->toBe('Team | 2%');
});
