<?php

namespace App\Services\Artifacts;

use App\Enums\AuditEventType;
use App\Models\ArtifactTypeAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Analytics\ProductAnalytics;
use App\Services\Billing\BundleTooLargeException;
use App\Services\Billing\DailyPublishLimiter;
use App\Services\Billing\QuotaExceededException;
use App\Services\Billing\QuotaService;
use App\Services\Governance\AuditLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use RuntimeException;

/**
 * What every publish owes the workspace, whether it sends a whole bundle or
 * edits part of one: the quota and daily limit before, and the audit event,
 * analytics event and daily count after.
 */
final class PublishAccounting
{
    public function __construct(
        private readonly QuotaService $quota,
        private readonly DailyPublishLimiter $daily,
        private readonly AuditLogger $audit,
        private readonly ProductAnalytics $analytics,
    ) {}

    /**
     * @throws QuotaExceededException
     * @throws BundleTooLargeException
     * @throws RequestException
     * @throws ConnectionException
     * @throws RuntimeException
     */
    public function assertCanPublish(Team $team, string $actor, int $totalBytes): void
    {
        $this->quota->assertCanCreateArtifact($team, $totalBytes);
        $this->daily->assertCanPublish($team, $actor);
    }

    /**
     * @param  list<array{path: string, sha256: string, ...}>  $files  every file of the published version
     */
    public function record(
        Team $team,
        string $actor,
        string $artifactId,
        int $version,
        bool $created,
        array $files,
        bool $countsTowardDaily,
        string $source,
        ?string $clientName,
        string $ip,
        string $userAgent,
    ): void {
        // Workspace-scoped: type assignments are written after this method, so
        // an empty set here means this create is the team's first artifact.
        $isFirstArtifact = $created && ! ArtifactTypeAssignment::query()
            ->where('team_id', $team->id)
            ->exists();

        $this->audit->record(
            AuditEventType::ArtifactDeployed,
            $team,
            $actor,
            // A version publish is audited against the version, so the log
            // records which publish happened rather than only the artifact.
            $created ? "artifact:{$artifactId}" : "artifact:{$artifactId} version:{$version}",
            $ip,
            $userAgent,
        );

        $actorUser = ctype_digit($actor) ? User::query()->find((int) $actor) : null;
        $actorKey = $actorUser ?? $actor;

        if ($created) {
            $this->analytics->artifactCreated($actorKey, $team, $source, [
                'artifact_id' => $artifactId,
                'version' => $version,
                'is_first_artifact' => $isFirstArtifact,
                'mcp_client_name' => $clientName,
            ]);
        }

        $this->analytics->artifactShared($actorKey, $team, $source, [
            'artifact_id' => $artifactId,
            'version' => $version,
            'created' => $created,
            'mcp_client_name' => $clientName,
        ]);

        $this->daily->recordPublish($team, $actor, $this->fingerprint($files), $countsTowardDaily);
    }

    /**
     * Path-sorted, so identical bundles match regardless of input order.
     *
     * @param  list<array{path: string, sha256: string, ...}>  $files
     */
    private function fingerprint(array $files): string
    {
        $hashes = array_column($files, 'sha256', 'path');
        ksort($hashes);

        return hash('sha256', implode("\0", array_map(
            fn (string|int $path, string $sha256): string => $path.':'.$sha256,
            array_keys($hashes),
            $hashes,
        )));
    }
}
