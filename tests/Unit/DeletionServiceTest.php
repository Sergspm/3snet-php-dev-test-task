<?php

declare(strict_types=1);

namespace Tests\Unit;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shared\Deletion\DeletionService;
use Tests\Fixture\Entity\AdvertEntity;
use Tests\Fixture\Entity\AdvertTagEntity;
use Tests\Fixture\Entity\AuditEntryEntity;
use Tests\Fixture\Entity\OrderEntity;
use Tests\Fixture\Entity\OrderItemEntity;
use Tests\Fixture\Entity\PaymentEntity;
use Tests\Fixture\Entity\ReportEntity;
use Tests\Fixture\Entity\ShipmentEntity;
use Tests\Support\FakeReadRepository;
use Tests\Support\OrmFactory;

/**
 * Тесты DeletionService, часть 2 вариант A.
 *
 * Покрываю решение canDelete по всем комбинациям RelationType и DeletionCascade, три способа
 * обнаружения связей (скалярный fk, join-таблица, json), разделение детей на childrenDelete и
 * childrenDetach, поиск родителей и границы вроде нулевого fk и мусора в json.
 *
 * Часть тестов характеризационные - фиксируют текущее поведение, которое я считаю неправильным,
 * такие помечены комментарием. Правильные ожидания лежат в DeletionServiceKnownBugsTest,
 * группа known-bugs.
 */
