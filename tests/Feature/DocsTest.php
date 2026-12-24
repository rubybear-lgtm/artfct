<?php

use App\Mcp\Servers\ArtfctServer;
use App\Mcp\Tools\OpenAiUiTool;
use App\Support\AiToolSetup;
use App\Support\PublicOpenApi;
use App\Support\PublicPricing;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * The docs page copy plus the setup data it renders, whitespace-collapsed, so
 * copy assertions hold whether a sentence lives in the page or in AiToolSetup.
 */
function docsCopy(): string
{
    $setup = json_encode(
        AiToolSetup::forCurrentEnvironment()->toArray(),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    );

    return preg_replace('/\s+/', ' ', file_get_contents(resource_path('js/pages/docs.tsx')).$setup);
}

test('docs page renders the generated OpenAPI contract', function () {
    $response = $this->get(route('docs'));

    $response
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('docs')
            ->where('contract.openapi', '3.1.0')
            ->has('contract.paths'));

    $contract = $response->inertiaProps('contract');

    expect($contract)
        ->toBe(PublicOpenApi::document((string) config('app.url')))
        ->and($contract['paths'])
        ->toHaveKeys([
            '/v1/artifacts',
            '/v1/artifacts/{id}',
            '/p/{id}',
        ])
        ->and($contract['paths'])->not->toHaveKey('/v1/search')
        ->and($contract['paths'])->not->toHaveKey('/internal/worker-events')
        ->and($contract['paths']['/v1/artifacts'])->not->toHaveKey('get');
});

