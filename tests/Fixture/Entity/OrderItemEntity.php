<?php

declare(strict_types=1);

namespace Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use Shared\Deletion\Attribute\RelationTo;
use Shared\Deletion\Enum\DeletionCascade;
use Shared\Deletion\Enum\RelationType;

/** Позиция заказа. Скалярный fk, каскадное удаление вместе с заказом. */
#[ORM\Entity]
#[ORM\Table(name: 'order_items')]
#[RelationTo(
    entity: OrderEntity::class,
    field: 'orderId',
    type: RelationType::BLOCKING,
    cascade: DeletionCascade::DELETE_CHILD,
)]
class OrderItemEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'integer', name: 'order_id')]
    private int $orderId;

    public function __construct(int $id, int $orderId)
    {
        $this->id = $id;
        $this->orderId = $orderId;
    }

    public function getId(): int
    {
        return $this->id;
    }
}
