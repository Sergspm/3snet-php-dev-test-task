<?php

declare(strict_types=1);

namespace Tests\Unit;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shared\Deletion\DeletionService;
use Tests\Fixture\Entity\AdvertTagEntity;
use Tests\Fixture\Entity\InvoiceEntity;
use Tests\Fixture\Entity\OrderEntity;
use Tests\Fixture\Entity\OrderItemEntity;
use Tests\Support\FakeReadRepository;
use Tests\Support\OrmFactory;

/**
 * Воспроизведение дефектов из REVIEW.md.
 *
 * Тесты описывают корректное поведение и поэтому падают на текущем коде. Вынесены в группу
 * known-bugs и исключены из прогона по умолчанию, чтобы не ломать ci. По сути это исполняемая
 * спецификация того, что надо починить: баг исправлен - тест переезжает в основной набор.
 *
 * Запуск: vendor/bin/phpunit --group known-bugs
 */
#[CoversClass(DeletionService::class)]
#[Group('known-bugs')]
final class DeletionServiceKnownBugsTest extends TestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = OrmFactory::createEntityManager();
    }

    /**
     * Прокси doctrine не резолвится в реальный класс.
     *
     * Сущность из getReference() или из ленивой ассоциации приходит сюда прокси-классом. Карта
     * построена по реальным fqcn, поэтому lookup промахивается, дети не находятся и canDelete()
     * отвечает "можно удалять"
     */
    #[Test]
    public function detectsChildrenWhenRootIsDoctrineProxy(): void
    {
        $finder = (new FakeReadRepository($this->em))
            ->withAssociation(OrderItemEntity::class, 'orderId', new OrderItemEntity(10, 1));

        $service = new DeletionService($this->em, $finder);

        // контроль: на обычном объекте все работает
        self::assertFalse($service->canDelete(new OrderEntity(1))->canDelete);

        $proxy = $this->em->getReference(OrderEntity::class, 1);
        self::assertNotSame(OrderEntity::class, $proxy::class, 'ожидался прокси Doctrine');

        // ждем то же самое решение, а сейчас вернется true
        self::assertFalse($service->canDelete($proxy)->canDelete);
    }

    /**
     * getScalarFkValue() падает на поле-ассоциации.
     *
     * В README модуля документирован ровно такой маппинг:
     *
     *     #[RelationTo(entity: OrderEntity::class, field: 'order', ...)]
     *     private OrderEntity $order;
     *
     * Рефлексия отдает объект, а сигнатура обещает int|string|null. Получаем TypeError.
     */
    #[Test]
    public function readsParentIdFromAssociationField(): void
    {
        $service = new DeletionService($this->em, new FakeReadRepository($this->em));

        $relations = $service->analyze(new InvoiceEntity(1, new OrderEntity(42)));

        self::assertCount(1, $relations->parents);
        self::assertSame([42], $relations->parents[0]->ids);
    }

    /**
     * Поиск родителей через join-таблицу написан на dql.
     *
     * $qb->from('advert_tag_relation', 'jt') - dql ждет fqcn сущности, а не имя таблицы. Ветка
     * many-to-many из README не работает вообще, вместо ответа прилетает исключение парсера.
     *
     * И даже если запрос починить, ответ все равно будет "удалять можно"
     */
    #[Test]
    public function blocksDeletionOfEntityLinkedThroughJoinTable(): void
    {
        $service = new DeletionService($this->em, new FakeReadRepository($this->em));

        $result = $service->canDelete(new AdvertTagEntity(3, 'sale'));

        self::assertFalse($result->canDelete, 'тег со связями в advert_tag_relation удалять нельзя (README, раздел 4)');
    }
}
