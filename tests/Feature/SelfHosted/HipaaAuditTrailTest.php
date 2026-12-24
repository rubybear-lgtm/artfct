<?php

use App\Enums\AuditEventType;
use App\Enums\Plan;
use App\Jobs\ProcessWorkerEvent;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\EnterpriseLicenseService;
use App\Services\Governance\AuditLogger;
use App\Services\Governance\SiemExportService;
use App\Services\WorkerEvents\WorkerEventHandlers;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function signWorkerEventPayload(string $secret, int $timestamp, string $rawBody): string
{
    return hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);
}

test('worker events persist artifact.viewed, artifact_db.read, and artifact_db.write with real IP and emit JSONL stdout', function () {
    $secret = 'worker-event-test-secret';
    $tmpFile = tempnam(sys_get_temp_dir(), 'artfct-audit-');
    config([
        'services.worker_events.secret' => $secret,
        'artfct.audit_stdout' => true,
        'logging.channels.audit_stdout.handler_with.stream' => $tmpFile,
    ]);

    $team = Team::factory()->create(['plan' => Plan::Enterprise]);
    $viewer = User::factory()->create();
    Queue::fake();

    $events = [
        [
            'id' => (string) Str::uuid(),
            'type' => 'artifact.viewed',
            'org_id' => $team->slug,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'artifact_id' => 'abc123def4567',
                'viewer_user_id' => $viewer->id,
                'ip' => '203.0.113.10',
            ],
        ],
        [
            'id' => (string) Str::uuid(),
            'type' => 'artifact_db.read',
            'org_id' => $team->slug,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'artifact_id' => 'abc123def4567',
                'actor' => (string) $viewer->id,
                'action' => 'GET',
                'collection' => 'cards',
                'doc_id' => 'c1',
                'ip' => '203.0.113.11',
            ],
        ],
        [
            'id' => (string) Str::uuid(),
            'type' => 'artifact_db.write',
            'org_id' => $team->slug,
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'artifact_id' => 'abc123def4567',
                'actor' => (string) $viewer->id,
                'action' => 'PUT',
                'collection' => 'cards',
                'doc_id' => 'c1',
                'ip' => '203.0.113.12',
            ],
        ],
    ];

    foreach ($events as $payload) {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $ts = now()->timestamp;
        $sig = signWorkerEventPayload($secret, $ts, $raw);

        $this->call(
            'POST',
            '/internal/worker-events',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_ARTFCT_TIMESTAMP' => (string) $ts,
                'HTTP_X_ARTFCT_SIGNATURE' => $sig,
            ],
            $raw,
        )->assertStatus(202);

        (new ProcessWorkerEvent($payload))->handle(app(WorkerEventHandlers::class));
    }

    expect(AuditEvent::query()->where('team_id', $team->id)->where('event_type', AuditEventType::ArtifactViewed)->where('ip', '203.0.113.10')->exists())->toBeTrue();
    expect(AuditEvent::query()->where('team_id', $team->id)->where('event_type', AuditEventType::ArtifactDbRead)->where('ip', '203.0.113.11')->exists())->toBeTrue();
    expect(AuditEvent::query()->where('team_id', $team->id)->where('event_type', AuditEventType::ArtifactDbWrite)->where('ip', '203.0.113.12')->exists())->toBeTrue();

    $stdoutLines = array_filter(explode("\n", trim((string) file_get_contents($tmpFile))));
    expect(count($stdoutLines))->toBe(3);

    $decoded = array_map(fn (string $l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR), $stdoutLines);
    expect(array_column($decoded, 'event'))->toBe(['artifact.viewed', 'artifact_db.read', 'artifact_db.write']);
    foreach ($decoded as $line) {
        expect($line)->toHaveKeys(['event', 'actor', 'org_id', 'artifact_id', 'ip', 'timestamp']);
        expect($line['org_id'])->toBe($team->slug);
        expect($line['artifact_id'])->toBe('abc123def4567');
    }

    // SIEM export includes canonical HIPAA fields and is Enterprise-gated in self-hosted mode.
    $pair = sodium_crypto_sign_keypair();
    $license = new EnterpriseLicenseService(base64_encode(sodium_crypto_sign_publickey($pair)));
    app()->instance(EnterpriseLicenseService::class, $license);
    $token = $license->sign([
        'org' => $team->slug,
        'features' => ['siem_export'],
        'exp' => now()->addDays(30)->timestamp,
    ], base64_encode(sodium_crypto_sign_secretkey($pair)));
    config([
        'artfct.self_hosted' => true,
        'artfct.license.token' => $token,
    ]);

    $export = app(SiemExportService::class)->export($team, 'admin@example.test', '198.51.100.1');
    $exportLines = array_map(
        fn (string $l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR),
        array_filter(explode("\n", trim($export))),
    );
    expect(array_column($exportLines, 'event'))->toContain('artifact.viewed', 'artifact_db.read', 'artifact_db.write', 'export.performed');

    @unlink($tmpFile);
});

test('AuditLogger stays silent on stdout when audit_stdout and regulated_mode are off', function () {
    $tmpFile = tempnam(sys_get_temp_dir(), 'artfct-audit-off-');
    config([
        'artfct.audit_stdout' => false,
        'artfct.regulated_mode' => false,
        'logging.channels.audit_stdout.handler_with.stream' => $tmpFile,
    ]);
    $team = Team::factory()->create();
    app(AuditLogger::class)->record(
        AuditEventType::ArtifactViewed,
        $team,
        '5',
        'artifact:xyz1234567890',
        '127.0.0.1',
        'agent',
    );
    expect(trim((string) file_get_contents($tmpFile)))->toBe('');
    @unlink($tmpFile);
});
