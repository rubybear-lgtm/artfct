<?php

return [
    /*
     * Register deploy-dark features here: 'feature-key' => ['name' => 'Feature name',
     * 'description' => 'What this releases.', 'expose_to_browser' => true].
     * Registration never enables a feature. Staff release it separately in /ops.
     *
     * A self-hosted deployment has no /ops, so 'self_hosted' decides there, for
     * every team. A feature without it stays off.
     */
    'registry' => [
        'artifact-db' => [
            'name' => 'Artifact database',
            'description' => 'Lets an artifact keep shared data (a kanban board, a tracker) that its page and agents read and write. Releasing it turns the database on for the chosen teams; the Worker also has to allow it in this environment.',
            // The engine reads the same variable and accepts the same words.
            'self_hosted' => in_array(strtolower(trim((string) env('ARTFCT_ARTIFACT_DB_ENABLED', ''))), ['1', 'true', 'all', 'on'], true),
        ],
        'artifact-templates' => [
            'name' => 'Artifact templates',
            'description' => 'Lets a team pull Artfct-authored templates (kanban board, team wiki, announcement board) into its library as working artifacts.',
        ],
        'unified-rail' => [
            'name' => 'Unified rail',
            'description' => 'One sidebar, two zones: the global product nav up top and screen-contextual filters or anchors below, with the collections shelf above content rows. Applies to Home, Artifacts, Collections, AI tool connections and Admin.',
            'expose_to_browser' => true,
        ],
        'strict-write-guards' => [
            'name' => 'Strict write guards',
            'description' => 'Requires base_version on deploy_artifact version updates and explicit expected_sharing: "public" confirmation on mutating writes to live public artifacts. Enable after MCP clients refresh the updated tool definitions.',
            'self_hosted' => true,
        ],
    ],
];
