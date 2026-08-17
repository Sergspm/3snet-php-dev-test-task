<?php

declare(strict_types=1);

namespace Shared\Deletion\Metrics;

use Prometheus\CollectorRegistry;
use Prometheus\Exception\MetricsRegistrationException;

/**
 * Адаптер порта на promphp/prometheus_client_php, он в composer.json в suggest.
 * В тестах не используется, там InMemoryMetricsRecorder.
 *
 * Адаптер нужен из-за двух особенностей promphp. Первая - набор имен лейблов на метрику должен
 * быть фиксированным, а значения передаются позиционно, поэтому тут ksort для стабильного порядка.
 * Вторая - при рассогласовании метаданных метрики он кидает исключение, а ронять из-за этого
 * удаление нельзя, отсюда подавление.
 */
final class PrometheusMetricsRecorder implements MetricsRecorderInterface
{
    /** @var list<float> */
    private const DEFAULT_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30, 60];

    public function __construct(
        private readonly CollectorRegistry $registry,
        private readonly string $namespace = 'app',
    ) {
    }

    public function counter(string $name, array $labels = [], int|float $delta = 1): void
    {
        [$names, $values] = self::split($labels);

        try {
            $this->registry
                ->getOrRegisterCounter($this->namespace, $name, $name, $names)
                ->incBy((int) $delta, $values);
        } catch (MetricsRegistrationException) {
            // метрика не имеет права ломать удаление
        }
    }

    public function histogram(string $name, float $value, array $labels = [], array $buckets = []): void
    {
        [$names, $values] = self::split($labels);

        try {
            $this->registry
                ->getOrRegisterHistogram($this->namespace, $name, $name, $names, $buckets ?: self::DEFAULT_BUCKETS)
                ->observe($value, $values);
        } catch (MetricsRegistrationException) {
        }
    }

    public function gaugeAdd(string $name, float $delta, array $labels = []): void
    {
        [$names, $values] = self::split($labels);

        try {
            $this->registry
                ->getOrRegisterGauge($this->namespace, $name, $name, $names)
                ->incBy($delta, $values);
        } catch (MetricsRegistrationException) {
        }
    }

    /**
     * @param array<string, string> $labels
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function split(array $labels): array
    {
        ksort($labels);

        return [array_keys($labels), array_values($labels)];
    }
}
