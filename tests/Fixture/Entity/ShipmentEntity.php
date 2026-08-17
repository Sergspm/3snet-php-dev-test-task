<?php

declare(strict_types=1);

namespace Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use Shared\Deletion\Attribute\RelationTo;
use Shared\Deletion\Enum\DeletionCascade;
use Shared\Deletion\Enum\RelationType;

/**
 * BLOCKING + NONE, то есть отгрузку нельзя удалять каскадом и она блокирует удаление заказа.
 */
#[ORM\Entity]
#[ORM\Table(name: 'shipments')]
#[RelationTo(
    entity: OrderEntity::class,
    field: 'orderId',
    type: RelationType::BLOCKING,
    cascade: DeletionCascade::NONE,
)]
class ShipmentEntity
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
