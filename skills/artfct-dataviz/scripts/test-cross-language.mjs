#!/usr/bin/env node
/**
 * Cross-language contract runner: asserts JS and Python palette validators
 * produce identical pass/fail verdicts and violation codes on every vector.
 */

import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { readFileSync } from "node:fs";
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
