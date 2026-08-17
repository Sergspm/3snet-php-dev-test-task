<?php

declare(strict_types=1);

namespace Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;
use Shared\Deletion\Attribute\RelationTo;
use Shared\Deletion\Enum\DeletionCascade;
use Shared\Deletion\Enum\RelationType;

/** Сценарий из README модуля, раздел 4 - связь через промежуточную таблицу. */
#[ORM\Entity]
#[ORM\Table(name: 'advert_tags')]
#[RelationTo(
    entity: AdvertEntity::class,
    field: 'id',
    type: RelationType::BLOCKING,
    cascade: DeletionCascade::DETACH_RELATIONS,
    joinTable: 'advert_tag_relation',
    joinColumn: 'advert_id',
    inverseJoinColumn: 'advert_tag_id',
)]
class AdvertTagEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string')]
    private string $name = '';

    public function __construct(int $id, string $name = '')
    {
        $this->id = $id;
        $this->name = $name;
    }

    public function getId(): int
    {
        return $this->id;
    }
}
