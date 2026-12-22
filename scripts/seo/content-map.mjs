/**
 * Reads and writes the content map's action queue through the hosted MCP server.
 */

import { mcpRpc } from '../release/smoke.mjs';

const COLLECTION = 'recommendations';

/**
 * @param {{ mcpUrl: string, token: string, artifactId: string, fetchImpl: typeof fetch }} options
 */
export async function contentMap({ mcpUrl, token, artifactId, fetchImpl }) {
    const session = await mcpRpc(fetchImpl, mcpUrl, token, null, 'initialize', {
        protocolVersion: '2025-03-26',
        capabilities: {},
        clientInfo: { name: 'artfct-index-watch', version: '1.0.0' },
    });

    if (!session.ok) {
        throw new Error(session.message);
    }

    const call = async (name, args) => {
        const response = await mcpRpc(fetchImpl, mcpUrl, token, session.sessionId, 'tools/call', {
            name,
            arguments: { id: artifactId, collection: COLLECTION, ...args },
        });

        if (!response.ok) {
            throw new Error(response.message);
        }

        if (response.result?.isError) {
            throw new Error(`${name} was refused by the content map.`);
        }

        return response.result?.structuredContent ?? JSON.parse(response.result.content[0].text);
    };

    return {
        async rows() {
            const rows = [];
            let cursor = null;

            do {
                const page = await call('db_list', { limit: 100, ...(cursor ? { cursor } : {}) });

                rows.push(...page.documents);
                cursor = page.next_cursor ?? null;
            } while (cursor);

            return rows;
        },

        /** `if_version` makes a row someone else just edited fail instead of being overwritten. */
        async write({ type, id, version, data }) {
            await call(type === 'create' ? 'db_set' : 'db_update', {
                doc_id: id,
                data,
                if_version: version,
            });
        },
    };
}
