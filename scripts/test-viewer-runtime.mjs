#!/usr/bin/env node
/**
 * Behavioral & security unit test for backend-core/src/viewer_runtime.rs
 * (`/__artfct/runtime.js`), proving:
 * 1. Messages from untrusted origins are ignored (origin isolation).
 * 2. `artfct:theme` from ARTFCT_APP_ORIGIN sets and clears `data-theme`.
 * 3. `artfct:before-reload` saves bounded JSON in artifact-origin sessionStorage
 *    and replies `artfct:snapshot-ready`; `artfct.hot.ready` restores and clears it.
 * 4. `artfct.use('unknown')` and `artfct.use('db')` on 404 resolve to `null`.
 */

import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";

const rustSource = readFileSync("backend-core/src/viewer_runtime.rs", "utf8");
const match = rustSource.match(/const RUNTIME_BODY: &str = r#"([\s\S]*?)"#;/);

assert.ok(match, "Could not extract RUNTIME_BODY from viewer_runtime.rs");

const runtimeBody = match[1];
const APP_ORIGIN = "https://artfct.dev";

function bootRuntime({ fetchImpl, storageMap = new Map() } = {}) {
	const listeners = [];
	const dataset = {};
	const sessionStorage = {
		getItem: (k) => (storageMap.has(k) ? storageMap.get(k) : null),
		setItem: (k, v) => storageMap.set(k, String(v)),
		removeItem: (k) => storageMap.delete(k),
	};
	const windowObj = {
		location: { pathname: "/" },
		sessionStorage,
		addEventListener: (type, fn) => {
			if (type === "message") {
				listeners.push(fn);
			}
		},
		fetch: fetchImpl ?? (async () => ({ ok: false, status: 404, json: async () => null })),
	};
	const sandbox = {
		window: windowObj,
		document: { documentElement: { dataset } },
		ARTFCT_APP_ORIGIN: APP_ORIGIN,
		Promise,
		Object,
		JSON,
		Boolean,
		String,
		encodeURIComponent,
	};

	vm.runInNewContext(`var ARTFCT_APP_ORIGIN = ${JSON.stringify(APP_ORIGIN)};\n${runtimeBody}`, sandbox);

	return {
		artfct: windowObj.artfct,
		dataset,
		storageMap,
		dispatchMessage: (event) => listeners.forEach((fn) => fn(event)),
	};
}

// 1. Untrusted origin must be ignored for both theme and before-reload.
{
	const { artfct, dataset, storageMap, dispatchMessage } = bootRuntime();
	let replies = 0;

	artfct.hot.snapshot(() => ({ filter: "open" }));
	dispatchMessage({
		origin: "https://evil.example",
		data: { type: "artfct:theme", theme: "dark" },
	});
	dispatchMessage({
		origin: "https://evil.example",
		data: { type: "artfct:before-reload" },
		source: { postMessage: () => {
 replies += 1; 
} },
	});

	assert.equal(dataset.theme, undefined, "Untrusted origin must not set data-theme");
	assert.equal(storageMap.size, 0, "Untrusted origin must not trigger hot snapshot");
	assert.equal(replies, 0, "Untrusted origin must not receive snapshot-ready");
}

// 2. Trusted origin sets/clears data-theme and round-trips artfct.hot snapshot.
{
	const sharedStorage = new Map();
	const run1 = bootRuntime({ storageMap: sharedStorage });
	let reply = null;

	run1.dispatchMessage({ origin: APP_ORIGIN, data: { type: "artfct:theme", theme: "dark" } });
	assert.equal(run1.dataset.theme, "dark");

	run1.dispatchMessage({ origin: APP_ORIGIN, data: { type: "artfct:theme", theme: "system" } });
	assert.equal(run1.dataset.theme, undefined);

	run1.artfct.hot.snapshot(() => ({ tab: "latency", query: "eu-west" }));
	run1.dispatchMessage({
		origin: APP_ORIGIN,
		data: { type: "artfct:before-reload" },
		source: {
			postMessage: (msg, origin) => {
				reply = { msg, origin };
			},
		},
	});

	assert.equal(reply?.msg?.type, "artfct:snapshot-ready");
	assert.equal(reply?.origin, APP_ORIGIN);
	assert.equal(sharedStorage.size, 1);

	const run2 = bootRuntime({ storageMap: sharedStorage });
	let restored = null;

	run2.artfct.hot.ready((snap) => {
		restored = snap;
	});

	assert.equal(JSON.stringify(restored), JSON.stringify({ tab: "latency", query: "eu-west" }));
	assert.equal(sharedStorage.size, 0, "Restored snapshot should be cleared once read");
}

// 3. Unknown capability and non-DB artifact degrade cleanly to null.
{
	const { artfct } = bootRuntime();

	assert.equal(await artfct.use("nonexistent"), null);
	assert.equal(await artfct.use("db"), null);
}

// 4. db.batch(writes) posts `{ writes: [...] }` matching BatchRequest on the server.
{
	const calls = [];
	const { artfct } = bootRuntime({
		fetchImpl: async (url, opts) => {
			calls.push({ url, opts });

			if (url === "/__artfct/db/session") {
				return {
					ok: true,
					status: 200,
					json: async () => ({ token: "tok-123", role: "writer" }),
				};
			}

			return {
				ok: true,
				status: 200,
				json: async () => ({ results: [] }),
			};
		},
	});
	const db = await artfct.use("db");

	assert.ok(db && db.canWrite === true);
	await db.batch([{ op: "set", collection: "cards", doc_id: "c1", data: { title: "Hi" } }]);
	const batchCall = calls.find((c) => c.url === "/__artfct/db/batch");

	assert.ok(batchCall, "Expected POST /__artfct/db/batch");
	const payload = JSON.parse(batchCall.opts.body);

	assert.ok(Array.isArray(payload.writes), "batch() must send { writes: [...] }");
	assert.equal(payload.ops, undefined, "batch() must not send { ops }");
	assert.equal(payload.writes[0].doc_id, "c1");
}

// 5. DB client refreshes session token once on 401 and retries; stops if refresh fails.
{
	let sessionCalls = 0;
	let docCalls = 0;
	const { artfct } = bootRuntime({
		fetchImpl: async (url, opts) => {
			if (url === "/__artfct/db/session") {
				sessionCalls += 1;

				return {
					ok: true,
					status: 200,
					json: async () => ({
						token: sessionCalls === 1 ? "tok-1" : "tok-2",
						role: "writer",
						sharing: "team",
					}),
				};
			}

			docCalls += 1;

			if (opts?.headers?.Authorization === "Bearer tok-1") {
				return { ok: false, status: 401, json: async () => ({ error: "expired" }) };
			}

			return { ok: true, status: 200, json: async () => ({ id: "row-1", version: 2 }) };
		},
	});

	const db = await artfct.use("db");

	assert.ok(db && db.canWrite === true);

	const res = await db.get("items", "row-1");

	assert.equal(res.ok, true);
	assert.equal(res.status, 200);
	assert.equal(res.data.version, 2);
	assert.equal(sessionCalls, 2, "Expected one initial session fetch and one 401 refresh");
	assert.equal(docCalls, 2, "Expected one failed attempt and one retried attempt");
}

console.log("PASS viewer_runtime.rs origin isolation, theme sync, hot reload, db.batch, null degradation, and 401 refresh");
