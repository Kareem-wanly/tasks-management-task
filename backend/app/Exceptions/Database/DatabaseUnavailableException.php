<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Exceptions\BusinessException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The database could not be reached (stopped, restarting, connection lost).
 * Says so in plain words instead of the driver's text, which may quote SQL
 * and data (SEC-5). The original exception is still logged in full.
 */
final class DatabaseUnavailableException extends BusinessException
{
    /** Seconds the caller is asked to wait before trying again. */
    public const RETRY_AFTER_SECONDS = 60;

    /** An API request that hit the outage. */
    public static function duringRequest(): self
    {
        return new self('The service is temporarily unavailable. Try again in a minute.');
    }

    /** Background sync work that hit the outage (shown on the sync status page). */
    public static function duringSync(): self
    {
        return new self('The database was unavailable. Sync will continue on its next run.');
    }

    public function status(): int
    {
        return Response::HTTP_SERVICE_UNAVAILABLE;
    }

    public function headers(): array
    {
        return ['Retry-After' => (string) self::RETRY_AFTER_SECONDS];
    }
}
