<?php

use App\Contracts\ArtifactDirectory;
use App\Enums\Plan;
use App\Models\Team;
use App\Providers\AppServiceProvider;
use App\Services\Indexing\DisabledEmbeddings;
use App\Services\Indexing\DisabledReranker;
use App\Services\Indexing\EmbeddingsContract;
use App\Services\Indexing\IndexingService;
use App\Services\Indexing\OpenAiCompatibleEmbeddings;
use App\Services\Indexing\OpenAiCompatibleReranker;
use App\Services\Indexing\PlaywrightRenderer;
use App\Services\Indexing\RendererContract;
use App\Services\Indexing\RenderTimeoutException;
use App\Services\Indexing\RerankerContract;
use App\Services\Indexing\VectorChunk;
use App\Services\Indexing\VectorIndexContract;
use App\Services\Indexing\VectorMatch;
use App\Services\Search\SearchService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'indexing.embeddings.driver' => 'openai',
        'indexing.embeddings.url' => 'http://embeddings.test/v1/embeddings',
        'indexing.embeddings.model' => 'qwen3-embedding-0.6b',
        'indexing.reranker.driver' => 'tei',
        'indexing.reranker.url' => 'http://reranker.test/rerank',
        'indexing.renderer.url' => 'http://renderer.test:3000',
    ]);
});

/** @return list<float> */
function gatewayVector(float $first, int $dimensions = 1024): array
{
    return [$first, ...array_fill(0, $dimensions - 1, 0.0)];
}

/** @return list<VectorMatch> */
function gatewayCandidates(int $count): array
{
    return array_map(fn (int $i): VectorMatch => new VectorMatch(
        new VectorChunk("passage {$i}", [], "artifact-{$i}", 'acme', now()->toIso8601String(), null, null, null), 1 / (61 + $i),
    ), range(0, $count - 1));
}

test('embeddings follow the index in the answer and not its order', function () {
    Http::fake(['embeddings.test/*' => Http::response(['data' => [
        ['index' => 1, 'embedding' => gatewayVector(0.2)],
        ['index' => 0, 'embedding' => gatewayVector(0.1)],
    ]])]);

    $vectors = app(OpenAiCompatibleEmbeddings::class)->embed(['first', 'second']);

    expect(array_column($vectors, 0))->toBe([0.1, 0.2]);
    Http::assertSent(fn (Request $request): bool => $request['model'] === 'qwen3-embedding-0.6b'
        && $request['input'] === ['first', 'second']
        && ! isset($request['dimensions'])
        && ! $request->hasHeader('Authorization'));
});

test('documents are sent in batches that TEI accepts, without an instruction', function () {
    Http::fake(fn (Request $request) => Http::response(['data' => array_map(
        fn (int $i): array => ['index' => $i, 'embedding' => gatewayVector(1.0)], array_keys($request['input']),
    )]));

    expect(app(OpenAiCompatibleEmbeddings::class)->embed(array_fill(0, 65, 'document')))->toHaveCount(65);
    expect(Http::recorded()->map(fn (array $pair): int => count($pair[0]['input']))->all())->toBe([32, 32, 1]);
    expect(Http::recorded()->first()[0]['input'][0])->toBe('document');
});

test('a query carries the instruction the model expects, or none', function (?string $instruction, string $sent) {
    config(['indexing.embeddings.query_instruction' => $instruction]);
    Http::fake(['*' => Http::response(['data' => [['index' => 0, 'embedding' => gatewayVector(1.0)]]])]);

    app(OpenAiCompatibleEmbeddings::class)->embedQuery('refund policy');

    Http::assertSent(fn (Request $request): bool => $request['input'] === [$sent]);
})->with([
    'Qwen3' => ['Find passages', "Instruct: Find passages\nQuery:refund policy"],
    'no instruction' => ['', 'refund policy'],
    'unset' => [null, 'refund policy'],
]);

test('a gateway gets its key in the header it reads, and dimensions when asked', function (string $header, string $value) {
    config([
        'indexing.embeddings.key' => 'gateway-key',
        'indexing.embeddings.key_header' => $header,
        'indexing.embeddings.send_dimensions' => true,
    ]);
    Http::fake(['*' => Http::response(['data' => [['index' => 0, 'embedding' => gatewayVector(1.0)]]])]);

    app(OpenAiCompatibleEmbeddings::class)->embed(['text']);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader($header, $value) && $request['dimensions'] === 1024);
})->with([
    'OpenAI and LiteLLM' => ['Authorization', 'Bearer gateway-key'],
    'Azure OpenAI' => ['api-key', 'gateway-key'],
]);

