<?php

declare(strict_types=1);

namespace App\Products\Import;

use Psr\Clock\ClockInterface;

/**
 * Watches a batched import against its deadline (by default 24 h from the
 * start, so every product gets updated at least once a day).
 *
 * After each batch it projects the remaining time from the current rate and
 * compares it with the time left:
 *
 *   time left ≥ 1.2 × projected           OnTrack
 *   time left ≥ 1.0 × projected           AtRisk      warning:   may be late, reserve < 20 %
 *   time left ≥ fallback estimate         WillMiss    critical:  full import will not finish,
 *                                                                 prices & stock still fit
 *   time left < fallback estimate         Infeasible  emergency: not even prices & stock fit
 *
 * The switch to price & stock happens automatically at the point of no
 * return: time left ≤ 1.5 × fallback estimate. Between the critical alert and
 * this point, people can still react (raise capacity, decide manually) and
 * the full import keeps running in case the rate recovers.
 */
final class ImportDeadlineMonitor
{
    /** Required reserve over the projection; absorbs normal rate fluctuation (supplier peak hours, DB load). */
    public const WARNING_RESERVE = 1.2;

    /** Safety factor for the fallback estimate, its cost ratio is only an estimate. */
    public const FALLBACK_SAFETY = 1.5;

    /** No forecast before this many batches and this share of products (too noisy). */
    public const MIN_SAMPLE_BATCHES = 3;
    public const MIN_SAMPLE_SHARE = 0.01;

    /** The recent rate is measured over this many last batches. */
    public const RATE_WINDOW_BATCHES = 10;

    /** Health improves only after this many consecutive better evaluations (no alert flapping). */
    public const RECOVERY_EVALUATIONS = 3;

    private readonly float $startedAt;

    private readonly float $deadline;

    private ImportMode $mode = ImportMode::Full;

    private int $processed = 0;

    private int $mustUpdateSeen = 0;

    private float $modeStartedAt;

    private int $processedAtModeStart = 0;

    private int $batchesInMode = 0;

    /** @var list<array{float, int}> [timestamp, processed] of the last batches */
    private array $samples = [];

    private ImportHealth $health = ImportHealth::Warmup;

    private int $betterStreak = 0;

    /**
     * @param positive-int $windowSeconds time from the start by which all products must be updated
     * @param float $priceAndStockCostRatio estimated cost of a price & stock update relative to a full import of one product
     */
    public function __construct(
        private readonly int $total,
        \DateTimeImmutable $startedAt,
        int $windowSeconds,
        private readonly float $priceAndStockCostRatio,
        private readonly ClockInterface $clock,
    ) {
        $this->startedAt = self::timestamp($startedAt);
        $this->deadline = $this->startedAt + $windowSeconds;
        $this->modeStartedAt = $this->startedAt;
        $this->samples[] = [$this->startedAt, 0];
    }

    public function mode(): ImportMode
    {
        return $this->mode;
    }

    /**
     * @param int $count products processed in the batch
     * @param int $mustUpdateCount of which products that must be fully updated every day
     */
    public function recordBatch(int $count, int $mustUpdateCount): ImportForecast
    {
        $now = self::timestamp($this->clock->now());

        $this->processed += $count;
        $this->mustUpdateSeen += $mustUpdateCount;
        $this->batchesInMode++;
        $this->samples[] = [$now, $this->processed];
        $this->samples = array_slice($this->samples, -(self::RATE_WINDOW_BATCHES + 1));

        $forecast = $this->forecast($now);
        $this->health = $this->stabilize($forecast->health);

        return $forecast;
    }

    public function switchToFallback(): void
    {
        $now = self::timestamp($this->clock->now());

        $this->mode = ImportMode::PriceAndStock;
        $this->modeStartedAt = $now;
        $this->processedAtModeStart = $this->processed;
        $this->batchesInMode = 0;
        $this->samples = [[$now, $this->processed]];
    }

    /**
     * The health to report: escalates immediately, improves only after
     * RECOVERY_EVALUATIONS consecutive better evaluations.
     */
    public function health(): ImportHealth
    {
        return $this->health;
    }

