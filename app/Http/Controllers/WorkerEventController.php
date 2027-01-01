<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWorkerEvent;
use App\Models\Team;
use App\Services\Events\ArtifactEventFeed;
use App\Services\WorkerEvents\WorkerEventSignature;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * `POST /internal/worker-events` — the Worker's durable event channel
 * (Worker -> Laravel). Verifies HMAC over the raw body, then in ONE database
 * transaction acquires the per-team serialization lock, inserts the dedupe row
 * in `worker_events_received`, assigns a monotonic `team_seq` in
 * `artifact_events` for feed events, and enqueues `ProcessWorkerEvent` with
 * `->beforeCommit()` so a crash cannot leave a dedupe row without a queued job.
 */
class WorkerEventController extends Controller
{
    public function __invoke(Request $request, ArtifactEventFeed $feed): JsonResponse
    {
        $secret = config('services.worker_events.secret');
        $signature = new WorkerEventSignature(is_string($secret) ? $secret : null);

        if (! $signature->verify(
            $request->header('X-Artfct-Timestamp'),
            $request->header('X-Artfct-Signature'),
            $request->getContent(),
            time(),
        )) {
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        $validator = Validator::make($request->json()->all(), [
            'id' => ['required', 'uuid'],
            'type' => ['required', 'string'],
            'org_id' => ['required', 'string'],
            'occurred_at' => ['required', 'date'],
            'data' => ['present', 'array'],
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'validation_failed'], 422);
        }

        /** @var array{id: string, type: string, org_id: string, occurred_at: string, data: array<string, mixed>} $event */
        $event = $validator->validated();

        $duplicate = false;

        try {
            DB::transaction(function () use ($event, $feed): void {
                $team = Team::query()->where('slug', $event['org_id'])->first();
                if ($team !== null) {
                    $feed->acquireTeamLock($team->id);
                }

                DB::table('worker_events_received')->insert([
                    'event_id' => $event['id'],
                    'type' => $event['type'],
                    'org_id' => $event['org_id'],
                    'received_at' => now(),
                ]);

                if ($team !== null && in_array($event['type'], ArtifactEventFeed::FEED_EVENT_TYPES, true)) {
                    $data = $event['data'];
                    $artifactId = is_string($data['artifact_id'] ?? null) ? $data['artifact_id'] : null;
                    $actorId = $this->extractActorId($event['type'], $data);
                    $visibilitySnapshot = $event['type'] === 'artifact.deleted' && is_string($data['visibility_snapshot'] ?? null)
                        ? $data['visibility_snapshot']
                        : null;
                    $ownerUserId = $event['type'] === 'artifact.deleted' && is_numeric($data['owner_user_id'] ?? null)
                        ? (int) $data['owner_user_id']
                        : null;

                    $feed->appendInCurrentTransaction(
                        team: $team,
                        eventId: $event['id'],
                        eventType: $event['type'],
                        artifactId: $artifactId,
                        actorId: $actorId,
                        payload: $data,
                        visibilitySnapshot: $visibilitySnapshot,
                        ownerUserId: $ownerUserId,
                        occurredAt: CarbonImmutable::parse($event['occurred_at']),
                    );
                }

                // Override config/queue.php `after_commit => true` so the job
                // row commits in the exact same transaction as the dedupe row.
                ProcessWorkerEvent::dispatch($event)->beforeCommit();
            });
        } catch (UniqueConstraintViolationException) {
            $duplicate = true;
        }

        if ($duplicate) {
            return response()->json(['status' => 'duplicate']);
        }

        return response()->json(['status' => 'accepted'], 202);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractActorId(string $eventType, array $data): ?string
    {
        if (in_array($eventType, ['artifact.created', 'artifact.deleted'], true)) {
            $raw = $data['actor_id'] ?? null;

            return is_string($raw) && $raw !== '' ? $raw : null;
        }

        foreach (['actor_id', 'actor_user_id', 'created_by'] as $key) {
            $raw = $data[$key] ?? null;
            if (is_string($raw) && $raw !== '') {
                return $raw;
            }
            if (is_int($raw)) {
                return (string) $raw;
            }
        }

        return null;
    }
}
