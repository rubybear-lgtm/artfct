<?php

namespace App\Http\Controllers;

use App\Support\AiToolSetup;
use App\Support\LandingAnswers;
use App\Support\PublicOpenApi;
use App\Support\PublicPricing;
use Illuminate\Http\Response;

/**
 * Serves the docs in the llms.txt format (https://llmstxt.org) so an AI tool
 * can read them without rendering the page: `/llms.txt` is a short index and
 * `/llms-full.txt` is the whole connection guide plus the REST API summary.
 */
class LlmsTextController extends Controller
{
    public function index(): Response
    {
        $setup = AiToolSetup::forCurrentEnvironment();
        $base = $setup->baseUrl;

        $lines = [
            '# Artfct',
            '',
            '> Artfct keeps what your AI tools make (reports, dashboards, tables, documents and mockups), shares it with your team, and lets every connected AI tool search and read it, with sources.',
            '',
            "Connect an AI tool by adding the hosted server address {$setup->mcpUrl()} and approving the sign-in in your browser, or by pasting an agent token as an Authorization Bearer header for bots that cannot open a browser. Artfct (artfct.dev) has no npm or CLI install (`npx artfct` is an unrelated package).",
            '',
            PublicPricing::freePlanSentence(),
            '',
            '## Docs',
            '',
            "- [Artfct questions and answers]({$base}/#questions)",
            "- [Full documentation for AI tools]({$base}/llms-full.txt): every setup guide, the tools, permissions, troubleshooting and the REST API in one file",
            "- [Agent setup guides]({$base}/connect): per-tool install pages for Claude Code, Codex, Cursor, VS Code, GitHub Copilot, Antigravity, ChatGPT and more",
            "- [Connect your AI tool]({$base}/docs#mcp): install the Artfct plugin in any Agent Plugins client (Claude Code, Codex, Cursor, VS Code, GitHub Copilot, Antigravity and more), or add the server to ChatGPT, OpenCode, OMP, Windsurf, Zed and any other tool",
            "- [Connect with a header]({$base}/docs#connect-agent-token): agent tokens for bots and custom connectors",
            "- [What your AI tool can do]({$base}/docs#connect-tools): the tools a connected AI tool can call",
            "- [Skills]({$base}/docs#skills): optional guidance packs for AI tools",
            "- [artfct-pstack verification proof]({$base}/blog/artfct-pstack): independent MIT-licensed add-on adapting Lauren Tan's upstream pstack skills to publish verification proof, decision logs and feature maps to Artfct (not official pstack)",
            "- [AI artifact management]({$base}/blog/ai-artifact-management): how to keep, find, update and retire finished AI outputs across tools",
            "- [REST API reference]({$base}/docs#rest-api): for your own code",
            "- [OpenAPI JSON]({$base}/openapi.json): public OpenAPI 3.1 document (internal and unimplemented routes omitted)",
            '',
            '## Optional',
            '',
            "- [Terms]({$base}/terms)",
            "- [Privacy policy]({$base}/privacy)",
        ];

        return $this->plainText($lines);
    }

