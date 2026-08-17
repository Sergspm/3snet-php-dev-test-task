<?php

declare(strict_types=1);

namespace Shared\Deletion\Metrics;

/**
 * Порт для записи метрик. Адаптеры лежат рядом.
 *
 * От реализаций требуется два свойства: быть дешевыми и не бросать исключений.
 *
 * Имена метрик в стиле prometheus - snake_case, базовые единицы, _total у счетчиков.
 */
interface MetricsRecorderInterface
{
    /**
     * Монотонно растущий счетчик.
     *
     * @param array<string, string> $labels
     */
    public function counter(string $name, array $labels = [], int|float $delta = 1): void;

    /**
     * Наблюдение в гистограмму. Длительности в секундах, размеры в штуках.
     *
     * @param array<string, string> $labels
     * @param list<float>           $buckets
     */
    public function histogram(string $name, float $value, array $labels = [], array $buckets = []): void;

    /**
     * Изменение gauge на дельту, +1 и -1 для in-flight.
     *
     * @param array<string, string> $labels
     */
    public function gaugeAdd(string $name, float $delta, array $labels = []): void;
}
