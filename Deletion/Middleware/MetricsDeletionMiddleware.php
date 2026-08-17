<?php

declare(strict_types=1);

namespace Shared\Deletion\Middleware;

use Closure;
use Shared\Deletion\Metrics\DeletionMeasurement;
use Shared\Deletion\Metrics\MetricsRecorderInterface;

/**
 * Метрики по операции удаления, то есть по одному вызову DeletionOrchestrator::execute().
 *
 * Удаление тут не delete одной строки, а обход графа с каскадом, поэтому меряем вес операции,
 * а не только частоту.
 *
 * Три решения продиктованы текущим интерфейсом:
 *  - хука "операция началась" нет, первым приходит любой before*, поэтому замер открывается лениво;
 *  - хука об ошибке нет, поэтому падения ловим разницей started/completed и счетчиком abandoned;
 *  - supports() оркестратор не вызывает, поэтому фильтрация продублирована внутри хуков.
 *
 * В контейнере нужны теги app.deletion_middleware и kernel.reset (method: reset). Второй
 * обязателен для воркеров messenger, иначе оборванные замеры копятся в памяти.
 */
final class MetricsDeletionMiddleware implements DeletionMiddlewareInterface
{
    public const METRIC_STARTED = 'deletion_operations_started_total';
    public const METRIC_COMPLETED = 'deletion_operations_completed_total';
    public const METRIC_ABANDONED = 'deletion_operations_abandoned_total';
    public const METRIC_OPERATION_DURATION = 'deletion_operation_duration_seconds';
    public const METRIC_PHASE_DURATION = 'deletion_phase_duration_seconds';
    public const METRIC_ROWS_AFFECTED = 'deletion_rows_affected_total';
    public const METRIC_OPERATION_ROWS = 'deletion_operation_rows';
    public const METRIC_OPERATION_ENTITIES = 'deletion_operation_entities';
    public const METRIC_IN_FLIGHT = 'deletion_in_flight';

    public const PHASE_DETACH = 'detach';
    public const PHASE_DELETE_CHILDREN = 'delete_children';
    public const PHASE_DELETE_ROOT = 'delete_root';

