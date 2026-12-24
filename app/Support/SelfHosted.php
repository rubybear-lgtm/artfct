<?php

namespace App\Support;

/**
 * Central policy accessor for Self-Hosted and Regulated (HIPAA) mode flags.
 */
final class SelfHosted
{
    public const REGULATED_SESSION_IDLE_MINUTES = 15;

    public const REGULATED_MCP_SESSION_TTL_MINUTES = 480;

    public const REGULATED_MCP_ACCESS_TOKEN_TTL_SECONDS = 900;

    public const REGULATED_MCP_REFRESH_TOKEN_TTL_DAYS = 1;

    public const REGULATED_ARTIFACT_TOKEN_TTL_MINUTES = 15;

    public static function isSelfHosted(): bool
    {
        return (bool) config('artfct.self_hosted', false);
    }

    public static function isRegulatedMode(): bool
    {
        return (bool) config('artfct.regulated_mode', false);
    }

    public static function telemetryDisabled(): bool
    {
        return self::isSelfHosted() || self::isRegulatedMode();
    }

    public static function auditStdoutEnabled(): bool
    {
        return (bool) config('artfct.audit_stdout', false) || self::isRegulatedMode();
    }

    public static function sessionIdleTimeoutMinutes(): ?int
    {
        $configured = config('artfct.session_idle_timeout_minutes');

        if ($configured !== null) {
            $minutes = max(1, (int) $configured);

            return self::isRegulatedMode()
                ? min($minutes, self::REGULATED_SESSION_IDLE_MINUTES)
                : $minutes;
        }

        if (self::isRegulatedMode()) {
            return self::REGULATED_SESSION_IDLE_MINUTES;
        }

        return null;
    }

    public static function mcpSessionTtlMinutes(): int
    {
        $configured = max(1, (int) config('auth.mcp_session_ttl_minutes', 20160));

        if (self::isRegulatedMode()) {
            return min($configured, self::REGULATED_MCP_SESSION_TTL_MINUTES);
        }

        return $configured;
    }

    public static function mcpAccessTokenTtlSeconds(): int
    {
        $configured = max(60, (int) config('auth.mcp_access_token_ttl_seconds', 3600));

        if (self::isRegulatedMode()) {
            return min($configured, self::REGULATED_MCP_ACCESS_TOKEN_TTL_SECONDS);
        }

        return $configured;
    }

    public static function mcpRefreshTokenTtlDays(): int
    {
        $configured = max(1, (int) config('auth.mcp_refresh_token_ttl_days', 30));

        if (self::isRegulatedMode()) {
            return min($configured, self::REGULATED_MCP_REFRESH_TOKEN_TTL_DAYS);
        }

        return $configured;
    }

    public static function artifactTokenTtlMinutes(): int
    {
        $configured = max(1, (int) config('services.artifact_access.token_ttl_minutes', 60));

        if (self::isRegulatedMode()) {
            return min($configured, self::REGULATED_ARTIFACT_TOKEN_TTL_MINUTES);
        }

        return $configured;
    }
}
