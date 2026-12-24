<?php

namespace App\Providers;

use App\Contracts\AnalyticsContract;
use App\Contracts\ArtifactContentSource;
use App\Contracts\ArtifactDirectory;
use App\Contracts\PublicArtifactSource;
use App\Listeners\CreatePersonalTeam;
use App\Mail\CloudflareEmailTransport;
use App\Models\User;
use App\Services\Analytics\FakeAnalytics;
use App\Services\Analytics\PostHogAnalytics;
use App\Services\Artifacts\FakeArtifactContentSource;
use App\Services\Artifacts\FakeArtifactDirectory;
use App\Services\Artifacts\FakePublicArtifactSource;
use App\Services\Artifacts\HttpArtifactContentSource;
use App\Services\Artifacts\HttpArtifactDirectory;
use App\Services\Artifacts\HttpPublicArtifactSource;
use App\Services\AuthKit\AuthKitClientContract;
use App\Services\AuthKit\FakeAuthKitClient;
use App\Services\AuthKit\RealAuthKitClient;
use App\Services\Billing\BillingContract;
use App\Services\Billing\FakeBilling;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\OrgLimitsWriter;
use App\Services\Billing\RealBilling;
use App\Services\Billing\RealUsage;
use App\Services\Billing\UsageContract;
use App\Services\Governance\ArtifactGovernanceContract;
use App\Services\Governance\FakeArtifactGovernance;
use App\Services\Governance\HttpArtifactGovernance;
use App\Services\Identity\DnsResolverContract;
use App\Services\Identity\FakeDnsResolver;
use App\Services\Identity\RealDnsResolver;
use App\Services\Indexing\DisabledEmbeddings;
use App\Services\Indexing\DisabledReranker;
use App\Services\Indexing\EmbeddingsContract;
use App\Services\Indexing\FakeEmbeddings;
use App\Services\Indexing\FakeRenderer;
use App\Services\Indexing\FakeReranker;
use App\Services\Indexing\FakeVectorIndex;
use App\Services\Indexing\OpenAiCompatibleEmbeddings;
use App\Services\Indexing\OpenAiCompatibleReranker;
use App\Services\Indexing\PgVectorIndex;
use App\Services\Indexing\PlaywrightRenderer;
use App\Services\Indexing\RealEmbeddings;
use App\Services\Indexing\RealRenderer;
use App\Services\Indexing\RealReranker;
use App\Services\Indexing\RendererContract;
use App\Services\Indexing\RerankerContract;
use App\Services\Indexing\VectorIndexContract;
use App\Services\Polis\FakePolisClient;
use App\Services\Polis\PolisClientContract;
use App\Services\Polis\RealPolisClient;
use App\Services\Sharing\OrgSettingsWriter;
use App\Services\Slack\ArtifactSharingContract;
use App\Services\Slack\FakeArtifactSharing;
use App\Services\Slack\FakeSlackPost;
use App\Services\Slack\RealArtifactSharing;
use App\Services\Slack\RealSlackPost;
use App\Services\Slack\SlackPostContract;
use App\Services\Templates\TemplateCatalog;
use App\Services\Tenancy\FakeTenantProvisioner;
use App\Services\Tenancy\RealTenantProvisioner;
use App\Services\Tenancy\TenantProvisionerContract;
use App\Services\WorkerEvents\ArtifactCreatedHandler;
use App\Services\WorkerEvents\ArtifactDbAuditHandler;
use App\Services\WorkerEvents\ArtifactDeletedHandler;
use App\Services\WorkerEvents\ArtifactSharingChangedHandler;
use App\Services\WorkerEvents\ArtifactVersionCreatedHandler;
use App\Services\WorkerEvents\ArtifactViewedHandler;
use App\Services\WorkerEvents\WorkerEventHandlers;
use App\Support\ClientIp;
use App\Support\SelfHosted;
use App\Support\StaffAccess;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use InvalidArgumentException;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * WorkOS AuthKit and DNS TXT lookups are bound to injectable fakes
     * outside production, the same "mock external services" policy
     * documented for ARTFCT_ORG_TOKEN in DOCUMENTATION.md — real
     * credentials/DNS become a config change, not a rewrite.
     */
    public function register(): void
    {
        $this->app->singleton(WorkerEventHandlers::class);
        $this->app->bind(OrgLimitsWriter::class, fn (): OrgLimitsWriter => OrgLimitsWriter::default());
        $this->app->bind(OrgSettingsWriter::class, fn (): OrgSettingsWriter => OrgSettingsWriter::default());
        $this->app->bind(TemplateCatalog::class, fn (): TemplateCatalog => TemplateCatalog::default());

        $workosConfigured = ! app()->environment('testing')
            && config('services.workos.client_id')
            && config('services.workos.secret')
            && config('services.workos.redirect_url');

        // Never fall back to the fake client in production: incomplete WorkOS
        // config there must fail loudly, not quietly serve a fake sign-in.
        $this->app->singleton(AuthKitClientContract::class, function ($app) use ($workosConfigured): AuthKitClientContract {
            if ($workosConfigured) {
                return $app->make(RealAuthKitClient::class);
            }

            // The fake client is bound only for local development and tests, never for
            // any other environment, whatever flags are set (RUB-460).
            if (! $app->environment(['local', 'testing'])) {
                throw new RuntimeException('WorkOS is not fully configured: WORKOS_CLIENT_ID, WORKOS_API_KEY and WORKOS_REDIRECT_URL are required outside local and testing.');
            }

            return $app->make(FakeAuthKitClient::class);
        });
        $this->app->singleton(
            DnsResolverContract::class,
            app()->environment('testing') ? FakeDnsResolver::class : RealDnsResolver::class,
        );
        $this->app->singleton(
            ArtifactDirectory::class,
            app()->environment('testing') ? FakeArtifactDirectory::class : fn (): HttpArtifactDirectory => HttpArtifactDirectory::default(),
        );
        $this->app->singleton(
            ArtifactContentSource::class,
            app()->environment('testing') ? FakeArtifactContentSource::class : fn (): HttpArtifactContentSource => HttpArtifactContentSource::default(),
        );
        $this->app->singleton(
            PublicArtifactSource::class,
            app()->environment('testing') ? FakePublicArtifactSource::class : fn (): HttpPublicArtifactSource => HttpPublicArtifactSource::default(),
        );
        $this->app->singleton(
            TenantProvisionerContract::class,
            app()->environment('testing') ? FakeTenantProvisioner::class : RealTenantProvisioner::class,
        );
        $this->app->singleton(
            PolisClientContract::class,
            app()->environment('testing') ? FakePolisClient::class : RealPolisClient::class,
        );
        $this->app->singleton(
            ArtifactGovernanceContract::class,
            app()->environment('testing') ? FakeArtifactGovernance::class : HttpArtifactGovernance::class,
        );
        $this->app->singleton(
            RendererContract::class,
            app()->environment('testing') ? FakeRenderer::class : fn ($app): RendererContract => $app->make(self::indexingDriver('renderer', [
                'cloudflare' => RealRenderer::class,
                'playwright' => PlaywrightRenderer::class,
            ])),
        );
        $this->app->singleton(
            EmbeddingsContract::class,
            app()->environment('testing') ? FakeEmbeddings::class : fn ($app): EmbeddingsContract => $app->make(self::indexingDriver('embeddings', [
                'cloudflare' => RealEmbeddings::class,
                'openai' => OpenAiCompatibleEmbeddings::class,
                'disabled' => DisabledEmbeddings::class,
            ])),
        );
        $this->app->singleton(
            VectorIndexContract::class,
            app()->environment('testing') ? FakeVectorIndex::class : PgVectorIndex::class,
        );
        $this->app->singleton(
            RerankerContract::class,
            app()->environment('testing') ? FakeReranker::class : fn ($app): RerankerContract => $app->make(self::indexingDriver('reranker', [
                'cloudflare' => RealReranker::class,
                'tei' => OpenAiCompatibleReranker::class,
                'cohere' => OpenAiCompatibleReranker::class,
                'disabled' => DisabledReranker::class,
            ])),
        );
        $this->app->singleton(
            UsageContract::class,
            app()->environment('testing') ? FakeUsage::class : RealUsage::class,
        );
        $this->app->singleton(
            BillingContract::class,
            app()->environment('testing') ? FakeBilling::class : RealBilling::class,
        );
        $this->app->singleton(
            ArtifactSharingContract::class,
            app()->environment('testing') ? FakeArtifactSharing::class : RealArtifactSharing::class,
        );
        $this->app->singleton(
            SlackPostContract::class,
            app()->environment('testing') ? FakeSlackPost::class : RealSlackPost::class,
        );
        // Tests always get the in-memory sink so CI never talks to PostHog.
        // Outside testing, PostHogAnalytics no-ops when disabled or keyless.
        $this->app->singleton(
            AnalyticsContract::class,
            app()->environment('testing') ? FakeAnalytics::class : PostHogAnalytics::class,
        );
    }

    /**
     * The adapter an operator chose in config/indexing.php. A misspelled name
     * stops here instead of sending artifact text to another service.
     *
     * @param  array<string, class-string>  $drivers
     * @return class-string
     */
    public static function indexingDriver(string $service, array $drivers): string
    {
        $driver = config("indexing.{$service}.driver");

        return $drivers[$driver] ?? throw new InvalidArgumentException(sprintf(
            'Unknown indexing %s driver [%s]. Use one of: %s.',
            $service,
            is_scalar($driver) ? (string) $driver : gettype($driver),
            implode(', ', array_keys($drivers)),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Flush batched PostHog events after the response is sent so capture
        // never sits on the request critical path.
        $this->app->terminating(function (): void {
            if ($this->app->bound(AnalyticsContract::class)) {
                $this->app->make(AnalyticsContract::class)->flush();
            }
        });

        // The one staff ability (spec 17). Deliberately not a `Gate::before`
        // hook: that would grant every ability, including the tenant policies,
        // to staff who are not members of the tenant.
        //
        // It is satisfied by `StaffAccess` and nothing else: the grant alone is
        // not enough outside a development host, the session proof is needed too.
        Gate::define('operate', fn (User $user): bool => StaffAccess::allows($user));

        // No sign-in inherits a staff session. The AuthKit callback writes the
        // flag after `login()`, so this runs first and cannot clear its own.
        Event::listen(Login::class, function (): void {
            if (app()->bound('session.store')) {
                app('session.store')->forget(StaffAccess::SESSION_KEY);
            }
        });

        // A browser that hits a refused or missing page lands on one branded,
        // plain-language screen instead of Laravel's bare "404 | Not Found".
        // JSON clients keep the machine-readable body they parse, and local
        // debug keeps Laravel's stack trace.
        Inertia::handleExceptionsUsing(function (ExceptionResponse $response): ?ExceptionResponse {
            $request = $response->request;

            // A dead invitation code is a page, not a generic 404. Rendering it
            // here (rather than from Route::missing, which runs inside
            // SubstituteBindings and so before the appended web middleware) is
            // what gives it the shared props the layout and page expect. It has
            // to precede the debug check below so the page renders in local
            // development too.
            if ($response->statusCode() === 404
                && $request->route()?->getName() === 'invitations.show'
                && ! $request->expectsJson()) {
                try {
                    return $response
                        ->render('invitations/show', [
                            'state' => 'invalid',
                            'invitation' => null,
                            'signedInAs' => $request->user()?->email,
                        ])
                        ->withSharedData();
                } catch (\Throwable $e) {
                    report($e);

                    return null;
                }
            }

            if (! in_array($response->statusCode(), [403, 404, 419, 429, 500, 503], true)) {
                return null;
            }

            if (config('app.debug')) {
                return null;
            }

            // Never replace a JSON error body. The path list mirrors the
            // shouldRenderJsonWhen patterns in bootstrap/app.php; checking the
            // rendered response too means a divergence there cannot break a
            // client contract.
            if ($request->expectsJson()
                || $request->is('api/*', 'oauth/register', 'oauth/token', 'oauth/revoke', 'mcp')
                || $response->response instanceof JsonResponse) {
                return null;
            }

            $props = ['status' => $response->statusCode()];

            if ($response->statusCode() === 429) {
                $retryAfter = $response->response->headers->get('Retry-After');

                // A non-positive hint is no hint: "Wait 0 seconds" is worse
                // than saying nothing.
                if (is_numeric($retryAfter) && (int) $retryAfter > 0) {
                    $props['retryAfter'] = (int) $retryAfter;
                }
            }

            try {
                return $response->render('error', $props)->withSharedData();
            } catch (\Throwable $e) {
                // A throwing share closure must not turn a handled error into a
                // bare framework error page.
                report($e);

                return null;
            }
        });

        Mail::extend('cloudflare', fn (): CloudflareEmailTransport => new CloudflareEmailTransport(
            (string) config('services.cloudflare_email.account_id'),
            (string) config('services.cloudflare_email.api_token'),
        ));

        Event::listen(Registered::class, CreatePersonalTeam::class);

        $this->app->make(WorkerEventHandlers::class)->register(
            'artifact.created',
            fn (array $event) => $this->app->make(ArtifactCreatedHandler::class)->handle($event),
        );
        $this->app->make(WorkerEventHandlers::class)->register(
            'artifact.version_created',
            fn (array $event) => $this->app->make(ArtifactVersionCreatedHandler::class)->handle($event),
        );
        $this->app->make(WorkerEventHandlers::class)->register(
            'artifact.deleted',
            fn (array $event) => $this->app->make(ArtifactDeletedHandler::class)->handle($event),
        );
        $this->app->make(WorkerEventHandlers::class)->register(
            'artifact.sharing_changed',
            fn (array $event) => $this->app->make(ArtifactSharingChangedHandler::class)->handle($event),
        );
        $this->app->make(WorkerEventHandlers::class)->register(
            'artifact.viewed',
            fn (array $event) => $this->app->make(ArtifactViewedHandler::class)->handle($event),
        );
        $this->app->make(WorkerEventHandlers::class)->register(
            'artifact_db.read',
            fn (array $event) => $this->app->make(ArtifactDbAuditHandler::class)->handle($event),
        );
        $this->app->make(WorkerEventHandlers::class)->register(
            'artifact_db.write',
            fn (array $event) => $this->app->make(ArtifactDbAuditHandler::class)->handle($event),
        );
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Trusted proxies are scoped to Cloudflare (RUB-372), so a request
        // arriving on the direct Railway path is not trusted to tell us its
        // scheme. Pin it to the configured application URL rather than inferring
        // it per request, so redirect URIs and signed links stay https wherever
        // the request came from.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Scoped to the platform's real ingress (RUB-372): Cloudflare fronts the
        // public domain and publishes its ranges, so Cloudflare is trusted while
        // the Railway edge -- neither enumerable nor a trustworthy source for a
        // header a caller can write -- is not.
        TrustProxies::at(array_values((array) config('trusted_ingress.edge_ranges', [])));

        // Sign-in and invitation endpoints: per IP, generous for people, tight for scripts.
        RateLimiter::for('invitations', fn (Request $request) => [
            Limit::perHour((int) config('auth.invitations_per_hour', 30))->by('user:'.$request->user()?->id),
            Limit::perHour((int) config('auth.invitations_per_hour', 30))->by('team:'.$request->route('team')),
        ]);
        RateLimiter::for('team-creation', fn (Request $request) => Limit::perHour(10)->by('user:'.$request->user()?->id));
        // RUB-372: a truthful client address is not available in this topology.
        // The transport peer is the platform's edge, and every header that could
        // carry the client is written by the caller, so any limit keyed on a
        // client address is either forgeable or coarser than it looks. The limit
        // is therefore expressed on an address the caller cannot set, and a
        // second key is added wherever the request itself names the account
        // being attacked. Per-client granularity is given up deliberately: the
        // cost is that callers arriving through one edge address share this
        // bucket, and the per-account key is what keeps that from being the only
        // control.
        RateLimiter::for('auth', function (Request $request): array {
            $perMinute = (int) config('auth.throttle_per_minute', 20);
            $limits = [Limit::perMinute($perMinute)->by(ClientIp::for($request))];

            $team = $request->route('team');
            $teamKey = is_object($team) ? ($team->slug ?? null) : $team;

            if (is_string($teamKey) && $teamKey !== '') {
                $limits[] = Limit::perMinute($perMinute)->by('auth-team:'.$teamKey);
            }

            return $limits;
        });
        // The account under attack, whatever address the guesses come from. The
        // `auth` limit on the same route covers the address.
        RateLimiter::for('password-login', fn (Request $request): Limit => Limit::perMinute(5)
            ->by('password-login:'.hash('sha256', Str::lower(trim($request->string('email')->value())))));
        // Registration is open to anyone, so this only guards the endpoint
        // against bursts. The budget for creating new clients is spent in the
        // controller, where a repeat of an existing registration costs nothing.
        // Neither key uses the client name: every copy of a client such as
        // Claude Code sends the same name, so a name-keyed bucket let one
        // caller lock out every user of that client.
        RateLimiter::for('oauth-registration', function (Request $request): Limit {
            $perMinute = (int) config('auth.oauth_registration_per_minute', 120);

            return Limit::perMinute($perMinute)->by('oauth-registration-burst:'.ClientIp::for($request));
        });
        RateLimiter::for('artifact-comment-store', fn (Request $request): Limit => Limit::perMinute(30)->by('comment-store:'.($request->user()->id ?? ClientIp::for($request))));
        RateLimiter::for('artifact-comment-resolve', fn (Request $request): Limit => Limit::perMinute(60)->by('comment-resolve:'.($request->user()->id ?? ClientIp::for($request))));
        // The operator console (spec 17): per signed-in staff user, else per
        // client address.
        RateLimiter::for('ops', fn (Request $request): Limit => Limit::perMinute(120)->by('ops:'.($request->user()->id ?? ClientIp::for($request))));
        RateLimiter::for('mcp', function (Request $request): array {
            $limit = (int) config('auth.mcp_throttle_per_minute', 120);
            $claims = $request->attributes->get('org_jwt_claims');
            $team = $request->attributes->get('org_jwt_team');

            $perConnection = Limit::perMinute($limit)->by('mcp:'.($claims['jti'] ?? ClientIp::for($request)));

            // A self-hosted deployment is one organization, so a limit on the
            // organization would let one busy AI tool stop everyone else's.
            return SelfHosted::isSelfHosted()
                ? [$perConnection]
                : [Limit::perMinute($limit)->by('mcp-org:'.($team->slug ?? ClientIp::for($request))), $perConnection];
        });

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
