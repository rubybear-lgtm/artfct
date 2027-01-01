import assert from 'node:assert/strict';
import { createHmac, randomUUID } from 'node:crypto';

const BASE_URL = process.env.ARTFCT_MCP_URL;
const TOKEN_A = process.env.AGENT_A_TOKEN;
const TOKEN_A_REFRESHED = process.env.AGENT_A_REFRESHED_TOKEN;
const TOKEN_B = process.env.AGENT_B_TOKEN;
const TOKEN_LEGACY = process.env.LEGACY_TOKEN;

if (!BASE_URL || !TOKEN_A || !TOKEN_A_REFRESHED || !TOKEN_B || !TOKEN_LEGACY) {
    console.error('Missing required env vars: ARTFCT_MCP_URL, AGENT_A_TOKEN, AGENT_A_REFRESHED_TOKEN, AGENT_B_TOKEN, LEGACY_TOKEN');
    process.exit(1);
}

class McpClient {
    constructor(name, token) {
        this.name = name;
        this.token = token;
        this.sessionId = null;
        this.nextId = 1;
    }

    async rpc(method, params = {}, isNotification = false) {
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json, text/event-stream',
            Authorization: `Bearer ${this.token}`,
        };

        if (this.sessionId) {
            headers['Mcp-Session-Id'] = this.sessionId;
        }

        const body = isNotification
            ? { jsonrpc: '2.0', method, params }
            : { jsonrpc: '2.0', id: this.nextId++, method, params };
        const res = await fetch(BASE_URL, { method: 'POST', headers, body: JSON.stringify(body) });
        const sid = res.headers.get('mcp-session-id');

        if (sid) {
            this.sessionId = sid;
        }

        if (isNotification) {
            return { status: res.status };
        }

        const text = await res.text();
        let parsed = null;

        if (res.headers.get('content-type')?.includes('text/event-stream')) {
            const lines = text.split('\n').filter((l) => l.startsWith('data:')).map((l) => l.slice(5).trim()).filter(Boolean);
            parsed = lines.length ? JSON.parse(lines[lines.length - 1]) : null;
        } else if (text.trim()) {
            parsed = JSON.parse(text);
        }

        return { status: res.status, json: parsed };
    }

    async initialize() {
        const r = await this.rpc('initialize', {
            protocolVersion: '2025-03-26',
            capabilities: {},
            clientInfo: { name: this.name, version: '1.0.0' },
        });
        assert.equal(r.status, 200, `Init failed for ${this.name}: ${JSON.stringify(r)}`);
        await this.rpc('notifications/initialized', {}, true);
    }

    async callTool(name, args) {
        const r = await this.rpc('tools/call', { name, arguments: args });
        const meta = r.json?.result?.content?.[0]?._meta?.artfct ?? null;

        return {
            status: r.status,
            isError: Boolean(r.json?.result?.isError || r.json?.error),
            errorCode: meta?.errorCode ?? null,
            text: r.json?.result?.content?.[0]?.text ?? null,
            data: r.json?.result?.structuredContent ?? null,
        };
    }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function mintViewerAccessToken(secret, artifactId, viewerId, seesPrivate = false) {
    const expiresAt = Math.floor(Date.now() / 1000) + 300;
    const scope = seesPrivate ? 'p' : 'm';
    const message = `${artifactId}.${expiresAt}.${viewerId}.${scope}`;
    const sig = createHmac('sha256', secret).update(message).digest('hex');

    return `${message}.${sig}`;
}

const agentA = new McpClient('claude-d5', TOKEN_A);
const agentARefreshed = new McpClient('claude-d5-refreshed', TOKEN_A_REFRESHED);
const agentB = new McpClient('codex-d5', TOKEN_B);
const legacy = new McpClient('legacy-d5', TOKEN_LEGACY);

await Promise.all([
    agentA.initialize(),
    agentARefreshed.initialize(),
    agentB.initialize(),
    legacy.initialize(),
]);