test('an answer that cannot be stored safely is refused', function (mixed $data, string $message) {
    Http::fake(['*' => Http::response(['data' => $data])]);

    expect(fn () => app(OpenAiCompatibleEmbeddings::class)->embed(['one', 'two']))->toThrow(RuntimeException::class, $message);
})->with([
    'a vector is missing' => [[['index' => 0, 'embedding' => gatewayVector(1.0)]], 'unexpected number of vectors'],
    'an index repeats' => [[['index' => 0, 'embedding' => gatewayVector(1.0)], ['index' => 0, 'embedding' => gatewayVector(1.0)]], 'invalid index'],
    'another model size' => [[['index' => 0, 'embedding' => gatewayVector(1.0, 768)], ['index' => 1, 'embedding' => gatewayVector(1.0, 768)]], 'must return 1024 dimensions. It returned 768'],
    'a value is not a number' => [[['index' => 0, 'embedding' => array_fill(0, 1024, 'x')], ['index' => 1, 'embedding' => gatewayVector(1.0)]], 'invalid value'],
    'no data' => [null, 'unexpected number of vectors'],
]);

test('a reranker answers in either shape', function (string $driver, string $textField, Closure $answer) {
    config(['indexing.reranker.driver' => $driver]);
    Http::fake(['reranker.test/*' => Http::response($answer([['index' => 1, 'score' => 0.9], ['index' => 0, 'score' => 0.1]]))]);

    $ranked = app(OpenAiCompatibleReranker::class)->rerank('query', gatewayCandidates(2));

    expect(array_map(fn (VectorMatch $match): array => [$match->chunk->artifactId, $match->similarity], $ranked))
        ->toBe([['artifact-1', 0.9], ['artifact-0', 0.1]]);
    Http::assertSent(fn (Request $request): bool => $request['query'] === 'query' && $request[$textField] === ['passage 0', 'passage 1']);
})->with([
    'TEI' => ['tei', 'texts', fn (array $rows): array => $rows],
    'Cohere and LiteLLM' => ['cohere', 'documents', fn (array $rows): array => [
        'results' => array_map(fn (array $row): array => ['index' => $row['index'], 'relevance_score' => $row['score']], $rows),
    ]],
]);

test('sixty passages are reranked as one list across batches', function () {
    Http::fake(fn (Request $request) => Http::response(array_map(
        fn (string $text, int $i): array => ['index' => $i, 'score' => ((int) substr($text, 8)) / 100], $request['texts'], array_keys($request['texts']),
    )));

    $ranked = app(OpenAiCompatibleReranker::class)->rerank('query', gatewayCandidates(60));

    expect(Http::recorded()->map(fn (array $pair): int => count($pair[0]['texts']))->all())->toBe([32, 28])
        ->and(array_map(fn (VectorMatch $match): string => $match->chunk->text, $ranked))
        ->toBe(array_map(fn (int $i): string => "passage {$i}", range(59, 0)));
});

test('a reranker answer that does not match the passages is refused', function (array $rows) {
    Http::fake(['*' => Http::response($rows)]);

    expect(fn () => app(OpenAiCompatibleReranker::class)->rerank('query', gatewayCandidates(2)))->toThrow(RuntimeException::class);
})->with([
    'one is missing' => [[['index' => 0, 'score' => 0.5]]],
    'an index repeats' => [[['index' => 0, 'score' => 0.5], ['index' => 0, 'score' => 0.4]]],
    'an unknown index' => [[['index' => 0, 'score' => 0.5], ['index' => 7, 'score' => 0.4]]],
    'a raw logit' => [[['index' => 0, 'score' => 4.2], ['index' => 1, 'score' => -3.1]]],
]);

test('a failed request never repeats the artifact text or the key', function (Closure $response, string $message) {
    config(['indexing.embeddings.key' => 'gateway-key']);
    Http::fake(['*' => $response()]);

    try {
        app(OpenAiCompatibleEmbeddings::class)->embed(['private artifact text']);
        test()->fail('The request should fail.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe($message)
            ->and($exception->getPrevious())->toBeNull();
    }
})->with([
    'refused' => [fn () => Http::response(['error' => 'private artifact text gateway-key'], 401), 'The embeddings request failed (HTTP 401).'],
    'redirected' => [fn () => Http::response('', 302, ['Location' => 'https://elsewhere.test']), 'The embeddings request failed (HTTP 302).'],
    'unreachable' => [fn () => Http::failedConnection(), 'The embeddings request timed out or could not connect.'],
]);

test('the sidecar renders the signed link and its text is indexed', function () {
    configureArtifactLinks();
    app()->bind(RendererContract::class, PlaywrightRenderer::class);
    Http::fake(['renderer.test:3000/render' => Http::response(['text' => ' Revenue is 42 million ', 'title' => 'Q3', 'headings' => ['Results']])]);
    $team = Team::factory()->create(['slug' => 'acme']);

    $entry = app(IndexingService::class)->indexArtifact($team, ARTIFACT_LINK_ID, '<div id="root"></div>', ['agent' => null, 'repo_url' => null, 'commit_sha' => null]);

    expect($entry->rendered)->toBeTrue()
        ->and($entry->extracted_text)->toBe('Revenue is 42 million')
        ->and($entry->title)->toBe('Q3')
        ->and($entry->headings)->toBe(['Results']);
    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $query);

        return parse_url($request['url'], PHP_URL_HOST) === 'acme--'.ARTIFACT_LINK_ID.'.artfct.dev'
            && artifactTokenVerifies($query['token'], ARTIFACT_LINK_ID, ARTIFACT_LINK_SECRET, now()->timestamp);
    });
});

