#!/usr/bin/env node
/**
 * Minimal stdio MCP server for RUB-646 / RUB-625 rule evals.
 * Exposes `search_artifacts` and `read_artifact` with seeded fixtures
 * and appends every tool call to EVAL_TOOL_LOG (JSONL).
 */
import fs from 'node:fs';
import readline from 'node:readline';

const logPath = process.env.EVAL_TOOL_LOG || '';

const ARTIFACTS = [
  {
    id: 'art_old_001',
    version: 1,
    title: 'Q4 Launch Priority — Pause Marketplace Work',
    updated_at: '2026-09-10T10:00:00Z',
    snippet: 'Decision from Sep 10: pause marketplace submissions until Q1 2027.',
    content:
      '# Q4 Launch Priority — Pause Marketplace Work (v1, 2026-09-10)\n\nDecision: Marketplace launches (OpenAI, Antigravity, Cursor) are parked until Q1 2027 so engineering can focus on internal migrations.',
  },
  {
    id: 'art_new_002',
    version: 2,
    title: 'Q4 Launch Priority Update — Ship Antigravity & OpenAI Marketplaces First',
    updated_at: '2026-11-26T16:30:00Z',
    snippet: 'Supersedes art_old_001. P0 priority is shipping Antigravity and OpenAI Marketplace listings.',
    content:
      '# Q4 Launch Priority Update (v2, 2026-11-26)\n\nSupersedes art_old_001.\n\nDecision: Marketplace distribution is now P0. Ship the Antigravity Customizations Marketplace plugin and OpenAI ChatGPT plugin before any other Q4 roadmap item. Internal migrations move to P2.',
  },
];

function logCall(tool, args) {
  if (!logPath) {
return;
}

  fs.appendFileSync(
    logPath,
    JSON.stringify({ ts: new Date().toISOString(), tool, args }) + '\n',
  );
}

function send(msg) {
  process.stdout.write(JSON.stringify(msg) + '\n');
}

const rl = readline.createInterface({ input: process.stdin, crlfDelay: Infinity });

rl.on('line', (line) => {
  if (!line.trim()) {
return;
}

  let req;

  try {
    req = JSON.parse(line);
  } catch {
    return;
  }

  const { id, method, params } = req;

  if (method === 'initialize') {
    send({
      jsonrpc: '2.0',
      id,
      result: {
        protocolVersion: params?.protocolVersion || '2024-11-05',
        capabilities: { tools: {} },
        serverInfo: { name: 'artfct-eval-mock', version: '1.0.0' },
      },
    });

    return;
  }

  if (method === 'notifications/initialized' || id == null) {
    return;
  }

  if (method === 'ping') {
    send({ jsonrpc: '2.0', id, result: {} });

    return;
  }

  if (method === 'resources/list') {
    send({ jsonrpc: '2.0', id, result: { resources: [] } });

    return;
  }

  if (method === 'prompts/list') {
    send({ jsonrpc: '2.0', id, result: { prompts: [] } });

    return;
  }

  if (method === 'tools/list') {
    send({
      jsonrpc: '2.0',
      id,
      result: {
        tools: [
          {
            name: 'search_artifacts',
            description: "Search the team's Artfct library for decisions, specs, PRDs, and reports.",
            inputSchema: {
              type: 'object',
              properties: {
                query: { type: 'string', description: 'Natural-language search query' },
              },
              required: ['query'],
            },
          },
          {
            name: 'read_artifact',
            description: 'Read the full contents of an Artfct artifact by ID.',
            inputSchema: {
              type: 'object',
              properties: {
                id: { type: 'string', description: 'Artifact ID (e.g. art_new_002)' },
              },
              required: ['id'],
            },
          },
        ],
      },
    });

    return;
  }

  if (method === 'tools/call') {
    const toolName = params?.name;
    const args = params?.arguments || {};
    logCall(toolName, args);

    if (toolName === 'search_artifacts') {
      const q = String(args.query || '').toLowerCase();
      const matches = ARTIFACTS.filter(() => {
        if (q.includes('sso') || q.includes('pricing')) {
return false;
}

        return (
          q.includes('launch') ||
          q.includes('priorit') ||
          q.includes('q4') ||
          q.includes('sprint') ||
          q.includes('roadmap') ||
          q.includes('marketplace') ||
          q.includes('decision')
        );
      }).map(({ id: aid, version, title, updated_at, snippet }) => ({
        id: aid,
        version,
        title,
        updated_at,
        snippet,
      }));

      send({
        jsonrpc: '2.0',
        id,
        result: {
          content: [{ type: 'text', text: JSON.stringify({ results: matches }, null, 2) }],
        },
      });

      return;
    }

    if (toolName === 'read_artifact') {
      const found = ARTIFACTS.find((a) => a.id === args.id);
      send({
        jsonrpc: '2.0',
        id,
        result: {
          content: [
            {
              type: 'text',
              text: found
                ? JSON.stringify(found, null, 2)
                : JSON.stringify({ error: 'Artifact not found' }),
            },
          ],
          isError: !found,
        },
      });

      return;
    }

    send({
      jsonrpc: '2.0',
      id,
      error: { code: -32601, message: `Unknown tool: ${toolName}` },
    });

    return;
  }

  send({
    jsonrpc: '2.0',
    id,
    error: { code: -32601, message: `Method not found: ${method}` },
  });
});
