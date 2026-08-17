<?php

declare(strict_types=1);

namespace Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shared\Deletion\DeletionService;
use Shared\Deletion\Metrics\InMemoryMetricsRecorder;
use Shared\Deletion\Middleware\DeletionMiddlewareInterface;
use Shared\Deletion\Middleware\MetricsDeletionMiddleware;
use Shared\Deletion\Service\DeletionOrchestrator;
use Shared\Persistence\GenericReadRepository;
use Tests\Fixture\Entity\AdvertEntity;
use Tests\Fixture\Entity\AdvertTagEntity;
use Tests\Fixture\Entity\AuditEntryEntity;
use Tests\Fixture\Entity\OrderEntity;
use Tests\Fixture\Entity\OrderItemEntity;
use Tests\Fixture\Entity\ShipmentEntity;
use Tests\Support\FakeClock;
use Tests\Support\OrmFactory;
use Tests\Support\RecordingMiddleware;

/**
 * Интеграционные тесты. Настоящий EntityManager, настоящая схема в sqlite, настоящие delete.
 *
 * Тут проверяется то, что на моках не проверить: что после execute() в базе осталось ровно то,
 * что должно, и что MetricsDeletionMiddleware реально получает вызовы от оркестратора
 */
#[CoversClass(DeletionOrchestrator::class)]
#[CoversClass(MetricsDeletionMiddleware::class)]
final class DeletionOrchestratorTest extends TestCase
{
    private EntityManagerInterface $em;

