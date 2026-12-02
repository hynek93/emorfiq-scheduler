<?php

declare(strict_types=1);

namespace App\Products\Import;

final readonly class ImportForecast
{
    public function __construct(
        public ImportMode $mode,
        public ImportHealth $health,
        public int $total,
        public int $processed,
        public float $elapsedSeconds,
        public float $timeLeftSeconds,
        public ?float $productsPerSecond,
        /** Remaining time in the current mode at the current rate. */
        public ?float $projectedRemainingSeconds,
        /** Estimated remaining time if switched to price & stock now (null in that mode already). */
        public ?float $fallbackRemainingSeconds,
        /** The point of no return has been reached: switch to price & stock now. */
        public bool $shouldSwitchToFallback,
    ) {
    }

    public function remaining(): int
    {
        return $this->total - $this->processed;
    }

    /**
     * Time left / projected remaining time; < 1 means the import will not finish.
     */
    public function reserveRatio(): ?float
    {
        if ($this->projectedRemainingSeconds === null || $this->projectedRemainingSeconds <= 0.0) {
            return null;
        }

        return $this->timeLeftSeconds / $this->projectedRemainingSeconds;
    }

    /**
     * @return array<string, scalar|null>
     */
    public function toLogContext(): array
    {
        $round = static fn (?float $v): ?float => $v === null ? null : round($v, 2);

        return [
            'mode' => $this->mode->value,
            'health' => $this->health->name,
            'processed' => $this->processed,
            'total' => $this->total,
            'progressPercent' => $this->total > 0 ? round(100 * $this->processed / $this->total, 1) : 100.0,
            'elapsedSeconds' => $round($this->elapsedSeconds),
            'timeLeftSeconds' => $round($this->timeLeftSeconds),
            'productsPerSecond' => $round($this->productsPerSecond),
            'projectedRemainingSeconds' => $round($this->projectedRemainingSeconds),
            'fallbackRemainingSeconds' => $round($this->fallbackRemainingSeconds),
            'reserveRatio' => $round($this->reserveRatio()),
        ];
    }
}
