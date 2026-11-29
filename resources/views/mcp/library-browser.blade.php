<x-mcp::app title="Artfct Library">
    <x-slot:head>
        @include('mcp.theme')
        <script type="module">
            @include('mcp.artifact-actions')

            createMcpApp((app) => {
                app.autoResize();
                const query = document.getElementById('query');
                const button = document.getElementById('submit');
                const status = document.getElementById('status');
                const results = document.getElementById('results');
                const actionStatus = document.getElementById('action-status');
                let connected = false;
                let activeDeepLink;
                let requestNumber = 0;

                function openDeepLink(hostContext) {
                    const deepLink = hostContext?.['openai/deepLink'];
                    const path = deepLink?.url;
                    if (!connected || typeof path !== 'string' || deepLink === activeDeepLink) return false;
                    if (path !== '/' && !path.startsWith('/?')) return false;
                    activeDeepLink = deepLink;
                    query.value = new URLSearchParams(path.slice(2)).get('q')?.slice(0, 500) || '';
                    loadArtifacts(query.value.trim());
                    return true;
                }

                app.onHostContextChanged(openDeepLink);

                app.onToolResult(({structuredContent, isError}) => {
                    const name = structuredContent?.organization_name;
                    if (isError || !name) {
                        if (!connected) status.textContent = 'The library could not be opened. Search to try again, or ask to search in the conversation.';
                        return;
                    }
                    document.getElementById('workspace').textContent = name;
                    connected = true;
                    if (!openDeepLink(app.getHostContext()) && !results.children.length && !button.disabled) {
                        loadArtifacts(query.value.trim());
                    }
                });

                async function loadArtifacts(term) {
                    const request = ++requestNumber;
                    button.disabled = true;
                    status.textContent = term ? 'Searching…' : 'Loading recent artifacts…';
                    actionStatus.textContent = '';
                    results.replaceChildren();
                    try {
                        const response = await app.callServerTool(term ? {
                            name: 'search_artifacts',
                            arguments: {query: term, limit: 15},
                        } : {
                            name: 'list_artifacts',
                            arguments: {sort: 'updated', limit: 8},
                        });
                        if (request !== requestNumber) return;
                        if (response.isError) throw new Error('Library unavailable');
                        const matches = term ? response.structuredContent?.results : response.structuredContent?.artifacts;
                        if (!Array.isArray(matches)) throw new Error('Library unavailable');
                        for (const artifact of matches) {
                            const item = document.createElement('li');
                            const title = document.createElement('h2');
                            title.textContent = artifact.title || 'Untitled artifact';
                            item.append(title);
                            const summary = artifact.description || artifact.snippet;
                            if (summary) {
                                const description = document.createElement('p');
                                description.textContent = summary;
                                item.append(description);
                            }
                            const actions = document.createElement('div');
                            actions.className = 'actions';
                            const preview = document.createElement('div');
                            preview.className = 'preview';
                            preview.hidden = true;
                            preview.tabIndex = 0;
                            preview.setAttribute('role', 'status');
                            if (typeof artifact.view_url === 'string' && /^https:\/\//.test(artifact.view_url)) {
                                const open = document.createElement('button');
                                open.type = 'button';
                                open.className = 'artifact-link';
                                open.textContent = 'Open in Artfct';
                                open.setAttribute('aria-label', `Open ${title.textContent} in Artfct`);
                                open.addEventListener('click', async () => {
                                    try {
                                        const result = await app.openLink(artifact.view_url);
                                        if (result?.isError) actionStatus.textContent = 'The artifact could not be opened in this app.';
                                    } catch {
                                        actionStatus.textContent = 'The artifact could not be opened in this app.';
                                    }
                                });
                                actions.append(open);
                            }
                            if (typeof artifact.id === 'string') {
                                const previewButton = document.createElement('button');
                                previewButton.type = 'button';
                                previewButton.textContent = 'Preview text';
                                previewButton.setAttribute('aria-label', `Preview text for ${title.textContent}`);
                                previewButton.addEventListener('click', async () => {
                                    if (!preview.hidden) {
                                        preview.hidden = true;
                                        previewButton.textContent = 'Preview text';
                                        previewButton.setAttribute('aria-expanded', 'false');
                                        return;
                                    }
                                    preview.hidden = false;
                                    previewButton.textContent = 'Hide preview';
                                    previewButton.setAttribute('aria-expanded', 'true');
                                    preview.textContent = 'Loading preview…';
                                    previewButton.disabled = true;
                                    try {
                                        preview.textContent = await readArtifactPreview(app, artifact);
                                    } catch {
                                        preview.textContent = 'Text preview unavailable. Open the artifact in Artfct.';
                                    } finally {
                                        previewButton.disabled = false;
                                    }
                                });
                                previewButton.setAttribute('aria-expanded', 'false');
                                actions.append(previewButton);

                                if (canAttachArtifact(app)) {
                                    const attach = document.createElement('button');
                                    attach.type = 'button';
                                    attach.textContent = 'Use in chat';
                                    attach.setAttribute('aria-label', `Use ${title.textContent} in chat`);
                                    attach.addEventListener('click', async () => {
                                        attach.disabled = true;
                                        try {
                                            await attachArtifact(app, artifact);
                                            actionStatus.textContent = `Added ${title.textContent} to this chat.`;
                                        } catch {
                                            actionStatus.textContent = 'Could not add the artifact. You can use its Artfct link.';
                                        } finally {
                                            attach.disabled = false;
                                        }
                                    });
                                    actions.append(attach);
                                }
                            }
                            item.append(actions, preview);
                            results.append(item);
                        }
                        if (term) {
                            status.textContent = matches.length === 0
                                ? 'No matching artifacts.'
                                : `${matches.length} ${matches.length === 1 ? 'result' : 'results'}`;
                        } else {
                            status.textContent = matches.length ? 'Recently updated' : 'No artifacts in this workspace yet.';
                        }
                    } catch {
                        if (request === requestNumber) status.textContent = 'The library is unavailable. Try again or ask to search in the conversation.';
                    } finally {
                        if (request === requestNumber) button.disabled = false;
                    }
                }

                function searchLibrary() {
                    if (!button.disabled) loadArtifacts(query.value.trim());
                }

                button.addEventListener('click', searchLibrary);
                query.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' && !event.isComposing) {
                        event.preventDefault();
                        searchLibrary();
                    }
                });
            });
        </script>
    </x-slot:head>

    <div class="brand">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1024 1024" aria-hidden="true"><defs><clipPath id="artfct-r"><rect width="1024" height="1024" rx="192"/></clipPath></defs><g clip-path="url(#artfct-r)"><rect width="1024" height="1024" fill="#701A24"/><path d="M37.50,1012.02 L37.50,1000.05 L39.12,999.78 C40.02,999.64 43.23,999.17 46.25,998.75 C89.29,992.76 114.53,977.87 135.20,946.25 C145.83,930.00 153.84,911.84 169.74,868.00 C172.28,860.99 181.62,835.34 190.49,811.00 C199.36,786.66 208.37,761.91 210.52,756.00 C213.99,746.45 225.26,715.63 232.10,697.00 C233.46,693.29 235.55,687.55 236.74,684.25 C237.93,680.95 241.08,672.29 243.75,665.00 C246.41,657.71 249.90,648.15 251.50,643.75 C253.10,639.35 259.62,621.58 265.99,604.25 C272.37,586.92 280.17,565.66 283.34,557.00 C286.51,548.34 290.30,537.99 291.76,534.00 C294.96,525.25 301.85,506.50 307.74,490.50 C310.12,484.04 315.45,469.52 319.58,458.25 C333.28,420.84 336.41,412.30 338.65,406.25 C339.87,402.95 344.41,390.57 348.73,378.75 C353.06,366.93 357.69,354.30 359.03,350.69 C360.36,347.09 364.52,335.73 368.27,325.44 C382.59,286.24 384.90,279.92 398.64,242.50 C402.63,231.64 409.64,212.51 414.22,200.00 C418.80,187.49 422.90,176.35 423.33,175.25 C423.76,174.15 425.30,169.99 426.74,166.00 C429.72,157.78 439.27,131.72 444.24,118.25 C446.06,113.30 449.33,104.41 451.49,98.50 C453.65,92.59 457.81,81.22 460.74,73.25 C463.68,65.28 467.33,55.26 468.85,51.00 C470.38,46.74 471.86,42.97 472.13,42.62 C472.51,42.14 479.54,42.00 504.23,42.00 L535.85,42.00 L537.99,47.63 C539.17,50.72 543.23,61.12 547.02,70.75 C559.72,103.06 588.09,175.10 594.37,191.00 C606.12,220.76 620.12,256.26 623.35,264.50 C625.13,269.04 629.28,279.61 632.59,288.00 C635.89,296.39 642.75,313.82 647.84,326.75 C660.09,357.91 670.20,383.54 683.03,416.00 C688.84,430.71 695.06,446.46 696.84,451.00 C698.63,455.54 704.10,469.38 709.00,481.75 C713.90,494.12 721.32,512.91 725.48,523.50 C729.65,534.09 735.49,548.94 738.48,556.50 C741.46,564.06 747.32,578.91 751.50,589.50 C755.68,600.09 762.43,617.19 766.52,627.50 C770.60,637.81 777.13,654.35 781.02,664.25 C784.91,674.15 795.36,700.48 804.22,722.75 C813.09,745.02 824.46,773.60 829.48,786.25 C882.23,919.10 885.63,926.82 902.37,951.80 C922.55,981.93 947.89,997.30 980.62,999.27 L986.50,999.62 L986.50,1011.81 L986.50,1024.00 L820.31,1024.00 L654.13,1024.00 L653.81,1022.44 C653.19,1019.34 653.46,1000.66 654.12,1000.12 C654.47,999.84 657.56,999.46 661.00,999.27 C704.11,996.93 723.71,990.73 730.00,977.42 C736.99,962.63 728.53,927.50 701.10,857.50 C698.35,850.49 692.34,835.19 687.75,823.50 C683.16,811.81 678.10,798.88 676.50,794.75 C674.91,790.62 672.37,784.10 670.85,780.25 C669.33,776.40 663.55,761.55 658.00,747.25 C644.98,713.66 644.07,711.37 643.59,710.62 C643.27,710.12 608.66,710.02 472.22,710.12 L301.25,710.25 L299.17,716.25 C282.87,763.20 263.46,819.75 255.76,842.75 C250.43,858.65 243.16,883.61 239.73,897.71 C232.45,927.71 231.19,951.97 236.21,965.79 C243.77,986.62 269.42,996.73 321.12,999.29 L327.50,999.60 L327.50,1011.80 L327.50,1024.00 L182.50,1024.00 L37.50,1024.00 L37.50,1012.02 Z M621.75,654.00 C621.92,653.72 620.34,649.05 618.22,643.62 C611.91,627.40 603.79,606.59 598.26,592.50 C595.40,585.21 589.99,571.38 586.23,561.75 C582.48,552.12 578.39,541.66 577.14,538.50 C566.46,511.30 557.73,489.00 554.25,480.00 C551.96,474.09 548.63,465.54 546.85,461.00 C545.07,456.46 540.76,445.44 537.28,436.50 C533.79,427.56 530.05,418.07 528.97,415.40 C527.88,412.74 525.67,407.11 524.05,402.90 C522.43,398.69 516.22,382.76 510.25,367.50 C499.94,341.11 490.13,315.94 480.03,290.00 C464.55,250.19 463.19,246.81 462.61,246.62 C462.34,246.53 461.54,248.09 460.84,250.10 C460.15,252.11 456.95,261.18 453.74,270.25 C450.53,279.32 446.70,290.24 445.24,294.50 C443.78,298.76 440.07,309.45 437.01,318.25 C433.94,327.05 430.22,337.74 428.75,342.00 C427.28,346.26 422.33,360.44 417.75,373.50 C413.17,386.56 407.66,402.31 405.51,408.50 C403.36,414.69 397.62,431.11 392.76,445.00 C387.89,458.89 382.61,474.07 381.01,478.75 C379.42,483.43 377.54,488.82 376.84,490.75 C376.13,492.68 372.75,502.35 369.33,512.25 C365.90,522.15 360.47,537.79 357.25,547.00 C354.04,556.21 350.10,567.58 348.51,572.25 C346.92,576.92 343.47,586.94 340.84,594.50 C326.16,636.79 320.50,653.39 320.50,654.11 C320.50,654.72 621.38,654.60 621.75,654.00 Z" fill="#F7F5F2" fill-rule="evenodd" stroke="#F7F5F2" stroke-width="56" stroke-linejoin="round"/></g></svg>
        <h1>Artfct library</h1>
    </div>
    <p id="workspace" class="meta"></p>
    <div class="search" role="search">
        <label for="query">Search your library</label>
        <div class="search-field">
            <input id="query" type="search" maxlength="500">
            <button id="submit" class="primary" type="button">Search</button>
        </div>
    </div>
    <p id="status" class="meta" role="status"></p>
    <p id="action-status" class="meta notes" role="status"></p>
    <ul id="results"></ul>
</x-mcp::app>
