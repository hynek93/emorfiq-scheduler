<?php

declare(strict_types=1);

namespace App\Products\Tasks;

use App\Products\Import\ImportDeadlineMonitor;
use App\Products\Import\ImportForecast;
use App\Products\Import\ImportHealth;
use App\Products\Import\ImportMode;
use App\Scheduling\TaskContext;
use App\Scheduling\TaskHandler;
use App\Scheduling\TaskInterruptedException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Sample import that processes products in batches and after each batch:
 *  - reports progress via TaskContext::heartbeat() (moves the watchdog deadline),
 *  - checks the forecast against the deadline (ImportDeadlineMonitor) and sends
 *    a warning / critical / emergency notification when it worsens,
 *  - at the point of no return switches to the price & stock mode: products
 *    that must be updated every day are still imported completely, all others
 *    get only their price and stock updated.
 *
 * The supplier feed is simulated (see fetchProducts()); optional task parameters:
 *  - batchSize                     products per batch / heartbeat (default 100)
 *  - deadlineWindowSeconds         all products must be updated within this time from the start (default 86400)
 *  - priceAndStockCostRatio        estimated cost of a price & stock update vs. a full import (default 0.2)
 *  - simulatedProductCount         number of products in the feed (default 1000)
 *  - simulatedLatencyMs            full import time per product (default 0)
 *  - simulatedPriceAndStockLatencyMs  price & stock update time per product (default latency / 5)
 *  - simulatedMustUpdateEvery      every N-th product must be fully updated every day (default 10)
 */
final class ImportProductsHandler implements TaskHandler
{
    private const DEFAULT_BATCH_SIZE = 100;
    private const DEFAULT_DEADLINE_WINDOW_SECONDS = 86400;
    private const DEFAULT_PRICE_AND_STOCK_COST_RATIO = 0.2;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    public function handle(TaskContext $context): void
    {
        $supplier = (string) $context->parameters['supplier'];
        $batchSize = max(1, (int) ($context->parameters['batchSize'] ?? self::DEFAULT_BATCH_SIZE));

        $monitor = new ImportDeadlineMonitor(
            total: $this->countProducts($context),
            startedAt: $context->startedAt,
            windowSeconds: (int) ($context->parameters['deadlineWindowSeconds'] ?? self::DEFAULT_DEADLINE_WINDOW_SECONDS),
            priceAndStockCostRatio: (float) ($context->parameters['priceAndStockCostRatio'] ?? self::DEFAULT_PRICE_AND_STOCK_COST_RATIO),
            clock: $this->clock,
        );

        $imported = 0;
        $priceAndStockOnly = 0;
        $failed = 0;
        $reportedHealth = $monitor->health();
        $forecast = null;

        foreach ($this->inBatches($this->fetchProducts($context), $batchSize) as $batch) {
            $mustUpdateCount = 0;

            foreach ($batch as $product) {
                $mustUpdateCount += $product['mustUpdate'] ? 1 : 0;

                try {
                    if ($monitor->mode() === ImportMode::Full || $product['mustUpdate']) {
                        $this->importProduct($product, $context);
                        $imported++;
                    } else {
                        $this->updatePriceAndStock($product, $context);
                        $priceAndStockOnly++;
                    }
                } catch (TaskInterruptedException $e) {
                    // Never swallow the watchdog's interruption, it must stop the task.
                    throw $e;
                } catch (\Throwable $e) {
                    // One broken product must not stop the whole import.
                    $failed++;
                    $this->logger->warning('Product import failed', [
                        'supplier' => $supplier,
                        'sku' => $product['sku'],
                        'exception' => $e,
                    ]);
                }
            }

            // Progress reported: the deadline for interrupting the task moves lockTtlSeconds ahead.
            $context->heartbeat();

            $forecast = $monitor->recordBatch(count($batch), $mustUpdateCount);

            if ($monitor->health() !== $reportedHealth) {
                $this->notifyHealthChange($supplier, $reportedHealth, $monitor->health(), $forecast);
                $reportedHealth = $monitor->health();
            }

            if ($forecast->shouldSwitchToFallback) {
                $monitor->switchToFallback();
                $this->logger->alert('Product import switched to price & stock only', [
                    'supplier' => $supplier,
                    'reason' => 'Full import cannot finish before the deadline; must-update products are still imported completely',
                ] + $forecast->toLogContext());
            }
        }

        $finishedLate = $forecast !== null && $forecast->timeLeftSeconds < 0.0;

        $this->logger->log(
            match (true) {
                $finishedLate => LogLevel::ERROR,
                $monitor->mode() === ImportMode::PriceAndStock => LogLevel::WARNING,
                default => LogLevel::INFO,
            },
            match (true) {
                $finishedLate => 'Products imported after the deadline',
                $monitor->mode() === ImportMode::PriceAndStock => 'Products imported, partly price & stock only',
                default => 'Products imported',
            },
            [
                'supplier' => $supplier,
                'imported' => $imported,
                'priceAndStockOnly' => $priceAndStockOnly,
                'failed' => $failed,
            ] + ($forecast?->toLogContext() ?? []),
        );
    }

