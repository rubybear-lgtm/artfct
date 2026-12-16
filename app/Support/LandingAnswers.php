<?php

namespace App\Support;

final class LandingAnswers
{
    public const DESCRIPTION = 'Artfct indexes the reports, specs, tables and mockups your agents make, so Claude, Cursor, Codex and ChatGPT can search, read and cite each other’s work.';

    public const ITEMS = [
        'what-is-artfct' => [
            'question' => 'What is Artfct?',
            'answer' => 'Artfct is a shared knowledge base for AI tools. Your team publishes work from one tool so another connected tool can find it, read it and cite the source.',
        ],
        'share-between-tools' => [
            'question' => 'How can I share work between Claude and Cursor?',
            'answer' => 'Connect Claude and Cursor to the same Artfct workspace. Ask Claude to publish a report for your team. In Cursor, ask for the report by topic and request an answer with a citation.',
        ],
        'search-artifacts' => [
            'question' => 'What can I search in Artfct?',
            'answer' => 'Search the artifacts you have access to, including reports, specs, tables, mockups and presentations. Ask your connected AI to cite the artifact and version it used so you can check the original.',
        ],
        'artfct-plugin' => [
            'question' => 'What does the Artfct plugin add to my chat?',
            'answer' => 'The Artfct plugin connects your AI to your workspace. In chats that support MCP Apps, you can browse the library, search and preview text. Where supported, “Use in chat” adds a reference. Ask your AI to read the artifact before using it.',
        ],
        'team-access' => [
            'question' => 'Does Artfct share my chats automatically?',
            'answer' => 'No. You choose which artifacts to publish and who can access them. Connecting an AI tool does not publish your chat history.',
        ],
    ];

    /** @return list<string> */
    public static function markdown(): array
    {
        $lines = [];
        foreach (self::ITEMS as $item) {
            $lines[] = '## '.$item['question'];
            $lines[] = '';
            $lines[] = $item['answer'];
            $lines[] = '';
        }

        return $lines;
    }
}
