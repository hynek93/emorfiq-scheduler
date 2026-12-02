<?php

declare(strict_types=1);

namespace App\Products\Import;

use Psr\Log\LogLevel;

/**
 * How the running import stands against its deadline. Ordered by severity.
 */
enum ImportHealth: int
{
    /** Not enough data for a reliable forecast yet. */
    case Warmup = 0;

    /** Projected to finish with a sufficient reserve. */
    case OnTrack = 1;

    /** Projected to finish, but with less than the required reserve: may be late. */
    case AtRisk = 2;

    /** Will not finish in the current mode; the fallback (prices & stock) still fits. */
    case WillMiss = 3;

    /** Even the fallback will not finish before the deadline (or it has passed). */
    case Infeasible = 4;

    public function logLevel(): string
    {
        return match ($this) {
            self::Warmup, self::OnTrack => LogLevel::INFO,
            self::AtRisk => LogLevel::WARNING,
            self::WillMiss => LogLevel::CRITICAL,
            self::Infeasible => LogLevel::EMERGENCY,
        };
    }

    public function isWorseThan(self $other): bool
    {
        return $this->value > $other->value;
    }
}
