<?php

declare(strict_types=1);

namespace Tests\Fixture\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Корневая сущность, сама ни от кого не зависит. */
#[ORM\Entity]
#[ORM\Table(name: 'orders')]
class OrderEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string')]
    private string $number = '';

    public function __construct(int $id, string $number = '')
    {
        $this->id = $id;
        $this->number = $number;
    }

    public function getId(): int
    {
        return $this->id;
    }
}
