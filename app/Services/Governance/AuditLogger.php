<?php

namespace App\Services\Governance;

use App\Enums\AuditEventType;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Support\ClientIp;
use App\Support\SelfHosted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Writes append-only audit rows (spec 11). Every write goes through
 * `AuditEvent::create()` — the model itself refuses any subsequent
 * update/delete, so this class has no corresponding "correct" or "remove"
 * method to define.
 */
final class AuditLogger
{
    public function record(
        AuditEventType $type,
        ?Team $team,
        string $actor,
        string $target,
        string $ip,
        string $userAgent,
        string $outcome = 'success',
        ?string $reason = null,
    ): AuditEvent {
        $event = AuditEvent::create([
            'team_id' => $team?->id,
            'event_type' => $type,
            'actor' => $actor,
            'target' => $target,
            'ip' => $ip,
            'user_agent' => $userAgent,
            'outcome' => $outcome,
            'reason' => $reason,
        ]);

        if (SelfHosted::auditStdoutEnabled()) {
            $artifactId = str_starts_with($target, 'artifact:')
                ? substr($target, strlen('artifact:'))
                : null;
            $line = json_encode(array_filter([
                'event' => $type->value,
                'actor' => str_starts_with($actor, 'staff:') ? 'staff' : $actor,
                'org_id' => $team?->slug,
                'artifact_id' => $artifactId,
                'ip' => $ip,
                'timestamp' => ($event->created_at ?? now())->toIso8601String(),
                'outcome' => $outcome,
                'reason' => $reason,
            ], static fn (mixed $v): bool => $v !== null), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

            Log::channel('audit_stdout')->info($line);
        }

        return $event;
    }

    /**
     * Convenience for controller call sites: pulls actor/IP/user-agent from
     * the current request rather than making every caller thread them
     * through by hand.
     */
    public function recordForRequest(
        Request $request,
        AuditEventType $type,
        ?Team $team,
        string $actor,
        string $target,
        string $outcome = 'success',
        ?string $reason = null,
    ): AuditEvent {
        return $this->record(
            $type,
            $team,
            $actor,
            $target,
            ClientIp::for($request),
            $request->userAgent() ?? 'unknown',
            $outcome,
            $reason,
        );
    }
}
