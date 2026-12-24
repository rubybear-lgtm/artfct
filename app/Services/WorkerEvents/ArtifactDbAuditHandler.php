<?php

namespace App\Services\WorkerEvents;

use App\Enums\AuditEventType;
use App\Models\Team;
use App\Services\Governance\AuditLogger;
use Illuminate\Support\Facades\Log;

/**
 * Persists `artifact_db.read` and `artifact_db.write` events emitted by the
 * engine so HIPAA audit logs capture every artifact database access alongside
 * `artifact.viewed`.
 */
final class ArtifactDbAuditHandler
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $event
     */
    public function handle(array $event): void
    {
        $type = match ($event['type'] ?? null) {
            'artifact_db.read' => AuditEventType::ArtifactDbRead,
            'artifact_db.write' => AuditEventType::ArtifactDbWrite,
            default => null,
        };
        $artifactId = $event['data']['artifact_id'] ?? null;
        $team = Team::query()->where('slug', $event['org_id'] ?? '')->first();

        if ($type === null || ! is_string($artifactId) || $artifactId === '' || $team === null) {
            Log::warning('artifact_db audit event for unknown team, type, or missing artifact id.', [
                'type' => $event['type'] ?? null,
                'org_id' => $event['org_id'] ?? null,
            ]);

            return;
        }

        $actor = is_string($event['data']['actor'] ?? null) && $event['data']['actor'] !== ''
            ? $event['data']['actor']
            : 'anon';
        $ip = is_string($event['data']['ip'] ?? null) && $event['data']['ip'] !== ''
            ? $event['data']['ip']
            : 'worker';
        $action = is_string($event['data']['action'] ?? null) ? $event['data']['action'] : null;
        $collection = is_string($event['data']['collection'] ?? null) ? $event['data']['collection'] : null;
        $docId = is_string($event['data']['doc_id'] ?? null) ? $event['data']['doc_id'] : null;

        $reasonParts = array_filter([
            $action,
            $collection !== null ? ($docId !== null ? "{$collection}/{$docId}" : $collection) : null,
        ]);

        $this->audit->record(
            $type,
            $team,
            $actor,
            "artifact:{$artifactId}",
            $ip,
            'worker-event',
            'success',
            $reasonParts !== [] ? implode(' ', $reasonParts) : null,
        );
    }
}
