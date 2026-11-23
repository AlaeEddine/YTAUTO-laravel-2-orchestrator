<?php

namespace App\Integration\Exceptions;

use RuntimeException;

/**
 * Raised when the narration integration is not usable in its current
 * configuration (missing base URL, auth, ...). The pipeline surfaces
 * this explicitly - it NEVER fakes a successful narration.
 */
class NarrationIntegrationException extends RuntimeException
{
    public static function notConfigured(string $what): self
    {
        return new self('Narration integration not configured: '.$what.'. Set the values in .env / config/narration.php and verify with `php artisan pipeline:inspect-narration`.');
    }

    public static function invalidResponse(string $what, array $context = []): self
    {
        $detail = $context !== [] ? ' '.json_encode($context) : '';

        return new self('Narration module returned an unusable response: '.$what.'.'.$detail);
    }

    public static function callFailed(string $what, ?string $detail = null): self
    {
        return new self('Narration module call failed: '.$what.($detail !== null ? ' - '.$detail : ''));
    }
}
