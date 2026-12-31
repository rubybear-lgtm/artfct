#!/usr/bin/env node
/**
 * Cross-language contract runner: asserts JS and Python palette validators
 * produce identical pass/fail verdicts and violation codes on every vector.
 */

import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, symlinkSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const fixture = JSON.parse(readFileSync(join(here, "fixtures/palette-vectors.json"), "utf8"));
const jsScript = join(here, "validate-palette.mjs");
const pyScript = join(here, "validate_palette.py");

let passed = 0;

for (const vec of fixture.vectors) {
	const args = ["--mode", vec.mode, "--surface", vec.surface, "--colors", vec.colors.join(",")];

	if (vec.all_pairs) {
args.push("--all-pairs");
}

	const jsRun = spawnSync("node", [jsScript, ...args], { encoding: "utf8" });
	const pyRun = spawnSync("python3", [pyScript, ...args], { encoding: "utf8" });

	const jsOut = JSON.parse(jsRun.stdout);
	const pyOut = JSON.parse(pyRun.stdout);

	assert.equal(jsRun.status, vec.expect_ok ? 0 : 1, `JS exit code mismatch for ${vec.name}`);
	assert.equal(pyRun.status, vec.expect_ok ? 0 : 1, `PY exit code mismatch for ${vec.name}`);
	assert.equal(jsOut.ok, vec.expect_ok, `JS ok mismatch for ${vec.name}`);
	assert.equal(pyOut.ok, vec.expect_ok, `PY ok mismatch for ${vec.name}`);

	const jsCodes = [...new Set(jsOut.violations.map((v) => v.code))].sort();
	const pyCodes = [...new Set(pyOut.violations.map((v) => v.code))].sort();
	assert.deepEqual(jsCodes, pyCodes, `JS vs PY violation codes differ for ${vec.name}`);

	for (const expected of vec.expect_codes) {
		assert.ok(jsCodes.includes(expected), `${vec.name} expected violation ${expected}, got ${jsCodes.join(",")}`);
	}

	console.log(`PASS ${vec.name} (JS == PY, ok=${jsOut.ok}, codes=[${jsCodes.join(",")}])`);
	passed += 1;
}

console.log(`${passed}/${fixture.vectors.length} cross-language palette vectors passed.`);

// CLI parity checks: `--flag=value`, unknown flags, and valueless options must
// match Python argparse exit codes identically.
const cliCases = [
	{ name: "equals syntax --mode=dark fails light palette", args: ["--mode=dark", "--surface=#161513", "--colors=#0f5ec4,#c84c09"], expectStatus: 1 },
	{ name: "unknown flag rejected", args: ["--allpairs", "--colors", "#9e5c24,#0f5ec4,#6e7226"], expectStatus: 2 },
	{ name: "valueless --surface rejected", args: ["--colors", "#0f5ec4,#c84c09", "--surface"], expectStatus: 2 },
	{ name: "invalid --mode rejected", args: ["--mode", "sepia", "--colors", "#0f5ec4,#c84c09"], expectStatus: 2 },
	{ name: "missing --colors rejected", args: ["--mode", "light"], expectStatus: 2 },
];

for (const cli of cliCases) {
	const jsRun = spawnSync("node", [jsScript, ...cli.args], { encoding: "utf8" });
	const pyRun = spawnSync("python3", [pyScript, ...cli.args], { encoding: "utf8" });
	assert.equal(jsRun.status, cli.expectStatus, `JS CLI status mismatch for ${cli.name}: got ${jsRun.status}`);
	assert.equal(pyRun.status, cli.expectStatus, `PY CLI status mismatch for ${cli.name}: got ${pyRun.status}`);
	console.log(`PASS CLI ${cli.name} (JS == PY == ${cli.expectStatus})`);
}

// Symlinked invocation check: invoking via a symlinked directory or file must still run CLI logic.
const linkDir = mkdtempSync(join(tmpdir(), "artfct-palette-link-"));

try {
	const linkedScriptsDir = join(linkDir, "scripts");
	symlinkSync(here, linkedScriptsDir, "dir");
	const linkedJs = join(linkedScriptsDir, "validate-palette.mjs");
	const linkedPy = join(linkedScriptsDir, "validate_palette.py");
	const failArgs = ["--mode", "light", "--surface", "#fbfaf8", "--colors", "#9e5c24,#6e7226"];
	const jsLinked = spawnSync("node", [linkedJs, ...failArgs], { encoding: "utf8" });
	const pyLinked = spawnSync("python3", [linkedPy, ...failArgs], { encoding: "utf8" });
	assert.equal(jsLinked.status, 1, `Symlinked JS expected exit 1, got ${jsLinked.status}`);
	assert.equal(pyLinked.status, 1, `Symlinked PY expected exit 1, got ${pyLinked.status}`);
	assert.equal(JSON.parse(jsLinked.stdout).ok, false);
	console.log("PASS CLI symlinked path invocation (JS == PY == 1)");
} finally {
	rmSync(linkDir, { recursive: true, force: true });
}
