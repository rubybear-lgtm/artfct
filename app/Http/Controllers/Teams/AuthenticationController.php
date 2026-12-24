<?php

namespace App\Http\Controllers\Teams;

use App\Enums\AuditEventType;
use App\Enums\AuthMode;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Rules\PublicHttpsUrl;
use App\Services\Billing\PlanGate;
use App\Services\Governance\AuditLogger;
use App\Services\Identity\AuthModeTransitioner;
use App\Services\Polis\PolisAdminClient;
use App\Support\SelfHosted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The "Authentication" settings page: verified domains, the sign-in mode
 * with a dry-run of what each change would do, and the org's SSO connection.
 * SSO is Enterprise-only; moving back to plain sign-in is always allowed.
 */
class AuthenticationController extends Controller
{
    public function show(Request $request, Team $team, AuthModeTransitioner $transitioner, PolisAdminClient $polis): Response
    {
        abort_unless($request->user()->belongsToTeam($team), 404);
        Gate::authorize('changeAuthMode', $team);

        try {
            $connections = $polis->connections($team->slug);
            $directories = SelfHosted::isSelfHosted() ? $polis->directories($team->slug) : [];
        } catch (\Throwable) {
            $connections = null;
            $directories = null;
        }

        return Inertia::render('teams/authentication', [
            'team' => ['slug' => $team->slug, 'name' => $team->name],
            'isEnterprise' => PlanGate::hasFeature($team, 'sso_scim'),
            'authMode' => $team->auth_mode->value,
            'domains' => $team->domains()->get()->map(fn ($domain): array => [
                'id' => $domain->id,
                'domain' => $domain->domain,
                'verificationToken' => $domain->verification_token,
                'txtRecordName' => $domain->txtRecordName(),
                'verified' => $domain->verified_at !== null,
            ]),
            'previews' => collect(AuthMode::cases())->mapWithKeys(fn (AuthMode $mode): array => [
                $mode->value => $transitioner->preview($team, $mode),
            ]),
            'connections' => $connections,
            'selfHosted' => SelfHosted::isSelfHosted(),
            'directories' => $directories,
        ]);
    }

    public function storeConnection(Request $request, Team $team, PolisAdminClient $polis, AuditLogger $auditLogger): RedirectResponse
    {
        abort_unless($request->user()->belongsToTeam($team), 404);
        Gate::authorize('changeAuthMode', $team);
        abort_unless(PlanGate::hasFeature($team, 'sso_scim'), 403, __('Enterprise SSO is an Enterprise feature.'));

        // The other two ways to connect are only offered, and only accepted, on
        // a self-hosted deployment.
        $type = SelfHosted::isSelfHosted() ? $request->input('type', 'saml_url') : 'saml_url';

        $publicUrl = new PublicHttpsUrl(allowedHosts: SelfHosted::privateIdpHosts());
        $validated = $request->validate(match ($type) {
            'saml_xml' => ['metadata_xml' => ['required', 'string', 'max:262144']],
            'oidc' => [
                'metadata_url' => ['required', 'url:https', 'max:2048', $publicUrl],
                'client_id' => ['required', 'string', 'max:255'],
                'client_secret' => ['required', 'string', 'max:1024'],
            ],
            default => ['metadata_url' => ['required', 'url:https', 'max:2048', $publicUrl]],
        });

        $redirectUrl = route('sso.authenticate', ['team' => $team->slug]);

        try {
            match ($type) {
                'saml_xml' => $polis->createSamlConnectionFromXml($team->slug, $validated['metadata_xml'], $redirectUrl),
                'oidc' => $polis->createOidcConnection($team->slug, $validated['metadata_url'], $validated['client_id'], $validated['client_secret'], $redirectUrl),
                default => $polis->createSamlConnection($team->slug, $validated['metadata_url'], $redirectUrl),
            };
        } catch (RequestException $exception) {
            // Polis explains itself (for example, that this identity provider
            // already belongs to another org); pass that on.
            $reason = $exception->response->json('error.message');

            throw ValidationException::withMessages([$type === 'saml_xml' ? 'metadata_xml' : 'metadata_url' => is_string($reason) && $reason !== ''
                ? __('Polis refused the connection: :reason', ['reason' => $reason])
                : $this->connectionFailure($type)]);
        } catch (\Throwable) {
            throw ValidationException::withMessages([$type === 'saml_xml' ? 'metadata_xml' : 'metadata_url' => $this->connectionFailure($type)]);
        }

        $auditLogger->recordForRequest($request, AuditEventType::AuthModeChanged, $team, (string) $request->user()->id, 'sso connection added');

        return back();
    }