    private InMemoryMetricsRecorder $recorder;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->em = OrmFactory::createEntityManager();
        OrmFactory::createSchema($this->em);
        $this->recorder = new InMemoryMetricsRecorder();
        $this->clock = new FakeClock();
    }

    #[Test]
    public function deletesRootWithCascadedChildren(): void
    {
        $order = new OrderEntity(1, 'A-1');
        $this->persist($order, new OrderItemEntity(10, 1), new OrderItemEntity(11, 1), new OrderItemEntity(20, 2));

        $this->orchestrator()->execute($order);

        self::assertSame(0, $this->rows('orders'));
        self::assertSame(1, $this->rows('order_items'), 'позиции чужого заказа трогать нельзя');
        self::assertSame(0, $this->rows('order_items', 'order_id = 1'));
    }

    #[Test]
    public function dryRunDoesNotTouchDatabase(): void
    {
        $order = new OrderEntity(1, 'A-1');
        $this->persist($order, new OrderItemEntity(10, 1));

        $this->orchestrator()->execute($order, dryRun: true);

        self::assertSame(1, $this->rows('orders'));
        self::assertSame(1, $this->rows('order_items'));

        // характеризационная проверка: сухой прогон в метриках и логах неотличим от реального,
        // middleware получает те же события
        self::assertSame(1, $this->recorder->counterValue(
            MetricsDeletionMiddleware::METRIC_COMPLETED,
            ['root_entity' => 'OrderEntity'],
        ));
    }

    #[Test]
    public function detachesManyToManyRowsWithoutDeletingChildren(): void
    {
        $advert = new AdvertEntity(1, 'Продам гараж');
        $this->persist($advert, new AdvertTagEntity(3, 'sale'), new AdvertTagEntity(4, 'garage'));
        $this->link(1, 3);
        $this->link(1, 4);
        $this->link(2, 3);

        $this->orchestrator()->execute($advert);

        self::assertSame(0, $this->rows('adverts'));
        self::assertSame(2, $this->rows('advert_tags'), 'сами теги удалять нельзя');
        self::assertSame(0, $this->rows('advert_tag_relation', 'advert_id = 1'));
        self::assertSame(1, $this->rows('advert_tag_relation'), 'связи чужого объявления не трогаем');
    }

    #[Test]
    public function feedsRealNumbersIntoMetricsMiddleware(): void
    {
        $order = new OrderEntity(1, 'A-1');
        $this->persist($order, new OrderItemEntity(10, 1), new OrderItemEntity(11, 1));

        $this->orchestrator()->execute($order);

        $labels = ['root_entity' => 'OrderEntity'];

        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_STARTED, $labels));
        self::assertSame(1, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_COMPLETED, $labels));
        self::assertSame(0.0, (float) $this->recorder->gaugeValue(MetricsDeletionMiddleware::METRIC_IN_FLIGHT, $labels));
        self::assertSame(2, $this->recorder->counterValue(MetricsDeletionMiddleware::METRIC_ROWS_AFFECTED, [
            'root_entity' => 'OrderEntity',
            'target_entity' => 'OrderItemEntity',
            'phase' => MetricsDeletionMiddleware::PHASE_DELETE_CHILDREN,
        ]));
        self::assertSame([3.0], $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_ROWS, $labels));
        self::assertCount(1, $this->recorder->observations(MetricsDeletionMiddleware::METRIC_OPERATION_DURATION, $labels));
    }

    #[Test]
    public function middlewareExceptionsAreSwallowedByOrchestrator(): void
    {
        // характеризационный: notify() ловит Throwable и молча гасит. упавший аудит, метрики
        // или чистка файлов остаются невидимыми.
        $order = new OrderEntity(1, 'A-1');
        $this->persist($order);

        $middleware = new RecordingMiddleware(hookToFail: 'beforeDeleteRoot');

        $this->orchestrator([$middleware])->execute($order);

        self::assertContains('beforeDeleteRoot', $middleware->calls);
        self::assertSame(0, $this->rows('orders'), 'удаление прошло, несмотря на упавший middleware');
    }

    #[Test]
    public function supportsIsNeverConsultedByOrchestrator(): void
    {
        // характеризационный: supports() в интерфейсе есть, но оркестратор его не вызывает.
        // фильтрация middleware по сущностям не работает.
        $order = new OrderEntity(1, 'A-1');
        $this->persist($order);

        $middleware = new RecordingMiddleware(supportsValue: false);

        $this->orchestrator([$middleware])->execute($order);

        self::assertFalse($middleware->supportsCalled);
        self::assertContains('beforeDeleteRoot', $middleware->calls, 'middleware вызван, хотя supports() вернул бы false');
    }

    /**
     * Дети с cascade = NONE удаляются вместе с родителем.
     *
     * DeletionService кладет BLOCKING-детей в childrenDelete, чтобы учесть их в canDelete, а
     * оркестратор берет ровно этот список как план удаления. Плюс execute() не смотрит на
     * canDelete, то есть блокирующая связь не блокирует ничего.
     *
     * Как должно быть: удаление заказа с отгрузкой запрещено, данные на месте.
     */
    #[Test]
    #[Group('known-bugs')]
    public function keepsChildrenMarkedWithCascadeNone(): void
    {
        $order = new OrderEntity(1, 'A-1');
        $this->persist($order, new ShipmentEntity(5, 1));

        $this->orchestrator()->execute($order);

        self::assertSame(1, $this->rows('shipments'), 'отгрузка помечена cascade=NONE и удаляться не должна');
    }

    /**
     * План удаления путает идентификатор ребенка с полем связи.
     *
     * Если pk называется не id, а например uuid, оркестратор подставляет в where поле-ссылку на
     * родителя, а значениями идут идентификаторы детей:
     *
     *     DELETE FROM audit_entries WHERE order_id IN ('a-1', 'a-2')
     *
     * В лучшем случае не удалится ничего, в худшем удалятся чужие строки.
     */
    #[Test]
    #[Group('known-bugs')]
    public function deletesChildrenWhosePrimaryKeyIsNotNamedId(): void
    {
        $order = new OrderEntity(1, 'A-1');
        $this->persist(
            $order,
            new OrderEntity(2, 'A-2'),
            new AuditEntryEntity('a-1', 1),
            new AuditEntryEntity('a-2', 1),
            new AuditEntryEntity('b-1', 2),
        );

        $this->orchestrator()->execute($order);

        self::assertSame(1, $this->rows('audit_entries'));
        self::assertSame(1, $this->rows('audit_entries', "uuid = 'b-1'"));
    }

    /**
     * @param list<DeletionMiddlewareInterface>|null $middlewares
     */
    private function orchestrator(?array $middlewares = null): DeletionOrchestrator
    {
        $middlewares ??= [
            new MetricsDeletionMiddleware(
                recorder: $this->recorder,
                clock: $this->clock->__invoke(...),
            ),
        ];

        return new DeletionOrchestrator(
            $this->em,
            new DeletionService($this->em, new GenericReadRepository($this->em)),
            $middlewares,
        );
    }

    private function persist(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->em->persist($entity);
        }

        $this->em->flush();
    }

    private function link(int $advertId, int $tagId): void
    {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO advert_tag_relation (advert_id, advert_tag_id) VALUES (?, ?)',
            [$advertId, $tagId],
        );
    }

    private function rows(string $table, ?string $where = null): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $table . ($where !== null ? ' WHERE ' . $where : '');

        return (int) $this->em->getConnection()->fetchOne($sql);
    }
}