    private function forecast(float $now): ImportForecast
    {
        $remaining = max(0, $this->total - $this->processed);
        $elapsed = $now - $this->startedAt;
        $timeLeft = $this->deadline - $now;
        $rate = $this->rate($now);

        $projected = null;
        $fallback = null;
        $health = ImportHealth::Warmup;
        $shouldSwitch = false;

        if ($remaining === 0) {
            $health = $timeLeft >= 0.0 ? ImportHealth::OnTrack : ImportHealth::Infeasible;
        } elseif ($timeLeft <= 0.0) {
            $health = ImportHealth::Infeasible;
            $shouldSwitch = $this->mode === ImportMode::Full;
        } elseif ($rate !== null && $this->hasEnoughSamples()) {
            $projected = $remaining / $rate;

            if ($this->mode === ImportMode::Full) {
                $mustUpdateShare = $this->processed > 0 ? $this->mustUpdateSeen / $this->processed : 1.0;
                $fallback = $projected
                    * ($mustUpdateShare + (1 - $mustUpdateShare) * $this->priceAndStockCostRatio);

                $health = match (true) {
                    $timeLeft >= $projected * self::WARNING_RESERVE => ImportHealth::OnTrack,
                    $timeLeft >= $projected => ImportHealth::AtRisk,
                    $timeLeft >= $fallback => ImportHealth::WillMiss,
                    default => ImportHealth::Infeasible,
                };
                $shouldSwitch = $health->value >= ImportHealth::WillMiss->value
                    && $timeLeft <= $fallback * self::FALLBACK_SAFETY;
            } else {
                $health = match (true) {
                    $timeLeft >= $projected * self::WARNING_RESERVE => ImportHealth::OnTrack,
                    $timeLeft >= $projected => ImportHealth::AtRisk,
                    default => ImportHealth::Infeasible,
                };
            }
        }

        return new ImportForecast(
            mode: $this->mode,
            health: $health,
            total: $this->total,
            processed: $this->processed,
            elapsedSeconds: $elapsed,
            timeLeftSeconds: $timeLeft,
            productsPerSecond: $rate,
            projectedRemainingSeconds: $projected,
            fallbackRemainingSeconds: $fallback,
            shouldSwitchToFallback: $shouldSwitch,
        );
    }

    /**
     * Pessimistic rate: the lower of the average since the mode started and
     * the rate over the last batches, so a slowdown shows up immediately.
     */
    private function rate(float $now): ?float
    {
        $rates = [];

        $sinceModeStart = $now - $this->modeStartedAt;
        if ($sinceModeStart > 0.0) {
            $rates[] = ($this->processed - $this->processedAtModeStart) / $sinceModeStart;
        }

        [$firstTime, $firstProcessed] = $this->samples[0];
        if ($now - $firstTime > 0.0) {
            $rates[] = ($this->processed - $firstProcessed) / ($now - $firstTime);
        }

        $rates = array_filter($rates, static fn (float $r): bool => $r > 0.0);

        return $rates === [] ? null : min($rates);
    }

    private function hasEnoughSamples(): bool
    {
        return $this->batchesInMode >= self::MIN_SAMPLE_BATCHES
            && $this->processed >= $this->total * self::MIN_SAMPLE_SHARE;
    }

    private function stabilize(ImportHealth $current): ImportHealth
    {
        if ($current === ImportHealth::Warmup && $this->health !== ImportHealth::Warmup) {
            // Warmup after a mode switch: keep the last known health.
            return $this->health;
        }

        if ($current->isWorseThan($this->health) || $this->health === ImportHealth::Warmup) {
            $this->betterStreak = 0;

            return $current;
        }

        if ($current === $this->health) {
            $this->betterStreak = 0;

            return $current;
        }

        return ++$this->betterStreak >= self::RECOVERY_EVALUATIONS ? $current : $this->health;
    }

    private static function timestamp(\DateTimeImmutable $time): float
    {
        return (float) $time->format('U.u');
    }
}
