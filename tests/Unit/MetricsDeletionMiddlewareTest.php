<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shared\Deletion\Metrics\InMemoryMetricsRecorder;
use Shared\Deletion\Middleware\MetricsDeletionMiddleware;
use Tests\Fixture\Entity\AdvertTagEntity;
use Tests\Fixture\Entity\OrderEntity;
use Tests\Fixture\Entity\OrderItemEntity;
use Tests\Support\FakeClock;
use Tests\Support\OrmFactory;

/**
 * Тесты MetricsDeletionMiddleware, часть 2 вариант B.
 *
 * Middleware работает внутри открытой транзакции, поэтому проверяю не только что метрика
 * записалась, но и живучесть - рассинхрон хуков, параллельные корни, оборванные операции,
 * прокси doctrine, отключение через supports().
 */
#[CoversClass(MetricsDeletionMiddleware::class)]
final class MetricsDeletionMiddlewareTest extends TestCase
{
    private InMemoryMetricsRecorder $recorder;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->recorder = new InMemoryMetricsRecorder();
        $this->clock = new FakeClock();
    }

    #[Test]
    public function recordsFullOperationLifecycle(): void
    {
        $middleware = $this->middleware();
        $root = new OrderEntity(1);

        $middleware->beforeDeleteChildren(OrderItemEntity::class, [10, 11], $root);
        $this->clock->advance(0.5);
        $middleware->afterDeleteChildren(OrderItemEntity::class, [10, 11], $root);

        $middleware->beforeDeleteRoot($root);
        $this->clock->advance(0.25);
        $middleware->afterDeleteRoot($root);

        $rootLabels = ['root_entity' => 'OrderEntity'];

        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_STARTED, $rootLabels));
        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_COMPLETED, $rootLabels));
        self::assertSame(0, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ABANDONED, $rootLabels));
        self::assertSame(0.0, (float) $this->recorder->gaugeValue(MetricsDeletionMiddleware::METRIC_IN_FLIGHT, $rootLabels));

        self::assertSame(
            [0.75],
            $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_DURATION, $rootLabels),
        );
        self::assertSame([3.0], $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_ROWS, $rootLabels));
        self::assertSame([2.0], $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_ENTITIES, $rootLabels));
    }

    #[Test]
    public function measuresEachPhaseSeparately(): void
    {
        $middleware = $this->middleware();
        $root = new OrderEntity(1);
        $relation = ['joinTable' => 'advert_tag_relation'];

        $middleware->beforeDetachRelations(OrderEntity::class, AdvertTagEntity::class, [1, 2], $relation, $root);
        $this->clock->advance(0.1);
        $middleware->afterDetachRelations(OrderEntity::class, AdvertTagEntity::class, [1, 2], $relation, $root);

        $middleware->beforeDeleteChildren(OrderItemEntity::class, [10], $root);
        $this->clock->advance(0.2);
        $middleware->afterDeleteChildren(OrderItemEntity::class, [10], $root);

        $middleware->beforeDeleteRoot($root);
        $this->clock->advance(0.4);
        $middleware->afterDeleteRoot($root);

        self::assertEqualsWithDelta(
            [0.1],
            $this->recorder->observations(
                MetricsDeletionMiddleware::METRIC_PHASE_DURATION,
                ['root_entity' => 'OrderEntity', 'phase' => MetricsDeletionMiddleware::PHASE_DETACH],
            ),
            0.000001,
        );
        self::assertEqualsWithDelta(
            [0.2],
            $this->recorder->observations(
                MetricsDeletionMiddleware::METRIC_PHASE_DURATION,
                ['root_entity' => 'OrderEntity', 'phase' => MetricsDeletionMiddleware::PHASE_DELETE_CHILDREN],
            ),
            0.000001,
        );
        self::assertEqualsWithDelta(
            [0.4],
            $this->recorder->observations(
                MetricsDeletionMiddleware::METRIC_PHASE_DURATION,
                ['root_entity' => 'OrderEntity', 'phase' => MetricsDeletionMiddleware::PHASE_DELETE_ROOT],
            ),
            0.000001,
        );
    }

    #[Test]
    public function countsAffectedRowsPerPhaseAndTargetEntity(): void
    {
        $middleware = $this->middleware();
        $root = new OrderEntity(1);
        $relation = ['joinTable' => 'advert_tag_relation'];

        $middleware->beforeDetachRelations(OrderEntity::class, AdvertTagEntity::class, [1, 2, 3], $relation, $root);
        $middleware->afterDetachRelations(OrderEntity::class, AdvertTagEntity::class, [1, 2, 3], $relation, $root);
        $middleware->beforeDeleteChildren(OrderItemEntity::class, [10, 11], $root);
        $middleware->afterDeleteChildren(OrderItemEntity::class, [10, 11], $root);
        $middleware->beforeDeleteRoot($root);
        $middleware->afterDeleteRoot($root);

        self::assertSame(3, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ROWS_AFFECTED, [
            'root_entity' => 'OrderEntity',
            'target_entity' => 'AdvertTagEntity',
            'phase' => MetricsDeletionMiddleware::PHASE_DETACH,
        ]));
        self::assertSame(2, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ROWS_AFFECTED, [
            'root_entity' => 'OrderEntity',
            'target_entity' => 'OrderItemEntity',
            'phase' => MetricsDeletionMiddleware::PHASE_DELETE_CHILDREN,
        ]));
        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ROWS_AFFECTED, [
            'root_entity' => 'OrderEntity',
            'target_entity' => 'OrderEntity',
            'phase' => MetricsDeletionMiddleware::PHASE_DELETE_ROOT,
        ]));
        self::assertSame([6.0], $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_ROWS, ['root_entity' => 'OrderEntity']));
    }

    #[Test]
    public function emptyChildIdsDoNotProduceNoiseMetrics(): void
    {
        $middleware = $this->middleware();
        $root = new OrderEntity(1);

        $middleware->beforeDeleteChildren(OrderItemEntity::class, [], $root);
        $middleware->afterDeleteChildren(OrderItemEntity::class, [], $root);
        $middleware->beforeDeleteRoot($root);
        $middleware->afterDeleteRoot($root);

        self::assertSame(0, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ROWS_AFFECTED, [
            'root_entity' => 'OrderEntity',
            'target_entity' => 'OrderItemEntity',
            'phase' => MetricsDeletionMiddleware::PHASE_DELETE_CHILDREN,
        ]));
        // корень посчитали, детей нет
        self::assertSame([1.0], $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_ROWS, ['root_entity' => 'OrderEntity']));
    }

    #[Test]
    public function measurementStartsFromWhicheverHookComesFirst(): void
    {
        // хука "операция началась" в интерфейсе нет. если у сущности ни связей, ни детей,
        // то первым и единственным before-хуком будет beforeDeleteRoot
        $middleware = $this->middleware();
        $root = new OrderEntity(1);

        $middleware->beforeDeleteRoot($root);
        $this->clock->advance(0.05);
        $middleware->afterDeleteRoot($root);

        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_STARTED, ['root_entity' => 'OrderEntity']));
        self::assertEqualsWithDelta(
            [0.05],
            $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_DURATION, ['root_entity' => 'OrderEntity']),
            0.000001,
        );
    }

    #[Test]
    public function keepsInterleavedOperationsIsolated(): void
    {
        // инстанс middleware переиспользуется воркером messenger, а execute() может быть вызван
        // вложенно. замеры смешиваться не должны
        $middleware = $this->middleware();
        $first = new OrderEntity(1);
        $second = new OrderEntity(2);

        $middleware->beforeDeleteChildren(OrderItemEntity::class, [10], $first);
        $this->clock->advance(0.1);
        $middleware->beforeDeleteChildren(OrderItemEntity::class, [20, 21], $second);
        $this->clock->advance(0.1);
        $middleware->afterDeleteChildren(OrderItemEntity::class, [20, 21], $second);
        $middleware->beforeDeleteRoot($second);
        $middleware->afterDeleteRoot($second);

        $this->clock->advance(0.3);
        $middleware->afterDeleteChildren(OrderItemEntity::class, [10], $first);
        $middleware->beforeDeleteRoot($first);
        $middleware->afterDeleteRoot($first);

        $labels = ['root_entity' => 'OrderEntity'];

        self::assertSame(2, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_STARTED, $labels));
        self::assertSame(2, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_COMPLETED, $labels));
        self::assertSame(0.0, (float) $this->recorder->gaugeValue(MetricsDeletionMiddleware::METRIC_IN_FLIGHT, $labels));

        // second: открыт на 0.1, закрыт на 0.2 => 0.1; first: открыт на 0.0, закрыт на 0.5 => 0.5
        $durations = $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_DURATION, $labels);
        self::assertEqualsWithDelta([0.1, 0.5], $durations, 0.000001);
    }

    #[Test]
    public function afterHookWithoutMatchingBeforeIsIgnored(): void
    {
        $middleware = $this->middleware();

        $middleware->afterDeleteChildren(OrderItemEntity::class, [10], new OrderEntity(1));
        $middleware->afterDeleteRoot(new OrderEntity(1));

        self::assertSame([], $this->recorder->counters());
        self::assertSame([], $this->recorder->histograms());
    }

    #[Test]
    public function resetClosesAbandonedMeasurements(): void
    {
        // операция упала внутри транзакции, after-хуки не пришли, замер повис
        $middleware = $this->middleware();
        $root = new OrderEntity(1);

        $middleware->beforeDeleteChildren(OrderItemEntity::class, [10], $root);
        $middleware->reset();

        $labels = ['root_entity' => 'OrderEntity'];

        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_STARTED, $labels));
        self::assertSame(0, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_COMPLETED, $labels));
        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ABANDONED, $labels));
        self::assertSame(0.0, (float) $this->recorder->gaugeValue(MetricsDeletionMiddleware::METRIC_IN_FLIGHT, $labels));
    }

    #[Test]
    public function evictsOldestMeasurementWhenLimitIsReached(): void
    {
        $middleware = $this->middleware();

        $roots = [];
        for ($i = 1; $i <= 65; ++$i) {
            $root = new OrderEntity($i);
            $roots[] = $root; // держим ссылки: иначе spl_object_id переиспользуется
            $middleware->beforeDeleteRoot($root);
        }

        $labels = ['root_entity' => 'OrderEntity'];

        self::assertSame(65, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_STARTED, $labels));
        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ABANDONED, $labels));
        self::assertSame(64.0, (float) $this->recorder->gaugeValue(MetricsDeletionMiddleware::METRIC_IN_FLIGHT, $labels));
    }

    #[Test]
    public function skipsExcludedRootEntities(): void
    {
        $middleware = new MetricsDeletionMiddleware(
            recorder: $this->recorder,
            excludedRootClasses: [OrderEntity::class],
            clock: $this->clock->__invoke(...),
        );

        $root = new OrderEntity(1);
        $middleware->beforeDeleteChildren(OrderItemEntity::class, [10], $root);
        $middleware->afterDeleteChildren(OrderItemEntity::class, [10], $root);
        $middleware->beforeDeleteRoot($root);
        $middleware->afterDeleteRoot($root);

        self::assertFalse($middleware->supports(OrderEntity::class));
        self::assertTrue($middleware->supports(OrderItemEntity::class));
        self::assertSame([], $this->recorder->counters());
        self::assertSame([], $this->recorder->histograms());
    }

    #[Test]
    public function collapsesDoctrineProxyIntoRealEntityLabel(): void
    {
        // иначе одна сущность даст два ряда метрик: OrderEntity из контроллера
        // и Proxies\__CG__\...\OrderEntity из ассоциации
        $em = OrmFactory::createEntityManager();
        $proxy = $em->getReference(OrderEntity::class, 1);

        self::assertNotSame(OrderEntity::class, $proxy::class, 'ожидался прокси Doctrine');

        $middleware = $this->middleware();
        $middleware->beforeDeleteRoot($proxy);
        $middleware->afterDeleteRoot($proxy);

        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_STARTED, ['root_entity' => 'OrderEntity']));
        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ROWS_AFFECTED, [
            'root_entity' => 'OrderEntity',
            'target_entity' => 'OrderEntity',
            'phase' => MetricsDeletionMiddleware::PHASE_DELETE_ROOT,
        ]));
    }

    #[Test]
    public function supportsHonoursSubclasses(): void
    {
        $middleware = new MetricsDeletionMiddleware(
            recorder: $this->recorder,
            excludedRootClasses: [\Throwable::class],
        );

        self::assertFalse($middleware->supports(\RuntimeException::class));
        self::assertTrue($middleware->supports(OrderEntity::class));
    }

    private function middleware(): MetricsDeletionMiddleware
    {
        return new MetricsDeletionMiddleware(
            recorder: $this->recorder,
            clock: $this->clock->__invoke(...),
        );
    }
}