    /** @var list<float> секунды. от 5 мс до минуты, удаление графа бывает долгим */
    private const DURATION_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0, 30.0, 60.0];

    /** @var list<float> строки. верх намеренно большой, одна операция может утащить сотни тысяч */
    private const ROWS_BUCKETS = [1, 10, 50, 100, 500, 1_000, 5_000, 10_000, 50_000, 100_000, 500_000];

    /** @var list<float> */
    private const ENTITIES_BUCKETS = [1, 2, 3, 5, 8, 13, 21, 34];

    /** Предохранитель: операция упала, afterDeleteRoot не пришел, замер повис. В воркере это утечка */
    private const MAX_OPEN_MEASUREMENTS = 64;

    /** @var array<int, DeletionMeasurement> ключ - spl_object_id($root) */
    private array $measurements = [];

    private readonly Closure $clock;

    private readonly Closure $labelResolver;

    /**
     * @param list<class-string> $excludedRootClasses корни, по которым метрики не нужны
     * @param Closure|null       $clock               монотонные часы в секундах, в тестах подменяются
     * @param Closure|null       $labelResolver       class-string в значение лейбла
     */
    public function __construct(
        private readonly MetricsRecorderInterface $recorder,
        private readonly array $excludedRootClasses = [],
        ?Closure $clock = null,
        ?Closure $labelResolver = null,
    ) {
        // hrtime, а не microtime - нужен монотонный источник, который не прыгнет при коррекции ntp
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000;
        $this->labelResolver = $labelResolver ?? self::shortName(...);
    }

    public function supports(string $entityClass): bool
    {
        $entityClass = self::realClass($entityClass);

        foreach ($this->excludedRootClasses as $excluded) {
            if ($entityClass === $excluded || is_subclass_of($entityClass, $excluded)) {
                return false;
            }
        }

        return true;
    }

    public function beforeDetachRelations(string $parentClass, string $childClass, array $childIds, array $relation, object $root): void
    {
        // $parentClass игнорирую: оркестратор шлет сюда класс корня даже для вложенных
        // уровней каскада, значению верить нельзя.
        $measurement = $this->open($root);
        if ($measurement !== null) {
            $this->startPhase($measurement, self::PHASE_DETACH, $childClass . '|' . ($relation['joinTable'] ?? ''));
        }
    }

    public function afterDetachRelations(string $parentClass, string $childClass, array $childIds, array $relation, object $root): void
    {
        $measurement = $this->find($root);
        if ($measurement !== null) {
            $this->stopPhase($measurement, self::PHASE_DETACH, $childClass . '|' . ($relation['joinTable'] ?? ''));
            $this->countRows($measurement, self::PHASE_DETACH, $childClass, count($childIds));
        }
    }

    public function beforeDeleteChildren(string $childClass, array $childIds, object $root): void
    {
        $measurement = $this->open($root);
        if ($measurement !== null) {
            $this->startPhase($measurement, self::PHASE_DELETE_CHILDREN, $childClass);
        }

    }

    public function afterDeleteChildren(string $childClass, array $childIds, object $root): void
    {
        $measurement = $this->find($root);
        if ($measurement !== null) {
            $this->stopPhase($measurement, self::PHASE_DELETE_CHILDREN, $childClass);
            $this->countRows($measurement, self::PHASE_DELETE_CHILDREN, $childClass, count($childIds));
        }
    }

    public function beforeDeleteRoot(object $root): void
    {
        $measurement = $this->open($root);
        if ($measurement !== null) {
            $this->startPhase($measurement, self::PHASE_DELETE_ROOT, '');
        }

    }

    public function afterDeleteRoot(object $root): void
    {
        $measurement = $this->find($root);
        if ($measurement !== null) {
            $this->stopPhase($measurement, self::PHASE_DELETE_ROOT, '');
            $this->countRows($measurement, self::PHASE_DELETE_ROOT, $root::class, 1);
    
            $labels = ['root_entity' => $measurement->rootLabel];
    
            $this->recorder->histogram(
                self::METRIC_OPERATION_DURATION,
                ($this->clock)() - $measurement->startedAt,
                $labels,
                self::DURATION_BUCKETS,
            );
            $this->recorder->histogram(self::METRIC_OPERATION_ROWS, (float) $measurement->rows, $labels, self::ROWS_BUCKETS);
            $this->recorder->histogram(
                self::METRIC_OPERATION_ENTITIES,
                (float) count($measurement->touchedClasses),
                $labels,
                self::ENTITIES_BUCKETS,
            );
            $this->recorder->counter(self::METRIC_COMPLETED, $labels);
            $this->recorder->gaugeAdd(self::METRIC_IN_FLIGHT, -1, $labels);
    
            unset($this->measurements[spl_object_id($root)]);
        }
    }

    /** Дергается по kernel.reset между сообщениями в воркере. Незакрытый замер это упавшая операция */
    public function reset(): void
    {
        foreach ($this->measurements as $id => $measurement) {
            $this->abandon($id, $measurement);
        }
    }

    private function open(object $root): ?DeletionMeasurement
    {
        if (!$this->supports($root::class)) {
            return null;
        }

        $id = spl_object_id($root);

        if (isset($this->measurements[$id])) {
            return $this->measurements[$id];
        }

        if (count($this->measurements) >= self::MAX_OPEN_MEASUREMENTS) {
            $oldestId = array_key_first($this->measurements);
            $this->abandon($oldestId, $this->measurements[$oldestId]);
        }

        $labels = ['root_entity' => ($this->labelResolver)(self::realClass($root::class))];

        $this->recorder->counter(self::METRIC_STARTED, $labels);
        $this->recorder->gaugeAdd(self::METRIC_IN_FLIGHT, 1, $labels);

        return $this->measurements[$id] = new DeletionMeasurement($labels['root_entity'], ($this->clock)());
    }

    private function find(object $root): ?DeletionMeasurement
    {
        return $this->measurements[spl_object_id($root)] ?? null;
    }

    private function abandon(int $id, DeletionMeasurement $measurement): void
    {
        $labels = ['root_entity' => $measurement->rootLabel];

        $this->recorder->counter(self::METRIC_ABANDONED, $labels);
        $this->recorder->gaugeAdd(self::METRIC_IN_FLIGHT, -1, $labels);

        unset($this->measurements[$id]);
    }

    private function startPhase(DeletionMeasurement $measurement, string $phase, string $discriminator): void
    {
        $measurement->openPhases[$phase . '#' . $discriminator] = ($this->clock)();
    }

    private function stopPhase(DeletionMeasurement $measurement, string $phase, string $discriminator): void
    {
        $key = $phase . '#' . $discriminator;
        $startedAt = $measurement->openPhases[$key] ?? null;

        // after* без парного before*, рассинхрон оркестратора. метрику портить не будем
        if ($startedAt !== null) {
            unset($measurement->openPhases[$key]);
    
            $this->recorder->histogram(
                self::METRIC_PHASE_DURATION,
                ($this->clock)() - $startedAt,
                ['root_entity' => $measurement->rootLabel, 'phase' => $phase],
                self::DURATION_BUCKETS,
            );
        }
    }

    private function countRows(DeletionMeasurement $measurement, string $phase, string $targetClass, int $rows): void
    {
        if ($rows > 0) {
            $targetLabel = ($this->labelResolver)(self::realClass($targetClass));
    
            $measurement->rows += $rows;
            $measurement->touchedClasses[$targetLabel] = true;
    
            $this->recorder->counter(
                self::METRIC_ROWS_AFFECTED,
                [
                    'root_entity' => $measurement->rootLabel,
                    'target_entity' => $targetLabel,
                    'phase' => $phase,
                ],
                $rows,
            );
        }
    }

    /** Прокси Proxies\__CG__\...\OrderEntity схлопываем в OrderEntity, иначе получим два ряда метрик */
    private static function realClass(string $class): string
    {
        $position = strrpos($class, '\\__CG__\\');

        return $position === false ? $class : substr($class, $position + 8);
    }

    private static function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
