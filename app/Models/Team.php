<?php

namespace App\Models;

use App\Concerns\GeneratesUniqueTeamSlugs;
use App\Enums\AuthMode;
use App\Enums\PaymentStatus;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Support\SelfHosted;
use Carbon\CarbonInterface;
use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property bool $is_personal
 * @property string|null $heard_about
 * @property string|null $heard_about_other
 * @property array<string, string>|null $acquisition
 * @property AuthMode $auth_mode
 * @property CarbonInterface|null $provisioned_at
 * @property string|null $provisioning_failed_step
 * @property string|null $release_version
 * @property int $schema_version
 * @property string|null $region
 * @property int|null $owner_user_id
 * @property bool $public_sharing_allowed
 * @property bool $external_origins_allowed
 * @property string|null $billing_email
 * @property int|null $retention_days
 * @property Plan $plan
 * @property PaymentStatus $payment_status
 * @property string|null $stripe_subscription_id
 * @property int|null $seats_billed
 * @property bool $cancel_at_period_end
 * @property Carbon|null $current_period_end
 * @property Carbon|null $stripe_event_at
 * @property Carbon|null $trial_started_at
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $trial_reminder_sent_at
 * @property string|null $custom_hostname
 * @property string|null $slack_workspace_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, TeamInvitation> $invitations
 * @property-read Collection<int, Membership> $memberships
 * @property-read Collection<int, User> $members
 * @property-read Collection<int, TeamDomain> $domains
 */
#[Fillable(['name', 'slug', 'is_personal', 'auth_mode', 'retention_days', 'custom_hostname', 'public_sharing_allowed', 'external_origins_allowed'])]
class Team extends Model
{
    /** @use HasFactory<TeamFactory> */
    use GeneratesUniqueTeamSlugs, HasFactory, SoftDeletes;

    /**
     * @return HasMany<OrgToken, $this>
     */
    public function orgTokens(): HasMany
    {
        return $this->hasMany(OrgToken::class);
    }

    /**
     * @return HasMany<McpConnection, $this>
     */
    public function mcpConnections(): HasMany
    {
        return $this->hasMany(McpConnection::class);
    }

    /**
     * The user who owns the team: the only one who may delete it or hand it
     * over (an admin, set at creation and by ownership transfer).
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Team $team) {
            if (empty($team->slug)) {
                $team->slug = static::generateUniqueTeamSlug($team->name);
            }
        });

        static::updating(function (Team $team) {
            // The slug is the tenant key: the Worker stores every artifact under
            // it and org tokens carry it as `org_id`. Letting a rename change it
            // would free the old slug while the old artifacts and tokens still
            // point at it, so another team could claim the slug and inherit
            // both. A rename therefore changes the display name only, and no
            // call path (`forceFill` and direct assignment included) may change
            // an already-set slug.
            if ($team->isDirty('slug') && ! empty($team->getOriginal('slug'))) {
                throw new \RuntimeException(
                    "Cannot change team [{$team->getOriginal('slug')}]'s slug to [{$team->slug}] — the slug is the tenant key and is immutable after creation."
                );
            }

            // Spec 11: "`region` is set at provisioning and is immutable
            // afterwards — moving a tenant between regions is a migration,
            // not a setting." Setting it for the first time (null -> value,
            // what spec-9 provisioning does) is allowed; changing an
            // already-set region is not, regardless of call path
            // (mass-assignment is excluded from `#[Fillable]` entirely, but
            // `forceFill` and direct property assignment both still reach
            // this guard).
            if ($team->isDirty('region') && $team->getOriginal('region') !== null) {
                throw new \RuntimeException(
                    "Cannot change team [{$team->slug}]'s region from [{$team->getOriginal('region')}] to [{$team->region}] — region is immutable after provisioning."
                );
            }
        });
    }

    /**
     * Get the first admin of this team (the creator, in the common case).
     */
    public function firstAdmin(): ?User
    {
        return $this->members()
            ->wherePivot('role', TeamRole::Admin->value)
            ->oldest('team_members.created_at')
            ->first();
    }

    /**
     * Get all members of this team.
     *
     * @return BelongsToMany<User, $this, Membership, 'pivot'>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_members', 'team_id', 'user_id')
            ->using(Membership::class)
            ->withPivot(['role'])
            ->withTimestamps();
    }

    /**
     * Get all memberships for this team.
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Get all invitations for this team.
     *
     * @return HasMany<TeamInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(TeamInvitation::class);
    }

    /**
     * Get all domains claimed for this team.
     *
     * @return HasMany<TeamDomain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(TeamDomain::class);
    }

    /**
     * Determine whether the team has at least one verified domain.
     */
    public function hasVerifiedDomain(): bool
    {
        return $this->domains()->whereNotNull('verified_at')->exists();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_personal' => 'boolean',
            'heard_about' => 'string',
            'heard_about_other' => 'string',
            'acquisition' => 'array',
            'auth_mode' => AuthMode::class,
            'provisioned_at' => 'datetime',
            'plan' => Plan::class,
            'payment_status' => PaymentStatus::class,
            'cancel_at_period_end' => 'boolean',
            'current_period_end' => 'datetime',
            'stripe_event_at' => 'datetime',
            'trial_started_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'trial_reminder_sent_at' => 'datetime',
            'public_sharing_allowed' => 'boolean',
            'external_origins_allowed' => 'boolean',
        ];
    }

    public function allowsPublicSharing(): bool
    {
        return ! SelfHosted::isRegulatedMode() && (bool) ($this->public_sharing_allowed ?? true);
    }

    public function allowsExternalOrigins(): bool
    {
        return ! SelfHosted::isRegulatedMode() && (bool) ($this->external_origins_allowed ?? true);
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
