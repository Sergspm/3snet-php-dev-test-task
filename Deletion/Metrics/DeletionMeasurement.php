<?php

declare(strict_types=1);

namespace Shared\Deletion\Metrics;

/**
 * Состояние одной операции удаления, то есть одного вызова DeletionOrchestrator::execute().
 *
 * @internal нужен только MetricsDeletionMiddleware
 */
final class DeletionMeasurement
{
    public int $rows = 0;

    /** @var array<string, true> затронутые классы, нужны чтобы посчитать ширину графа */
    public array $touchedClasses = [];

    /** @var array<string, float> открытые таймеры фаз, ключ фазы => момент старта */
    public array $openPhases = [];

    public function __construct(
        public readonly string $rootLabel,
        public readonly float $startedAt,
    ) {
    }
}
