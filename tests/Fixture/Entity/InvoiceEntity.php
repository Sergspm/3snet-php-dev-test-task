<?php

declare(strict_types=1);

namespace Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use Shared\Deletion\Attribute\RelationTo;
use Shared\Deletion\Enum\DeletionCascade;
use Shared\Deletion\Enum\RelationType;

/**
 * Связь по описанию в README модуля: поле-ассоциация, а не скалярный fk.
 *
 *   private OrderEntity $order;
 *
 * Нужна, чтобы показать - на документированном сценарии DeletionService падает.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invoices')]
#[RelationTo(
    entity: OrderEntity::class,
    field: 'order',
    type: RelationType::BLOCKING,
    cascade: DeletionCascade::DELETE_CHILD,
)]
class InvoiceEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\ManyToOne(targetEntity: OrderEntity::class)]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: true)]
    private ?OrderEntity $order;

    public function __construct(int $id, ?OrderEntity $order)
    {
        $this->id = $id;
        $this->order = $order;
    }

    public function getId(): int
    {
        return $this->id;
    }
}