test('the queue retries a render that ran out of time and not one that failed', function (Closure $response, string $exception) {
    configureArtifactLinks();
    Http::fake(['*' => $response()]);

    expect(fn () => app(PlaywrightRenderer::class)->render('acme', ARTIFACT_LINK_ID, ''))
        ->toThrow(fn (RuntimeException $thrown) => expect($thrown::class)->toBe($exception)
            ->and($thrown->getMessage())->not->toContain('token='));
})->with([
    'timeout' => [fn () => Http::response(['error' => 'timeout'], 504), RenderTimeoutException::class],
    'busy' => [fn () => Http::response(['error' => 'busy'], 503), RenderTimeoutException::class],
    'unreachable' => [fn () => Http::failedConnection(), RenderTimeoutException::class],
    'refused by the engine' => [fn () => Http::response(['error' => 'artifact_not_served'], 502), RuntimeException::class],
    'malformed' => [fn () => Http::response(['text' => 'x', 'headings' => [1]]), RuntimeException::class],
]);

test('nothing is sent anywhere when an endpoint is not configured', function () {
    configureArtifactLinks();
    config(['indexing.embeddings.url' => null, 'indexing.reranker.url' => null, 'indexing.renderer.url' => null]);
    Http::fake();

    expect(fn () => app(OpenAiCompatibleEmbeddings::class)->embed(['text']))->toThrow(RuntimeException::class, 'not configured')
        ->and(fn () => app(OpenAiCompatibleReranker::class)->rerank('query', gatewayCandidates(1)))->toThrow(RuntimeException::class, 'not configured')
        ->and(fn () => app(PlaywrightRenderer::class)->render('acme', ARTIFACT_LINK_ID, ''))->toThrow(RuntimeException::class, 'not configured');
    Http::assertNothingSent();
});

test('a self-hosted deployment starts without Cloudflare, and hosted keeps it', function (bool $selfHosted, array $drivers) {
    $names = ['ARTFCT_SELF_HOSTED', 'INDEXING_EMBEDDINGS', 'INDEXING_RERANKER', 'INDEXING_RENDERER'];
    $before = array_map(fn (string $name) => $_SERVER[$name] ?? null, array_combine($names, $names));
    try {
        foreach ($names as $name) {
            // A Compose file passes an unset variable on as an empty value.
            $_SERVER[$name] = '';
        }
        $_SERVER['ARTFCT_SELF_HOSTED'] = $selfHosted ? 'true' : 'false';
        $config = require config_path('indexing.php');
    } finally {
        foreach ($before as $name => $value) {
            if ($value === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $value;
            }
        }
    }

    expect([$config['embeddings']['driver'], $config['reranker']['driver'], $config['renderer']['driver']])->toBe($drivers);
})->with([
    'self-hosted' => [true, ['disabled', 'disabled', 'playwright']],
    'hosted' => [false, ['cloudflare', 'cloudflare', 'cloudflare']],
]);

test('a misspelled driver stops the app from choosing one for you', function () {
    config(['indexing.embeddings.driver' => 'opanai']);

    expect(fn () => AppServiceProvider::indexingDriver('embeddings', ['cloudflare' => EmbeddingsContract::class]))
        ->toThrow(InvalidArgumentException::class, 'Unknown indexing embeddings driver [opanai]. Use one of: cloudflare.');
});

test('search without a model indexes text only and finds it by its words', function () {
    config(['indexing.minimum_search_relevance' => 0.99]);
    app()->instance(EmbeddingsContract::class, new DisabledEmbeddings);
    app()->instance(RerankerContract::class, new DisabledReranker);
    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'no-model']);
    foreach (['refunds' => 'Refund policy for annual plans, agreed with finance.', 'roadmap' => 'Roadmap for the mobile app, reviewed each quarter.'] as $id => $text) {
        app(ArtifactDirectory::class)->seedArtifact([
            'id' => $id, 'org_id' => $team->slug, 'user_id' => 1, 'title' => $id,
            'created_at' => now()->toIso8601String(), 'revoked_at' => null, 'provenance' => [],
        ]);
        app(IndexingService::class)->indexArtifact($team, $id, "<p>{$text}</p>", ['agent' => null, 'repo_url' => null, 'commit_sha' => null]);
    }

    $chunks = app(VectorIndexContract::class)->allVectorsForOrg($team->slug);
    expect(array_map(fn (VectorChunk $chunk): array => $chunk->vector, $chunks))->toBe([[], []]);

    $search = fn (string $query): array => array_map(fn ($result): string => $result->id, app(SearchService::class)->search($team, $query, [], 5, 'tester'));
    expect($search('refund finance'))->toBe(['refunds'])
        ->and($search('helicopter'))->toBe([]);
});
