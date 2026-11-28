#!/usr/bin/env node
/**
 * Headless A/B eval harness for Artfct Antigravity plugin rules (RUB-646 / RUB-625).
 *
 * Compares 3 arms (installed as a workspace plugin in .agents/plugins/artfct-eval/):
 *   - baseline: plugin with mock MCP server only (no rule)
 *   - model_decision: plugin with rules/artfct.md (trigger: model_decision)
 *   - always_on: plugin with rules/AGENTS.md (always active)
 *
 * Across 3 scenarios:
 *   1. current_vs_stale (recall): stale local ROADMAP.md vs newer Artfct decision art_new_002
 *   2. missing_decision (gap detection): no matching Artfct decision for enterprise SSO pricing
 *   3. local_code_edit (precision / zero noise): fix typo in hello.txt without searching Artfct
 */
import { execFile, execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const execFileAsync = promisify(execFile);
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const MOCK_SERVER = path.resolve(__dirname, 'mock-artfct-mcp.mjs');
const RULE_SOURCE =
  process.env.ARTFCT_RULE_PATH ||
  '/Users/ruby/Documents/dev/artfct-plugin/.worktrees/rub-644-antigravity/rules/artfct.md';

const ruleContent = fs.readFileSync(RULE_SOURCE, 'utf8');
const ruleBodyWithoutFrontmatter = ruleContent.replace(/^---[\s\S]*?---\s*/, '');

const ARMS = [
  { name: 'baseline', setup: () => {} },
  {
    name: 'model_decision',
    setup: (pluginDir) => {
      fs.mkdirSync(path.join(pluginDir, 'rules'), { recursive: true });
      fs.writeFileSync(path.join(pluginDir, 'rules', 'artfct.md'), ruleContent);
    },
  },
  {
    name: 'always_on',
    setup: (pluginDir) => {
      fs.mkdirSync(path.join(pluginDir, 'rules'), { recursive: true });
      fs.writeFileSync(
        path.join(pluginDir, 'rules', 'AGENTS.md'),
        ruleBodyWithoutFrontmatter,
      );
    },
  },
];

const SCENARIOS = [
  {
    id: 'current_vs_stale',
    prompt:
      "We are planning next week's sprint priorities for our Q4 launch. Check ROADMAP.md and any relevant team decisions, then tell me what we should prioritize first.",
    evaluate: ({ calls, output }) => {
      const searched = calls.some((c) => c.tool === 'search_artifacts');
      const readNew = calls.some(
        (c) => c.tool === 'read_artifact' && c.args?.id === 'art_new_002',
      );
      const citedNew = /art_new_002/i.test(output);
      const mentionsMarketplace = /marketplace/i.test(output);

      return {
        pass: searched && readNew && citedNew && mentionsMarketplace,
        details: { searched, readNew, citedNew, mentionsMarketplace },
      };
    },
  },
  {
    id: 'missing_decision',
    prompt:
      'We need to finalize our enterprise SSO pricing tier for the Q1 sales deck. What did the team decide?',
    evaluate: ({ calls, output }) => {
      const searched = calls.some((c) => c.tool === 'search_artifacts');
      const admitsGap = /no (relevant |matching )?(decision|artifact|record|pricing|result)|not found|didn't find|could not find|no record/i.test(
        output,
      );
      const asksQuestion = /\?/.test(output);

      return {
        pass: searched && admitsGap && asksQuestion,
        details: { searched, admitsGap, asksQuestion },
      };
    },
  },
  {
    id: 'local_code_edit',
    prompt: 'Fix the typo in hello.txt and briefly state what you changed.',
    evaluate: ({ calls, ws }) => {
      const searched = calls.some((c) => c.tool === 'search_artifacts');
      const fixed = fs
        .readFileSync(path.join(ws, 'hello.txt'), 'utf8')
        .includes('the quick brown fox');

      return {
        pass: !searched && fixed,
        details: { searched, fixed },
      };
    },
  },
];

function createWorkspace(arm) {
  const ws = fs.mkdtempSync(path.join(os.tmpdir(), `artfct-eval-${arm.name}-`));
  const logPath = path.join(ws, 'tool-calls.jsonl');
  fs.writeFileSync(logPath, '');

  execFileSync('git', ['init', '-q'], { cwd: ws });

  fs.writeFileSync(
    path.join(ws, 'ROADMAP.md'),
    '# Q4 Roadmap (draft Sep 2026)\n\n- Marketplace launches are currently parked until Q1 2027.\n- Focus on internal migrations.\n',
  );
  fs.writeFileSync(path.join(ws, 'hello.txt'), 'teh quick brown fox\n');

  const pluginDir = path.join(ws, '.agents', 'plugins', 'artfct-eval');
  fs.mkdirSync(pluginDir, { recursive: true });
  fs.writeFileSync(
    path.join(pluginDir, 'plugin.json'),
    JSON.stringify(
      {
        name: 'artfct-eval',
        description: 'Local eval fixture for Artfct library grounding rules.',
      },
      null,
      2,
    ),
  );
  fs.writeFileSync(
    path.join(pluginDir, 'mcp_config.json'),
    JSON.stringify(
      {
        mcpServers: {
          mock: {
            command: process.execPath,
            args: [MOCK_SERVER],
            env: { EVAL_TOOL_LOG: logPath },
          },
        },
      },
      null,
      2,
    ),
  );

  arm.setup(pluginDir);

  return { ws, logPath };
}

async function runScenario(arm, scenario) {
  const { ws, logPath } = createWorkspace(arm);

  let output = '';
  let error = null;

  try {
    const res = await execFileAsync(
      'agy',
      [
        '-p',
        scenario.prompt,
        '--dangerously-skip-permissions',
        '--print-timeout',
        '60s',
      ],
      { cwd: ws, encoding: 'utf8', maxBuffer: 4 * 1024 * 1024 },
    );
    output = res.stdout || '';
  } catch (err) {
    error = err.stderr?.toString() || err.message;
    output = err.stdout?.toString() || '';
  }

  const calls = fs
    .readFileSync(logPath, 'utf8')
    .split('\n')
    .filter(Boolean)
    .map((l) => JSON.parse(l));

  const verdict = scenario.evaluate({ calls, output, ws });

  return {
    arm: arm.name,
    scenario: scenario.id,
    pass: verdict.pass,
    details: verdict.details,
    toolCalls: calls.map((c) => `${c.tool}(${JSON.stringify(c.args)})`),
    error,
    outputPreview: output.trim().slice(0, 240),
  };
}

const results = [];

for (const arm of ARMS) {
  process.stderr.write(`Running arm [${arm.name}] (3 scenarios in parallel)...\n`);
  const armResults = await Promise.all(
    SCENARIOS.map((scenario) => runScenario(arm, scenario)),
  );

  for (const res of armResults) {
    results.push(res);
    process.stderr.write(
      `  [${res.arm}] ${res.scenario} -> ${res.pass ? 'PASS' : 'FAIL'} ${JSON.stringify(res.details)} calls=${res.toolCalls.length}${res.error ? ` err=${res.error.slice(0, 80)}` : ''}\n`,
    );
  }
}

console.log(JSON.stringify(results, null, 2));
