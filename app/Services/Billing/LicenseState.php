<?php

namespace App\Services\Billing;

use App\Enums\LicenseStatus;
use Carbon\CarbonImmutable;

final readonly class LicenseState
{
    /**
     * @param  list<string>  $features
     */
    public function __construct(
        public LicenseStatus $status,
        public array $features = [],
        public ?int $maxBuilders = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?int $daysRemaining = null,
        public ?string $org = null,
        public ?string $reason = null,
    ) {}

    public function hasFeature(string $feature): bool
    {
        if (! $this->status->allowsEnterpriseFeatures()) {
            return false;
        }

        return in_array($feature, $this->features, true) || in_array('*', $this->features, true);
    }

    public function allowsPublish(): bool
    {
        return $this->status->allowsPublish();
    }

    /**
     * @return array{status: string, daysRemaining: int|null, expiresAt: string|null, showBanner: bool, reason: string|null}
     */
    public function toInertiaArray(): array
    {
        return [
            'status' => $this->status->value,
            'daysRemaining' => $this->daysRemaining,
            'expiresAt' => $this->expiresAt?->toIso8601String(),
            'showBanner' => $this->status->showsBanner(),
            'reason' => $this->reason,
        ];
    }
}
