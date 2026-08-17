<?php

declare(strict_types=1);

namespace Shared\Persistence;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Этого класса в архиве не было, хотя DeletionService на него завязан. Восстановил по местам
 * вызова - getId, findByAssociation, findByJoinTable, findByJsonContains - чтобы модуль вообще
 * можно было запустить и покрыть тестами.
 *
 * Не final специально: иначе не подменить и не замокать. В боевом коде тут должен быть интерфейс.
 */
class GenericReadRepository
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function getId(object $entity): int|string|null
    {
        $values = $this->em->getClassMetadata($entity::class)->getIdentifierValues($entity);

        if (count($values) > 1) {
            throw new \LogicException(sprintf('Composite identifier is not supported for %s.', $entity::class));
        }

        $id = array_values($values)[0] ?? null;

        return is_object($id) ? $this->getId($id) : $id;
    }

    /**
     * @return list<object>
     */
    public function findByAssociation(string $entityClass, string $field, object $parent): array
    {
        $meta = $this->em->getClassMetadata($entityClass);

        if (!$meta->hasAssociation($field) && !$meta->hasField($field)) {
            return [];
        }

        $value = $meta->hasAssociation($field) ? $parent : $this->getId($parent);

        return $this->em->createQueryBuilder()
            ->select('e')
            ->from($entityClass, 'e')
            ->where('e.' . $field . ' = :parent')
            ->setParameter('parent', $value)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<object>
     */
    public function findByJoinTable(
        string $entityClass,
        string $joinTable,
        string $joinColumn,
        string $inverseJoinColumn,
        object $parent
    ): array {
        $conn = $this->em->getConnection();
        $platform = $conn->getDatabasePlatform();

        $sql = sprintf(
            'SELECT %s AS child_id FROM %s WHERE %s = ?',
            $platform->quoteIdentifier($inverseJoinColumn),
            $platform->quoteIdentifier($joinTable),
            $platform->quoteIdentifier($joinColumn),
        );

        $childIds = $conn->fetchFirstColumn($sql, [$this->getId($parent)]);

        if ($childIds === []) {
            return [];
        }

        $meta = $this->em->getClassMetadata($entityClass);
        $idField = $meta->getSingleIdentifierFieldName();

        return $this->em->createQueryBuilder()
            ->select('e')
            ->from($entityClass, 'e')
            ->where('e.' . $idField . ' IN (:ids)')
            ->setParameter('ids', $childIds)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<object>
     */
    public function findByJsonContains(string $entityClass, string $field, mixed $value): array
    {
        $meta = $this->em->getClassMetadata($entityClass);
        $platform = $this->em->getConnection()->getDatabasePlatform();

        if (!$platform instanceof AbstractMySQLPlatform) {
            // fallback для запуска вне mysql, в тестах на sqlite. выгружаем и фильтруем в php.
            // в проде работает mysql-ветка ниже
            return array_values(array_filter(
                $this->em->getRepository($entityClass)->findAll(),
                function (object $entity) use ($meta, $field, $value): bool {
                    $raw = $meta->getFieldValue($entity, $field);
                    $raw = is_string($raw) ? json_decode($raw, true) : $raw;

                    return is_array($raw) && in_array((string) $value, array_map(strval(...), $raw), true);
                }
            ));
        }

        $table = $meta->getTableName();
        $column = $meta->getColumnName($field);
        $idColumn = $meta->getSingleIdentifierColumnName();

        $sql = sprintf(
            'SELECT %s AS id FROM %s WHERE JSON_CONTAINS(%s, ?)',
            $platform->quoteIdentifier($idColumn),
            $platform->quoteIdentifier($table),
            $platform->quoteIdentifier($column),
        );

        $ids = $this->em->getConnection()->fetchFirstColumn($sql, [json_encode($value)]);

        if ($ids === []) {
            return [];
        }

        return $this->em->createQueryBuilder()
            ->select('e')
            ->from($entityClass, 'e')
            ->where('e.' . $meta->getSingleIdentifierFieldName() . ' IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }
}
