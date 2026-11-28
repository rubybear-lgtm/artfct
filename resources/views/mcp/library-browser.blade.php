<x-mcp::app title="Artfct Library">
    <x-slot:head>
        <style>
            body { margin: 0; padding: 16px; font: 14px system-ui; color: var(--color-text-primary, CanvasText); }
            h1 { margin: 0 0 12px; font-size: 20px; }
            form { display: flex; gap: 6px; align-items: center; }
            input { min-width: 0; flex: 1; }
            input, button { font: inherit; padding: 7px; }
            ul { list-style: none; padding: 0; }
            li { border-block-start: 1px solid var(--color-border-primary, GrayText); padding: 10px 0; overflow-wrap: anywhere; }
            li p { margin: 6px 0; }
        </style>
        <script type="module">
            createMcpApp((app) => {
                app.autoResize();
                const form = document.getElementById('search');
                const query = document.getElementById('query');
                const button = document.getElementById('submit');
                const status = document.getElementById('status');
                const results = document.getElementById('results');

                app.onToolResult(({structuredContent}) => {
                    const name = structuredContent?.organization_name;
                    if (name) document.getElementById('workspace').textContent = name;
                });

                form.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    if (button.disabled || !query.value.trim()) return;
                    button.disabled = true;
                    status.textContent = 'Searching…';
                    results.replaceChildren();
                    try {
                        const response = await app.callServerTool({
                            name: 'search_artifacts',
                            arguments: {query: query.value.trim(), limit: 15},
                        });
                        if (response.isError) throw new Error('Search unavailable');
                        const matches = response.structuredContent?.results || [];
                        for (const artifact of matches) {
                            const item = document.createElement('li');
                            const title = document.createElement('strong');
                            title.textContent = artifact.title || 'Untitled artifact';
                            const description = document.createElement('p');
                            description.textContent = artifact.description || artifact.snippet || '';
                            item.append(title, description);
                            if (typeof artifact.view_url === 'string' && /^https:\/\//.test(artifact.view_url)) {
                                const open = document.createElement('button');
                                open.type = 'button';
                                open.textContent = 'Open in Artfct';
                                open.setAttribute('aria-label', `Open ${title.textContent} in Artfct`);
                                open.addEventListener('click', async () => {
                                    try {
                                        const result = await app.openLink(artifact.view_url);
                                        if (result?.isError) status.textContent = 'The artifact could not be opened in this app.';
                                    } catch {
                                        status.textContent = 'The artifact could not be opened in this app.';
                                    }
                                });
                                item.append(open);
                            }
                            results.append(item);
                        }
                        status.textContent = matches.length ? `${matches.length} results` : 'No matching artifacts.';
                    } catch {
                        status.textContent = 'Search is unavailable. Try again or ask to search in the conversation.';
                    } finally {
                        button.disabled = false;
                    }
                });
            });
        </script>
    </x-slot:head>

    <h1>Artfct Library</h1>
    <p id="workspace"></p>
    <form id="search">
        <label for="query">Search</label>
        <input id="query" type="search" required maxlength="500">
        <button id="submit" type="submit">Search</button>
    </form>
    <p id="status" role="status"></p>
    <ul id="results"></ul>
</x-mcp::app>
