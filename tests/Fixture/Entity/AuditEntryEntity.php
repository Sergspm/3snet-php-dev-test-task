<?php

declare(strict_types=1);

namespace Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use Shared\Deletion\Attribute\RelationTo;
use Shared\Deletion\Enum\DeletionCascade;
use Shared\Deletion\Enum\RelationType;

/**
 * Сущность с идентификатором, который называется не id. Кейс реальный - uuid-ключи.
 * Ломает построение плана в оркестраторе.
 */
#[ORM\Entity]
#[ORM\Table(name: 'audit_entries')]
#[RelationTo(
    entity: OrderEntity::class,
    field: 'orderId',
    type: RelationType::REFERENCE,
    cascade: DeletionCascade::DELETE_CHILD,
)]
class AuditEntryEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'string')]
    private string $uuid;

    #[ORM\Column(type: 'integer', name: 'order_id')]
    private int $orderId;

    public function __construct(string $uuid, int $orderId)
    {
        $this->uuid = $uuid;
        $this->orderId = $orderId;
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }
}