#[CoversClass(DeletionService::class)]
final class DeletionServiceTest extends TestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = OrmFactory::createEntityManager();
    }

    #[Test]
    public function allowsDeletionWhenThereAreNoDependents(): void
    {
        $result = $this->service()->canDelete(new OrderEntity(1));

        self::assertTrue($result->canDelete);
        self::assertSame([], $result->dependents);
    }

    #[Test]
    public function blocksDeletionWhenBlockingChildrenExist(): void
    {
        $finder = $this->finder()->withAssociation(
            OrderItemEntity::class,
            'orderId',
            new OrderItemEntity(10, 1),
            new OrderItemEntity(11, 1),
        );

        $result = $this->service($finder)->canDelete(new OrderEntity(1));

        self::assertFalse($result->canDelete);
        self::assertCount(1, $result->dependents);

        $group = $result->dependents[0];
        self::assertSame(OrderItemEntity::class, $group->childClass);
        self::assertTrue($group->hard);
        self::assertSame(2, $group->count);
        self::assertSame([10, 11], $group->ids);
        self::assertSame('orderId', $group->field);
    }

    #[Test]
    public function blockingChildrenWithCascadeNoneAlsoBlock(): void
    {
        $finder = $this->finder()->withAssociation(ShipmentEntity::class, 'orderId', new ShipmentEntity(5, 1));

        $relations = $this->service($finder)->analyze(new OrderEntity(1));

        self::assertFalse($relations->canDelete);

        // такие дети попадают в childrenDelete, хотя cascade = NONE.
        // а этот же список оркестратор использует как план удаления
        self::assertCount(1, $relations->childrenDelete);
        self::assertSame(ShipmentEntity::class, $relations->childrenDelete[0]->childClass);
    }

    #[Test]
    public function referenceChildrenWithCascadeNoneAreSilentlyDropped(): void
    {
        $finder = $this->finder()->withAssociation(PaymentEntity::class, 'orderId', new PaymentEntity(7, 1));

        $result = $this->service($finder)->canDelete(new OrderEntity(1));

        self::assertTrue($result->canDelete);

        // характеризационный: платежи нашли, но никуда не положили - ни в план, ни в отчет.
        // после удаления заказа останутся висячие ссылки
        self::assertSame([], $result->dependents);
    }

    #[Test]
    public function detachChildrenDoNotBlockParentDeletion(): void
    {
        $finder = $this->finder()->withJoinTable(
            AdvertTagEntity::class,
            'advert_tag_relation',
            new AdvertTagEntity(3, 'sale'),
        );

        $relations = $this->service($finder)->analyze(new AdvertEntity(1));

        self::assertTrue($relations->canDelete);
        self::assertSame([], $relations->childrenDelete);
        self::assertCount(1, $relations->childrenDetach);
        self::assertSame([3], $relations->childrenDetach[0]->ids);

        // hard = true, связь помечена BLOCKING, но на удаление родителя это не влияет
        self::assertTrue($relations->childrenDetach[0]->hard);
    }

    #[Test]
    public function findsChildrenThroughJsonColumn(): void
    {
        $finder = $this->finder()->withJsonContains(
            ReportEntity::class,
            'orderIds',
            new ReportEntity(100, [1, 2]),
        );

        $relations = $this->service($finder)->analyze(new OrderEntity(1));

        self::assertFalse($relations->canDelete);
        self::assertCount(1, $relations->childrenDelete);
        self::assertSame(ReportEntity::class, $relations->childrenDelete[0]->childClass);
        self::assertSame([100], $relations->childrenDelete[0]->ids);
    }

    #[Test]
    public function splitsChildrenIntoDeleteAndDetachBuckets(): void
    {
        $finder = $this->finder()
            ->withAssociation(OrderItemEntity::class, 'orderId', new OrderItemEntity(10, 1))
            ->withAssociation(AuditEntryEntity::class, 'orderId', new AuditEntryEntity('a-1', 1));

        $relations = $this->service($finder)->analyze(new OrderEntity(1));

        $classes = array_map(static fn ($group) => $group->childClass, $relations->childrenDelete);
        sort($classes);

        self::assertSame([AuditEntryEntity::class, OrderItemEntity::class], $classes);
        self::assertSame([], $relations->childrenDetach);
    }

    #[Test]
    public function canDeleteMergesParentsAndChildrenIntoSingleList(): void
    {
        $finder = $this->finder()
            ->withAssociation(OrderItemEntity::class, 'orderId', new OrderItemEntity(10, 1))
            ->withJoinTable(AdvertTagEntity::class, 'advert_tag_relation', new AdvertTagEntity(3));

        $result = $this->service($finder)->canDelete(new OrderEntity(1));

        self::assertCount(1, $result->dependents, 'теги привязаны к Advert, а не к Order');
        self::assertSame(OrderItemEntity::class, $result->dependents[0]->childClass);
    }

    #[Test]
    public function findsParentByScalarForeignKey(): void
    {
        $relations = $this->service()->analyze(new OrderItemEntity(10, 42));

        self::assertCount(1, $relations->parents);
        self::assertSame(OrderEntity::class, $relations->parents[0]->childClass);
        self::assertSame([42], $relations->parents[0]->ids);
        self::assertSame(1, $relations->parents[0]->count);
        self::assertSame('orderId', $relations->parents[0]->field);
    }

    #[Test]
    public function parentRelationsAreNeverMarkedAsBlocking(): void
    {
        // на OrderItemEntity стоит BLOCKING, а hard приходит false. отсюда мертвая ветка
        // $hasHardParent в analyze() и неработающее поведение из README
        $relations = $this->service()->analyze(new OrderItemEntity(10, 42));

        self::assertFalse($relations->parents[0]->hard);
        self::assertTrue($relations->canDelete);
    }

    #[Test]
    public function findsParentsThroughJsonField(): void
    {
        $relations = $this->service()->analyze(new ReportEntity(1, [7, 8, 9]));

        self::assertCount(1, $relations->parents);
        self::assertSame(3, $relations->parents[0]->count);
        self::assertSame([7, 8, 9], $relations->parents[0]->ids);
    }

    #[Test]
    public function jsonWithNonScalarValuesProducesNonListOfIds(): void
    {
        // array_filter сохраняет ключи, на выходе не list, хотя phpdoc обещает list<int|string>.
        // json_encode такого массива вернет объект вместо массива
        $relations = $this->service()->analyze(new ReportEntity(1, [7, ['nested'], 9]));

        self::assertSame([0 => 7, 2 => 9], $relations->parents[0]->ids);
        self::assertNotSame(array_values($relations->parents[0]->ids), $relations->parents[0]->ids);
    }

    #[Test]
    public function emptyJsonProducesNoParentGroup(): void
    {
        $relations = $this->service()->analyze(new ReportEntity(1, []));

        self::assertSame([], $relations->parents);
    }

    #[Test]
    public function zeroForeignKeyIsNotTreatedAsParentReference(): void
    {
        $relations = $this->service()->analyze(new OrderItemEntity(10, 0));

        self::assertSame([], $relations->parents);
    }

    #[Test]
    public function relationMapIsBuiltLazilyOnFirstAccess(): void
    {
        $rules = $this->service()->getChildRelationRules(OrderEntity::class);

        $children = array_map(static fn (array $rule) => $rule[0], $rules);

        self::assertContains(OrderItemEntity::class, $children);
        self::assertContains(ShipmentEntity::class, $children);
        self::assertContains(PaymentEntity::class, $children);
        self::assertNotContains(AdvertTagEntity::class, $children);
    }

    #[Test]
    public function relationMapIsEmptyForUnknownClass(): void
    {
        self::assertSame([], $this->service()->getChildRelationRules(\stdClass::class));
    }

    private function finder(): FakeReadRepository
    {
        return new FakeReadRepository($this->em);
    }

    private function service(?FakeReadRepository $finder = null): DeletionService
    {
        return new DeletionService($this->em, $finder ?? $this->finder());
    }
}
