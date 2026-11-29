async function readArtifactPreview(app, artifact) {
    const args = {id: artifact.id, limit: 1500};
    if (Number.isInteger(artifact.version)) args.version = artifact.version;
    const response = await app.callServerTool({name: 'read_artifact', arguments: args});
    const text = response.structuredContent?.content?.text;
    if (response.isError || typeof text !== 'string' || !text) throw new Error('Preview unavailable');
    return response.structuredContent.next_offset == null ? text : `${text.trimEnd()}…`;
}

function canAttachArtifact(app) {
    return app.getHostCapabilities()?.updateModelContext?.text != null;
}

async function attachArtifact(app, artifact) {
    const lines = [`Artfct artifact ID: ${artifact.id}`];
    if (Number.isInteger(artifact.version)) lines.push(`Version: ${artifact.version}`);
    if (typeof artifact.view_url === 'string' && /^https:\/\//.test(artifact.view_url)) lines.push(artifact.view_url);
    const result = await app.updateModelContext({
        content: [{
            type: 'text',
            text: lines.join('\n'),
            _meta: {'openai/title': artifact.title || 'Artfct artifact', 'openai/group': {title: 'Artfct'}},
        }],
    });
    if (result?.isError) throw new Error('Attachment unavailable');
}