// Optional mode: verify a specific recovered outage event_id appears in list_events
if (process.env.EXPECT_OUTAGE_EVENT_ID) {
    const targetEventId = process.env.EXPECT_OUTAGE_EVENT_ID;
    const targetArtifactId = process.env.EXPECT_OUTAGE_ARTIFACT_ID || undefined;
    let found = null;

    for (let attempt = 0; attempt < 15; attempt++) {
        const feed = await agentB.callTool('list_events', {
            ...(targetArtifactId ? { artifact_id: targetArtifactId } : {}),
            limit: 100,
        });
        assert.equal(feed.isError, false, `list_events failed during outage check: ${JSON.stringify(feed)}`);
        found = feed.data.events.find((e) => e.event_id === targetEventId) ?? null;

        if (found) {
            break;
        }

        await sleep(1_000);
    }

    assert.ok(found, `Expected recovered >300s outage event ${targetEventId} in list_events`);
    console.log(JSON.stringify({ outage_recovery_300s_plus: { pass: true, event_id: found.event_id, team_seq: found.team_seq } }, null, 2));
    process.exit(0);
}

const results = {};

// 1. Deploy protected Team Handoffs board + target artifact (v1 -> v3)
const board = await agentA.callTool('deploy_artifact', {
    title: 'D5 Protected Handoffs',
    description: 'Local on-prem D5 verification board.',
    artifact_type: 'dashboard',
    sharing: 'team',
    edit_access: 'edit',
    html: '<!doctype html><html><body><h1>D5 Handoffs</h1></body></html>',
    db: { collections: { handoffs: { index: 'routing_key', protected_handoffs: true } } },
});
assert.equal(board.isError, false, `Board deploy failed: ${JSON.stringify(board)}`);
const boardId = board.data.id;

const targetV1 = await agentA.callTool('deploy_artifact', {
    title: 'D5 Target Doc',
    description: 'Target artifact for fenced delivery.',
    artifact_type: 'document',
    sharing: 'team',
    edit_access: 'edit',
    html: '<!doctype html><html><body><h1>Target v1</h1><p>Initial body.</p></body></html>',
});
assert.equal(targetV1.isError, false, `Target v1 failed: ${JSON.stringify(targetV1)}`);
const targetId = targetV1.data.id;

const targetV2 = await agentA.callTool('deploy_artifact', {
    artifact_id: targetId,
    base_version: 1,
    html: '<!doctype html><html><body><h1>Target v2</h1><p>Second body.</p></body></html>',
});
assert.equal(targetV2.data?.version, 2);

const targetV3 = await agentA.callTool('deploy_artifact', {
    artifact_id: targetId,
    base_version: 2,
    html: '<!doctype html><html><body><h1>Target v3</h1><p>Third body.</p></body></html>',
});
assert.equal(targetV3.data?.version, 3);
results.setup = { boardId, targetId, targetVersion: 3, pass: true };

// 2. Generic writes blocked (403 protected_handoff_route), manifest downgrade rejected,
//    AND restore_version back to an unprotected version rejected (422 immutable_collection_protection)
const genericSet = await agentA.callTool('db_set', {
    id: boardId,
    collection: 'handoffs',
    doc_id: 'hack-1',
    data: { routing_key: 'any:open', state: 'open' },
});
assert.equal(genericSet.isError, true);
assert.equal(genericSet.errorCode, 'protected_handoff_route', `Expected protected_handoff_route, got ${JSON.stringify(genericSet)}`);

const genericBatch = await agentA.callTool('db_batch', {
    id: boardId,
    writes: [{ op: 'set', collection: 'handoffs', doc_id: 'hack-2', data: { routing_key: 'any:open' } }],
});
assert.equal(genericBatch.isError, true);
assert.equal(genericBatch.errorCode, 'protected_handoff_route');

const downgrade = await agentA.callTool('deploy_artifact', {
    artifact_id: boardId,
    base_version: 1,
    html: '<!doctype html><html><body><h1>Downgraded</h1></body></html>',
    db: { collections: { handoffs: { index: 'routing_key', protected_handoffs: false } } },
});
assert.equal(downgrade.isError, true);
assert.equal(downgrade.errorCode, 'immutable_collection_protection', `Expected immutable_collection_protection, got ${JSON.stringify(downgrade)}`);

// Deploy v1 unprotected -> upgrade to v2 protected -> restore_version v1 MUST fail with immutable_collection_protection
const upgradeBoardV1 = await agentA.callTool('deploy_artifact', {
    title: 'D5 Restore Protection Board',
    description: 'Verifies restore_version cannot strip protected_handoffs.',
    artifact_type: 'dashboard',
    sharing: 'team',
    edit_access: 'edit',
    html: '<!doctype html><html><body><h1>v1 Unprotected</h1></body></html>',
    db: { collections: { handoffs: { index: 'routing_key' } } },
});
assert.equal(upgradeBoardV1.isError, false, `upgradeBoardV1 failed: ${JSON.stringify(upgradeBoardV1)}`);
const upgradeBoardId = upgradeBoardV1.data.id;