    public function destroyConnection(Request $request, Team $team, PolisAdminClient $polis, AuditLogger $auditLogger): RedirectResponse
    {
        abort_unless($request->user()->belongsToTeam($team), 404);
        Gate::authorize('changeAuthMode', $team);
        abort_if($team->auth_mode === AuthMode::Polis, 422, __('Switch off SSO-only sign-in before removing the connection.'));

        $polis->deleteConnections($team->slug);
        $auditLogger->recordForRequest($request, AuditEventType::AuthModeChanged, $team, (string) $request->user()->id, 'sso connection removed');

        Inertia::flash('toast', ['type' => 'success', 'message' => __('SSO connection removed.')]);

        return back();
    }

    /**
     * Create the SCIM directory an identity provider pushes users to. Polis
     * sends each change on to our webhook. The token is shown once.
     */
    public function storeDirectory(Request $request, Team $team, PolisAdminClient $polis, AuditLogger $auditLogger): RedirectResponse
    {
        $this->authorizeDirectory($request, $team);
        abort_unless(PlanGate::hasFeature($team, 'sso_scim'), 403, __('Directory sync is an Enterprise feature.'));

        $webhookSecret = (string) config('services.polis.webhook_secret');

        if ($webhookSecret === '') {
            throw ValidationException::withMessages(['directory' => __('Set POLIS_WEBHOOK_SECRET on this deployment first.')]);
        }

        try {
            if ($polis->directories($team->slug) !== []) {
                throw ValidationException::withMessages(['directory' => __('This organization already has a directory. Remove it first.')]);
            }

            $directory = $polis->createDirectory($team->slug, $team->name, config('services.polis.webhook_url') ?: route('webhooks.polis'), $webhookSecret);
        } catch (RequestException|ConnectionException|\RuntimeException) {
            throw ValidationException::withMessages(['directory' => __('Polis could not create the directory. Check that it is running, then try again.')]);
        }

        $auditLogger->recordForRequest($request, AuditEventType::AuthModeChanged, $team, (string) $request->user()->id, 'scim directory added');
        Inertia::flash('scimDirectory', $directory);

        return back();
    }

    /**
     * Stop directory sync. Nobody is removed from the team by this.
     */
    public function destroyDirectory(Request $request, Team $team, PolisAdminClient $polis, AuditLogger $auditLogger): RedirectResponse
    {
        $this->authorizeDirectory($request, $team);

        try {
            $polis->deleteDirectories($team->slug);
        } catch (RequestException|ConnectionException|\RuntimeException) {
            throw ValidationException::withMessages(['directory' => __('Polis could not remove the directory. Check that it is running, then try again.')]);
        }

        $auditLogger->recordForRequest($request, AuditEventType::AuthModeChanged, $team, (string) $request->user()->id, 'scim directory removed');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Directory sync removed.')]);

        return back();
    }

    private function authorizeDirectory(Request $request, Team $team): void
    {
        abort_unless(SelfHosted::isSelfHosted() && $request->user()->belongsToTeam($team), 404);
        Gate::authorize('changeAuthMode', $team);
    }

    private function connectionFailure(string $type): string
    {
        return match ($type) {
            'saml_xml' => __('Polis could not create the connection from that metadata.'),
            'oidc' => __('Polis could not create the connection from that discovery URL.'),
            default => __('Polis could not create the connection from that metadata URL.'),
        };
    }
}
