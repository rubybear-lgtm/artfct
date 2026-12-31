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
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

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
        ?string $publisher,
        ?string $clientName,
        string $ip,
        string $userAgent,
    ): void {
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

        // Channel (`mcp` / `web` / …) stays on shared events. The optional
        // add-on marker only sets artifact_created.source so existing
        // source=mcp dashboards keep counting MCP publishes.
        // Worker create always returns 201, including identical-content
        // republish. Type assignment is written after this method, so a
        // missing row for this artifact_id means the team has not recorded it.
        if ($created && $this->isNewArtifactForTeam($team, $artifactId)) {
            $this->analytics->artifactCreated($actorKey, $team, $publisher ?? $source, [
                'artifact_id' => $artifactId,
                'version' => $version,
                'is_first_artifact' => $this->isFirstArtifactForTeam($team),
                'mcp_client_name' => $clientName,
                'publisher' => $publisher,
            ]);
        }

        $this->analytics->artifactShared($actorKey, $team, $source, [
            'artifact_id' => $artifactId,
            'version' => $version,
            'created' => $created,
            'mcp_client_name' => $clientName,
            'publisher' => $publisher,
        ]);

        $this->daily->recordPublish($team, $actor, $this->fingerprint($files), $countsTowardDaily);
    }

    /**
     * True when this team has not yet recorded a type for this artifact id.
     * Failures default to false so analytics never breaks publish.
     */
    private function isNewArtifactForTeam(Team $team, string $artifactId): bool
    {
        try {
            return ! ArtifactTypeAssignment::query()
                ->where('team_id', $team->id)
                ->where('artifact_id', $artifactId)
                ->exists();
        } catch (Throwable $exception) {
            Log::warning('artifact_created insert lookup failed.', [
                'team_id' => $team->id,
                'artifact_id' => $artifactId,
                'exception' => $exception->getMessage(),
            ]);
            report($exception);

            return false;
        }
    }

    /**
     * Workspace-scoped first create. Type assignments are written after this
     * method, so an empty set means this insert is the team's first typed
     * artifact. Failures default to false so analytics never breaks publish.
     */
    private function isFirstArtifactForTeam(Team $team): bool
    {
        try {
            return ! ArtifactTypeAssignment::query()
                ->where('team_id', $team->id)
                ->exists();
        } catch (Throwable $exception) {
            Log::warning('is_first_artifact lookup failed.', [
                'team_id' => $team->id,
                'exception' => $exception->getMessage(),
            ]);
            report($exception);

            return false;
        }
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