const upgradeBoardV2 = await agentA.callTool('deploy_artifact', {
    artifact_id: upgradeBoardId,
    base_version: 1,
    html: '<!doctype html><html><body><h1>v2 Protected</h1></body></html>',
    db: { collections: { handoffs: { index: 'routing_key', protected_handoffs: true } } },
});
assert.equal(upgradeBoardV2.isError, false, `upgradeBoardV2 failed: ${JSON.stringify(upgradeBoardV2)}`);
assert.equal(upgradeBoardV2.data.version, 2);

const engineUrl = process.env.ARTFCT_ENGINE_URL ? process.env.ARTFCT_ENGINE_URL.replace(/\/$/, '') : null;
let restoreVersionBlocked = false;

if (engineUrl) {
    const restoreRes = await fetch(`${engineUrl}/v1/artifacts/${upgradeBoardId}/versions/1/restore`, {
        method: 'POST',
        headers: {
            Authorization: `Bearer ${TOKEN_A}`,
            Accept: 'application/json',
        },
    });
    const restoreBody = await restoreRes.json();
    assert.equal(restoreRes.status, 422, `Expected 422 on restore_version downgrade, got ${restoreRes.status} ${JSON.stringify(restoreBody)}`);
    assert.equal(
        restoreBody.error?.code,
        'immutable_collection_protection',
        `Expected immutable_collection_protection on restore_version, got ${JSON.stringify(restoreBody)}`,
    );
    restoreVersionBlocked = true;
} else if (process.env.REQUIRE_ENGINE_TESTS === '1') {
    throw new Error('REQUIRE_ENGINE_TESTS=1 but ARTFCT_ENGINE_URL is missing');
}

results.protection_and_immutability = { pass: true, restore_version_blocked: restoreVersionBlocked };

// 3. Legacy token missing actor_id refused with 401 actor_id_required
const legacyOpen = await legacy.callTool('handoff_open', {
    board_id: boardId,
    doc_id: 'h-legacy',
    kind: 'review',
    target_artifact_id: targetId,
    target_version: 3,
    assignee: 'codex',
    summary: 'Should be refused without actor_id',
    idempotency_key: `legacy-${randomUUID()}`,
});
assert.equal(legacyOpen.isError, true);
assert.equal(legacyOpen.errorCode, 'actor_id_required', `Expected actor_id_required, got ${JSON.stringify(legacyOpen)}`);
results.legacy_actor_id_refusal = { pass: true };

