<?php

declare(strict_types=1);

namespace Shared\Deletion\Metrics;

/**
 * Реализация в память. Нужна тестам и удобна для локальной отладки - можно посмотреть дампом
 */
final class InMemoryMetricsRecorder implements MetricsRecorderInterface
{
    /** @var array<string, int|float> */
    private array $counters = [];

    /** @var array<string, list<float>> */
    private array $histograms = [];

    /** @var array<string, int|float> */
    private array $gauges = [];

    public function counter(string $name, array $labels = [], int|float $delta = 1): void
    {
        $key = self::key($name, $labels);
        $this->counters[$key] = ($this->counters[$key] ?? 0) + $delta;
    }

    public function histogram(string $name, float $value, array $labels = [], array $buckets = []): void
    {
        $this->histograms[self::key($name, $labels)][] = $value;
    }

    public function gaugeAdd(string $name, float $delta, array $labels = []): void
    {
        $key = self::key($name, $labels);
        $this->gauges[$key] = ($this->gauges[$key] ?? 0) + $delta;
    }

    /**
     * @param array<string, string> $labels
     */
    public function counterValue(string $name, array $labels = []): int|float
    {
        return $this->counters[self::key($name, $labels)] ?? 0;
    }

    /**
     * @param array<string, string> $labels
     *
     * @return list<float>
     */
    public function observations(string $name, array $labels = []): array
    {
        return $this->histograms[self::key($name, $labels)] ?? [];
    }

    /**
     * @param array<string, string> $labels
     */
    public function gaugeValue(string $name, array $labels = []): int|float
    {
        return $this->gauges[self::key($name, $labels)] ?? 0;
    }

    /**
     * @return array<string, int|float>
     */
    public function counters(): array
    {
        return $this->counters;
    }

    /**
     * @return array<string, list<float>>
     */
    public function histograms(): array
    {
        return $this->histograms;
    }

    public function reset(): void
    {
        $this->counters = [];
        $this->histograms = [];
        $this->gauges = [];
    }

    /**
     * @param array<string, string> $labels
     */
    private static function key(string $name, array $labels): string
    {
        if ($labels === []) {
            return $name;
        }

        ksort($labels);

        $parts = [];
        foreach ($labels as $label => $value) {
            $parts[] = $label . '=' . $value;
        }

        return $name . '{' . implode(',', $parts) . '}';
    }
}
