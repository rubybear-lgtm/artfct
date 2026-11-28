<x-mcp::app title="Artfct artifact">
    <x-slot:head>
        <style>
            body { margin: 0; padding: 16px; font: 14px system-ui; color: var(--color-text-primary, CanvasText); }
            h1 { margin: 4px 0; font-size: 18px; }
            p { margin: 8px 0; overflow-wrap: anywhere; }
            pre { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 240px; overflow: auto; }
            button { font: inherit; padding: 7px 12px; }
        </style>
        <script type="module">
            createMcpApp((app) => {
                app.autoResize();
                const title = document.getElementById('title');
                const notes = document.getElementById('notes');
                const version = document.getElementById('version');
                const open = document.getElementById('open');
                const previewButton = document.getElementById('preview-button');
                const preview = document.getElementById('preview');
                let link;
                let selected;

                app.onToolResult(({structuredContent: artifact, isError}) => {
                    selected = isError ? undefined : artifact;
                    previewButton.hidden = typeof selected?.id !== 'string';
                    previewButton.disabled = false;
                    preview.hidden = true;
                    preview.textContent = '';
                    link = undefined;
                    open.hidden = true;
                    title.textContent = isError ? 'Artifact unavailable' : (artifact?.title || 'Artfct artifact');
                    notes.textContent = artifact?.description || artifact?.message || '';
                    version.textContent = artifact?.version == null ? '' : `Version ${artifact.version}`;
                    if (typeof artifact?.view_url === 'string' && /^https:\/\//.test(artifact.view_url)) {
                        link = artifact.view_url;
                        open.hidden = false;
                    }
                });

                previewButton.addEventListener('click', async () => {
                    const current = selected;
                    if (!current || previewButton.disabled) return;
                    previewButton.disabled = true;
                    preview.hidden = false;
                    preview.textContent = 'Loading preview…';
                    const args = {id: current.id};
                    if (Number.isInteger(current.version)) args.version = current.version;
                    try {
                        const response = await app.callServerTool({name: 'read_artifact', arguments: args});
                        if (selected !== current) return;
                        const text = response.structuredContent?.content?.text;
                        preview.textContent = typeof text === 'string' && text ? text : 'Text preview unavailable. Open the artifact in Artfct.';
                    } catch {
                        if (selected === current) preview.textContent = 'Text preview unavailable. Open the artifact in Artfct.';
                    } finally {
                        if (selected === current) previewButton.disabled = false;
                    }
                });

                open.addEventListener('click', async () => {
                    if (link) {
                        try {
                            const result = await app.openLink(link);
                            if (result?.isError) notes.textContent = 'Open the Artfct link from the conversation.';
                        } catch {
                            notes.textContent = 'Open the Artfct link from the conversation.';
                        }
                    }
                });
            });
        </script>
    </x-slot:head>

    <h1 id="title">Artfct artifact</h1>
    <p id="version"></p>
    <p id="notes" role="status"></p>
    <button id="preview-button" type="button" hidden>Preview text</button>
    <button id="open" type="button" hidden>Open in Artfct</button>
    <pre id="preview" role="status" hidden></pre>
</x-mcp::app>