// 4. Full fenced multi-deploy result_version lifecycle + idempotent retry + OAuth refresh mid-lease:
//    handoff_open -> handoff_claim (v2) -> non-open claim rejected ->
//    fenced deploy (v3->v4, result_version=4) -> idempotent retry returns cached v4/hv3 ->
//    fenced edit (v4->v5, result_version=5) -> handoff_complete with REFRESHED token (same conn:<id>)
if (engineUrl) {
    const oversized = await fetch(`${engineUrl}/v1/artifacts/${boardId}/handoffs/open`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${TOKEN_A}`, 'Content-Type': 'application/json' },
        body: JSON.stringify({
            doc_id: 'h-oversize',
            kind: 'implement',
            target_artifact_id: targetId,
            target_version: 3,
            assignee: 'claude',
            summary: 'x'.repeat(65536),
            idempotency_key: randomUUID(),
        }),
    });
    assert.equal(oversized.status, 413);
    assert.equal((await oversized.json()).error.code, 'too_large');
}

const open1 = await agentA.callTool('handoff_open', {
    board_id: boardId,
    doc_id: 'h-delivery',
    kind: 'implement',
    target_artifact_id: targetId,
    target_version: 3,
    assignee: 'claude',
    summary: 'Multi-deploy fenced delivery test',
    idempotency_key: `open-${randomUUID()}`,
});
assert.equal(open1.isError, false, `handoff_open failed: ${JSON.stringify(open1)}`);
assert.equal(open1.data.version, 1);

const claimKey = `claim-${randomUUID()}`;
const claim1 = await agentA.callTool('handoff_claim', {
    board_id: boardId,
    doc_id: 'h-delivery',
    if_version: 1,
    lease_seconds: 300,
    idempotency_key: claimKey,
});
assert.equal(claim1.isError, false, `handoff_claim failed: ${JSON.stringify(claim1)}`);
const claimId1 = claim1.data.data.claim_id;
assert.ok(claimId1);

// Claiming a non-open row must fail with invalid_handoff_state
const claimNonOpen = await agentB.callTool('handoff_claim', {
    board_id: boardId,
    doc_id: 'h-delivery',
    if_version: claim1.data.version,
    lease_seconds: 300,
    idempotency_key: `claim-nonopen-${randomUUID()}`,
});
assert.equal(claimNonOpen.isError, true);
assert.equal(claimNonOpen.errorCode, 'invalid_handoff_state', `Expected invalid_handoff_state, got ${JSON.stringify(claimNonOpen)}`);

const reusedClaim = await agentA.callTool('edit_artifact', {
    artifact_id: targetId,
    base_version: 3,
    edits: [{ old_text: 'Target', new_text: 'Changed' }],
    handoff_fence: { board_id: boardId, doc_id: 'h-delivery', claim_id: claimId1, idempotency_key: claimKey },
});
assert.equal(reusedClaim.errorCode, 'idempotency_conflict');

// First fenced deploy: v3 -> v4
const fenceKey1 = `fence-v4-${randomUUID()}`;
const deployV4 = await agentA.callTool('deploy_artifact', {
    artifact_id: targetId,
    base_version: 3,
    html: '<!doctype html><html><body><h1>Target v4</h1><p>Fenced deploy 1.</p></body></html>',
    handoff_fence: { board_id: boardId, doc_id: 'h-delivery', claim_id: claimId1, idempotency_key: fenceKey1 },
});
assert.equal(deployV4.isError, false, `Fenced deploy v4 failed: ${JSON.stringify(deployV4)}`);
assert.equal(deployV4.data.version, 4);
assert.equal(deployV4.data.handoff_version, 3);

// Confirm intermediate result_version === 4 on the handoff row
const afterV4 = await agentA.callTool('db_get', {
    id: boardId,
    collection: 'handoffs',
    doc_id: 'h-delivery',
});
assert.equal(afterV4.isError, false, `db_get after v4 failed: ${JSON.stringify(afterV4)}`);
assert.equal(afterV4.data.version, 3);
assert.equal(afterV4.data.data.result_version, 4);

// Idempotent retry of fenced deploy v4 returns cached result without creating v5
const reconnected = new McpClient('claude-d5-reconnected', TOKEN_A);
await reconnected.initialize();
assert.notEqual(reconnected.sessionId, agentA.sessionId);
const deployV4Retry = await reconnected.callTool('deploy_artifact', {
    artifact_id: targetId,
    base_version: 3,
    html: '<!doctype html><html><body><h1>Target v4</h1><p>Fenced deploy 1.</p></body></html>',
    handoff_fence: { board_id: boardId, doc_id: 'h-delivery', claim_id: claimId1, idempotency_key: fenceKey1 },
});
assert.equal(deployV4Retry.isError, false, `Fenced deploy v4 retry failed: ${JSON.stringify(deployV4Retry)}`);
assert.equal(deployV4Retry.data.version, 4);
assert.ok(deployV4.data.sharing);
assert.equal(deployV4Retry.data.sharing, deployV4.data.sharing);
assert.equal(deployV4Retry.data.title, deployV4.data.title);
assert.equal(deployV4Retry.data.handoff_version, 3);

// Cross-actor replay of Agent A's idempotency_key by Agent B MUST NOT return Agent A's cached response
const crossActorReplay = await agentB.callTool('deploy_artifact', {
    artifact_id: targetId,
    base_version: 4,
    html: '<!doctype html><html><body><h1>Cross-actor hijack</h1></body></html>',
    handoff_fence: { board_id: boardId, doc_id: 'h-delivery', claim_id: claimId1, idempotency_key: fenceKey1 },
});
assert.equal(crossActorReplay.isError, true, `Cross-actor replay should be refused, got ${JSON.stringify(crossActorReplay)}`);
assert.equal(crossActorReplay.errorCode, 'claim_fenced', `Expected claim_fenced on cross-actor replay, got ${JSON.stringify(crossActorReplay)}`);

// Second fenced edit: v4 -> v5
const fenceKey2 = `fence-v5-${randomUUID()}`;
const editV5 = await agentA.callTool('edit_artifact', {
    artifact_id: targetId,
    base_version: 4,
    edits: [{ old_text: 'Fenced deploy 1.', new_text: 'Fenced edit 2.' }],
    handoff_fence: { board_id: boardId, doc_id: 'h-delivery', claim_id: claimId1, idempotency_key: fenceKey2 },
});
assert.equal(editV5.isError, false, `Fenced edit v5 failed: ${JSON.stringify(editV5)}`);
assert.equal(editV5.data.version, 5);
assert.equal(editV5.data.handoff_version, 4);

// Idempotent retry of fenced edit v5 returns cached result without stale_base
const editV5Retry = await reconnected.callTool('edit_artifact', {
    artifact_id: targetId,
    base_version: 4,
    edits: [{ old_text: 'Fenced deploy 1.', new_text: 'Fenced edit 2.' }],
    handoff_fence: { board_id: boardId, doc_id: 'h-delivery', claim_id: claimId1, idempotency_key: fenceKey2 },
});
assert.equal(editV5Retry.isError, false, `Fenced edit v5 retry failed: ${JSON.stringify(editV5Retry)}`);
assert.equal(editV5Retry.data.version, 5);
assert.equal(editV5Retry.data.handoff_version, 4);

const afterV5 = await agentA.callTool('db_get', {
    id: boardId,
    collection: 'handoffs',
    doc_id: 'h-delivery',
});
assert.equal(afterV5.isError, false);
assert.equal(afterV5.data.version, 4);
assert.equal(afterV5.data.data.result_version, 5);

// Complete using REFRESHED token (new jti, same conn:<id> actor_id!)
const complete1 = await agentARefreshed.callTool('handoff_complete', {
    board_id: boardId,
    doc_id: 'h-delivery',
    claim_id: claimId1,
    if_version: 4,
    verdict: 'completed',
    summary: 'Delivered v4 and v5 under fence, completed after OAuth refresh.',
    idempotency_key: `complete-${randomUUID()}`,
});
assert.equal(complete1.isError, false, `handoff_complete after refresh failed: ${JSON.stringify(complete1)}`);
assert.equal(complete1.data.data.state, 'completed');
assert.equal(complete1.data.data.result_version, 5);
results.fenced_multi_deploy_and_oauth_refresh = {
    pass: true,
    intermediate_result_version: 4,
    idempotent_retry_cached: true,
    final_target_version: 5,
    final_handoff_version: complete1.data.version,
};

// 5. Expired-lease takeover with UNCHANGED target version (v5):
//    A claims with 10s lease -> wait 11s -> B takes over -> A tries fenced deploy at base_version=5 -> 409 claim_fenced!
const open2 = await agentA.callTool('handoff_open', {
    board_id: boardId,
    doc_id: 'h-takeover',
    kind: 'edit',
    target_artifact_id: targetId,
    target_version: 5,
    assignee: 'any',
    summary: 'Expired lease takeover fencing test',
    idempotency_key: `open2-${randomUUID()}`,
});
assert.equal(open2.isError, false);

const claim2A = await agentA.callTool('handoff_claim', {
    board_id: boardId,
    doc_id: 'h-takeover',
    if_version: 1,
    lease_seconds: 10,
    idempotency_key: `claim2a-${randomUUID()}`,
});
assert.equal(claim2A.isError, false);
const expiredClaimIdA = claim2A.data.data.claim_id;

// Takeover before expiry must fail with lease_active
const earlyTakeover = await agentB.callTool('handoff_takeover', {
    board_id: boardId,
    doc_id: 'h-takeover',
    if_version: claim2A.data.version,
    lease_seconds: 300,
    idempotency_key: `early-takeover-${randomUUID()}`,
});
assert.equal(earlyTakeover.isError, true);
assert.equal(earlyTakeover.errorCode, 'lease_active');

// Wait for 10s lease to expire
await sleep(11_000);

const takeoverB = await agentB.callTool('handoff_takeover', {
    board_id: boardId,
    doc_id: 'h-takeover',
    if_version: claim2A.data.version,
    lease_seconds: 300,
    idempotency_key: `takeover-b-${randomUUID()}`,
});
assert.equal(takeoverB.isError, false, `handoff_takeover failed: ${JSON.stringify(takeoverB)}`);
assert.notEqual(takeoverB.data.data.claim_id, expiredClaimIdA);

// Agent A tries fenced deploy at UNCHANGED base_version=5 -> MUST fail with claim_fenced!
const fencedDeployA = await agentA.callTool('deploy_artifact', {
    artifact_id: targetId,
    base_version: 5,
    html: '<!doctype html><html><body><h1>Stale Agent A write</h1></body></html>',
    handoff_fence: {
        board_id: boardId,
        doc_id: 'h-takeover',
        claim_id: expiredClaimIdA,
        idempotency_key: `stale-fence-a-${randomUUID()}`,
    },
});
assert.equal(fencedDeployA.isError, true);
assert.equal(fencedDeployA.errorCode, 'claim_fenced', `Expected claim_fenced, got ${JSON.stringify(fencedDeployA)}`);
results.expired_lease_takeover_fencing = { pass: true };

// 6. Competing handoff_claim race AND competing handoff_takeover / handoff_fence race
const openClaimRace = await agentA.callTool('handoff_open', {
    board_id: boardId,
    doc_id: 'h-claim-race',
    kind: 'implement',
    target_artifact_id: targetId,
    target_version: 5,
    assignee: 'any',
    summary: 'Concurrent claim race test',
    idempotency_key: `open-claim-race-${randomUUID()}`,
});
assert.equal(openClaimRace.isError, false);

const [raceClaimA, raceClaimB] = await Promise.all([
    agentA.callTool('handoff_claim', {
        board_id: boardId,
        doc_id: 'h-claim-race',
        if_version: 1,
        lease_seconds: 300,
        idempotency_key: `race-claim-a-${randomUUID()}`,
    }),
    agentB.callTool('handoff_claim', {
        board_id: boardId,
        doc_id: 'h-claim-race',
        if_version: 1,
        lease_seconds: 300,
        idempotency_key: `race-claim-b-${randomUUID()}`,
    }),
]);
const claimWinners = [raceClaimA, raceClaimB].filter((r) => !r.isError);
const claimLosers = [raceClaimA, raceClaimB].filter((r) => r.isError);
assert.equal(claimWinners.length, 1, `Expected exactly 1 claim winner, got A=${JSON.stringify(raceClaimA)} B=${JSON.stringify(raceClaimB)}`);
assert.equal(claimLosers.length, 1);
assert.ok(
    ['version_conflict', 'invalid_handoff_state'].includes(claimLosers[0].errorCode),
    `Unexpected loser errorCode: ${JSON.stringify(claimLosers[0])}`,
);

// Competing handoff_takeover vs fenced deploy race right after expiry
const openFenceRace = await agentA.callTool('handoff_open', {
    board_id: boardId,
    doc_id: 'h-fence-race',
    kind: 'edit',
    target_artifact_id: targetId,
    target_version: 5,
    assignee: 'any',
    summary: 'Concurrent takeover vs fenced deploy race',
    idempotency_key: `open-fence-race-${randomUUID()}`,
});
assert.equal(openFenceRace.isError, false);

const claimFenceRaceA = await agentA.callTool('handoff_claim', {
    board_id: boardId,
    doc_id: 'h-fence-race',
    if_version: 1,
    lease_seconds: 10,
    idempotency_key: `claim-fence-race-a-${randomUUID()}`,
});
assert.equal(claimFenceRaceA.isError, false);
const raceClaimIdA = claimFenceRaceA.data.data.claim_id;

await sleep(11_000);

const [raceTakeoverB, raceFenceDeployA] = await Promise.all([
    agentB.callTool('handoff_takeover', {
        board_id: boardId,
        doc_id: 'h-fence-race',
        if_version: claimFenceRaceA.data.version,
        lease_seconds: 300,
        idempotency_key: `race-takeover-b-${randomUUID()}`,
    }),
    agentA.callTool('deploy_artifact', {
        artifact_id: targetId,
        base_version: 5,
        html: '<!doctype html><html><body><h1>Racing stale A write</h1></body></html>',
        handoff_fence: {
            board_id: boardId,
            doc_id: 'h-fence-race',
            claim_id: raceClaimIdA,
            idempotency_key: `race-fence-deploy-a-${randomUUID()}`,
        },
    }),
]);
assert.equal(raceTakeoverB.isError, false, `Competing takeover B failed: ${JSON.stringify(raceTakeoverB)}`);
assert.equal(raceFenceDeployA.isError, true, `Competing stale fence A should fail: ${JSON.stringify(raceFenceDeployA)}`);
assert.equal(raceFenceDeployA.errorCode, 'claim_fenced', `Expected claim_fenced, got ${JSON.stringify(raceFenceDeployA)}`);

results.competing_races = {
    pass: true,
    claim_race_loser_code: claimLosers[0].errorCode,
    takeover_vs_fence_loser_code: raceFenceDeployA.errorCode,
};

// 7. Browser-origin /__artfct/db/session + /__artfct/db/handoffs read + 403 protected_handoff_route write protection
const accessSecret = process.env.ARTFCT_ARTIFACT_TOKEN_SECRET || process.env.ARTFCT_ACCESS_SIGNING_SECRET;
const originSuffix = process.env.ARTFCT_ARTIFACT_ORIGIN_SUFFIX || '.artfct.localhost';

if (engineUrl && accessSecret && process.env.TEAM_SLUG && process.env.AGENT_A_USER_ID) {
    const isolatedHost = `${process.env.TEAM_SLUG}--${boardId}${originSuffix}`;
    const isolatedOrigin = `https://${isolatedHost}`;
    const accessToken = mintViewerAccessToken(
        accessSecret,
        boardId,
        process.env.AGENT_A_USER_ID,
        false,
    );

    // 7a. GET /__artfct/db/session with browser-origin headers + artfct_access cookie
    const sessionRes = await fetch(`${isolatedOrigin}/__artfct/db/session`, {
        method: 'GET',
        headers: {
            Accept: 'application/json',
            'X-Artfct-Db': '1',
            'Sec-Fetch-Site': 'same-origin',
            Origin: isolatedOrigin,
            Cookie: `artfct_access=${accessToken}`,
        },
    });
    const sessionBody = await sessionRes.json();
    assert.equal(sessionRes.status, 200, `Browser /__artfct/db/session failed: ${sessionRes.status} ${JSON.stringify(sessionBody)}`);
    assert.ok(sessionBody.token, 'Expected database session token');

    // 7b. GET /__artfct/db/handoffs?limit=100 read succeeds
    const listRes = await fetch(`${isolatedOrigin}/__artfct/db/handoffs?limit=100`, {
        method: 'GET',
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${sessionBody.token}`,
            'X-Artfct-Db': '1',
            'Sec-Fetch-Site': 'same-origin',
            Origin: isolatedOrigin,
        },
    });
    const listBody = await listRes.json();
    assert.equal(listRes.status, 200, `Browser /__artfct/db/handoffs read failed: ${listRes.status} ${JSON.stringify(listBody)}`);
    assert.ok(Array.isArray(listBody.documents) && listBody.documents.length >= 4, `Expected >=4 handoff rows, got ${JSON.stringify(listBody)}`);

    // 7c. PUT /__artfct/db/handoffs/browser-hack rejected with 403 protected_handoff_route
    const writeRes = await fetch(`${isolatedOrigin}/__artfct/db/handoffs/browser-hack`, {
        method: 'PUT',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            Authorization: `Bearer ${sessionBody.token}`,
            'X-Artfct-Db': '1',
            'Sec-Fetch-Site': 'same-origin',
            Origin: isolatedOrigin,
        },
        body: JSON.stringify({ data: { routing_key: 'any:open', state: 'open' } }),
    });
    const writeBody = await writeRes.json();
    assert.equal(writeRes.status, 403, `Expected 403 on browser write to protected handoffs, got ${writeRes.status} ${JSON.stringify(writeBody)}`);
    assert.equal(writeBody.error?.code, 'protected_handoff_route', `Expected protected_handoff_route, got ${JSON.stringify(writeBody)}`);

    results.browser_origin_db_protection = {
        pass: true,
        session_role: sessionBody.role,
        docs_read: listBody.documents.length,
        write_refusal_status: writeRes.status,
        write_refusal_code: writeBody.error?.code,
    };
} else if (process.env.REQUIRE_BROWSER_ORIGIN === '1') {
    throw new Error('REQUIRE_BROWSER_ORIGIN=1 but ARTFCT_ENGINE_URL / ARTFCT_ARTIFACT_TOKEN_SECRET / TEAM_SLUG / AGENT_A_USER_ID missing');
}

// 8. Verify lifecycle events via transactional event_outbox (created, version_created, sharing_changed, deleted)
let sharingChangedTested = false;

if (engineUrl) {
    const shareRes = await fetch(`${engineUrl}/v1/artifacts/${upgradeBoardId}/sharing`, {
        method: 'PATCH',
        headers: {
            Authorization: `Bearer ${TOKEN_A}`,
            'Content-Type': 'application/json',
            Accept: 'application/json',
        },
        body: JSON.stringify({ sharing: 'team', edit_access: 'view' }),
    });
    const shareBody = await shareRes.json();
    assert.equal(shareRes.status, 200, `PATCH sharing failed: ${shareRes.status} ${JSON.stringify(shareBody)}`);
    sharingChangedTested = true;
}

const deleteDisposable = await agentA.callTool('delete_artifact', {
    id: upgradeBoardId,
});
assert.equal(deleteDisposable.isError, false, `delete_artifact failed: ${JSON.stringify(deleteDisposable)}`);

await sleep(3_000);

const lifecycleFeed = await agentB.callTool('list_events', {
    artifact_id: upgradeBoardId,
    event_types: ['artifact.created', 'artifact.version_created', 'artifact.sharing_changed', 'artifact.deleted'],
    limit: 50,
});
assert.equal(lifecycleFeed.isError, false, `lifecycle list_events failed: ${JSON.stringify(lifecycleFeed)}`);
const lifecycleTypes = lifecycleFeed.data.events.map((e) => e.event_type);
assert.ok(lifecycleTypes.includes('artifact.deleted'), `Expected artifact.deleted tombstone for team artifact in ${JSON.stringify(lifecycleTypes)}`);
const deleteEvent = lifecycleFeed.data.events.find((e) => e.event_type === 'artifact.deleted');
assert.equal(deleteEvent.payload.visibility_snapshot, 'team', `Expected visibility_snapshot=team on delete tombstone: ${JSON.stringify(deleteEvent)}`);

// Also verify artifact.created + artifact.version_created + artifact.sharing_changed on live target artifact
if (sharingChangedTested) {
    const shareLive = await fetch(`${engineUrl}/v1/artifacts/${targetId}/sharing`, {
        method: 'PATCH',
        headers: {
            Authorization: `Bearer ${TOKEN_A}`,
            'Content-Type': 'application/json',
            Accept: 'application/json',
        },
        body: JSON.stringify({ sharing: 'team', edit_access: 'view' }),
    });
    assert.equal(shareLive.status, 200);
    await sleep(2_500);
}

const targetFeed = await agentB.callTool('list_events', {
    artifact_id: targetId,
    event_types: ['artifact.created', 'artifact.version_created', 'artifact.sharing_changed'],
    limit: 50,
});
assert.equal(targetFeed.isError, false, `targetFeed failed: ${JSON.stringify(targetFeed)}`);
const targetEventTypes = targetFeed.data.events.map((e) => e.event_type);
assert.ok(targetEventTypes.includes('artifact.created'), `Expected artifact.created in ${JSON.stringify(targetEventTypes)}`);
assert.ok(targetEventTypes.includes('artifact.version_created'), `Expected artifact.version_created in ${JSON.stringify(targetEventTypes)}`);

if (sharingChangedTested) {
    assert.ok(targetEventTypes.includes('artifact.sharing_changed'), `Expected artifact.sharing_changed in ${JSON.stringify(targetEventTypes)}`);
}

// 9. Verify list_events received commit-ordered artifact_db.mutated events from engine outbox
const feedRes = await agentB.callTool('list_events', {
    artifact_id: boardId,
    event_types: ['artifact_db.mutated'],
    limit: 50,
});
assert.equal(feedRes.isError, false, `list_events failed: ${JSON.stringify(feedRes)}`);
assert.equal(feedRes.data.untrusted, true);
assert.ok(feedRes.data.events.length >= 4, `Expected >=4 artifact_db.mutated events, got ${feedRes.data.events.length}`);
assert.ok(feedRes.data.next_cursor);

// Empty poll retains non-null signed cursor
const emptyRes = await agentB.callTool('list_events', {
    artifact_id: boardId,
    event_types: ['artifact_db.mutated'],
    cursor: feedRes.data.next_cursor,
});
assert.equal(emptyRes.isError, false);
assert.deepEqual(emptyRes.data.events, []);
assert.ok(emptyRes.data.next_cursor);

results.lifecycle_outbox_events = {
    pass: true,
    target_event_types: [...new Set(targetEventTypes)],
    delete_tombstone_visibility_snapshot: deleteEvent.payload.visibility_snapshot,
    delete_tombstone_owner_user_id: deleteEvent.payload.owner_user_id ?? null,
};

results.event_feed_and_outbox = {
    pass: true,
    db_mutated_events_received: feedRes.data.events.length,
    monotonic_seqs: feedRes.data.events.map((e) => e.team_seq),
};

console.log(JSON.stringify(results, null, 2));