    private function notifyHealthChange(
        string $supplier,
        ImportHealth $from,
        ImportHealth $to,
        ImportForecast $forecast,
    ): void {
        $message = match ($to) {
            ImportHealth::Warmup => 'Product import forecast not available yet',
            ImportHealth::OnTrack => match (true) {
                $forecast->mode === ImportMode::PriceAndStock => 'Product import on track in price & stock mode',
                $from === ImportHealth::Warmup => 'Product import on track',
                default => 'Product import back on track',
            },
            ImportHealth::AtRisk => 'Product import may be late: reserve below 20 %',
            ImportHealth::WillMiss => $forecast->mode === ImportMode::Full
                ? 'Product import will not finish in time; price & stock fallback still possible'
                : 'Product import will not finish in time',
            ImportHealth::Infeasible => 'Product import cannot finish in time, not even prices & stock',
        };

        // Improvements are logged as info; real notifications (Slack, e-mail, pager)
        // are routed by level in the logging configuration: warning and above.
        $level = $to->isWorseThan($from) ? $to->logLevel() : LogLevel::INFO;

        $this->logger->log($level, $message, ['supplier' => $supplier, 'previousHealth' => $from->name] + $forecast->toLogContext());
    }

    /**
     * Simulated; a real implementation would ask the supplier (count endpoint,
     * feed header) or fall back to the count from the previous run.
     */
    private function countProducts(TaskContext $context): int
    {
        return (int) ($context->parameters['simulatedProductCount'] ?? 1000);
    }

    /**
     * Simulated supplier feed; a real implementation would stream the
     * supplier's API or file here (e.g. page by page).
     *
     * @return \Generator<int, array{sku: string, name: string, price: float, stock: int, mustUpdate: bool}>
     */
    private function fetchProducts(TaskContext $context): \Generator
    {
        $supplier = (string) $context->parameters['supplier'];
        $count = $this->countProducts($context);
        $mustUpdateEvery = max(1, (int) ($context->parameters['simulatedMustUpdateEvery'] ?? 10));

        for ($i = 1; $i <= $count; $i++) {
            yield [
                'sku' => sprintf('%s-%05d', strtoupper($supplier), $i),
                'name' => "Product $i",
                'price' => round(10 + $i * 0.5, 2),
                'stock' => $i % 50,
                // A real implementation would take this from our data: e.g. products
                // with recent orders, in active campaigns, or marked manually.
                'mustUpdate' => $i % $mustUpdateEvery === 0,
            ];
        }
    }

    /**
     * @param array{sku: string, name: string, price: float, stock: int, mustUpdate: bool} $product
     */
    private function importProduct(array $product, TaskContext $context): void
    {
        // A real implementation would upsert the whole product (texts, parameters, images) here.
        $this->simulateLatency((int) ($context->parameters['simulatedLatencyMs'] ?? 0));
    }

    /**
     * @param array{sku: string, name: string, price: float, stock: int, mustUpdate: bool} $product
     */
    private function updatePriceAndStock(array $product, TaskContext $context): void
    {
        // A real implementation would update only the price and stock columns here
        // (or use the supplier's lightweight price & stock feed).
        $latencyMs = (int) ($context->parameters['simulatedLatencyMs'] ?? 0);
        $this->simulateLatency((int) ($context->parameters['simulatedPriceAndStockLatencyMs'] ?? intdiv($latencyMs, 5)));
    }

    private function simulateLatency(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }

    /**
     * @template T
     * @param iterable<T> $items
     * @param positive-int $size
     * @return \Generator<int, list<T>>
     */
    private function inBatches(iterable $items, int $size): \Generator
    {
        $batch = [];
        foreach ($items as $item) {
            $batch[] = $item;
            if (count($batch) === $size) {
                yield $batch;
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $batch;
        }
    }
}