test('hosted MCP docs and API reference use the URL configured for the current environment', function (string $baseUrl) {
    config(['app.url' => $baseUrl]);

    $this->get(route('docs'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('docs')
            ->where('contract.servers.0.url', $baseUrl));
})->with([
    'staging' => 'https://staging.artfct.dev',
    'production' => 'https://artfct.dev',
]);

test('the MCP config block on the docs page is the hosted URL only', function () {
    config(['app.url' => 'https://staging.artfct.dev']);

    $this->get(route('docs'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('setup.mcpUrl', 'https://staging.artfct.dev/mcp')
            ->where('setup.llmsFullUrl', 'https://staging.artfct.dev/llms-full.txt')
            ->where('setup.guides.0.id', 'connect-claude-code')
            ->where('setup.guides.0.steps.0.code', "/plugin marketplace add artfct-dev/artfct-plugin\n/plugin install artfct@artfct")
            ->where('setup.guides.0.fallback.steps.0.code', 'claude mcp add --transport http artfct https://staging.artfct.dev/mcp')
            ->missing('setup.quickInstall')
            ->where('setup.skills.0.install', 'https://github.com/artfct-dev/artfct-plugin'));

    expect(file_get_contents(resource_path('js/pages/docs.tsx')))->not->toContain('add-mcp');

    expect(file_get_contents(resource_path('js/pages/docs.tsx')))
        ->toContain('<CodeBlock code={setup.mcpUrl} />')
        ->not->toContain('"command": "artfct"');
});

test('one-click install links carry the hosted MCP URL', function () {
    $setup = new AiToolSetup('https://staging.artfct.dev');

    $cursorConfig = json_decode((string) base64_decode(substr($setup->cursorInstallLink(), strpos($setup->cursorInstallLink(), 'config=') + 7)), true);
    $vscodeConfig = json_decode(urldecode(substr($setup->vscodeInstallLink(), strpos($setup->vscodeInstallLink(), '?') + 1)), true);

    expect($setup->cursorInstallLink())->toStartWith('cursor://anysphere.cursor-deeplink/mcp/install?name=artfct&config=')
        ->and($cursorConfig)->toBe(['url' => 'https://staging.artfct.dev/mcp'])
        ->and($setup->cursorWebInstallLink())->toStartWith('https://cursor.com/install-mcp?')
        ->and($setup->vscodeInstallLink())->toStartWith('vscode:mcp/install?')
        ->and($vscodeConfig)->toBe(['name' => 'artfct', 'type' => 'http', 'url' => 'https://staging.artfct.dev/mcp'])
        ->and($setup->vscodeWebInstallLink())->toStartWith('https://vscode.dev/redirect/mcp/install?');

    $guides = collect($setup->guides())->keyBy('id');

    expect($guides['connect-cursor']['fallback']['installLink'])->toBe($setup->cursorInstallLink())
        ->and($guides['connect-vscode']['fallback']['installLink'])->toBe($setup->vscodeInstallLink());

    config(['app.url' => 'https://staging.artfct.dev']);

    $this->get(route('docs'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('setup.cursorInstallLink', $setup->cursorInstallLink())
            ->where('setup.vscodeInstallLink', $setup->vscodeInstallLink()));

    expect($this->get('/llms-full.txt')->getContent())
        ->toContain($setup->cursorInstallLink())
        ->toContain($setup->vscodeWebInstallLink());
});

test('the agent setup prompt connects, verifies and hands over to set-up, leaving sign-in to the person', function () {
    $setup = new AiToolSetup('https://staging.artfct.dev');

    expect($setup->agentSetupPrompt())
        ->toContain("\n\n{\n    \"mcpServers\": {\n        \"artfct\": {\n            \"type\": \"http\",\n            \"url\": \"https://staging.artfct.dev/mcp\"\n        }\n    }\n}\n\n")
        ->toContain('Work out which app you are running in')
        ->not->toContain('npx skills add')
        ->not->toContain('artfct-init')
        ->toContain('If your app installs Agent Plugins from a repository')
        ->toContain('Kiro, OpenHands or Perplexity Computer')
        ->toContain('offer to help connect them to the same workspace')
        ->not->toContain('not yet tested')
        ->toContain('https://staging.artfct.dev/mcp')
        ->toContain('get_connection')
        ->toContain('call `get_guidance` with topic `onboarding` and `host`')
        ->toContain('`coding-agent` for any other coding agent such as Codex or VS Code')
        ->toContain('Set-up ends there')
        ->toContain('restart')
        ->toContain('Never ask me for a password or a token')
        ->toContain('Connected to the wrong team')
        ->not->toContain($setup->projectInstructions())
        ->toContain('https://staging.artfct.dev/llms-full.txt')
        ->and($setup->projectInstructions())
        ->toContain('base_version')
        ->and($setup->agentInstructionLine())
        ->toContain('search_artifacts')
        ->toContain('deploy_artifact');

    config(['app.url' => 'https://staging.artfct.dev']);

    $this->get(route('docs'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('setup.agentSetupPrompt', $setup->agentSetupPrompt())
            ->where('setup.agentInstructionLine', $setup->agentInstructionLine()));

    expect($this->get('/llms-full.txt')->getContent())
        ->toContain($setup->agentSetupPrompt());
});

test('the docs document only the hosted server', function () {
    $page = file_get_contents(resource_path('js/pages/docs.tsx'));

    expect($page)
        ->not->toContain('install.sh')
        ->not->toContain('artfct deploy')
        ->not->toContain('artfct setup')
        ->not->toContain('artfct mcp serve')
        ->not->toContain('artfct doctor')
        ->not->toContain('id="cli"')
        ->not->toContain('optional command line');
});

test('connection guidance is hosted only and states its limits', function () {
    $page = file_get_contents(resource_path('js/pages/docs.tsx'));
    $connections = file_get_contents(resource_path('js/pages/teams/mcp-connections.tsx'));

    expect($connections)->not->toContain('Local CLI')
        ->and($connections)->not->toContain('install.sh')
        ->and($connections)->not->toContain('artfct setup')
        ->and($connections)->not->toContain('artfct login');

    expect(config('auth.mcp_throttle_per_minute'))->toBe(120)
        ->and(config('auth.mcp_activity_retention_days'))->toBe(90)
        ->and(docsCopy())->toContain('120 requests per minute')
        ->and(docsCopy())->toContain('90 days by default');
});

test('the MCP docs explain workspace terminology and first-time access', function () {
    $page = preg_replace('/\s+/', ' ', file_get_contents(resource_path('js/pages/docs.tsx')));

    expect($page)
        ->toContain('your organization is called a team')
        ->toContain('your AI tool may also call it a workspace')
        ->toContain('AI tool connections')
        ->toContain('Artfct asks you to create')
        ->toContain('ask its administrator to invite')
        ->toContain('agent token')
        ->toContain('Agent &amp; API tokens')
        ->toContain('connect-agent-token')
        ->toContain('This address belongs to the site you are reading now')
        ->toContain('login.url()')
        ->toContain('terms.url()')
        ->toContain('privacy.url()');
});

test('team wording replaces workspace everywhere outside AI tool terminology', function () {
    $page = docsCopy();
    $landing = preg_replace('/\s+/', ' ', file_get_contents(resource_path('js/pages/landing.tsx')));

    expect($page)
        ->toContain('Save new artifacts to your team.')
        ->toContain('pick the team on the approval page')
        ->toContain('publish to your team and find what is already there')
        ->not->toContain('team’s workspace')
        ->and($page)->toContain('your AI tool may also call it a workspace')
        ->and($page)->toContain('Which Artfct workspace am I connected to?')
        ->and($landing)->not->toContain('shared workspace')
        ->and(file_get_contents(resource_path('js/components/home/campaign.tsx')))->toContain('One spec changes.')
        ->and(file_get_contents(resource_path('js/pages/landing.tsx')))->toContain('Your team works together.');
});

test('the docs give step-by-step setup for every verified AI tool', function () {
    $setup = new AiToolSetup('https://staging.artfct.dev');
    $guides = collect($setup->guides())->keyBy('id');
    $codes = fn (string $id): array => collect($guides[$id]['steps'])->pluck('code')->filter()->values()->all();

    $fallbackCodes = fn (string $id): array => collect($guides[$id]['fallback']['steps'])->pluck('code')->filter()->values()->all();

    // RUB-597: a plugin guide is verified only where the plugin install itself
    // was run for real; OpenCode's verification is for its server steps.
    expect($guides->where('verified', true)->keys()->all())
        ->toBe(['connect-claude-code', 'connect-codex', 'connect-hermes', 'connect-openclaw', 'connect-opencode'])
        ->and($codes('connect-claude-code'))->toBe(["/plugin marketplace add artfct-dev/artfct-plugin\n/plugin install artfct@artfct"])
        ->and($fallbackCodes('connect-claude-code'))->toBe(['claude mcp add --transport http artfct https://staging.artfct.dev/mcp'])
        ->and($codes('connect-codex'))->toBe(["codex plugin marketplace add artfct-dev/artfct-plugin\ncodex plugin add artfct@artfct", 'codex mcp login artfct'])
        ->and($fallbackCodes('connect-codex'))->toBe(['codex mcp add artfct --url https://staging.artfct.dev/mcp', 'codex mcp login artfct'])
        ->and($codes('connect-hermes'))->toBe(["hermes plugins install artfct-dev/artfct-plugin\nhermes plugins enable artfct"])
        ->and($codes('connect-openclaw'))->toBe(['openclaw plugins install artfct --marketplace https://github.com/artfct-dev/artfct-plugin'])
        ->and($codes('connect-opencode'))->toBe(['opencode mcp add artfct --url https://staging.artfct.dev/mcp', 'opencode mcp auth artfct'])
        ->and($guides['connect-opencode']['steps'][1]['text'])->toContain('select Approve once')
        ->and($codes('connect-antigravity'))->toBe(['agy plugin install https://github.com/artfct-dev/artfct-plugin'])
        ->and($fallbackCodes('connect-antigravity')[0])->toBe('agy mcp add artfct https://staging.artfct.dev/mcp')
        ->and(json_decode($fallbackCodes('connect-antigravity')[1], true))->toBe(['artfct' => ['serverUrl' => 'https://staging.artfct.dev/mcp', 'oauth' => []]])
        ->and($guides['connect-antigravity']['fallback']['steps'][1]['text'])->toContain('~/.gemini/config/mcp_config.json');

    expect(docsCopy())
        ->toContain('Which Artfct workspace am I connected to?')
        ->toContain('claude mcp remove artfct');
});

test('setup guides for tools we have not verified end to end carry their steps without a public untested label', function () {
    $guides = collect((new AiToolSetup('https://artfct.dev'))->guides())->keyBy('id');

    expect($guides->where('verified', false)->keys()->all())
        ->toBe(['connect-copilot', 'connect-devin', 'connect-omp', 'connect-antigravity', 'connect-claude', 'connect-chatgpt', 'connect-perplexity', 'connect-grok-bot', 'connect-mausbot', 'connect-cursor', 'connect-vscode', 'connect-kiro', 'connect-windsurf', 'connect-zed', 'connect-openhands', 'connect-other'])
        ->and(json_decode(collect($guides['connect-omp']['steps'])->pluck('code')->filter()->values()->all()[0], true))->toBe(['mcpServers' => ['artfct' => ['type' => 'http', 'url' => 'https://artfct.dev/mcp']]])
        ->and($guides['connect-omp']['steps'][0]['text'])->toContain('~/.omp/agent/mcp.json')
        ->and(collect($guides['connect-copilot']['steps'])->pluck('code')->filter()->values()->all())->toBe(['copilot plugin install artfct-dev/artfct-plugin'])
        ->and(collect($guides['connect-cursor']['steps'])->pluck('code')->filter()->values()->all())->toBe(['git clone https://github.com/artfct-dev/artfct-plugin ~/.cursor/plugins/local/artfct'])
        ->and(collect($guides['connect-cursor']['fallback']['steps'])->pluck('code')->filter()->all())->toContain('cursor-agent mcp login artfct')
        ->and(json_decode($guides['connect-vscode']['fallback']['steps'][0]['code'], true))->toBe(['servers' => ['artfct' => ['type' => 'http', 'url' => 'https://artfct.dev/mcp']]])
        ->and(json_decode($guides['connect-windsurf']['steps'][0]['code'], true))->toBe(['mcpServers' => ['artfct' => ['serverUrl' => 'https://artfct.dev/mcp']]]);

    expect(file_get_contents(resource_path('js/pages/docs.tsx')))
        ->not->toContain('{!guide.verified && (')
        ->not->toContain('Not yet tested by us');

    expect(file_get_contents(resource_path('js/pages/connect-show.tsx')))
        ->not->toContain('verified end to end');
});

test('the documented actions match the tools the server registers for the model', function () {
    $registered = collect((new ReflectionClass(ArtfctServer::class))->getProperty('tools')->getDefaultValue())
        ->reject(fn (string $tool): bool => is_subclass_of($tool, OpenAiUiTool::class))
        ->map(fn (string $tool): string => (new ReflectionClass($tool))->getAttributes(Name::class)[0]->getArguments()[0])
        ->sort()
        ->values()
        ->all();

    $documented = collect((new AiToolSetup('https://artfct.dev'))->tools())->pluck('name')->sort()->values()->all();

    expect($documented)->toBe($registered);
});

test('every documented action needs a permission the docs explain', function () {
    $setup = new AiToolSetup('https://artfct.dev');
    $permissions = collect($setup->permissions())->pluck('name')->push('Any');

    foreach ($setup->tools() as $tool) {
        expect($permissions)->toContain($tool['permission']);
    }
});

test('llms.txt indexes the docs for AI tools', function () {
    config(['app.url' => 'https://staging.artfct.dev']);

    $response = $this->get('/llms.txt');

    $response->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

    expect($response->getContent())
        ->toStartWith("# Artfct\n\n> ")
        ->toContain('https://staging.artfct.dev/mcp')
        ->toContain('(https://staging.artfct.dev/llms-full.txt)')
        ->toContain('(https://staging.artfct.dev/docs#mcp)')
        ->toContain('(https://staging.artfct.dev/docs#rest-api)');
});

test('llms-full.txt carries every setup guide, action and endpoint the docs page shows', function () {
    config(['app.url' => 'https://staging.artfct.dev']);
    $setup = AiToolSetup::forCurrentEnvironment();

    $response = $this->get('/llms-full.txt');

    $response->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
    $body = $response->getContent();

    expect($body)
        ->not->toContain('add-mcp')
        ->toContain($setup->pluginRepoUrl())
        ->toContain($setup->projectInstructions())
        ->toContain('An agent does not add this during set-up')
        ->not->toContain('offers to set up your project')
        ->toContain("### ChatGPT\n")
        ->not->toContain('not yet tested')
        ->not->toContain('deploy_to_canvas');

    foreach ($setup->guides() as $guide) {
        expect($body)->toContain("### {$guide['label']}");

        foreach ($guide['steps'] as $step) {
            expect($body)->toContain($step['text']);

            foreach (explode("\n", $step['code'] ?? '') as $line) {
                expect($body)->toContain($line);
            }
        }
    }

    $agentToken = $setup->agentTokenSetup();
    expect($body)->toContain("### {$agentToken['title']}")
        ->toContain($agentToken['intro']);
    foreach ($agentToken['steps'] as $step) {
        expect($body)->toContain($step['text']);
    }

    foreach ([...$setup->tools(), ...$setup->permissions(), ...$setup->troubleshooting(), ...$setup->skills()] as $row) {
        expect($body)->toContain($row['name']);
    }

    expect($body)
        ->toContain('`POST /v1/artifacts`')
        ->toContain('/openapi.json')
        ->not->toContain('`GET /v1/artifacts`')
        ->not->toContain('`POST /v1/search`')
        ->not->toContain('`POST /internal/worker-events`')
        ->not->toContain('`POST /v1/internal/org-limits`');
});

test('openapi.json serves the public contract without internal or unimplemented routes', function () {
    config(['app.url' => 'https://staging.artfct.dev']);

    $response = $this->get('/openapi.json');

    $response->assertOk()->assertHeader('Content-Type', 'application/json; charset=UTF-8');

    $document = $response->json();

    expect($document['openapi'])->toBe('3.1.0')
        ->and($document['servers'][0]['url'])->toBe('https://staging.artfct.dev')
        ->and($document['paths'])->toHaveKey('/v1/artifacts')
        ->and($document['paths']['/v1/artifacts'])->toHaveKey('post')
        ->and($document['paths']['/v1/artifacts'])->not->toHaveKey('get')
        ->and($document['paths'])->not->toHaveKey('/v1/search')
        ->and($document['paths'])->not->toHaveKey('/internal/worker-events')
        ->and($document['paths'])->not->toHaveKey('/v1/internal/org-limits')
        ->and($document['components']['schemas'])->not->toHaveKey('SearchRequest')
        ->and(collect($document['tags'] ?? [])->pluck('name')->all())->toContain('Retrieval');
});

function docsHtmlWithoutInertiaPage(string $html): string
{
    $html = preg_replace('#<script data-page="app" type="application/json">.*?</script>#s', '', $html) ?? $html;

    return preg_replace('#<script[^>]*type="application/(ld\+)?json"[^>]*>.*?</script>#s', '', $html) ?? $html;
}

test('docs crawler fallback states Free plan limits without relying on Inertia JSON', function () {
    $html = docsHtmlWithoutInertiaPage($this->get(route('docs'))->assertOk()->getContent());

    expect($html)
        ->toContain(PublicPricing::freePlanSentence())
        ->toContain('no npm or CLI install');
});

test('docs SSR HTML renders every AI tool tab panel when the SSR server is available', function () {
    $html = $this->get(route('docs'))->assertOk()->getContent();
    $guideIds = collect(AiToolSetup::forCurrentEnvironment()->guides())->pluck('id')->all();

    expect($html)->toContain('data-server-rendered')
        ->and(substr_count($html, 'role="tabpanel"'))->toBe(21)
        ->and(preg_match_all('/role="tabpanel"[^>]*\shidden|hidden[^>]*role="tabpanel"/', $html))->toBe(20)
        ->and($html)->toContain(PublicPricing::freePlanSentence());

    foreach ($guideIds as $id) {
        expect($html)->toContain('id="'.$id.'-panel"');
    }
})->skip(fn () => getenv('TEST_INERTIA_SSR') !== 'true', 'Needs TEST_INERTIA_SSR=true so feature requests use the Inertia SSR daemon.');

test('docs Inertia payload and HTML omit internal and unimplemented OpenAPI routes', function () {
    $response = $this->get(route('docs'))->assertOk();
    $html = docsHtmlWithoutInertiaPage($response->getContent());
    $paths = $response->inertiaProps('contract.paths');

    expect($paths)->not->toHaveKey('/v1/search')
        ->and($paths)->not->toHaveKey('/internal/worker-events')
        ->and($paths)->not->toHaveKey('/v1/internal/org-limits')
        ->and($html)->not->toContain('/internal/worker-events')
        ->and($html)->not->toContain('/v1/internal/org-limits');
});

test('docs and llms copy state Free plan limits and that there is no npm CLI', function () {
    config(['app.url' => 'https://staging.artfct.dev']);

    $docs = preg_replace('/\s+/', ' ', file_get_contents(resource_path('js/pages/docs.tsx')));
    $llms = $this->get('/llms-full.txt')->assertOk()->getContent();
    $index = $this->get('/llms.txt')->assertOk()->getContent();
    $agentToken = AiToolSetup::forCurrentEnvironment()->agentTokenSetup();

    $docsHtml = docsHtmlWithoutInertiaPage($this->get(route('docs'))->assertOk()->getContent());

    expect($docs)
        ->toContain('npx artfct')
        ->toContain('unrelated package')
        ->and($this->get(route('docs'))->assertOk()->inertiaProps('freePlanLimits'))
        ->toBe(PublicPricing::freePlanSentence())
        ->and($docsHtml)
        ->toContain(PublicPricing::freePlanSentence())
        ->and($llms)
        ->toContain('50 artifacts per month')
        ->toContain('500 MiB storage')
        ->toContain('npx artfct')
        ->toContain('unrelated package')
        ->and(substr_count($llms, $agentToken['intro']))->toBe(1)
        ->and($index)
        ->toContain('50 artifacts per month')
        ->toContain('npx artfct');
});

test('artfct-pstack blog uses namespaced setup commands for Claude Code and Codex', function () {
    $markdown = $this->get('/blog/artfct-pstack', ['Accept' => 'text/markdown'])
        ->assertOk()
        ->getContent();

    expect($markdown)
        ->toContain('/artfct-pstack:setup-artfct')
        ->toContain('/artfct-pstack:setup-pstack-omp')
        ->toContain('/artfct-pstack:poteto-mode')
        ->toContain('/artfct-pstack:publish-evidence')
        ->toContain('artfct-pstack:setup-artfct')
        ->toContain('artfct-pstack:setup-pstack-omp')
        ->not->toContain("```bash\n/setup-artfct\n/setup-pstack-omp\n```")
        ->not->toContain('- `/poteto-mode fix the scroll drift');
});

test('the MausBot guide and its failure check appear on the docs page and in llms-full.txt', function () {
    config(['app.url' => 'https://staging.artfct.dev']);

    $guide = collect(AiToolSetup::forCurrentEnvironment()->guides())->firstWhere('id', 'connect-mausbot');

    expect($guide)->not->toBeNull()
        ->and($guide['method'])->toBe('Remote MCP')
        ->and($guide['kind'])->toBe('chat')
        ->and($guide['verified'])->toBeFalse()
        ->and($guide['steps'][0]['code'])->toBe('https://staging.artfct.dev/mcp')
        ->and($guide['steps'][2]['text'])->toContain('Which Artfct workspace am I connected to?');

    $body = $this->get('/llms-full.txt')->assertOk()->getContent();

    expect($body)->toContain("### {$guide['label']}");

    foreach ($guide['steps'] as $step) {
        expect($body)->toContain($step['text']);

        foreach (explode("\n", $step['code'] ?? '') as $line) {
            expect($body)->toContain($line);
        }
    }

    expect($body)
        ->toContain('`POST https://staging.artfct.dev/mcp`')
        ->toContain('`401`')
        ->toContain('`WWW-Authenticate`');

    expect(docsCopy())
        ->toContain('an unauthenticated `POST https://staging.artfct.dev/mcp` answers `401` with a `WWW-Authenticate` header');
});

test('the connections page links to the setup guide that exists on the docs page', function () {
    $connections = file_get_contents(resource_path('js/pages/teams/mcp-connections.tsx'));
    $page = file_get_contents(resource_path('js/pages/docs.tsx'));

    expect($connections)
        ->toContain('${docs.url()}#mcp')
        ->not->toContain('#cli')
        ->and($page)->toContain('id="mcp"');
});

/*
 * Guards the tab pattern the way the tests above guard the guide content:
 * the roving tabIndex and arrow keys are client-only, so a source assertion
 * is the only check that fails if someone drops them.
 */
test('the AI tool tabs keep roving focus and arrow-key navigation', function () {
    $page = preg_replace('/\s+/', ' ', file_get_contents(resource_path('js/pages/docs.tsx')));

    expect($page)
        ->toContain('role="tablist"')
        ->toContain('tabIndex={guide.id === current.id ? 0 : -1}')
        ->toContain("case 'ArrowLeft':")
        ->toContain("case 'ArrowRight':")
        ->toContain("case 'Home':")
        ->toContain("case 'End':")
        ->toContain("querySelectorAll<HTMLButtonElement>('[role=\"tab\"]')")
        ->toContain('.focus();');
});

test('every JSON snippet in the setup guides is pretty-printed', function () {
    $snippets = collect((new AiToolSetup('https://artfct.dev'))->guides())
        ->flatMap(fn (array $guide): array => collect($guide['steps'])->pluck('code')->filter()->all())
        ->filter(fn (string $code): bool => str_starts_with(ltrim($code), '{'));

    expect($snippets)->not->toBeEmpty();

    foreach ($snippets as $code) {
        $pretty = json_encode(json_decode($code, false, flags: JSON_THROW_ON_ERROR), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        expect($code)->toBe($pretty)->toContain("\n    ");
    }
});
