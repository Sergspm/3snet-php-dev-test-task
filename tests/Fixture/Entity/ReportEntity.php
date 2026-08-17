<?php

declare(strict_types=1);

namespace Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use Shared\Deletion\Attribute\RelationTo;
use Shared\Deletion\Enum\DeletionCascade;
use Shared\Deletion\Enum\RelationType;

/** Многие ко многим через json-колонку. Заказ, попавший в отчет, удалять нельзя. */
#[ORM\Entity]
#[ORM\Table(name: 'reports')]
#[RelationTo(
    entity: OrderEntity::class,
    field: 'orderIds',
    type: RelationType::BLOCKING,
    cascade: DeletionCascade::NONE,
)]
class ReportEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    /** @var array<int, int|string> */
    #[ORM\Column(type: 'json', name: 'order_ids')]
    private array $orderIds;

    /**
     * @param array<int, int|string> $orderIds
     */
    public function __construct(int $id, array $orderIds)
    {
        $this->id = $id;
        $this->orderIds = $orderIds;
    }

    public function getId(): int
    {
        return $this->id;
    }
}