    public function full(): Response
    {
        $setup = AiToolSetup::forCurrentEnvironment();

        $lines = [
            '# Artfct documentation',
            '',
            '> Artfct keeps what your AI tools make, shares it with your team, and lets every connected AI tool search and read it, with sources.',
            '',
            ...LandingAnswers::markdown(),
            '## Connect your AI tool',
            '',
            'Artfct (artfct.dev) has no npm or CLI install (`npx artfct` is an unrelated package). Connect at '.$setup->mcpUrl().' with browser OAuth; use an Authorization: Bearer agent token only for bots that cannot open a browser.',
            '',
            'Artfct ships as an Agent Plugin (https://agent-plugins.org). If your AI tool installs plugins, install the Artfct plugin from this repository with the tool\'s own plugin install: one install brings the Artfct skills and the connection, and you approve the sign-in in your browser. Per-tool setup pages live at '."{$setup->baseUrl}/connect".' and each guide below gives the exact install.',
            '',
            ...$this->codeBlock($setup->pluginRepoUrl()),
            '',
            'Tools without plugin support connect to the hosted server instead. Add this address and approve the sign-in that opens in your browser. Use the same address on every tool:',
            '',
            ...$this->codeBlock($setup->mcpUrl()),
            '',
            '### One-click server install (Cursor and VS Code)',
            '',
            'Cursor and VS Code open an install prompt straight from a link. Each still asks you to sign in the first time you use it.',
            '',
            ...$this->codeBlock($setup->cursorInstallLink()),
            ...$this->codeBlock($setup->cursorWebInstallLink()),
            ...$this->codeBlock($setup->vscodeInstallLink()),
            ...$this->codeBlock($setup->vscodeWebInstallLink()),
            '',
        ];

        foreach ($setup->guides() as $guide) {
            $lines[] = "### {$guide['label']}";
            $lines[] = '';
            $lines[] = $setup->guideMarkdown($guide);
            $lines[] = '';
        }

        $lines = [
            ...$lines,
            '### Check that it works',
            '',
            'Ask your AI tool: "Which Artfct workspace am I connected to?" It should answer with your team’s name.',
            '',
            "### {$setup->agentTokenSetup()['title']}",
            '',
            $setup->guideMarkdown($setup->agentTokenSetup()),
            '',
            '## What your AI tool can do',
            '',
            '| Tool | What it does | Permission |',
            '| --- | --- | --- |',
            ...array_map(
                fn (array $tool): string => "| `{$tool['name']}` | {$tool['does']} | {$tool['permission']} |",
                $setup->tools(),
            ),
            '',
            '## Permissions',
            '',
            'During sign-in your tool asks for the permissions it needs and you approve them. Each connection only reaches the team you signed in to.',
            '',
            '| Permission | Allows | Details |',
            '| --- | --- | --- |',
            ...array_map(
                fn (array $permission): string => "| `{$permission['name']}` | {$permission['type']} | {$permission['note']} |",
                $setup->permissions(),
            ),
            '',
            '## Troubleshooting',
            '',
            ...array_map(
                fn (array $problem): string => "- **{$problem['name']}** ({$problem['type']}): {$problem['note']}",
                $setup->troubleshooting(),
            ),
            '',
            '## Limits and data kept',
            '',
            PublicPricing::freePlanSentence(),
            '',
            'Each team can make 120 requests per minute, and so can each connection. Past that, your tool is asked to wait (status 429, with a Retry-After header). Records of what connected tools did are kept for 90 days by default.',
            '',
            '## Project instructions',
            '',
            'Optional, and for a person to do by hand. An agent does not add this during set-up. Paste it into AGENTS.md, CLAUDE.md or your Cursor rules so your AI tool knows when to use Artfct. It stays in the file until you delete it:',
            '',
            ...$this->codeBlock($setup->projectInstructions(), 'md'),
            '',
            'Or paste this into any agent. It finds the steps for its own app, connects (or walks you through it), and checks the connection. It does not change project files:',
            '',
            ...$this->codeBlock($setup->agentSetupPrompt()),
            '',
            '## Skills',
            '',
            ...array_map(
                fn (array $skill): string => "- **{$skill['name']}**: {$skill['note']} Install with `{$skill['install']}`.",
                $setup->skills(),
            ),
            '',
            '### Verification proof with artfct-pstack',
            '',
            "Guide: {$setup->baseUrl}/blog/artfct-pstack (repository: https://github.com/artfct-dev/artfct-pstack).",
            '',
            'Upstream pstack is Lauren Tan’s (poteto) MIT-licensed verification workflow at https://github.com/cursor/plugins/tree/main/pstack. `artfct-pstack` is Artfct’s independent MIT-licensed add-on — not official pstack, not a rebrand, and not endorsed by Cursor or Lauren Tan — that adapts those skills and adds setup and publishing so teams can publish verification proof, decision logs, feature maps and browser evidence to a shared Artfct library across Claude Code, Codex, Antigravity, OMP, OpenClaw, Hermes, GitHub Copilot and Cursor. Install `artfct-plugin` first to connect Artfct; without Artfct connected, runs stay local like plain pstack.',
            '',
            '### AI artifact management',
            '',
            "Guide: {$setup->baseUrl}/blog/ai-artifact-management.",
            '',
            'AI artifact management is the process of saving finished AI outputs where a team can find them again, keep them up to date, and retire them when they are out of date. Artfct is one option: connect tools over MCP, publish finished HTML or Markdown, update versions at the same link, and search the library from connected agents.',
            '',
            ...PublicOpenApi::restApiSummaryLines($setup->baseUrl),
        ];

        return $this->plainText($lines);
    }

    /**
     * @return list<string>
     */
    private function codeBlock(string $code, string $language = ''): array
    {
        return ["```{$language}", ...explode("\n", $code), '```'];
    }

    /**
     * @param  list<string>  $lines
     */
    private function plainText(array $lines): Response
    {
        return response(implode("\n", $lines)."\n")
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
