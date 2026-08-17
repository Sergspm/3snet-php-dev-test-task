<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\EntityManagerInterface;
use Shared\Persistence\GenericReadRepository;

/**
 * Тестовый дубль слоя чтения.
 *
 * getId() оставил настоящий, он завязан на метаданные doctrine и подменять его значит подменять
 * предмет теста. А выборки задаются руками, иначе тест DeletionService станет тестом sql.
 */
final class FakeReadRepository extends GenericReadRepository
{
    /** @var array<string, list<object>> */
    private array $byAssociation = [];

    /** @var array<string, list<object>> */
    private array $byJoinTable = [];

    /** @var array<string, list<object>> */
    private array $byJson = [];

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em);
    }

    public function withAssociation(string $entityClass, string $field, object ...$rows): self
    {
        $this->byAssociation[$entityClass . '::' . $field] = array_values($rows);

        return $this;
    }

    public function withJoinTable(string $entityClass, string $joinTable, object ...$rows): self
    {
        $this->byJoinTable[$entityClass . '::' . $joinTable] = array_values($rows);

        return $this;
    }

    public function withJsonContains(string $entityClass, string $field, object ...$rows): self
    {
        $this->byJson[$entityClass . '::' . $field] = array_values($rows);

        return $this;
    }

    public function findByAssociation(string $entityClass, string $field, object $parent): array
    {
        return $this->byAssociation[$entityClass . '::' . $field] ?? [];
    }

    public function findByJoinTable(
        string $entityClass,
        string $joinTable,
        string $joinColumn,
        string $inverseJoinColumn,
        object $parent
    ): array {
        return $this->byJoinTable[$entityClass . '::' . $joinTable] ?? [];
    }

    public function findByJsonContains(string $entityClass, string $field, mixed $value): array
    {
        return $this->byJson[$entityClass . '::' . $field] ?? [];
    }
}
