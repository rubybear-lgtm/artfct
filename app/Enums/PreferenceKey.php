<?php

namespace App\Enums;

/**
 * The only preferences the server stores. Each key declares who may set it and
 * the exact values it accepts. Values are served to agents as data to act on,
 * so they are a closed set and never free text: a preference can never carry
 * an instruction written by a person or an agent.
 *
 * A preference changes how an agent behaves, never what it is allowed to do.
 * Permissions and team policy (for example `public_sharing_allowed`) are
 * enforced separately and are not overridden by any value here.
 */
enum PreferenceKey: string
{
    /** Whether an agent saves documents and reports it makes to Artfct. */
    case SaveToArtfct = 'save_to_artfct';

    /**
     * Scopes the key may be set at. A key that lists only `user` is personal
     * and cannot be given a team default.
     *
     * @return list<PreferenceScope>
     */
    public function scopes(): array
    {
        return match ($this) {
            self::SaveToArtfct => [PreferenceScope::User, PreferenceScope::Team],
        };
    }

    /**
     * The values a person can choose from today.
     *
     * @return list<string>
     */
    public function values(): array
    {
        return match ($this) {
            self::SaveToArtfct => ['ask', 'never'],
        };
    }

    /**
     * Values from earlier versions, with what each one means now. They are
     * still accepted, so an older plugin or a stored row never fails.
     *
     * @return array<string, string>
     */
    public function retiredValues(): array
    {
        return match ($this) {
            // Published work nobody asked to publish, and a team default could
            // decide that for a member who never chose it.
            self::SaveToArtfct => ['always' => 'ask'],
        };
    }

    /** The value that applies for one a client sent or the database holds. */
    public function canonical(string $value): string
    {
        return $this->retiredValues()[$value] ?? $value;
    }

    /** What applies when neither the person nor their team has chosen. */
    public function default(): string
    {
        return match ($this) {
            self::SaveToArtfct => 'ask',
        };
    }

    public function allows(PreferenceScope $scope): bool
    {
        return in_array($scope, $this->scopes(), true);
    }

    public function accepts(string $value): bool
    {
        return in_array($this->canonical($value), $this->values(), true);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_map(static fn (self $key): string => $key->value, self::cases());
    }

    /** Why a retired value now reads differently, or null when it is still current. */
    public function retiredNotice(string $value): ?string
    {
        $canonical = $this->canonical($value);

        return $canonical === $value ? null : "The saved choice `{$value}` is no longer available and now works as `{$canonical}`.";
    }
}
