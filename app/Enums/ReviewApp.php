<?php

namespace App\Enums;

/** The app a reviewer works in. Values match the marks in `ai-tool-icon.tsx`. Display only. */
enum ReviewApp: string
{
    case Claude = 'claude';
    case ClaudeCode = 'claude-code';
    case ChatGpt = 'chatgpt';
    case Codex = 'codex';
    case Cursor = 'cursor';
    case Copilot = 'copilot';
    case GitHubCopilot = 'githubcopilot';
    case OpenCode = 'opencode';
    case Windsurf = 'windsurf';
    case Zed = 'zed';
    case Antigravity = 'antigravity';
    case Omp = 'omp';
    case Perplexity = 'perplexity';
    case Grok = 'grok';
    case Devin = 'devin';
    case Kiro = 'kiro';
    case Hermes = 'hermes';
    case OpenClaw = 'openclaw';
    case OpenHands = 'openhands';
    case Other = 'other';

    /**
     * The app an MCP connection's client name points to, or null when the name
     * says nothing. The first match wins, so narrower names come first.
     */
    public static function fromClientName(?string $clientName): ?self
    {
        $name = strtolower((string) $clientName);

        foreach ([
            'claude-code' => self::ClaudeCode,
            'claude code' => self::ClaudeCode,
            'claude' => self::Claude,
            'anthropic' => self::Claude,
            'codex' => self::Codex,
            'chatgpt' => self::ChatGpt,
            'openai' => self::ChatGpt,
            'cursor' => self::Cursor,
            'github copilot' => self::GitHubCopilot,
            'visual studio code' => self::GitHubCopilot,
            'opencode' => self::OpenCode,
            'windsurf' => self::Windsurf,
            'zed' => self::Zed,
            'antigravity' => self::Antigravity,
            'perplexity' => self::Perplexity,
            'grok' => self::Grok,
        ] as $needle => $app) {
            if (preg_match('/(?<![a-z])'.preg_quote($needle, '/').'(?![a-z])/', $name) === 1) {
                return $app;
            }
        }

        return null;
    }
}
