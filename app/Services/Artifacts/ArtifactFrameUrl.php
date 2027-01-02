<?php

namespace App\Services\Artifacts;

use App\Enums\AuditEventType;
use App\Models\Team;
use App\Models\User;
use App\Services\Governance\AuditLogger;
use Illuminate\Http\Request;

/**
 * The isolated-origin URL a signed-in member's artifact is framed from. The
 * artifact viewer and the review page both frame through here, so the frame
 * URL, its signed link and its audit row are the same everywhere.
 */
final class ArtifactFrameUrl
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * A public artifact is served by the Worker to anyone, so it is framed
     * untokened and nothing is minted or audited. Every other artifact gets a
     * short-lived signed link, minted and audited for this request.
     */
    public function forMember(Request $request, User $user, Team $team, string $artifactId, ?int $selectedVersion, mixed $sharing): string
    {
        if ($sharing === 'public') {
            return ArtifactAccessLink::default()->publicArtifactUrl($team->slug, $artifactId, $selectedVersion);
        }

        return $this->mintSigned($request, $user, $team, $artifactId, $selectedVersion);
    }

    /**
     * Mints a signed link for one member's click or viewer load, auditing the
     * mint without recording the bearer token.
     */
    private function mintSigned(Request $request, User $user, Team $team, string $artifactId, ?int $selectedVersion): string
    {
        $links = ArtifactAccessLink::default();
        $expiresAt = now()->addMinutes($links->ttlMinutes());
        $url = $links->forArtifact($team->slug, $artifactId, $expiresAt, $selectedVersion, (string) $user->id, $user->isAdminOf($team));

        abort_if($url === null, 503, 'Signed artifact links are not configured on this environment.');

        // `target` carries the artifact and the expiry and nothing else:
        // the token is a bearer credential, so it belongs in the isolated-origin
        // URL and nowhere near an append-only row that is read back on the
        // audit page and exported to SIEM.
        $this->auditLogger->recordForRequest(
            $request,
            AuditEventType::ArtifactLinkMinted,
            $team,
            (string) $user->id,
            "artifact:{$artifactId} expires:".$expiresAt->toIso8601String(),
        );

        return $url;
    }
}
