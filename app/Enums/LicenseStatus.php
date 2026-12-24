<?php

namespace App\Enums;

enum LicenseStatus: string
{
    case Unconfigured = 'unconfigured';
    case Valid = 'valid';
    case GracePeriod = 'grace_period';
    case Expired = 'expired';
    case Invalid = 'invalid';

    public function allowsEnterpriseFeatures(): bool
    {
        return match ($this) {
            self::Valid, self::GracePeriod => true,
            self::Unconfigured, self::Expired, self::Invalid => false,
        };
    }

    public function allowsPublish(): bool
    {
        return match ($this) {
            self::Unconfigured, self::Valid, self::GracePeriod => true,
            self::Expired, self::Invalid => false,
        };
    }

    public function showsBanner(): bool
    {
        return match ($this) {
            self::GracePeriod, self::Expired, self::Invalid => true,
            self::Unconfigured, self::Valid => false,
        };
    }
}
